<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Models\NotificationEvent;
use App\Models\NotificationType;
use App\Services\NotificationService;
use App\Support\NotificationConditionEvaluator;
use App\Support\NotificationEvents\Requisition\Created as RequisitionCreated;
use App\Support\NotificationEvents\Requisition\StatusChange as RequisitionStatusChange;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessNotificationEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Clase que resuelve cada disparador, por `evento.disparador`: calcula los valores de sus campos y el contexto del mensaje.
     */
    public const HANDLERS = [
        'requisition.created' => RequisitionCreated::class,
        'requisition.status_change' => RequisitionStatusChange::class,
    ];

    public function __construct(public array $photo)
    {
        $this->onQueue(Notification::QUEUE);
    }

    /**
     * Un campo vigilado cambió si aparece en `changes`. Si se vigila un dato dentro de un JSON (`data.store_id`), solo cuenta
     * cuando ese dato cambió, no cualquier otro del mismo campo.
     */
    private function watchedChanged(array $watch): bool
    {
        foreach ($watch as $path) {
            [$field, $key] = array_pad(explode('.', $path, 2), 2, null);
            $change = $this->photo['changes'][$field] ?? null;

            if (!$change) {
                continue;
            }

            if ($key === null) {
                return true;
            }

            $decode = fn ($value) => is_string($value) ? json_decode($value, true) : $value;

            if (data_get($decode($change['old']), $key) !== data_get($decode($change['new']), $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Busca los disparadores que escuchan el modelo y el método del observer de la foto, descarta los que vigilan un campo
     * que no cambió y, por cada alerta activa del disparador cuyas condiciones se cumplen, manda la notificación.
     */
    public function handle(NotificationService $notification_service): void
    {
        foreach (NotificationEvent::get() as $event) {
            foreach ($event->settings['triggers'] ?? [] as $trigger) {
                if ($trigger['model'] !== $this->photo['model'] || !in_array($this->photo['observer'], (array) $trigger['observer'], true)) {
                    continue;
                }

                if ($this->photo['observer'] === 'updated' && !empty($trigger['watch']) && !$this->watchedChanged($trigger['watch'])) {
                    continue;
                }

                $handler = self::HANDLERS[$event->settings['key'] . '.' . $trigger['key']] ?? null;
                $resolved = $handler ? app($handler)->resolve($this->photo) : null;

                if (!$resolved) {
                    continue;
                }

                $alerts = NotificationType::event($event->settings['key'])->trigger($trigger['key'])->get()
                    ->filter(fn ($alert) => ($alert->settings['active'] ?? true)
                        && NotificationConditionEvaluator::passes($alert->settings['conditions'] ?? [], $resolved['values'])
                        && NotificationConditionEvaluator::passesParameters($trigger['parameters'] ?? [], (array) ($alert->settings['parameters'] ?? []), $resolved['values']));

                foreach ($alerts as $alert) {
                    $notification_service->notify(
                        $alert,
                        $resolved['context'],
                        $resolved['root'],
                        $this->photo['actor_id'],
                        (bool) ($trigger['once_per_day'] ?? false),
                        $resolved['path'] ?? null,
                        $resolved['creator_id'] ?? null,
                    );
                }
            }
        }
    }
}
