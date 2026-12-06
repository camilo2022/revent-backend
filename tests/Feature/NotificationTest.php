<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\NotificationType;
use App\Models\Permission;
use App\Models\RequestType;
use App\Models\Requisition;
use App\Models\User;
use Database\Seeders\NotificationsSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;
use OwenIt\Auditing\Models\Audit;
use Tests\TestCase;

/**
 * Notificaciones (como en Kanri): eventos de la solicitud (creada → quienes gestionan; cambio de estado → quien la creó),
 * la campana (listar, marcar leída, marcar todas, sin leer) y la validación de las alertas.
 * Usa los usuarios sembrados `alegra` (crea solicitudes) y `operaciones` (las gestiona). La cola corre en sync.
 */
class NotificationTest extends TestCase
{
    use DatabaseTransactions;

    private const OWN = ['requisitions.all', 'requisitions.find', 'requisitions.store', 'requisitions.update', 'requisitions.delete', 'requisitions.restore'];

    private const ADMIN = ['notification_types.all', 'notification_types.find', 'notification_types.store', 'notification_types.update', 'notification_types.delete', 'notification_types.restore'];

    protected function setUp(): void
    {
        parent::setUp();
        // Quien crea y quien actualiza salen de la auditoría: se audita también al correr las pruebas
        config(['audit.console' => true]);
        // Evento de la solicitud y alertas por defecto (si ya existen no se repiten)
        $this->seed(NotificationsSeeder::class);
    }

    private function acting(string $username, array $permissions): User
    {
        $user = User::where('username', $username)->firstOrFail();
        $user->syncRoles([]);
        $user->syncPermissions($permissions);
        Sanctum::actingAs($user = $user->fresh());
        // La auditoría toma el usuario del guard api
        Auth::guard('api')->setUser($user);

        return $user;
    }

    private function type(): RequestType
    {
        return RequestType::create(['name' => 'PRUEBA AVISOS', 'description' => 'Prueba', 'settings' => ['form' => [
            ['field' => 'title', 'label' => 'TÍTULO', 'type' => 'text', 'rules' => []],
        ]]]);
    }

    /** Solicitud creada por $username: el creador queda en la auditoría (evento created), como al crearla por la API. */
    private function requisitionOf(string $username, RequestType $type): Requisition
    {
        Requisition::disableAuditing();
        $requisition = Requisition::create(['request_type_id' => $type->id, 'date' => now(), 'status' => Requisition::PENDING, 'data' => [], 'fields' => $type->fields()]);
        Requisition::enableAuditing();

        Audit::create([
            'auditable_type' => Requisition::class, 'auditable_id' => $requisition->id, 'event' => 'created',
            'user_type' => User::class, 'user_id' => User::where('username', $username)->value('id'), 'old_values' => [], 'new_values' => [],
        ]);

        return $requisition;
    }

    private function alert(string $name): NotificationType
    {
        return NotificationType::where('name', $name)->firstOrFail();
    }

    public function test_crear_una_solicitud_avisa_a_quienes_la_gestionan(): void
    {
        $type = $this->type();
        $manager = User::where('username', 'operaciones')->firstOrFail();
        $manager->syncPermissions(['requisitions.manage', 'requisitions.view_all']);
        $creator = $this->acting('alegra', self::OWN);

        $id = $this->postJson('/api/requisitions/store', ['request_type_id' => $type->id, 'data' => ['title' => 'Hola']])
            ->assertStatus(201)->json('data.requisition.id');

        $notification = Notification::where('user_id', $manager->id)->where('model_type', Requisition::class)->where('model_id', $id)->first();

        $this->assertNotNull($notification);
        $this->assertSame($this->alert('SOLICITUD CREADA')->id, $notification->notification_type_id);
        $this->assertSame(Notification::SENT, $notification->status);
        $this->assertNotNull($notification->sent_at);
        $this->assertSame('Nueva solicitud', $notification->title);
        $this->assertSame("/requisitions?show={$id}", $notification->path);
        $this->assertStringContainsString("N° {$id} de PRUEBA AVISOS", $notification->message);
        $this->assertStringContainsString('creada por ' . $creator->employee->person->names, $notification->message);
        // Las variables quedan como texto: sin las marcas del editor
        $this->assertStringNotContainsString('data-variable', $notification->message);
        // Quien la crea no tiene requisitions.manage: no se avisa a sí mismo
        $this->assertFalse(Notification::where('user_id', $creator->id)->where('model_id', $id)->where('model_type', Requisition::class)->exists());
    }

    public function test_el_cambio_de_estado_avisa_a_quien_la_creo(): void
    {
        $type = $this->type();
        $requisition = $this->requisitionOf('alegra', $type);
        $creator = User::where('username', 'alegra')->firstOrFail();
        $manager = $this->acting('operaciones', ['requisitions.all', 'requisitions.view_all', 'requisitions.manage']);

        $this->putJson("/api/requisitions/status/{$requisition->id}", ['status' => Requisition::IN_REVIEW, 'status_observation' => 'Lo revisa diseño'])
            ->assertOk();

        $notifications = Notification::where('notification_type_id', $this->alert('SOLICITUD CAMBIÓ DE ESTADO')->id)->where('model_id', $requisition->id)->get();

        $this->assertCount(1, $notifications);
        $this->assertSame($creator->id, $notifications[0]->user_id);
        $this->assertSame('Tu solicitud cambió de estado', $notifications[0]->title);
        $this->assertStringContainsString('pasó de Pendiente a En revisión', $notifications[0]->message);
        $this->assertStringContainsString('Cambio de ' . $manager->employee->person->names, $notifications[0]->message);

        // Guardar sin cambiar el estado no avisa (el disparador vigila solo el estado)
        $requisition->refresh()->update(['observation' => 'Otra cosa']);
        $this->assertSame(1, Notification::where('notification_type_id', $this->alert('SOLICITUD CAMBIÓ DE ESTADO')->id)->where('model_id', $requisition->id)->count());
    }

    public function test_listar_marcar_leida_marcar_todas_y_sin_leer(): void
    {
        $user = $this->acting('alegra', []);
        $other = User::where('username', 'operaciones')->firstOrFail();
        $typeId = $this->alert('SOLICITUD CREADA')->id;
        Notification::where('user_id', $user->id)->delete();

        $make = fn (int $userId, string $status = Notification::SENT) => Notification::create([
            'notification_type_id' => $typeId, 'user_id' => $userId, 'title' => 'Aviso', 'message' => '<p>Hola</p>', 'status' => $status,
        ]);
        $first = $make($user->id);
        $make($user->id);
        $make($user->id);
        $make($user->id, Notification::PENDING); // aún no se envía: no aparece
        $foreign = $make($other->id);

        $this->getJson('/api/notifications/all')
            ->assertOk()
            ->assertJsonCount(3, 'data.notifications')
            ->assertJsonPath('data.meta.unread', 3)
            ->assertJsonPath('data.notifications.0.notification_type.settings.icon', 'cilNotes');

        $this->getJson('/api/notifications/all?per_page=0')->assertStatus(422)->assertJsonValidationErrors('per_page');

        $this->putJson("/api/notifications/update/{$first->id}")->assertOk()->assertJsonPath('data.notification.id', $first->id);
        $this->assertNotNull($first->fresh()->read_at);
        $this->getJson('/api/notifications/all')->assertJsonPath('data.meta.unread', 2);
        $this->getJson('/api/notifications/all?unread=1')->assertJsonCount(2, 'data.notifications');

        // La de otro usuario no se puede marcar
        $this->putJson("/api/notifications/update/{$foreign->id}")->assertStatus(422)->assertJsonValidationErrors('id');

        $this->putJson('/api/notifications/update_all')->assertOk()->assertJsonPath('data.meta.unread', 0);
        $this->assertNull($foreign->fresh()->read_at);
    }

    public function test_las_alertas_validan_y_se_crean_editan_e_inactivan(): void
    {
        $this->acting('operaciones', []);
        $this->getJson('/api/notification_types/all')->assertStatus(403);

        $this->acting('operaciones', self::ADMIN);
        $manage = Permission::where('name', 'requisitions.manage')->value('id');

        $this->getJson('/api/notification_types/all?with_trashed=1')->assertOk()
            ->assertJsonPath('data.events.0.settings.key', 'requisition')
            ->assertJsonStructure(['data' => ['notification_types', 'events', 'model_types' => ['permission', 'position', 'user'], 'formats']]);

        $this->postJson('/api/notification_types/store', ['name' => 'mal', 'settings' => ['event' => 'planetas', 'trigger' => 'x', 'icon' => 'FaBell', 'color' => 'rojo', 'title' => 'mal título', 'message' => '<p>x</p>']])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'settings.event', 'settings.icon', 'settings.color', 'settings.title']);

        $valid = [
            'name' => 'SOLICITUD RECHAZADA PRUEBA',
            'description' => 'UNA SOLICITUD PASA A RECHAZADO',
            'settings' => [
                'event' => 'requisition',
                'trigger' => 'status_change',
                'conditions' => [['field' => 'status', 'operator' => '=', 'value' => Requisition::REJECTED]],
                'icon' => 'cilBan',
                'color' => '#DC2626',
                'title' => 'Solicitud rechazada prueba',
                'message' => '<p>La solicitud <span data-variable="requisition_id" class="var-chip">N°</span> fue rechazada: <span data-variable="requisition_status_observation" class="var-chip">Motivo</span><script>alert(1)</script></p>',
                'notify_creator' => true,
                'recipients' => [['model_type' => Permission::class, 'model_ids' => [$manage]]],
            ],
        ];

        // Sin la opción del campo del disparador, con una variable que no existe y sin destinatarios
        $bad = $valid;
        $bad['settings'] = [...$valid['settings'], 'conditions' => [], 'message' => '<p><span data-variable="planeta" class="var-chip">X</span></p>', 'notify_creator' => false, 'recipients' => []];
        $this->postJson('/api/notification_types/store', $bad)
            ->assertStatus(422)->assertJsonValidationErrors(['settings.conditions', 'settings.message', 'settings.recipients']);

        // Un formato que no corresponde al tipo de dato y un registro que no existe
        $bad = $valid;
        $bad['settings']['message'] = '<p><span data-variable="requisition_date" data-format="#.##0" class="var-chip">Fecha</span></p>';
        $bad['settings']['recipients'] = [['model_type' => User::class, 'model_ids' => [999999999]]];
        $this->postJson('/api/notification_types/store', $bad)->assertStatus(422)->assertJsonValidationErrors(['settings.message', 'settings.recipients.0.model_ids']);

        $id = $this->postJson('/api/notification_types/store', $valid)->assertStatus(201)
            ->assertJsonPath('data.notification_type.settings.active', true)
            ->assertJsonPath('data.notification_type.recipients.permission.0.id', $manage)
            ->json('data.notification_type.id');

        $this->assertStringNotContainsString('script', NotificationType::find($id)->settings['message']);

        // La misma opción del disparador y el mismo título no se repiten
        $this->postJson('/api/notification_types/store', [...$valid, 'name' => 'OTRA RECHAZADA'])
            ->assertStatus(422)->assertJsonValidationErrors(['settings.trigger', 'settings.conditions', 'settings.title', 'settings.message']);

        $this->getJson("/api/notification_types/find/{$id}")->assertOk()
            ->assertJsonPath('data.notification_type.trigger.key', 'status_change')
            ->assertJsonStructure(['data' => ['notification_type' => ['settings' => ['variables']], 'model_types', 'formats']]);

        // Configurar: solo ícono, color, título, mensaje y destinatarios (el disparador no cambia)
        $creator = User::where('username', 'alegra')->value('id');
        $this->putJson("/api/notification_types/update/{$id}", ['settings' => [...$valid['settings'], 'trigger' => 'created', 'title' => 'Rechazo de solicitud', 'recipients' => [['model_type' => User::class, 'model_ids' => [$creator]]]]])
            ->assertOk()
            ->assertJsonPath('data.notification_type.settings.title', 'Rechazo de solicitud')
            ->assertJsonPath('data.notification_type.settings.trigger', 'status_change')
            ->assertJsonPath('data.notification_type.recipients.user.0.id', $creator)
            ->assertJsonPath('data.notification_type.recipients.permission', []);

        // La alerta nueva se dispara al rechazar: quien la creó recibe la general y la de rechazo
        $type = $this->type();
        $requisition = $this->requisitionOf('alegra', $type);
        $this->acting('operaciones', ['requisitions.all', 'requisitions.view_all', 'requisitions.manage']);
        $this->putJson("/api/requisitions/status/{$requisition->id}", ['status' => Requisition::REJECTED, 'status_observation' => 'Falta la medida'])->assertOk();
        $rejected = Notification::where('notification_type_id', $id)->where('model_id', $requisition->id)->firstOrFail();
        $this->assertSame($creator, $rejected->user_id);
        $this->assertStringContainsString("La solicitud {$requisition->id} fue rechazada: Falta la medida", $rejected->message);

        // Inactivar y reactivar
        $this->acting('operaciones', self::ADMIN);
        $this->deleteJson("/api/notification_types/delete/{$id}")->assertOk();
        $this->assertSoftDeleted('subitems', ['id' => $id]);
        $this->deleteJson("/api/notification_types/delete/{$id}")->assertStatus(422);
        $this->patchJson("/api/notification_types/restore/{$id}")->assertOk();
        $this->assertNotSoftDeleted('subitems', ['id' => $id]);
    }
}
