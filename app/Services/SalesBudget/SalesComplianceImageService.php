<?php

namespace App\Services\SalesBudget;

use Carbon\Carbon;

/**
 * Imagen PNG del tablero de cumplimiento del día, dibujada en el servidor con GD: la misma tabla que arma "Crear imagen" en el
 * navegador (cortes con sus colores, falta para el corte en curso, presupuesto, diferencia, % del día, facturas y ticket),
 * para el reporte que sale por correo cada hora. Usa la letra DejaVu que ya trae dompdf.
 */
class SalesComplianceImageService
{
    /** Colores de nivel del tablero: 1 azul, 2 verde, 3 naranja, 4 amarillo, 5 rojo. */
    private const LEVELS = [1 => '#7dd3fc', 2 => '#86efac', 3 => '#fdac5f', 4 => '#fef08a', 5 => '#fb9a9a'];

    private const PAD = 36;
    private const ROW = 40;

    private $img;
    private array $colors = [];
    private string $font;
    private string $bold;

    public function __construct()
    {
        $this->font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf');
        $this->bold = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
    }

    /** @param array $day lo que devuelve SalesComplianceService::day() */
    public function png(array $day): string
    {
        $stores = $day['stores'];
        $cuts = $day['cuts'];
        $running = collect($cuts)->firstWhere('state', 'en curso');
        $goal = $running ? collect($day['color_ranges'])->first(fn ($c) => !$c['now'] && $c['label'] === $running['label'])['goal'] ?? null : null;

        // Columnas: # | Tienda | cortes… | Falta | Presupuesto | Diferencia | % del día | Facturas | Ticket | Prod.
        $columns = [['#', 46], ['Tienda', 250]];
        foreach ($cuts as $cut) {
            $columns[] = [$cut['label'], 215];
            if ($running && $cut['key'] === $running['key'] && $goal !== null) {
                $columns[] = ['Falta para', 150];
            }
        }
        foreach ([['Presupuesto', 160], ['Diferencia', 170], ['% del día', 104], ['Facturas', 96], ['Ticket', 124], ['Prod./ticket', 120]] as $c) {
            $columns[] = $c;
        }

        $tableWidth = array_sum(array_column($columns, 1));
        $width = $tableWidth + self::PAD * 2;
        $headerHeight = 230;
        $height = $headerHeight + 54 + self::ROW * (count($stores) + 1) + self::PAD + 30;

        $this->img = imagecreatetruecolor($width, $height);
        imagefill($this->img, 0, 0, $this->color('#f3f4f6'));

        $this->header($day, $width);
        $y = $headerHeight;
        $this->tableHead($columns, $cuts, $running, $goal, $y);
        $y += 54;

        foreach (array_values($stores) as $i => $store) {
            $this->row($store, $columns, $cuts, $running, $goal, $y, (string) ($i + 1));
            $y += self::ROW;
        }

        $this->row($day['total'], $columns, $cuts, $running, $goal, $y, '', true);
        $this->text('Ventas de Siigo con IVA, menos notas crédito. Generado ' . now()->format('d/m/Y h:i A') . '.', 11, self::PAD, $height - 22, '#6b7280');

        ob_start();
        imagepng($this->img, null, 6);
        $png = ob_get_clean();
        imagedestroy($this->img);

        return $png;
    }

    private function header(array $day, int $width): void
    {
        $date = Carbon::parse($day['date'])->locale('es');
        $this->text('Cumplimiento de ventas', 26, self::PAD, 62, '#111827', true);
        $this->text(ucfirst($date->isoFormat('dddd, D [de] MMMM')) . ($day['is_today'] && $day['clock'] ? ' hasta las ' . $day['clock'] : ''), 15, self::PAD, 92, '#6b7280');

        $total = $day['total'];
        $expected = $day['is_today'] ? (collect($day['cuts'])->firstWhere('state', 'en curso')['expected'] ?? 100) : 100;
        $cards = [
            ['Cumplimiento del día', $total['percent'] === null ? '—' : $this->pct($total['percent']), 'A esta hora deberían llevar ' . $this->pct($expected), $total['level']],
            ['Venta total', $this->money($total['total']), $total['budget_now'] ? 'Esperado a esta hora ' . $this->money($total['budget_now']) : ($total['budget'] ? 'Presupuesto ' . $this->money($total['budget']) : 'Sin presupuesto'), null],
            [($day['last_week']['is_week_ago'] ? 'Semana pasada' : 'Día de comparación') . ($day['is_today'] ? ' a esta hora' : ''), $this->money($day['last_week']['total']), ($day['last_week']['difference'] >= 0 ? '+' : '−') . $this->money(abs($day['last_week']['difference'])), null],
            ['Ticket promedio', $total['ticket'] ? $this->money($total['ticket']) : '—', number_format($total['invoices'], 0, ',', '.') . ' facturas' . (($total['units_per_ticket'] ?? null) !== null ? ' · ' . $this->num($total['units_per_ticket']) . ' prod./ticket' : ''), null],
        ];

        $cardWidth = (int) (($width - self::PAD * 2 - 3 * 16) / 4);
        foreach ($cards as $i => [$label, $value, $foot, $level]) {
            $x = self::PAD + $i * ($cardWidth + 16);
            $this->box($x, 112, $x + $cardWidth, 205, '#ffffff', '#e5e7eb');
            if ($level) {
                imagefilledrectangle($this->img, $x, 112, $x + $cardWidth, 117, $this->color(self::LEVELS[$level]));
            }
            $this->text($label, 12, $x + 16, 140, '#6b7280', true);
            $this->text($value, 22, $x + 16, 174, '#111827', true);
            $this->text($foot, 11, $x + 16, 195, '#6b7280');
        }
    }

    private function tableHead(array $columns, array $cuts, ?array $running, $goal, int $y): void
    {
        $x = self::PAD;
        foreach ($columns as $i => [$label, $w]) {
            $isCut = collect($cuts)->firstWhere('label', $label);
            $align = $i < 2 ? 'left' : 'right';
            $this->text($label, 11, $x + 8, $y + 22, '#374151', true, $w - 16, $align);
            $sub = $isCut ? ($isCut['state'] === 'en curso' ? 'a esta hora ' . $this->pct($isCut['expected']) : ($isCut['state'] === 'pendiente' ? 'falta, meta ' . $this->pct($isCut['expected']) : 'meta ' . $this->pct($isCut['expected']))) : ($label === 'Falta para' && $running ? ($running['label'] === 'Cierre' ? 'el cierre' : 'las ' . $running['label'] . ', ' . $this->pct($goal)) : '');
            if ($sub !== '') {
                $this->text($sub, 9, $x + 8, $y + 40, '#9ca3af', false, $w - 16, $align);
            }
            $x += $w;
        }
    }

    private function row(array $store, array $columns, array $cuts, ?array $running, $goal, int $y, string $position, bool $total = false): void
    {
        $x = self::PAD;
        $bg = $total ? '#e5e7eb' : '#ffffff';
        $this->box(self::PAD, $y + 2, self::PAD + array_sum(array_column($columns, 1)), $y + self::ROW - 2, $bg, null);
        $missing = $running && $goal !== null && $store['budget'] !== null ? max(0, $store['budget'] * $goal / 100 - $store['total']) : null;
        $cutIndex = 0;

        foreach ($columns as $i => [$label, $w]) {
            $mid = $y + 26;
            if ($i === 0) {
                $this->text($position, 12, $x + 8, $mid, '#6b7280', false, $w - 16);
            } elseif ($i === 1) {
                $this->text($this->fit($store['name'], $w - 16, 12, true), 12, $x + 8, $mid, '#111827', true);
            } elseif ($label === 'Falta para') {
                $this->text($missing === null ? '—' : ($missing > 0 ? $this->money($missing) : 'Cumplida'), 12, $x + 8, $mid, $missing ? '#b91c1c' : '#15803d', true, $w - 16, 'right');
            } elseif (collect($cuts)->firstWhere('label', $label)) {
                $cell = $store['cuts'][$cutIndex] ?? null;
                $cut = $cuts[$cutIndex];
                $cutIndex++;
                if (!$cell) {
                    imagefilledrectangle($this->img, $x + 3, $y + 4, $x + $w - 1, $y + self::ROW - 4, $this->color('#f6f7f8'));
                } else {
                    if ($cell['level']) {
                        imagefilledrectangle($this->img, $x + 3, $y + 4, $x + $w - 1, $y + self::ROW - 4, $this->color(self::LEVELS[$cell['level']]));
                    }
                    if ($cut['state'] === 'en curso') {
                        imagesetthickness($this->img, 2);
                        imagerectangle($this->img, $x + 3, $y + 4, $x + $w - 1, $y + self::ROW - 4, $this->color('#111827'));
                        imagesetthickness($this->img, 1);
                    }
                    $this->text($cell['percent'] === null ? '' : $this->pct($cell['percent']), 12, $x + 10, $mid, '#111827', true);
                    $this->text($this->money($cell['amount']), 11, $x + 8, $mid, '#111827', true, $w - 16, 'right');
                }
            } else {
                [$value, $color, $boldText] = match ($label) {
                    'Presupuesto' => [$store['budget'] === null ? 'Sin presupuesto' : $this->money($store['budget']), '#374151', false],
                    'Diferencia' => [$store['difference'] === null ? '—' : ($store['difference'] >= 0 ? '+' : '−') . $this->money(abs($store['difference'])), $store['difference'] === null ? '#6b7280' : ($store['difference'] >= 0 ? '#15803d' : '#b91c1c'), true],
                    '% del día' => [$store['percent'] === null ? '—' : $this->pct($store['percent']), '#111827', true],
                    'Facturas' => [number_format($store['invoices'], 0, ',', '.'), '#374151', false],
                    'Ticket' => [$store['ticket'] ? $this->money($store['ticket']) : '—', '#374151', false],
                    'Prod./ticket' => [($store['units_per_ticket'] ?? null) === null ? '—' : $this->num($store['units_per_ticket']), '#374151', false],
                    default => ['', '#374151', false],
                };
                if ($label === '% del día' && ($store['level'] ?? null)) {
                    imagefilledrectangle($this->img, $x + 3, $y + 4, $x + $w - 1, $y + self::ROW - 4, $this->color(self::LEVELS[$store['level']]));
                }
                $this->text($value, 12, $x + 8, $mid, $color, $boldText || $total, $w - 16, 'right');
            }
            $x += $w;
        }
    }

    private function text(string $text, int $size, int $x, int $y, string $color, bool $bold = false, ?int $width = null, string $align = 'left'): void
    {
        $font = $bold ? $this->bold : $this->font;
        if ($width !== null && $align === 'right') {
            $box = imagettfbbox($size, 0, $font, $text);
            $x += $width - ($box[2] - $box[0]);
        }
        imagettftext($this->img, $size, 0, $x, $y, $this->color($color), $font, $text);
    }

    /** Recorta un nombre largo para que quepa en la columna. */
    private function fit(string $text, int $width, int $size, bool $bold): string
    {
        $font = $bold ? $this->bold : $this->font;
        while (mb_strlen($text) > 3) {
            $box = imagettfbbox($size, 0, $font, $text);
            if ($box[2] - $box[0] <= $width) {
                return $text;
            }
            $text = rtrim(mb_substr($text, 0, -2)) . '…';
        }

        return $text;
    }

    private function box(int $x1, int $y1, int $x2, int $y2, string $fill, ?string $border): void
    {
        imagefilledrectangle($this->img, $x1, $y1, $x2, $y2, $this->color($fill));
        if ($border) {
            imagerectangle($this->img, $x1, $y1, $x2, $y2, $this->color($border));
        }
    }

    private function color(string $hex): int
    {
        return $this->colors[$hex] ??= imagecolorallocate($this->img, hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));
    }

    private function money(float|int|null $n): string
    {
        return '$' . number_format((float) $n, 0, ',', '.');
    }

    private function pct(float|int|null $n): string
    {
        return rtrim(rtrim(number_format((float) $n, 1, ',', '.'), '0'), ',') . '%';
    }

    private function num(float|int $n): string
    {
        return number_format((float) $n, 1, ',', '.');
    }
}
