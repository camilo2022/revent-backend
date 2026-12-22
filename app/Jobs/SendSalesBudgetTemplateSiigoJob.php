<?php

namespace App\Jobs;

use App\Mail\SalesBudgetTemplateMail;
use App\Services\SalesBudget\SalesBudgetDatabase;
use App\Services\SalesBudget\SalesBudgetTemplateService;
use App\Services\Siigo\SiigoSalesCacheService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Sincroniza las ventas del mismo mes del año anterior (tarda varios minutos) y envía por correo la plantilla del presupuesto.
 * Si otra persona ya las sincronizó, solo envía la plantilla.
 */
class SendSalesBudgetTemplateSiigoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const STATUS_PREFIX = 'SIIGO:SALES:STATUS:';
    private const REQUEST_PREFIX = 'SIIGO:SALES:REQUEST:';

    public int $tries = 1;
    public int $timeout = 3600;

    /**
     * @param int|null $warehouse tienda, o null para todas
     * @param bool     $api       la pidió la API: se llena con el presupuesto de la base de datos y no con el de la web
     */
    public function __construct(private string $month, private ?int $warehouse, private string $email, private bool $api = false)
    {
        $this->onQueue('reports');
    }

    public function handle(SiigoSalesCacheService $sales, SalesBudgetTemplateService $template): void
    {
        ini_set('memory_limit', '-1');

        $base = SalesBudgetTemplateService::baseMonth($this->month);

        if (!$sales->hasMonth($base)) {
            self::setStatus($base, 'consultando', 0);
            $sales->refreshMonth($base, fn (int $day, int $days) => self::setStatus($base, 'consultando', (int) round($day * 100 / $days)));
        }

        Cache::forget(self::STATUS_PREFIX . $base);

        if ($this->api) {
            $template = $template->withBudgets(app(SalesBudgetDatabase::class));
        }

        Mail::to($this->email)->send(new SalesBudgetTemplateMail($this->month, $base, $template->file($this->month, $this->warehouse)));

        Cache::forget(self::requestKey($this->month, $this->warehouse, $this->email));
    }

    public function failed(\Throwable $e): void
    {
        $base = SalesBudgetTemplateService::baseMonth($this->month);

        Log::error("[SendSalesBudgetTemplateSiigoJob] Plantilla {$this->month} para {$this->email}: " . $e->getMessage());

        self::setStatus($base, 'error', 0);
        Cache::forget(self::requestKey($this->month, $this->warehouse, $this->email));

        rescue(fn () => Mail::to($this->email)->send(new SalesBudgetTemplateMail($this->month, $base, null)));
    }

    /** Pone la solicitud en cola, salvo que la misma persona ya haya pedido esa plantilla. */
    public static function request(string $month, ?int $warehouse, string $email, bool $api = false): void
    {
        if (!Cache::add(self::requestKey($month, $warehouse, $email), true, now()->addHours(2))) {
            return;
        }

        $base = SalesBudgetTemplateService::baseMonth($month);

        if (!in_array(self::status($base)['state'] ?? null, ['en cola', 'consultando'], true)) {
            self::setStatus($base, 'en cola', 0);
        }

        self::dispatch($month, $warehouse, $email, $api);
    }

    /** @return array{state:string,percent:int}|null cómo va la sincronización de un mes de ventas */
    public static function status(string $base): ?array
    {
        return Cache::get(self::STATUS_PREFIX . $base);
    }

    private static function setStatus(string $base, string $state, int $percent): void
    {
        Cache::put(self::STATUS_PREFIX . $base, ['state' => $state, 'percent' => $percent], now()->addHours(2));
    }

    private static function requestKey(string $month, ?int $warehouse, string $email): string
    {
        return self::REQUEST_PREFIX . md5("{$month}|{$warehouse}|" . strtolower($email));
    }
}
