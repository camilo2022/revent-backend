<?php

namespace App\Jobs;

use App\Mail\SyncUnicoSiigoMail;
use App\Services\Siigo\SiigoClient;
use App\Services\Siigo\SiigoSalesCacheService;
use App\Services\Siigo\SyncUnicoRunLog;
use Carbon\Carbon;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SyncUnicoSiigoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;
    public int $tries = 1;

    private array $unico_summary = [
        'enviadas' => 0,
        'insertadas' => 0,
        'rechazadas' => 0,
        'detalle_rechazadas' => [],
    ];

    /** Resumen de las ventas de todas las tiendas, para el tablero de cumplimiento (no se envía a Único). */
    private array $sales_documents = [];

    public function __construct(public array $params)
    {
        $this->onQueue('sync-unico');
    }

    public function handle(): void
    {
        try {
            $started_at = now()->toDateTimeString();
            $token_siigo = $this->auth_siigo();
            $token_unico = $this->auth_unico();

            // A Único solo van las facturas. Las notas crédito se consultan igual, pero solo para el tablero de cumplimiento
            $invoices = $this->invoices_siigo($token_siigo, $token_unico, $this->params);
            $this->invoices_siigo($token_siigo, $token_unico, $this->params, true, false);

            $this->cache_sales($started_at);

            $grouped = collect($invoices)
                ->groupBy('mall_id')
                ->map(function ($items, $mallId) {
                    return [
                        'mall_id' => $mallId,
                        'purchase_subtotal' => $items->sum('purchase_subtotal'),
                        'purchase_total' => $items->sum('purchase_total'),
                        'price' => $items->sum('price'),
                        'invoices' => $items->count(),
                    ];
                })
                ->values();

            $this->notify_result(true, [
                'total_invoices' => count($invoices),
                'grouped' => $grouped,
                'unico_summary' => $this->unico_summary,
            ]);
        } catch (\Throwable $e) {
            $this->notify_result(false, ['error' => $e->getMessage()]);
            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        $this->notify_result(false, ['error' => $exception->getMessage()]);
    }

    private function notify_result(bool $success, array $details): void
    {
        $this->record_result($success, $details);

        try {
            Mail::to([config('siigo.mail.technology')])->send(new SyncUnicoSiigoMail($success, $details));
        } catch (\Throwable $mailException) {
            Log::warning('No se pudo enviar notificación de SyncUnicoSiigoJob', [
                'error' => $mailException->getMessage(),
            ]);
        }
    }

    /** Deja el resultado en el historial de la pantalla de sincronización; nunca interrumpe el job. */
    private function record_result(bool $success, array $details): void
    {
        try {
            $log = app(SyncUnicoRunLog::class);
            $runId = $this->params['run_id'] ?? null;

            $success
                ? $log->succeeded($runId, $this->params, (int) ($details['total_invoices'] ?? 0), $details['unico_summary'] ?? [])
                : $log->failed($runId, $this->params, (string) ($details['error'] ?? 'Error desconocido'));
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar el resultado de SyncUnicoSiigoJob', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Siigo ya entregó las ventas de todas las tiendas: se aprovechan para el tablero de cumplimiento y el acumulado del mes,
     * sin consultarlas otra vez. Solo con días completos y sin otros filtros; un fallo aquí nunca afecta el envío a Único.
     */
    private function cache_sales(string $started_at): void
    {
        try {
            $filters = array_filter(
                array_diff_key($this->params, array_flip(['page_size', 'source', 'run_id'])),
                fn ($value) => $value !== null && $value !== ''
            );
            $start = Carbon::parse($filters['created_start'] ?? null);
            $end = Carbon::parse($filters['created_end'] ?? null);

            if (array_diff(array_keys($filters), ['created_start', 'created_end', 'page']) || (int) ($filters['page'] ?? 1) !== 1
                || !isset($filters['created_start'], $filters['created_end'])
                || $start->format('H:i:s') !== '00:00:00' || $end->format('H:i:s') !== '23:59:59') {
                return;
            }

            app(SiigoSalesCacheService::class)->storeDays($start->toDateString(), $end->toDateString(), $this->sales_documents, $started_at);
        } catch (\Throwable $e) {
            Log::warning('No se pudieron guardar las ventas de SyncUnicoSiigoJob para el tablero', ['error' => $e->getMessage()]);
        }
    }

    private function auth_siigo(): string
    {
        return app(SiigoClient::class)->token();
    }

    /** @param bool $send si se envían a Único (las notas crédito ya no se envían; se traen solo para el tablero) */
    private function invoices_siigo(string $token_siigo, string $token_unico, array $filters = [], bool $credit_notes = false, bool $send = true): array
    {
        $allowedFilters = [
            'created_start',
            'created_end',
            'updated_start',
            'updated_end',
            'name',
            'customer_identification',
            'customer_branch_office',
            'document_id',
            'date_start',
            'date_end',
            'page',
            'page_size'
        ];

        $queryParams = array_filter(
            array_intersect_key($filters, array_flip($allowedFilters)),
            fn ($value) => $value !== null && $value !== ''
        );

        $siigo = app(SiigoClient::class);
        $url = config('siigo.endpoints.api.' . ($credit_notes ? 'credit_notes' : 'invoices')) . '?' . http_build_query($queryParams);

        $allPurchases = [];

        do {
            $response = $siigo->api($token_siigo)->get($url);

            if ($response->status() === 429) {
                sleep(1);
                continue;
            }

            if (! $response->successful()) {
                throw new Exception('Error consultando ' . ($credit_notes ? 'notas crédito' : 'facturas') . ': ' . $response->body());
            }

            $data = $response->json();

            foreach ($data['results'] as $document) {
                $this->sales_documents[] = app(SiigoSalesCacheService::class)->summarize($document, $credit_notes);
            }

            $processedInvoices = $send ? $this->process_invoices($data['results'], $credit_notes) : [];

            if (!empty($processedInvoices)) {
                $this->purchases_unico($token_unico, $processedInvoices);
                $allPurchases = array_merge($allPurchases, $processedInvoices);
            }

            $url = $data['_links']['next']['href'] ?? null;

            if ($url) usleep(config('siigo.http.page_pause_us'));

            unset($data, $response);
        } while ($url);

        return $allPurchases;
    }

    private function process_invoices(array $invoices, bool $credit_note = false): array
    {
        $sign = $credit_note ? -1 : 1;
        $valid_documents = $this->valid_documents($invoices);

        $malls = [
            704 => (object) [
                "fantasy_name" => "REVENT CALZADO",
                "place_local_code" => "162",
                "place_number" => "247",
                "mall_id" => 1,
                "mall_name" => "UNICO CALI"
            ],
            596 => (object) [
                "fantasy_name" => "REVENT CALZADO",
                "place_local_code" => "476",
                "place_number" => "057",
                "mall_id" => 2,
                "mall_name" => "UNICO BARRANQUILLA"
            ]
        ];

        $result = [];

        foreach ($invoices as $invoice) {
            if (!isset($malls[$invoice['cost_center'] ?? null])) {
                continue;
            }

            foreach ($invoice['items'] ?? [] as $item) {
                $parts = preg_split('/[*-]/', $item['description'] ?? '');
                $count = count($parts);

                $name = $parts[0] ?? '#N/A';
                $color = $parts[1] ?? '#N/A';
                $category = '#N/A';
                $size = '#N/A';

                if ($count === 3) {
                    $size = $parts[2] ?? '#N/A';
                } elseif ($count === 4) {
                    $category = $parts[2] ?? '#N/A';
                    $size = $parts[3] ?? '#N/A';
                } elseif ($count >= 5) {
                    $category = $parts[$count - 2] ?? '#N/A';
                    $size = $parts[$count - 1] ?? '#N/A';
                }

                $result[] = [
                    'document_number' => in_array($invoice['customer']['identification'] ?? null, $valid_documents)
                        ? $invoice['customer']['identification']
                        : '22222222222',
                    'place_local_code' => $malls[$invoice['cost_center']]->place_local_code,
                    'mall_id' => $malls[$invoice['cost_center']]->mall_id,
                    'purchase_mode_id' => 1,
                    'purchase_date' => Carbon::parse($invoice['date'])->format('d/m/Y'),
                    'purchase_number' => $invoice['name'],
                    'purchase_discount' => null,
                    'purchase_taxes' => $sign * collect($item['taxes'] ?? [])->sum('value'),
                    'purchase_subtotal' => $sign * ($item['price'] ?? 0) * ($item['quantity'] ?? 0),
                    'purchase_total' => $sign * ($item['total'] ?? 0),
                    'purchase_channel_id' => 1,
                    'name' => $name,
                    'category' => $category,
                    'quantity' => isset($item['quantity']) ? $sign * $item['quantity'] : null,
                    'price' => $item['price'] ?? null,
                    'discount' => null,
                    'sku' => $item['code'] ?? null,
                    'size' => $size,
                    'color' => $color,
                    'description' => $item['description'] ?? null,
                ];
            }
        }

        return $result;
    }

    private function auth_unico(): string
    {
        $response = Http::withHeaders([
            'Content-Type' => 'application/json'
        ])->post(config('services.unico.base_url') . '/api/v1/api-users/auth/login', [
            'name'   => config('services.unico.name'),
            'password' => config('services.unico.password'),
        ]);

        if (! $response->successful()) {
            throw new Exception('Error autenticando en Unico: ' . $response->body());
        }

        return $response->json('data.access_token');
    }

    private function purchases_unico(string $token, array $purchases): array
    {
        $response = Http::withToken($token)
            ->acceptJson()
            ->post(config('services.unico.base_url') . '/api/v1/api-users/purchases', [
                'purchases' => $purchases,
            ]);

        if (! $response->successful()) {
            throw new Exception('Error cargando ventas en Unico: ' . $response->body());
        }

        $json = $response->json();

        $data = $json['data'] ?? [];

        $this->unico_summary['enviadas'] += $data['enviadas'] ?? 0;
        $this->unico_summary['insertadas'] += $data['insertadas'] ?? 0;
        $this->unico_summary['rechazadas'] += $data['rechazadas'] ?? 0;
        $this->unico_summary['detalle_rechazadas'] = array_merge(
            $this->unico_summary['detalle_rechazadas'],
            $data['detalle_rechazadas'] ?? []
        );

        return $json;
    }

    private function valid_documents(array $invoices): array
    {
        $documents = collect($invoices)
            ->pluck('customer.identification')
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        if (empty($documents)) {
            return [];
        }

        $response = Http::acceptJson()->post(config('services.unico.fidelizacion_url'), [
            'cedulas' => $documents,
        ]);

        if (!$response->successful()) {
            return [];
        }

        return $response->json('data', []);
    }
}
