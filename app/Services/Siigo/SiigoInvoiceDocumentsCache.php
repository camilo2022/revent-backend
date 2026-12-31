<?php

namespace App\Services\Siigo;

use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Facturas y notas crédito de Siigo guardadas por día de creación, para que el reporte de facturación (y el 360) no tenga
 * que volver a pedirlas cada vez. Solo se guardan los días ya cerrados; hoy y los últimos días (config recent_days, donde
 * todavía se corrigen o anulan facturas) siempre se consultan. De cada documento se guarda lo que usan los reportes, nada
 * del cliente.
 *
 * Las compras y los productos (que el reporte necesita completos) se guardan aparte y se reutilizan por unas horas.
 */
class SiigoInvoiceDocumentsCache
{
    private const DISK = 'local';
    private const DIR = 'siigo/facturas';
    public const TYPES = ['invoices', 'credit_notes'];

    /** Los reportes programados de la mañana salen seguidos: usan la misma descarga de compras y productos si es de hace menos de una hora. */
    public const SHARED_MINUTES = 60;

    public function __construct(private SiigoClient $client)
    {
    }

    /**
     * Documentos creados entre dos momentos (Y-m-d H:i:s, ambos incluidos). Los días guardados se leen del disco; los demás
     * (o todos, con $refresh) se consultan en Siigo y, si ya cerraron, se guardan.
     *
     * @param array{from_cache:int,from_siigo:int} $counts días leídos de cada lado (se suman)
     */
    public function documents(string $type, string $start, string $end, string $token, bool $refresh = false, array &$counts = []): array
    {
        $counts += ['from_cache' => 0, 'from_siigo' => 0];
        $documents = [];

        foreach ($this->days($start, $end) as $date) {
            $day = $refresh || $this->isRecent($date) ? null : $this->read($type, $date);

            if ($day === null) {
                // Se decide antes de consultar: si la consulta cruza la medianoche, el día no queda guardado a medias
                $closed = $this->isClosed($date);
                $day = $this->fetch($type, $date, $token);
                $counts['from_siigo']++;

                // Un día de facturas sin ninguna es casi siempre Siigo respondiendo vacío: no se guarda
                if ($closed && ($day || $type !== 'invoices')) {
                    $this->write($type, $date, $day);
                }
            } else {
                $counts['from_cache']++;
            }

            foreach ($day as $document) {
                $created = $this->created($document);

                if ($created >= $start && $created <= $end) {
                    $documents[] = $document;
                }
            }
        }

        return $documents;
    }

    /**
     * Un listado completo (compras o productos): se reutiliza el guardado si tiene menos de las horas configuradas;
     * si no hay, se consulta y se guarda. Con $minutes se cambia ese tiempo (0 = consultar siempre).
     */
    public function catalog(string $name, callable $fetch, ?int $minutes = null): array
    {
        $path = self::DIR . "/catalogos/{$name}.json.gz";
        $minutes ??= 60 * (int) config('siigo.invoices.catalog_cache_hours', 12);

        if ($minutes > 0 && ($saved = $this->load($path)) && Carbon::parse($saved['saved_at'])->gt(now()->subMinutes($minutes))) {
            return $saved['data'];
        }

        $data = $fetch();
        $this->save($path, ['saved_at' => now()->toDateTimeString(), 'data' => $data]);

        return $data;
    }

    /** Qué hay guardado para un rango: cuántos días de cada tipo y cuáles faltan; y desde cuándo están las compras y productos. */
    public function status(string $start, string $end): array
    {
        $days = $this->days($start, $end);

        if (count($days) > 400) {
            throw new \InvalidArgumentException('El periodo es demasiado largo.');
        }

        $missing = array_values(array_filter($days, fn ($date) => !$this->has('invoices', $date) || !$this->has('credit_notes', $date)));
        $catalogs = [];

        foreach (['purchases', 'products'] as $name) {
            $catalogs[$name] = Storage::disk(self::DISK)->exists(self::DIR . "/catalogos/{$name}.json.gz")
                ? Carbon::createFromTimestamp(Storage::disk(self::DISK)->lastModified(self::DIR . "/catalogos/{$name}.json.gz"))->toDateTimeString()
                : null;
        }

        return [
            'days' => count($days),
            'cached' => count($days) - count($missing),
            'missing' => $missing,
            // Hoy nunca queda guardado: siempre se consulta
            'includes_today' => in_array(now()->toDateString(), $days, true),
            // Días del periodo que se consultan siempre, aunque estén guardados
            'always_fetched' => count(array_filter($days, fn ($date) => $this->isRecent($date))),
            'catalogs' => $catalogs,
            'catalog_hours' => (int) config('siigo.invoices.catalog_cache_hours', 12),
            'recent_days' => (int) config('siigo.invoices.recent_days', 3),
        ];
    }

    /** Días del rango, sin pasar de hoy. */
    private function days(string $start, string $end): array
    {
        $days = [];
        $last = min(Carbon::parse($end)->toDateString(), now()->toDateString());

        for ($day = Carbon::parse($start)->startOfDay(); $day->toDateString() <= $last; $day->addDay()) {
            $days[] = $day->toDateString();
        }

        return $days;
    }

    private function fetch(string $type, string $date, string $token): array
    {
        // Siigo no incluye la fecha final: se pide hasta el día siguiente y se deja solo lo creado ese día
        $query = ['created_start' => $date, 'created_end' => Carbon::parse($date)->addDay()->toDateString(), 'page_size' => 100];
        $documents = $this->client->paginate(config("siigo.endpoints.api.{$type}"), $query, $token);

        return array_values(array_filter(
            array_map(fn ($document) => $this->trim($document), $documents),
            fn ($document) => substr($this->created($document), 0, 10) === $date
        ));
    }

    /** Lo que usan los reportes de facturación; nada del cliente. */
    private function trim(array $document): array
    {
        return [
            'id' => $document['id'] ?? null,
            'name' => $document['name'] ?? null,
            'prefix' => $document['prefix'] ?? null,
            'number' => $document['number'] ?? null,
            'date' => $document['date'] ?? null,
            'cost_center' => $document['cost_center'] ?? null,
            'seller' => $document['seller'] ?? null,
            'total' => $document['total'] ?? null,
            'annulled' => $document['annulled'] ?? null,
            'public_url' => $document['public_url'] ?? null,
            'invoice' => isset($document['invoice']['name']) ? ['name' => $document['invoice']['name']] : null,
            'metadata' => ['created' => data_get($document, 'metadata.created')],
            // El reporte 360 solo cuenta los medios de pago
            'payments' => array_map(fn ($payment) => ['id' => $payment['id'] ?? null, 'name' => $payment['name'] ?? null, 'value' => $payment['value'] ?? null], $document['payments'] ?? []),
            'items' => array_map(fn ($item) => [
                'code' => $item['code'] ?? null,
                'description' => $item['description'] ?? null,
                'quantity' => $item['quantity'] ?? null,
                'discount' => isset($item['discount']) ? ['value' => $item['discount']['value'] ?? null, 'percentage' => $item['discount']['percentage'] ?? null] : null,
                'price' => $item['price'] ?? null,
                'total' => $item['total'] ?? null,
                'taxes' => array_map(fn ($tax) => ['id' => $tax['id'] ?? null, 'name' => $tax['name'] ?? null, 'value' => $tax['value'] ?? null], $item['taxes'] ?? []),
                'warehouse' => isset($item['warehouse']) ? ['id' => $item['warehouse']['id'] ?? null, 'name' => $item['warehouse']['name'] ?? null] : null,
            ], $document['items'] ?? []),
        ];
    }

    /** Fecha y hora de creación como Y-m-d H:i:s. */
    private function created(array $document): string
    {
        return substr(str_replace('T', ' ', (string) data_get($document, 'metadata.created')), 0, 19);
    }

    /** Un día se guarda cuando ya terminó (se consulta al día siguiente o después). */
    private function isClosed(string $date): bool
    {
        return $date < now()->toDateString();
    }

    /** Los últimos días cerrados se vuelven a consultar siempre: ahí todavía se corrigen y anulan facturas. */
    private function isRecent(string $date): bool
    {
        return $date >= now()->subDays((int) config('siigo.invoices.recent_days', 3))->toDateString();
    }

    private function path(string $type, string $date): string
    {
        return self::DIR . "/{$type}/" . substr($date, 0, 7) . "/{$date}.json.gz";
    }

    private function has(string $type, string $date): bool
    {
        return Storage::disk(self::DISK)->exists($this->path($type, $date));
    }

    private function read(string $type, string $date): ?array
    {
        return $this->load($this->path($type, $date))['documents'] ?? null;
    }

    private function write(string $type, string $date, array $documents): void
    {
        $this->save($this->path($type, $date), ['saved_at' => now()->toDateTimeString(), 'documents' => $documents]);
    }

    private function load(string $path): ?array
    {
        if (!Storage::disk(self::DISK)->exists($path)) {
            return null;
        }

        // Un archivo dañado o a medio escribir cuenta como no guardado: se vuelve a consultar
        try {
            $json = gzdecode(Storage::disk(self::DISK)->get($path));
            $data = $json === false ? null : json_decode($json, true);
        } catch (\Throwable) {
            $data = null;
        }

        return is_array($data) ? $data : null;
    }

    /** Se escribe a un temporal y se renombra: quien lee nunca ve un archivo a medias. */
    private function save(string $path, array $data): void
    {
        $disk = Storage::disk(self::DISK);
        $temporary = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';

        $disk->put($temporary, gzencode(json_encode($data, JSON_UNESCAPED_UNICODE), 6));
        $disk->delete($path);
        $disk->move($temporary, $path);
    }
}
