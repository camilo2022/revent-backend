<?php

namespace Tests\Feature;

use App\Models\RequestType;
use App\Models\Requisition;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;
use OwenIt\Auditing\Models\Audit;
use Tests\TestCase;

/**
 * Tipos de solicitud dinámicos y solicitudes: validación de la estructura, respuestas validadas con los campos del tipo,
 * tiendas solo las asignadas, cada quien ve las suyas y quien gestiona ve todas y cambia el estado.
 * Usa los usuarios sembrados `alegra` (tienda ALEGRA) y `operaciones` (todas las tiendas).
 */
class RequisitionTest extends TestCase
{
    use DatabaseTransactions;

    private const OWN = ['requisitions.all', 'requisitions.find', 'requisitions.store', 'requisitions.update', 'requisitions.delete', 'requisitions.restore'];

    protected function setUp(): void
    {
        parent::setUp();
        // Quien crea y quien actualiza salen de la auditoría: se audita también al correr las pruebas
        config(['audit.console' => true]);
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

    /** Solicitud creada por $owner: el creador queda en la auditoría (evento created), como al crearla por la API. */
    private function requisitionOf(string $username, RequestType $type, string $status = Requisition::PENDING, array $fields = []): Requisition
    {
        Requisition::disableAuditing();
        $requisition = Requisition::create(['request_type_id' => $type->id, 'date' => now(), 'status' => $status, 'data' => [], 'fields' => $fields]);
        Requisition::enableAuditing();

        Audit::create([
            'auditable_type' => Requisition::class, 'auditable_id' => $requisition->id, 'event' => 'created',
            'user_type' => User::class, 'user_id' => User::where('username', $username)->value('id'), 'old_values' => [], 'new_values' => [],
        ]);

        return $requisition;
    }

    private function type(): RequestType
    {
        return RequestType::create(['name' => 'PRUEBA PIEZAS', 'description' => 'Prueba', 'settings' => ['form' => [
            ['field' => 'store_id', 'label' => 'TIENDA', 'type' => 'selectdinamic', 'model' => 'stores', 'cardinality' => 'single', 'rules' => ['required']],
            ['field' => 'usage', 'label' => 'USO', 'type' => 'select', 'options' => ['DIGITAL', 'IMPRESO'], 'cardinality' => 'single', 'rules' => ['required']],
            ['field' => 'piece_types', 'label' => 'TIPO', 'type' => 'select', 'options' => ['POST', 'AFICHE'], 'cardinality' => 'multiple', 'rules' => []],
            ['field' => 'title', 'label' => 'TÍTULO', 'type' => 'text', 'rules' => ['min:3', 'max:10']],
        ]]]);
    }

    private function alegra(): Store
    {
        return Store::where('siigo_warehouse_id', 3)->firstOrFail();
    }

    public function test_el_tipo_valida_su_estructura(): void
    {
        $this->acting('operaciones', ['request_types.store']);

        $this->postJson('/api/request_types/store', ['name' => 'MAL TIPO', 'description' => 'x', 'settings' => ['form' => [
            ['field' => 'Uso Mal', 'label' => 'USO', 'type' => 'select'],
            ['field' => 'store', 'label' => 'USO', 'type' => 'selectdinamic'],
            ['field' => 'title', 'label' => 'TÍTULO', 'type' => 'text', 'rules' => ['min:10', 'max:5', 'after:2026-01-01']],
            ['field' => 'store', 'label' => 'otra', 'type' => 'selectdinamic', 'model' => 'planetas'],
        ]]])->assertStatus(422)->assertJsonValidationErrors([
            'settings.form.0.field', 'settings.form.0.options', 'settings.form.1.label', 'settings.form.1.model',
            'settings.form.2.rules.min', 'settings.form.2.rules.after', 'settings.form.3.field', 'settings.form.3.label', 'settings.form.3.model',
        ]);

        $this->postJson('/api/request_types/store', ['name' => 'COMPRA PRUEBA', 'description' => 'x', 'settings' => ['form' => [
            ['field' => 'supplier_id', 'label' => 'PROVEEDOR', 'type' => 'selectdinamic', 'model' => 'suppliers', 'options' => ['ignorada'], 'cardinality' => 'single', 'rules' => ['required']],
        ]]])->assertStatus(201)->assertJsonPath('data.request_type.settings.form.0', ['field' => 'supplier_id', 'label' => 'PROVEEDOR', 'type' => 'selectdinamic', 'rules' => ['required'], 'model' => 'suppliers', 'cardinality' => 'single']);
    }

    public function test_crea_la_solicitud_con_las_respuestas_del_tipo_y_la_tienda_asignada(): void
    {
        $type = $this->type();
        $user = $this->acting('alegra', self::OWN);
        $store = $this->alegra();

        $this->postJson('/api/requisitions/store', ['request_type_id' => $type->id, 'data' => ['usage' => 'OTRO', 'piece_types' => ['PENDÓN'], 'title' => 'ab']])
            ->assertStatus(422)->assertJsonValidationErrors(['data.store_id', 'data.usage', 'data.piece_types.0', 'data.title']);

        $other = Store::where('siigo_warehouse_id', 9)->firstOrFail();
        $this->postJson('/api/requisitions/store', ['request_type_id' => $type->id, 'data' => ['store_id' => $other->id, 'usage' => 'DIGITAL']])
            ->assertStatus(422)->assertJsonValidationErrors(['data.store_id' => 'La tienda no existe o no está asignada a tu usuario.']);

        $response = $this->postJson('/api/requisitions/store', ['request_type_id' => $type->id, 'observation' => 'Urgente', 'data' => ['store_id' => $store->id, 'usage' => 'IMPRESO', 'piece_types' => ['AFICHE'], 'title' => 'Promo', 'extra' => 'no se guarda']])
            ->assertStatus(201)
            ->assertJsonPath('data.requisition.status', Requisition::PENDING)
            ->assertJsonPath('data.requisition.user_created.id', $user->id)
            ->assertJsonPath('data.requisition.data.store_id', ['id' => $store->id, 'name' => $store->name])
            ->assertJsonPath('data.requisition.data.piece_types', ['AFICHE'])
            ->assertJsonPath('data.requisition.date', now()->toDateString());

        $this->assertArrayNotHasKey('extra', $response->json('data.requisition.data'));
        $this->assertCount(4, $response->json('data.requisition.fields'));
    }

    public function test_cada_quien_ve_las_suyas_y_quien_gestiona_ve_todas(): void
    {
        $type = $this->type();
        $mine = $this->requisitionOf('alegra', $type);
        $others = $this->requisitionOf('operaciones', $type);

        $this->acting('alegra', self::OWN);
        $ids = collect($this->getJson('/api/requisitions/all?request_type_id=' . $type->id)->assertOk()->json('data.requisitions'))->pluck('id');
        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($others->id));
        $this->getJson("/api/requisitions/find/{$others->id}")->assertStatus(404);

        $this->acting('operaciones', ['requisitions.all', 'requisitions.view_all']);
        $ids = collect($this->getJson('/api/requisitions/all?request_type_id=' . $type->id)->assertOk()->json('data.requisitions'))->pluck('id');
        $this->assertTrue($ids->contains($mine->id) && $ids->contains($others->id));
    }

    public function test_solo_quien_la_creo_la_edita_y_mientras_este_pendiente(): void
    {
        $type = $this->type();
        $store = $this->alegra();
        $requisition = $this->requisitionOf('alegra', $type, Requisition::IN_REVIEW, $type->fields());

        $this->acting('alegra', self::OWN);
        $this->putJson("/api/requisitions/update/{$requisition->id}", ['data' => ['store_id' => $store->id, 'usage' => 'DIGITAL']])
            ->assertStatus(422)->assertJsonValidationErrors('id');
        $this->deleteJson("/api/requisitions/delete/{$requisition->id}")->assertStatus(422);

        $requisition->update(['status' => Requisition::PENDING]);
        $this->putJson("/api/requisitions/update/{$requisition->id}", ['data' => ['store_id' => $store->id, 'usage' => 'DIGITAL']])
            ->assertOk()->assertJsonPath('data.requisition.data.usage', 'DIGITAL');
    }

    public function test_quien_gestiona_cambia_el_estado_solo_por_los_pasos_permitidos(): void
    {
        $type = $this->type();
        $requisition = $this->requisitionOf('alegra', $type);

        $this->acting('alegra', self::OWN);
        $this->putJson("/api/requisitions/status/{$requisition->id}", ['status' => Requisition::IN_REVIEW])->assertStatus(403);

        $manager = $this->acting('operaciones', ['requisitions.all', 'requisitions.view_all', 'requisitions.manage']);
        $this->putJson("/api/requisitions/status/{$requisition->id}", ['status' => Requisition::COMPLETED])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->putJson("/api/requisitions/status/{$requisition->id}", ['status' => Requisition::REJECTED])->assertStatus(422)->assertJsonValidationErrors('status_observation');
        $this->putJson("/api/requisitions/status/{$requisition->id}", ['status' => Requisition::IN_REVIEW, 'status_observation' => 'Lo revisa diseño'])
            ->assertOk()->assertJsonPath('data.requisition.status', 'En revisión')
            // El último que la actualizó (quien la gestiona) sale de la auditoría; quien la creó sigue siendo alegra
            ->assertJsonPath('data.requisition.user_updated.id', $manager->id)
            ->assertJsonPath('data.requisition.user_created.username', 'alegra');
    }

    public function test_los_campos_de_archivo_suben_conservan_y_quitan_archivos(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $type = RequestType::create(['name' => 'PRUEBA ARCHIVOS', 'description' => 'Prueba', 'settings' => ['form' => [
            ['field' => 'supports', 'label' => 'SOPORTES', 'type' => 'file', 'rules' => ['required']],
        ]]]);
        $this->acting('alegra', self::OWN);
        $file = fn (string $name) => \Illuminate\Http\UploadedFile::fake()->create($name, 100);

        $this->post('/api/requisitions/store', ['request_type_id' => $type->id], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('data.supports');
        $this->post('/api/requisitions/store', ['request_type_id' => $type->id, 'data' => ['supports' => [$file('virus.exe')]]], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('data.supports.0');

        $created = $this->post('/api/requisitions/store', ['request_type_id' => $type->id, 'data' => ['supports' => [$file('espacio.jpg'), $file('medidas.pdf')]]], ['Accept' => 'application/json'])
            ->assertStatus(201)->json('data.requisition');
        $this->assertSame(['espacio.jpg', 'medidas.pdf'], array_column($created['data']['supports'], 'name'));
        [$keep, $drop] = array_column($created['data']['supports'], 'path');
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists([$keep, $drop]);

        // Editar: se quita uno, se conserva el otro y se agrega uno nuevo (multipart con _method=PUT)
        $updated = $this->post("/api/requisitions/update/{$created['id']}", ['_method' => 'PUT', 'remove_files' => ['supports' => [$drop]], 'data' => ['supports' => [$file('nuevo.png')]]], ['Accept' => 'application/json'])
            ->assertOk()->json('data.requisition.data.supports');
        $this->assertSame(['espacio.jpg', 'nuevo.png'], array_column($updated, 'name'));
        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing($drop);
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists($keep);
    }

    public function test_auditoria_autogestion_y_archivos_disfrazados(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $type = $this->type();
        $others = $this->requisitionOf('operaciones', $type);

        // La auditoría de una solicitud ajena no se ve sin «ver todas»
        $this->acting('alegra', [...self::OWN, 'audits.find']);
        $this->getJson("/api/requisitions/audits/{$others->id}")->assertStatus(404);

        // Quien gestiona no gestiona las suyas
        $this->acting('operaciones', ['requisitions.all', 'requisitions.view_all', 'requisitions.manage']);
        $this->putJson("/api/requisitions/status/{$others->id}", ['status' => Requisition::IN_REVIEW])->assertStatus(422)->assertJsonValidationErrors(['status' => 'No puedes gestionar una solicitud que creaste tú.']);

        // Un HTML con nombre .pdf se rechaza por su contenido
        $fileType = RequestType::create(['name' => 'PRUEBA HTML', 'description' => 'x', 'settings' => ['form' => [['field' => 'supports', 'label' => 'SOPORTES', 'type' => 'file', 'rules' => []]]]]);
        $this->acting('alegra', self::OWN);
        // Archivo real (el tipo se lee del contenido, no del nombre)
        $tmp = tempnam(sys_get_temp_dir(), 'html');
        file_put_contents($tmp, '<!DOCTYPE html><html><head><title>x</title></head><body><script>alert(1)</script></body></html>');
        $html = new \Illuminate\Http\UploadedFile($tmp, 'soporte.pdf', null, null, true);
        $this->post('/api/requisitions/store', ['request_type_id' => $fileType->id, 'data' => ['supports' => [$html]]], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('data.supports.0');

        // Tipo con el formulario mal formado: 422, nunca 500
        $this->acting('operaciones', ['request_types.store']);
        $this->postJson('/api/request_types/store', ['name' => 'MAL FORMADO', 'description' => 'x', 'settings' => ['form' => ['a' => ['field' => 'x', 'label' => 'X', 'type' => 'text', 'rules' => 'required']]]])->assertStatus(422);
    }

    public function test_las_opciones_de_tiendas_son_solo_las_asignadas(): void
    {
        $this->acting('alegra', self::OWN);
        $names = collect($this->getJson('/api/requisitions/options/stores')->assertOk()->json('data.options'))->pluck('name');
        $this->assertSame([$this->alegra()->name], $names->all());

        $this->getJson('/api/requisitions/options/planetas')->assertStatus(422);
    }

    public function test_reporte_de_solicitudes_por_tipo_con_sus_columnas_y_archivos(): void
    {
        $type = RequestType::create(['name' => 'PRUEBA REPORTE', 'description' => 'x', 'settings' => ['form' => [
            ['field' => 'usage', 'label' => 'USO', 'type' => 'select', 'options' => ['DIGITAL', 'IMPRESO'], 'cardinality' => 'single', 'rules' => []],
            ['field' => 'supports', 'label' => 'SOPORTES', 'type' => 'file', 'rules' => []],
        ]]]);
        $requisition = $this->requisitionOf('alegra', $type);
        $requisition->update(['data' => ['usage' => 'IMPRESO', 'supports' => [['name' => 'arte.pdf', 'path' => 'requisitions/1/x.pdf', 'url' => 'http://x/arte.pdf', 'size' => 10]]]]);
        $report = \App\Models\Report::create(['name' => 'PRUEBA SOLICITUDES', 'description' => 'x', 'settings' => [
            'model' => Requisition::class,
            'context' => ['label' => 'Tipo de solicitud', 'model' => RequestType::class, 'key' => 'request_type_id', 'source' => 'settings.form', 'values' => 'data'],
            'fields' => [['name' => 'Solicitud', 'fields' => [['label' => 'N°', 'data_key' => 'id', 'type' => 'text']]]],
            'filters' => [],
        ]]);
        $this->acting('operaciones', ['reports.all', 'reports.find', 'reports.generate']);

        // La lista de reportes trae el contexto con sus opciones
        $listed = collect($this->getJson('/api/reports/all')->assertOk()->json('data.reports'))->firstWhere('id', $report->id);
        $this->assertSame('Tipo de solicitud', $listed['context']['label']);

        // Con el tipo elegido el reporte trae sus campos como columnas
        $groups = $this->getJson("/api/reports/find/{$report->id}?context={$type->id}")->assertOk()->json('data.report.fields');
        $this->assertSame(['data.usage', 'data.supports'], array_column($groups[1]['fields'], 'data_key'));

        // El tipo es obligatorio; con él salen las respuestas y los archivos con su enlace
        $this->postJson("/api/reports/generate/{$report->id}", ['fields' => ['id']])->assertStatus(422)->assertJsonValidationErrors('context');
        $rows = $this->postJson("/api/reports/generate/{$report->id}", ['context' => $type->id, 'fields' => ['id', 'data.usage', 'data.supports']])
            ->assertOk()->json('data.rows');
        $this->assertSame([['id' => $requisition->id, 'data.usage' => 'IMPRESO', 'data.supports' => [['name' => 'arte.pdf', 'url' => 'http://x/arte.pdf']]]], $rows);

        // Un contexto que no es un valor simple es un error de validación, no un 500
        $this->postJson("/api/reports/generate/{$report->id}", ['context' => [$type->id], 'fields' => ['id']])->assertStatus(422)->assertJsonValidationErrors('context');
    }

    public function test_sin_creador_en_la_auditoria_nadie_la_gestiona(): void
    {
        $type = $this->type();
        Requisition::disableAuditing();
        $requisition = Requisition::create(['request_type_id' => $type->id, 'date' => now(), 'status' => Requisition::PENDING, 'data' => [], 'fields' => []]);
        Requisition::enableAuditing();

        $this->acting('operaciones', ['requisitions.all', 'requisitions.view_all', 'requisitions.manage']);
        $this->putJson("/api/requisitions/status/{$requisition->id}", ['status' => Requisition::IN_REVIEW])->assertStatus(422)->assertJsonValidationErrors('status');
    }
}
