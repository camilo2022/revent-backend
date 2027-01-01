<?php

namespace App\Services\Siigo;

use App\Services\SiigoTransferNTPdfService;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Traslados por recepcionar: notas (NT-) que entraron a una bodega "TRANSITO ..." y todavía tienen unidades ahí.
 *
 * Los movimientos de las bodegas de tránsito dicen qué entró y qué salió. Cada salida se asocia a su nota así:
 *  1. Por la observación que pone la recepción de traslados ("APROBACION DE TRASLADO DE TRANSITO: NT-123").
 *  2. Si se recibió directo en Siigo y no la tiene, por producto: a la nota anterior que más se le parece. Solo hasta
 *     cuadrar con lo que hoy queda en la bodega, y se marca como estimada.
 *
 * Así una nota nunca muestra pendientes unidades que ya no están en tránsito.
 */
class SiigoPendingTransfersService
{
    private const KEY = 'SIIGO:PENDING-TRANSFERS';
    private const DOCUMENT_PREFIX = 'SIIGO:PENDING-TRANSFERS:NT:';
    private const DOCUMENT_DAYS = 100;
    private const TRANSFER_PREFIX = 'NT-';
    private const TRANSIT_PREFIX = 'TRANSITO ';
    private const PATH_TRANSFER_VIEW = '/ACEntryApi/api/v1/WarehouseTransfer/GetDataView';
    private const ATTEMPTS = 4;

    public function __construct(
        private SiigoClient $client,
        private SiigoCatalogService $catalog,
        private SiigoTraceabilityService $traceability,
        private SiigoReportService $reports,
        private SiigoTransferNTPdfService $notes,
        private SiigoProductModels $models
    ) {
    }

    /** Lo último guardado; con $refresh se consulta Siigo si ya pasaron los minutos configurados. */
    public function board(bool $refresh = false): array
    {
        $saved = $this->store()->get(self::KEY);
        $error = false;

        if (!$saved || ($refresh && !$this->isFresh($saved))) {
            try {
                $saved = $this->sync();
            } catch (\Throwable $e) {
                if (!$saved) {
                    throw $e;
                }

                report($e);
                $error = true;
            }
        }

        return $saved + ['fresh' => $this->isFresh($saved), 'error' => $error];
    }

    /** Consulta Siigo y guarda el resultado. Si algo falta, lo anterior queda intacto. */
    public function sync(): array
    {
        $startedAt = now()->toDateTimeString();

        return $this->store()->lock(self::KEY . ':LOCK', 600)->block(300, function () use ($startedAt) {
            $saved = $this->store()->get(self::KEY);

            // Otra persona lo actualizó mientras se esperaba el turno
            if ($saved && $saved['updated_at'] >= $startedAt) {
                return $saved;
            }

            $data = ['updated_at' => now()->toDateTimeString()] + $this->fetch();
            $this->store()->forever(self::KEY, $data);

            return $data;
        });
    }

    private function isFresh(array $saved): bool
    {
        return Carbon::parse($saved['updated_at'])->gt(now()->subMinutes(config('siigo.pending_transfers.refresh_minutes')));
    }

    /* ----------------------------------------------------------------- Consulta */

    private function fetch(): array
    {
        $token = $this->client->token();
        $since = now()->subMonthsNoOverflow(config('siigo.pending_transfers.months'))->toDateString();
        $warehouses = $this->catalog->warehouses($token);
        $transits = collect($warehouses)->filter(fn ($warehouse) => $this->isTransit($warehouse['name']))->mapWithKeys(fn ($warehouse) => [(int) $warehouse['id'] => $this->clean($warehouse['name'])])->all();
        $movements = [];

        foreach ($this->pool($token, array_map(fn ($id) => ['post', $this->reports->url(), $this->traceability->movementsBody($id, $since, $warehouses)], array_combine(array_keys($transits), array_keys($transits)))) as $id => $response) {
            $movements[$id] = $this->group($response->json('data.Value.Table') ?? []);
        }

        // Ninguna bodega de tránsito con movimientos no existe: es Siigo respondiendo vacío
        if (!array_filter($movements, fn ($warehouse) => $warehouse['notes'])) {
            throw new SiigoIncompleteDataException('Siigo no devolvió movimientos de las bodegas de tránsito');
        }

        // Solo se leen las recepciones que tocan productos de una nota que todavía puede tener unidades en tránsito
        $needed = [];

        foreach ($movements as $id => $warehouse) {
            $codes = array_flip(array_merge(...array_map(fn ($note) => array_keys($note['lines']), array_values($this->candidates($warehouse))), ...[[]]));
            $movements[$id]['exits'] = array_filter($warehouse['exits'], fn ($exit) => array_intersect_key($exit['lines'], $codes));

            foreach ($movements[$id]['exits'] as $exit) {
                if ($exit['transfer']) {
                    $needed[] = $exit['id'];
                }
            }
        }

        $documents = $this->documents($token, $needed);
        $transfers = [];
        $older = 0;

        foreach ($movements as $id => $warehouse) {
            [$pending, $old] = $this->reconcile($warehouse, $documents, $this->finalWarehouse($transits[$id]));
            $older += $old;

            foreach ($pending as $note) {
                $transfers[] = $note + ['transit' => $transits[$id]];
            }
        }

        return ['since' => $since, 'older_units' => $older, 'transfers' => $this->describe($token, $transfers)];
    }

    /**
     * Movimientos de una bodega: saldo de hoy por producto, notas que entraron y documentos que salieron.
     *
     * @return array{names:array<string,string>,balance:array<string,int>,notes:array<int,array>,exits:array<int,array>}
     */
    private function group(array $rows): array
    {
        $data = ['names' => [], 'balance' => [], 'notes' => [], 'exits' => []];

        foreach ($rows as $row) {
            $code = strtoupper(trim((string) ($row['ProductCode'] ?? '')));

            if ($code === '') {
                continue;
            }

            $in = (int) round((float) ($row['EntryQuantity'] ?? 0));
            $out = (int) round((float) ($row['OutputQuantity'] ?? 0));
            // El saldo anterior viene en la primera fila de cada producto
            $data['balance'][$code] = ($data['balance'][$code] ?? (int) round((float) ($row['InitialQuantityHidden'] ?? 0))) + $in - $out;
            $data['names'][$code] ??= (string) ($row['ProductName'] ?? '');

            $voucher = (string) ($row['Voucher'] ?? '');
            $id = $row['VoucherID'] ?? null;

            if ($id === null || $voucher === '') {
                continue;
            }

            $isTransfer = str_starts_with($voucher, self::TRANSFER_PREFIX);

            foreach (['notes' => $isTransfer ? $in : 0, 'exits' => $out] as $side => $quantity) {
                if ($quantity > 0) {
                    $data[$side][$id] ??= ['id' => $id, 'voucher' => $voucher, 'date' => substr((string) $row['ElaborationDate'], 0, 10), 'transfer' => $isTransfer, 'lines' => []];
                    $data[$side][$id]['lines'][$code] = ($data[$side][$id]['lines'][$code] ?? 0) + $quantity;
                }
            }
        }

        return $data;
    }

    /** Notas con algún producto que todavía tiene saldo en la bodega de tránsito. */
    private function candidates(array $warehouse): array
    {
        return array_filter($warehouse['notes'], function ($note) use ($warehouse) {
            foreach ($note['lines'] as $code => $quantity) {
                if ($warehouse['balance'][$code] > 0) {
                    return true;
                }
            }

            return false;
        });
    }

    /* ----------------------------------------------------------------- Cruce */

    /**
     * @param array<int|string,array> $documents recepciones leídas, por id
     * @return array{0:array<int,array>,1:int} [notas con unidades pendientes, unidades en tránsito de notas más antiguas]
     */
    private function reconcile(array $warehouse, array $documents, string $final): array
    {
        // Lo que sale de tránsito solo se recibe si entra a la bodega final; si entró a otra se muestra, pero no cuenta como recibido
        foreach ($warehouse['exits'] as $id => $exit) {
            $destinations = array_map(fn ($name) => $this->clean($name), $documents[$id]['destinations'] ?? []);
            $warehouse['exits'][$id]['elsewhere'] = $destinations && !in_array($this->clean($final), $destinations, true) ? implode(', ', $destinations) : null;
        }

        $candidates = $this->candidates($warehouse);
        $notes = $warehouse['notes'];
        $order = fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']];
        uasort($notes, $order);
        uasort($warehouse['exits'], $order);

        $byVoucher = array_column($notes, 'id', 'voucher');
        $pending = array_map(fn ($note) => $note['lines'], $notes);
        $received = [];
        $unmatched = [];

        // 1. Recepciones que dicen en la observación qué nota aprueban
        foreach ($warehouse['exits'] as $exit) {
            $left = $exit['lines'];
            preg_match_all('/NT-\d+/i', $this->approvals($documents[$exit['id']]['observation'] ?? ''), $references);

            foreach (array_unique(array_map('strtoupper', $references[0])) as $reference) {
                if (isset($byVoucher[$reference])) {
                    $this->receive($pending, $received, $byVoucher[$reference], $exit, $left, $left, false);
                }
            }

            // Si aprueba una nota de antes del periodo, no hay nada que asociar
            if (($left = array_filter($left)) && (!$references[0] || array_intersect_key(array_flip(array_map('strtoupper', $references[0])), $byVoucher))) {
                $unmatched[] = ['lines' => $left] + $exit;
            }
        }

        // 2. Lo que las notas dan por pendiente pero ya no está en la bodega: salió sin la observación
        $byCode = [];

        foreach ($pending as $id => $lines) {
            foreach ($lines as $code => $quantity) {
                $byCode[$code] = ($byCode[$code] ?? 0) + $quantity;
            }
        }

        $gone = [];

        foreach ($byCode as $code => $quantity) {
            $gone[$code] = max(0, $quantity - max(0, $warehouse['balance'][$code]));
        }

        foreach ($unmatched as $exit) {
            $left = $exit['lines'];

            do {
                $best = null;
                $most = 0;

                foreach ($notes as $id => $note) {
                    if ($note['date'] > $exit['date']) {
                        break;
                    }

                    $common = 0;

                    foreach ($left as $code => $quantity) {
                        $common += min($quantity, $pending[$id][$code] ?? 0, $gone[$code] ?? 0);
                    }

                    if ($common > $most) {
                        [$best, $most] = [$id, $common];
                    }
                }

                if ($best !== null) {
                    $limits = array_map(fn ($code, $quantity) => min($quantity, $gone[$code] ?? 0), array_keys($left), $left);
                    $taken = $this->receive($pending, $received, $best, $exit, array_combine(array_keys($left), $limits), $left, true);

                    foreach ($taken as $code => $quantity) {
                        $gone[$code] -= $quantity;
                    }
                }
            } while ($best !== null);
        }

        // Diferencias de Siigo sin documento (por ejemplo, un saldo anterior negativo): se descuentan de la nota más antigua
        foreach ($notes as $id => $note) {
            foreach ($pending[$id] as $code => $quantity) {
                $adjust = min($quantity, $gone[$code] ?? 0);

                if ($adjust > 0) {
                    $pending[$id][$code] -= $adjust;
                    $gone[$code] -= $adjust;
                }
            }
        }

        $result = [];
        $inNotes = 0;

        foreach ($candidates as $id => $note) {
            $units = array_sum($pending[$id]);

            if ($units <= 0) {
                continue;
            }

            $inNotes += $units;
            $sent = array_sum($note['lines']);
            $receptions = array_values($received[$id] ?? []);
            $items = [];
            $elsewhere = 0;

            foreach ($note['lines'] as $code => $quantity) {
                $other = array_sum(array_map(fn ($reception) => $reception['elsewhere'] ? $reception['lines'][$code] ?? 0 : 0, $receptions));
                $elsewhere += $other;
                $items[] = $this->product((string) $code, $warehouse['names'][$code]) + [
                    'sent' => $quantity,
                    'received' => $quantity - $pending[$id][$code] - $other,
                    'pending' => $pending[$id][$code],
                    'receptions' => array_values(array_map(
                        fn ($reception) => ['voucher' => $reception['voucher'], 'url' => $reception['url'], 'quantity' => $reception['lines'][$code], 'estimated' => $reception['estimated'], 'elsewhere' => $reception['elsewhere']],
                        array_filter($receptions, fn ($reception) => isset($reception['lines'][$code]))
                    )),
                ];
            }

            usort($items, fn ($a, $b) => [$a['name'], $a['size']] <=> [$b['name'], $b['size']]);

            $result[] = [
                'id' => $id,
                'voucher' => $note['voucher'],
                'url' => SiigoLinks::transferNote($id),
                'date' => $note['date'],
                'sent' => $sent,
                'received' => $sent - $units - $elsewhere,
                'pending' => $units,
                'receptions' => array_map(fn ($reception) => array_diff_key($reception, ['lines' => 1]) + ['quantity' => array_sum($reception['lines'])], $receptions),
                'items' => $items,
            ];
        }

        $inWarehouse = array_sum(array_map(fn ($quantity) => max(0, $quantity), $warehouse['balance']));

        return [$result, max(0, $inWarehouse - $inNotes)];
    }

    /**
     * Pasa unidades de pendientes a recibidas en una nota. $limits es lo máximo por producto y $left lo que queda de la salida.
     *
     * @return array<string,int> unidades tomadas por producto
     */
    private function receive(array &$pending, array &$received, int|string $note, array $exit, array $limits, array &$left, bool $estimated): array
    {
        $taken = [];

        foreach ($limits as $code => $limit) {
            $quantity = min($limit, $pending[$note][$code] ?? 0);

            if ($quantity > 0) {
                $taken[$code] = $quantity;
                $pending[$note][$code] -= $quantity;
                $left[$code] -= $quantity;
            }
        }

        if ($taken) {
            $key = $exit['id'] . ($estimated ? 'E' : '');
            $received[$note][$key] ??= [
                'voucher' => $exit['voucher'],
                'url' => $exit['transfer'] ? SiigoLinks::transferNote($exit['id']) : '',
                'date' => $exit['date'],
                'estimated' => $estimated,
                'elsewhere' => $exit['elsewhere'],
                'lines' => [],
            ];

            foreach ($taken as $code => $quantity) {
                $received[$note][$key]['lines'][$code] = ($received[$note][$key]['lines'][$code] ?? 0) + $quantity;
            }
        }

        return $taken;
    }

    /** Solo la parte de la observación que dice qué se aprueba: el resto puede nombrar otras notas. */
    private function approvals(string $observation): string
    {
        return preg_match('/APROBACI[OÓ]N\s+DE\s+TRASLADO.*$/isu', $observation, $match) ? $match[0] : '';
    }

    private function product(string $code, string $name): array
    {
        $parts = array_map('trim', preg_split('/[-*]/', $name, -1, PREG_SPLIT_NO_EMPTY));
        $count = count($parts);
        $valid = $count === 5 || $count === 4;

        return [
            'code' => $code,
            'name' => $name,
            'reference' => $valid ? $parts[0] : null,
            'color' => $valid ? $parts[1] : null,
            'category' => $valid ? $this->models->of($code, mb_strtoupper($parts[$count - 2])) : null,
            'size' => $valid ? $parts[$count - 1] : null,
        ];
    }

    /* ----------------------------------------------------------------- Documentos */

    /** Agrega a cada nota de dónde salió, a dónde va, la observación, quién la hizo y su antigüedad. */
    private function describe(string $token, array $transfers): array
    {
        $documents = $this->documents($token, array_column($transfers, 'id'));
        $users = $this->users($token, array_column($transfers, 'id'));
        [$late, $veryLate] = config('siigo.pending_transfers.late_days');

        $transfers = array_map(function ($transfer) use ($documents, $users, $late, $veryLate) {
            $days = (int) Carbon::parse($transfer['date'])->diffInDays(now()->startOfDay());

            return $transfer + [
                'origin' => $documents[$transfer['id']]['origin'],
                'destination' => $this->finalWarehouse($transfer['transit']),
                'observation' => $documents[$transfer['id']]['observation'],
                'user' => $users[$transfer['id']] ?? '',
                'days' => $days,
                'age' => $days >= $veryLate ? 'red' : ($days >= $late ? 'orange' : 'green'),
            ];
        }, $transfers);

        usort($transfers, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        return $transfers;
    }

    /** @return array<int|string,array{observation:string,origin:string,destinations:array<int,string>}> */
    private function documents(string $token, array $ids): array
    {
        return $this->remember($token, $ids, 'NOTE', SiigoTransferNTPdfService::HTML_VIEW_PATH, fn ($id) => ['ACEntryID' => $id, 'OverWrite' => 'true'], function (Response $response) {
            $html = $response->json('response') ?? $response->json('result.response');
            $items = $this->notes->parse_transfer_items($html);

            return $items ? [
                'observation' => $this->observation($html),
                'origin' => implode(', ', array_unique(array_column($items, 'WarehouseOrigin'))),
                'destinations' => array_values(array_unique(array_column($items, 'WarehouseDestination'))),
            ] : null;
        });
    }

    /** @return array<int|string,string> */
    private function users(string $token, array $ids): array
    {
        return $this->remember($token, $ids, 'USER', self::PATH_TRANSFER_VIEW, fn ($id) => ['id' => $id], fn (Response $response) => $response->json('DocName')
            ? trim(preg_replace('/\s+/u', ' ', (string) $response->json('CreatedByUser')))
            : null);
    }

    /** Lee de Siigo los documentos que falten y los guarda uno a uno: si se corta a la mitad, la próxima vez sigue donde iba. */
    private function remember(string $token, array $ids, string $type, string $path, callable $query, callable $parse): array
    {
        $result = [];
        $missing = [];

        foreach (array_unique($ids) as $id) {
            $saved = $this->store()->get(self::DOCUMENT_PREFIX . "{$type}:{$id}");
            $saved === null ? $missing[$id] = ['get', $this->client->url('services', $path), $query($id)] : $result[$id] = $saved;
        }

        $this->pool($token, $missing, function ($id, Response $response) use (&$result, $type, $parse) {
            $value = $parse($response);

            if ($value === null) {
                return false;
            }

            $this->store()->put(self::DOCUMENT_PREFIX . "{$type}:{$id}", $value, now()->addDays(self::DOCUMENT_DAYS));
            $result[$id] = $value;

            return true;
        });

        return $result;
    }

    private function observation(string $html): string
    {
        if (!preg_match('/Observaciones:\s*<\/strong>.*?<tr[^>]*>\s*<td[^>]*>(.*?)<\/td>/isu', $html, $match)) {
            return '';
        }

        $text = html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $match[1])), ENT_QUOTES, 'UTF-8');

        return trim(preg_replace(['/[^\S\n]+/u', '/\s*\n\s*/u'], [' ', "\n"], $text));
    }

    /**
     * Consultas en paralelo, por grupos. Siigo a veces responde un error que un instante después ya no da: se reintenta, y si
     * algo sigue faltando no se devuelve nada a medias.
     *
     * @param array<int|string,array{0:string,1:string,2:array}> $requests
     * @param ?callable $accept recibe (id, respuesta) y dice si sirve
     * @return array<int|string,Response>
     */
    private function pool(string $token, array $requests, ?callable $accept = null): array
    {
        $done = [];

        for ($attempt = 1; $attempt <= self::ATTEMPTS && $requests; $attempt++) {
            if ($attempt > 1) {
                Sleep::for(2 * ($attempt - 1))->seconds();
            }

            foreach (array_chunk($requests, config('siigo.pending_transfers.pool'), true) as $chunk) {
                $responses = Http::pool(function (Pool $pool) use ($chunk, $token) {
                    foreach ($chunk as $id => [$method, $url, $data]) {
                        $pool->as((string) $id)->withToken($token)->acceptJson()->asJson()->timeout(120)->{$method}($url, $data);
                    }
                });

                foreach (array_keys($chunk) as $id) {
                    $response = $responses[(string) $id] ?? null;

                    if ($response instanceof Response && $response->successful() && (!$accept || $accept($id, $response))) {
                        // Con $accept lo que importa ya quedó guardado: no se retiene la respuesta en memoria
                        $done[$id] = $accept ? true : $response;
                        unset($requests[$id]);
                    }
                }
            }
        }

        if ($requests) {
            throw new SiigoIncompleteDataException('Siigo no respondió ' . count($requests) . ' consultas de traslados');
        }

        return $done;
    }

    /** La bodega a la que va lo que está en "TRANSITO ...". */
    private function finalWarehouse(string $transit): string
    {
        return mb_substr($transit, mb_strlen(self::TRANSIT_PREFIX));
    }

    private function isTransit(string $name): bool
    {
        return str_starts_with($this->clean($name), self::TRANSIT_PREFIX);
    }

    private function clean(string $name): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    private function store(): Repository
    {
        return Cache::store(config('siigo.sales_compliance.sales_store'));
    }
}
