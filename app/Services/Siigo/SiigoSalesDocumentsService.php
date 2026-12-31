<?php

namespace App\Services\Siigo;

use Carbon\Carbon;

/**
 * Documentos de venta de todos los centros de costo (reporte 5430 de Siigo): nombre del cliente,
 * fecha y hora exacta de cada factura y su enlace en Siigo Nube. La API pública no entrega
 * esos datos, por eso la hoja 360 los toma de este reporte.
 */
class SiigoSalesDocumentsService
{
    public function __construct(private SiigoClient $client)
    {
    }

    /** Días por consulta: con todos los centros de costo a la vez Siigo responde una semana, pero no el mes completo. */
    private const DAYS = 7;

    /** @return array<string,array{url:string,date:string,name:string}> indexado por nombre del documento (ej. FV-1-123) */
    public function between(string $token, string $start, string $end): array
    {
        $documents = [];
        $last = Carbon::parse($end)->startOfDay();

        for ($from = Carbon::parse($start)->startOfDay(); $from->lte($last); $from->addDays(self::DAYS)) {
            foreach ($this->range($token, $from->copy(), $from->copy()->addDays(self::DAYS - 1)->min($last)) as $item) {
                $documents[$item['DocName']] = [
                    'url' => SiigoLinks::salesInvoice($item['ACEntryID']),
                    'date' => $item['DocDate'],
                    'name' => strtoupper($item['FullName']),
                ];
            }
        }

        return $documents;
    }

    /** Si Siigo no puede con el rango (semanas de mucha venta), se pide por mitades hasta llegar a un solo día. */
    private function range(string $token, Carbon $from, Carbon $to): array
    {
        try {
            return $this->fetch($token, $from->format('Ymd'), $to->format('Ymd'));
        } catch (\Throwable $e) {
            if ($from->isSameDay($to)) {
                throw $e;
            }

            $middle = $from->copy()->addDays(intdiv((int) $from->diffInDays($to), 2));

            return array_merge($this->range($token, $from, $middle), $this->range($token, $middle->copy()->addDay(), $to));
        }
    }

    private function fetch(string $token, string $dateFrom, string $dateTo): array
    {
        $filter = base64_encode(json_encode([
            ['Field' => 'AccountID', 'Value' => []],
            ['Field' => 'DocDate', 'Value' => [$dateFrom, $dateTo, null]],
            ['Field' => '_var_IncudeCreditNote', 'Value' => ['1']],
            ['Field' => 'CostCenterCode', 'Value' => []],
            ['Field' => 'Currency', 'Value' => ['ALL']],
        ], JSON_UNESCAPED_UNICODE));

        $params = json_encode([
            'IncludeRetICAAndRetIVA' => '1',
            'Title' => base64_encode('Todos'),
            'Filter' => $filter,
            'LngTitle' => '28848',
            'Condition' => '',
            'TabID' => '1636',
        ], JSON_UNESCAPED_UNICODE);

        $body = [
            'AddOns' => [config('siigo.report_addons.pos_web')],
            'FilterCriterias' => '[]',
            'GetTotalCount' => false,
            'GridOrderCriteria' => null,
            'Id' => 5430,
            'Params' => $params,
            'Skip' => 0,
            'Sort' => ' ',
            'Take' => 0,
        ];

        // Si una falla pasajera (Siigo responde "Inconveniente técnico") tumbara el reporte, no saldría nunca
        $response = app(SiigoRetryPolicy::class)->retryWhenUnavailable(
            $this->client->services($token)->timeout(180)->asJson(),
            false
        )->post(config('siigo.endpoints.services.acreport'), $body);

        if (!$response->successful()) {
            throw new \Exception($response->body());
        }

        return $response->json('data.Value.Table') ?? [];
    }
}
