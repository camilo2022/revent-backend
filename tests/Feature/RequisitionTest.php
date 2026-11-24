<?php

namespace Tests\Feature;

use App\Models\RequestType;
use App\Models\Requisition;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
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

    private function acting(string $username, array $permissions): User
    {
        $user = User::where('username', $username)->firstOrFail();
        $user->syncRoles([]);
        $user->syncPermissions($permissions);
        Sanctum::actingAs($user = $user->fresh());

        return $user;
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
            ->assertJsonPath('data.requisition.status', 'pending')
            ->assertJsonPath('data.requisition.user_id', $user->id)
            ->assertJsonPath('data.requisition.data.store_id', ['id' => $store->id, 'name' => $store->name])
            ->assertJsonPath('data.requisition.data.piece_types', ['AFICHE'])
            ->assertJsonPath('data.requisition.date', now()->toDateString());

        $this->assertArrayNotHasKey('extra', $response->json('data.requisition.data'));
        $this->assertCount(4, $response->json('data.requisition.fields'));
    }

    public function test_cada_quien_ve_las_suyas_y_quien_gestiona_ve_todas(): void
    {
        $type = $this->type();
        $alegra = User::where('username', 'alegra')->firstOrFail();
        $mine = Requisition::create(['request_type_id' => $type->id, 'user_id' => $alegra->id, 'date' => now(), 'status' => 'pending', 'data' => [], 'fields' => []]);
        $others = Requisition::create(['request_type_id' => $type->id, 'user_id' => User::where('username', 'operaciones')->value('id'), 'date' => now(), 'status' => 'pending', 'data' => [], 'fields' => []]);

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
        $alegra = User::where('username', 'alegra')->firstOrFail();
        $requisition = Requisition::create(['request_type_id' => $type->id, 'user_id' => $alegra->id, 'date' => now(), 'status' => 'in_review', 'data' => [], 'fields' => $type->fields()]);

        $this->acting('alegra', self::OWN);
        $this->putJson("/api/requisitions/update/{$requisition->id}", ['data' => ['store_id' => $store->id, 'usage' => 'DIGITAL']])
            ->assertStatus(422)->assertJsonValidationErrors('id');
        $this->deleteJson("/api/requisitions/delete/{$requisition->id}")->assertStatus(422);

        $requisition->update(['status' => 'pending']);
        $this->putJson("/api/requisitions/update/{$requisition->id}", ['data' => ['store_id' => $store->id, 'usage' => 'DIGITAL']])
            ->assertOk()->assertJsonPath('data.requisition.data.usage', 'DIGITAL');
    }

    public function test_quien_gestiona_cambia_el_estado_solo_por_los_pasos_permitidos(): void
    {
        $type = $this->type();
        $requisition = Requisition::create(['request_type_id' => $type->id, 'user_id' => User::where('username', 'alegra')->value('id'), 'date' => now(), 'status' => 'pending', 'data' => [], 'fields' => []]);

        $this->acting('alegra', self::OWN);
        $this->putJson("/api/requisitions/status/{$requisition->id}", ['status' => 'in_review'])->assertStatus(403);

        $this->acting('operaciones', ['requisitions.all', 'requisitions.view_all', 'requisitions.manage']);
        $this->putJson("/api/requisitions/status/{$requisition->id}", ['status' => 'completed'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->putJson("/api/requisitions/status/{$requisition->id}", ['status' => 'rejected'])->assertStatus(422)->assertJsonValidationErrors('status_observation');
        $this->putJson("/api/requisitions/status/{$requisition->id}", ['status' => 'in_review', 'status_observation' => 'Lo revisa diseño'])
            ->assertOk()->assertJsonPath('data.requisition.status', 'in_review')->assertJsonPath('data.requisition.status_label', 'En revisión');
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
        $others = Requisition::create(['request_type_id' => $type->id, 'user_id' => User::where('username', 'operaciones')->value('id'), 'date' => now(), 'status' => 'pending', 'data' => [], 'fields' => []]);

        // La auditoría de una solicitud ajena no se ve sin «ver todas»
        $this->acting('alegra', [...self::OWN, 'audits.find']);
        $this->getJson("/api/requisitions/audits/{$others->id}")->assertStatus(404);

        // Quien gestiona no gestiona las suyas
        $this->acting('operaciones', ['requisitions.all', 'requisitions.view_all', 'requisitions.manage']);
        $this->putJson("/api/requisitions/status/{$others->id}", ['status' => 'in_review'])->assertStatus(422)->assertJsonValidationErrors(['status' => 'No puedes gestionar una solicitud que creaste tú.']);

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
}
