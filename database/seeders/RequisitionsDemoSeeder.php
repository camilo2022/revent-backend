<?php

namespace Database\Seeders;

use App\Models\Area;
use App\Models\BloodType;
use App\Models\CompensationFund;
use App\Models\Country;
use App\Models\DocumentType;
use App\Models\Employee;
use App\Models\Gender;
use App\Models\HealthEntity;
use App\Models\PensionFund;
use App\Models\Person;
use App\Models\Position;
use App\Models\RequestType;
use App\Models\RiskManager;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Datos de ejemplo de solicitudes:
 *  - Tipo «PIEZAS GRÁFICAS PARA TIENDAS» (formato de mercadeo), con un campo de relación a Tiendas.
 *  - Usuario `lider.tiendas` (líder de un grupo de tiendas) con el rol Solicitudes y 5 tiendas asignadas.
 * Idempotente: no duplica tipos ni el usuario, y no cambia la contraseña si el usuario ya existe.
 *   php artisan db:seed --class=RequisitionsDemoSeeder   (después de ErpItemsSeeder y ErpPermissionsSeeder)
 */
class RequisitionsDemoSeeder extends Seeder
{
    private const LEADER = 'lider.tiendas';

    /** Tiendas del grupo de la líder (por id de bodega de Siigo). */
    private const LEADER_WAREHOUSES = [3, 9, 24, 32, 33]; // ALEGRA, MAYALES, PORTAL, CASTELLANA, UNICO BQ

    public function run(): void
    {
        // Formulario con la misma forma que los de Kanri: field en inglés (snake_case), label en mayúsculas y reglas de Laravel
        $this->type('PIEZAS GRÁFICAS PARA TIENDAS', 'Solicitud de piezas gráficas (digitales o impresas) para la publicidad de una tienda.', [
            ['field' => 'store_id', 'label' => 'CIUDAD Y TIENDA O CENTRO COMERCIAL', 'type' => 'selectdinamic', 'model' => 'stores', 'cardinality' => 'single', 'rules' => ['required'], 'section' => 'DATOS DE LA SOLICITUD', 'help' => 'Solo aparecen las tiendas que tienes asignadas.'],
            ['field' => 'usage', 'label' => 'USO', 'type' => 'select', 'options' => ['DIGITAL', 'IMPRESO', 'AMBOS'], 'cardinality' => 'single', 'rules' => ['required'], 'section' => 'PIEZAS QUE NECESITAS'],
            ['field' => 'piece_types', 'label' => 'TIPO', 'type' => 'select', 'options' => ['HISTORIA', 'POST', 'AFICHE', 'PENDÓN', 'AVISO', 'OTRO'], 'cardinality' => 'multiple', 'rules' => ['required'], 'section' => 'PIEZAS QUE NECESITAS'],
            ['field' => 'other_piece_type', 'label' => 'OTRO TIPO (CUÁL)', 'type' => 'text', 'rules' => ['max:100'], 'section' => 'PIEZAS QUE NECESITAS'],
            ['field' => 'measurements', 'label' => 'MEDIDAS POR PIEZA', 'type' => 'textarea', 'rules' => ['required', 'max:1000'], 'section' => 'PIEZAS QUE NECESITAS', 'help' => 'Digital: ancho × alto en píxeles. Impreso: ancho × alto en cm y cantidad de copias; adjunta foto del espacio con sus dimensiones.'],
            ['field' => 'placement', 'label' => 'DÓNDE SE PUBLICARÁ O INSTALARÁ', 'type' => 'text', 'rules' => ['required', 'max:255'], 'section' => 'PIEZAS QUE NECESITAS'],
            ['field' => 'message', 'label' => 'QUÉ NECESITAS COMUNICAR Y QUÉ ESPERAS LOGRAR', 'type' => 'textarea', 'rules' => ['required', 'max:2000'], 'section' => 'INFORMACIÓN QUE DEBE LLEVAR', 'help' => 'Promoción, apertura, evento u otro.'],
            ['field' => 'required_texts', 'label' => 'TEXTO Y DATOS OBLIGATORIOS', 'type' => 'textarea', 'rules' => ['required', 'max:2000'], 'section' => 'INFORMACIÓN QUE DEBE LLEVAR', 'help' => 'Título, precios, descuento, productos, ubicación y contacto.'],
            ['field' => 'valid_from', 'label' => 'VIGENCIA DE LA CAMPAÑA: DESDE', 'type' => 'date', 'rules' => [], 'section' => 'INFORMACIÓN QUE DEBE LLEVAR'],
            ['field' => 'valid_until', 'label' => 'VIGENCIA DE LA CAMPAÑA: HASTA', 'type' => 'date', 'rules' => [], 'section' => 'INFORMACIÓN QUE DEBE LLEVAR'],
            ['field' => 'conditions', 'label' => 'CONDICIONES O RESTRICCIONES', 'type' => 'textarea', 'rules' => ['max:1000'], 'section' => 'INFORMACIÓN QUE DEBE LLEVAR'],
            ['field' => 'call_to_action', 'label' => 'ACCIÓN QUE DEBE REALIZAR EL CLIENTE', 'type' => 'text', 'rules' => ['max:255'], 'section' => 'INFORMACIÓN QUE DEBE LLEVAR'],
            ['field' => 'file_due_at', 'label' => 'FECHA Y HORA EN QUE NECESITAS EL ARCHIVO', 'type' => 'datetime', 'rules' => ['required'], 'section' => 'ENTREGA Y MATERIAL DE APOYO'],
            ['field' => 'publish_date', 'label' => 'FECHA DE PUBLICACIÓN O INSTALACIÓN', 'type' => 'date', 'rules' => [], 'section' => 'ENTREGA Y MATERIAL DE APOYO'],
            ['field' => 'attachments', 'label' => 'ADJUNTOS (FOTOS, REFERENCIAS O MEDIDAS)', 'type' => 'file', 'rules' => [], 'section' => 'ENTREGA Y MATERIAL DE APOYO', 'help' => 'Foto del espacio con sus dimensiones, referencias o medidas. Hasta 10 archivos de 10 MB.'],
            ['field' => 'link', 'label' => 'ENLACE', 'type' => 'text', 'rules' => ['max:255', 'regex:/^https?:\/\/\S+$/'], 'section' => 'ENTREGA Y MATERIAL DE APOYO', 'help' => 'Si el material está en una carpeta compartida (debe empezar por http:// o https://).'],
            ['field' => 'notes', 'label' => 'OBSERVACIONES', 'type' => 'textarea', 'rules' => ['max:1000'], 'section' => 'ENTREGA Y MATERIAL DE APOYO', 'help' => 'Si la solicitud es urgente, explica el motivo.'],
        ]);

        $this->leader();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function type(string $name, string $description, array $fields): void
    {
        if (RequestType::withTrashed()->where('name', $name)->exists()) {
            return;
        }

        RequestType::create(['name' => $name, 'description' => $description, 'settings' => ['form' => $fields]]);
    }

    private function leader(): void
    {
        $user = User::where('username', self::LEADER)->first() ?? $this->createLeader();

        $roles = Role::whereIn('name', ['requisitions'])->get();
        $user->assignRole($roles);
        $user->givePermissionTo($roles->flatMap->permissions->unique('id'));

        $stores = Store::whereIn('siigo_warehouse_id', self::LEADER_WAREHOUSES)->pluck('id');
        $user->stores()->syncWithoutDetaching($stores);
    }

    private function createLeader(): User
    {
        $country = Country::where('iso3', 'COL')->first() ?? Country::firstOrFail();
        $notApplicable = fn (string $model) => $model::firstOrCreate(['name' => 'No aplica'], ['description' => 'No aplica']);

        $area = Area::firstOrCreate(['name' => 'COMERCIAL'], ['description' => 'Área comercial.']);
        $position = Position::firstOrCreate(['name' => 'LIDER DE TIENDAS'], ['description' => 'Líder de un grupo de tiendas.']);
        $position->area()->syncWithoutDetaching([$area->id]);

        $person = Person::create([
            'names' => 'Líder',
            'last_names' => 'Tiendas',
            'document_type_id' => (DocumentType::where('settings->code', 'NIT')->first() ?? DocumentType::first())->id,
            'document' => $this->nextUnique('people', 'document', 9900000001),
            'gender_id' => $notApplicable(Gender::class)->id,
            'birth_date' => '2000-01-01',
            'blood_type_id' => $notApplicable(BloodType::class)->id,
            'location_id' => $country->id,
            'location_type' => Country::class,
            'address' => 'Por definir',
            'neighborhood' => 'Por definir',
            'phone_country_id' => $country->id,
            'phone' => $this->nextUnique('people', 'phone', 3000000001),
            'email' => self::LEADER . '@' . config('siigo.mail.domain', 'revent.com.co'),
        ]);

        $employee = Employee::create([
            'person_id' => $person->id,
            'position_id' => $position->id,
            'risk_manager_id' => $notApplicable(RiskManager::class)->id,
            'health_entity_id' => $notApplicable(HealthEntity::class)->id,
            'pension_fund_id' => $notApplicable(PensionFund::class)->id,
            'compensation_fund_id' => $notApplicable(CompensationFund::class)->id,
            'start_date' => now()->format('Y-m-d'),
            'end_date' => null,
        ]);

        $password = Str::password(16);

        $user = new User();
        $user->employee_id = $employee->id;
        $user->username = self::LEADER;
        $user->password = $password;
        $user->save();

        // La contraseña inicial se muestra una sola vez; no se guarda en ningún archivo
        $this->command?->warn('Usuario ' . self::LEADER . ' creado. Contraseña inicial: ' . $password);

        return $user;
    }

    /** Siguiente valor numérico libre de la columna, empezando en $start. */
    private function nextUnique(string $table, string $column, int $start): string
    {
        $max = DB::table($table)->where($column, 'like', substr((string) $start, 0, 8) . '%')->max($column);
        $value = $max ? ((int) $max) + 1 : $start;

        while (DB::table($table)->where($column, (string) $value)->exists()) {
            $value++;
        }

        return (string) $value;
    }
}
