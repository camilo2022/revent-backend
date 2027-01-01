<?php

/**
 * Configuración central de la integración con Siigo.
 *
 * Todo valor que cambie por ambiente (credenciales, URLs, correos) se lee del
 * .env a través de este archivo. En el código se consulta con config('siigo.*');
 * nunca se escribe una URL, credencial o correo directamente en un controlador.
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Credenciales de la API pública (api.siigo.com)
    |--------------------------------------------------------------------------
    */
    'username' => env('SIIGO_USERNAME'),
    'access_key' => env('SIIGO_ACCESS_KEY'),
    'partner_id' => env('SIIGO_PARTNER_ID', 'consultadeFacturas'),

    /*
    |--------------------------------------------------------------------------
    | Hosts
    |--------------------------------------------------------------------------
    | api       : API pública (REST v1)
    | services  : microservicios internos de Siigo Nube
    | nube      : front de Siigo Nube (solo para armar enlaces)
    | monolith  : ERP de la empresa (ASPX), incluye el nombre de la empresa
    */
    'urls' => [
        'api' => rtrim(env('SIIGO_BASE_URL', 'https://api.siigo.com'), '/'),
        'services' => rtrim(env('SIIGO_SERVICES_URL', 'https://services.siigo.com'), '/'),
        'nube' => rtrim(env('SIIGO_NUBE_URL', 'https://siigonube.siigo.com'), '/'),
        'monolith' => rtrim(env('SIIGO_MONOLITH_URL', 'https://monolithprod.siigo.com/REVENTCALZADOSAS'), '/'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Endpoints (relativos a su host)
    |--------------------------------------------------------------------------
    */
    'endpoints' => [
        'api' => [
            'auth' => '/auth',
            'warehouses' => '/v1/warehouses',
            'products' => '/v1/products',
            'purchases' => '/v1/purchases',
            'invoices' => '/v1/invoices',
            'credit_notes' => '/v1/credit-notes',
            'users' => '/v1/users',
            'cost_centers' => '/v1/cost-centers',
            'customers' => '/v1/customers',
        ],
        'services' => [
            'report' => '/document/api/v1/reports/getreport',
            'autocomplete' => '/catalog/api/v1/Autocomplete/GetData',
            'catalog' => '/catalog/api',
            'quicksearch' => '/cross/api/v2/quicksearch',
            'load_settings' => '/cross/globalstate/api/v1/Settings/LoadSettings',
            'purchase_item' => '/ACEntryApi/api/v2/Purchase/GetItem',
            'acreport' => '/ACReportApi/api/v1/Report/post',
        ],
        'monolith' => [
            'erp_doc_handler' => '/Components/ERP/Business/ERPDocHandler.ashx',
            'default' => '/Default.aspx',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Enlaces a documentos en Siigo Nube (relativos a urls.nube)
    | {id} se reemplaza con SiigoLinks::*
    |--------------------------------------------------------------------------
    */
    'links' => [
        'payment' => '/#/paymentsv2/1016/view/{id}',
        'purchase_invoice' => '/#/purchase/1008/{id}',
        'sales_invoice' => '/#/invoice/843/{id}',
        'transfer_note' => '/#/inventories/1372/{id}',
        'inventory_entry' => '/#/inventories/1542/{id}',
        'credit_note' => '/#/credit-note/1017/{id}',
        'purchase_order_tab' => 1671,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tiempos de espera y reintentos de las llamadas HTTP
    |--------------------------------------------------------------------------
    */
    'http' => [
        'connect_timeout' => 30,
        'timeout' => 600,
        'retries' => 5,
        'retry_sleep_ms' => 10000,
        'page_pause_us' => 500000,
        // Segundos máximos para descargar cada imagen remota de un PDF. Sin esto dompdf espera para siempre y cuelga el worker.
        'pdf_image_timeout' => 15,
    ],

    /*
    |--------------------------------------------------------------------------
    | Archivos de exporte
    |--------------------------------------------------------------------------
    | Los Excel se envían adjuntos al correo. Si pesan más de max_attachment_mb
    | se guardan en el disco público (exports/) con enlace de descarga.
    */
    'exports' => [
        'max_attachment_mb' => (int) env('SIIGO_EXPORT_MAX_ATTACHMENT_MB', 25),
        // Páginas que se piden a Siigo al mismo tiempo en los reportes rápidos de inventario y compras.
        'pool' => 8,
    ],

    /*
    |--------------------------------------------------------------------------
    | Complementos (add-ons) que Siigo exige en algunos reportes
    |--------------------------------------------------------------------------
    */
    'report_addons' => [
        'pos_web' => [
            'name' => 'POS Web',
            'state' => true,
            'tenantId' => env('SIIGO_POS_WEB_TENANT_ID', '0x00000000000000000000000000605286'),
            'type' => 1,
            'module' => 5,
            'complements' => null,
            'dateActive' => '07/06/2026 11:52:42.756',
            'documentBase' => 0,
            'payrollComplements' => null,
            'posActiveCashiers' => [
                'baseCashiers' => 1,
                'aditionalCashiers' => 26,
            ],
            'readOnly' => null,
            'subState' => 1,
            'updateType' => 1,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Productos que no cuentan como venta
    |--------------------------------------------------------------------------
    | Los reportes de facturación y la sincronización con Único omiten estos códigos:
    | son las bolsas, que van en la factura con un valor simbólico (en las facturas revisadas, $1).
    */
    'invoices' => [
        'excluded_product_codes' => ['G18022025', 'P18022025'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Inventario y trazabilidad
    |--------------------------------------------------------------------------
    | excluded_warehouses     : ids de bodega que no salen en el reporte de inventario
    | excluded_account_groups : ids de grupo de cuenta que no salen en el reporte de inventario
    | entries_since           : desde cuándo se buscan los ingresos por traslado (fechas de ingreso del inventario)
    | entry_account_groups    : grupos que se consultan en la trazabilidad para esas fechas
    */
    'inventory' => [
        'excluded_warehouses' => [34, 35, 36, 44, 45, 47, -1],
        'excluded_account_groups' => [1190, 1338],
        'entries_since' => env('SIIGO_INVENTORY_ENTRIES_SINCE', '2015-01-01'),
        'entry_account_groups' => [
            ['id' => 1337, 'name' => 'Compra de Calzados'],
            ['id' => 1189, 'name' => 'Elab. de Calzados '],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Correos
    |--------------------------------------------------------------------------
    | Listas separadas por coma en el .env; si no existen se usan los valores
    | por defecto de aquí.
    */
    'mail' => [
        'domain' => env('SIIGO_MAIL_DOMAIN', 'revent.com.co'),

        // Destinatarios por defecto de los exportes (facturas, compras, 360).
        'exports' => array_filter(array_map('trim', explode(',', env(
            'SIIGO_MAIL_EXPORTS',
            'operaciones@revent.com.co,ingenieria@revent.com.co,leanmanagement@revent.com.co,tecnologia@revent.com.co'
        )))),

        // Destinatarios por defecto del exporte de inventario.
        'inventory' => array_filter(array_map('trim', explode(',', env(
            'SIIGO_MAIL_INVENTORY',
            'operaciones@revent.com.co,ingenieria@revent.com.co,leanmanagement@revent.com.co,tecnologia@revent.com.co,auditoria@revent.com.co,inventario@revent.com.co'
        )))),

        'accounting' => env('SIIGO_MAIL_ACCOUNTING', 'contabilidad@revent.com.co'),
        'operations' => env('SIIGO_MAIL_OPERATIONS', 'operaciones@revent.com.co'),
        'technology' => env('SIIGO_MAIL_TECHNOLOGY', 'tecnologia@revent.com.co'),

        // Alerta diaria de traslados directos entre bodegas.
        'direct_transfers' => array_filter(array_map('trim', explode(',', env('SIIGO_MAIL_DIRECT_TRANSFERS', 'auditoria@revent.com.co')))),
        'purchase_reception' => env('SIIGO_MAIL_PURCHASE_RECEPTION', 'recepciondeoc@revent.com.co'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Quién puede pedir enlace de acceso a cada módulo protegido
    |--------------------------------------------------------------------------
    | Para account_payable el valor es el "required_token" que viaja en el enlace.
    */
    'access' => [
        'account_payable' => [
            'contabilidad@revent.com.co' => true,
            'tecnologia@revent.com.co' => true,
            'reventcalzado@gmail.com' => false,
        ],
        'invoice_purchase_order' => array_filter(array_map('trim', explode(',', env(
            'SIIGO_ACCESS_INVOICE_PURCHASE_ORDER',
            'tecnologia@revent.com.co,operaciones@revent.com.co,recepciondeoc@revent.com.co'
        )))),
        // Carga del presupuesto de ventas: solo estos correos.
        // El tablero de cumplimiento lo puede ver cualquier correo del dominio de la empresa (siigo.mail.domain).
        'sales_budget' => array_filter(array_map('trim', explode(',', env(
            'SIIGO_ACCESS_SALES_BUDGET',
            'ingenieria@revent.com.co,leanmanagement@revent.com.co,tecnologia@revent.com.co'
        )))),
        // Comparativo de ventas: solo estos correos
        'sales_comparison' => array_filter(array_map('trim', explode(',', env(
            'SIIGO_ACCESS_SALES_COMPARISON',
            'tecnologia@revent.com.co,ingenieria@revent.com.co,leanmanagement@revent.com.co,operaciones@revent.com.co'
        )))),
        // Ventas contra inventario: solo estos correos
        'sales_inventory' => array_filter(array_map('trim', explode(',', env(
            'SIIGO_ACCESS_SALES_INVENTORY',
            'tecnologia@revent.com.co,ingenieria@revent.com.co,leanmanagement@revent.com.co,operaciones@revent.com.co'
        )))),
        // Conversión por hora: solo estos correos
        'conversion' => array_filter(array_map('trim', explode(',', env(
            'SIIGO_ACCESS_CONVERSION',
            'tecnologia@revent.com.co,ingenieria@revent.com.co,leanmanagement@revent.com.co,operaciones@revent.com.co'
        )))),
        // Traslados por recepcionar: los mismos correos de compras por recepcionar, salvo que se indiquen otros
        'pending_transfers' => array_filter(array_map('trim', explode(',', env(
            'SIIGO_ACCESS_PENDING_TRANSFERS',
            'tecnologia@revent.com.co,operaciones@revent.com.co,recepciondeoc@revent.com.co'
        )))),
        'link_ttl_hours' => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Copia de cuentas por pagar
    |--------------------------------------------------------------------------
    | Un job nocturno la guarda en archivos privados y las pantallas solo la usan cuando Siigo no responde.
    | path        : carpeta de los archivos (uno por consulta)
    | queue       : cola propia del job
    | months      : meses de pagos que se guardan
    | max_wait    : segundos que se espera cada petición antes de mostrar la copia (solo si hay copia guardada)
    | auth_wait   : segundos que se espera la autenticación al comprobar si Siigo responde
    | retry_after : segundos en que no se vuelve a llamar a Siigo después de comprobar que está caído
    | pause_ms    : pausa del job entre un proveedor y otro, para no gastar el límite de solicitudes de Siigo
    */
    'account_payable_copy' => [
        'path' => storage_path('app/private/accounts_payable'),
        'queue' => 'accounts-payable',
        'months' => 12,
        'max_wait' => 120,
        'auth_wait' => 15,
        'retry_after' => 45,
        'pause_ms' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cumplimiento de ventas por tienda
    |--------------------------------------------------------------------------
    | El tablero compara lo facturado en Siigo con el presupuesto del día.
    | Entran todas las bodegas menos las de tránsito y las excluidas, así que una tienda nueva aparece sola.
    */
    'sales_compliance' => [
        // Ventas en archivos y presupuesto en la base de datos: cada caché se limpia por separado
        'sales_store' => 'file',
        'budget_store' => 'database',
        'refresh_minutes' => 5,

        // A quién le llega el reporte de cada hora del cumplimiento del día (con la imagen del tablero)
        'report_emails' => array_filter(array_map('trim', explode(',', env('SIIGO_SALES_COMPLIANCE_REPORT_EMAILS', 'ingenieria@revent.com.co,leanmanagement@revent.com.co')))),

        // Premios del Top 10 de asesoras en cada corte 360, del 1.er al 10.º puesto
        'prizes_360' => [170000, 130000, 110000, 90000, 75000, 70000, 65000, 60000, 55000, 50000],

        'excluded_warehouses' => [
            2,     // PRINCIPAL
            4,     // PUNTO DE VENTA
            13,    // PROD FABRICA
            15,    // REVENT
            16,    // BOLSAS DE PAPEL
            27,    // CARIBE PLAZA 1
            31,    // WEB
            34,    // CREAR ENSAMBLES
            35,    // Credito de Calzado
            36,    // ECOMMERCE
            44,    // INSTAGRAM
            45,    // GARANTIAS
            47,    // TEMPORADA 2025
            10093, // IMPORTADO
        ],
        'excluded_prefix' => 'TRANSITO ',

        // Orden fijo de las tiendas en el tablero, el mismo del reporte diario en Excel. Una tienda nueva sale al final.
        'store_order' => [
            3,  // ALEGRA
            33, // UNICO BQ
            24, // PORTAL
            28, // PLAZA DEL SOL
            37, // CARNAVAL
            59, // NUESTRO ATLANTICO
            32, // CASTELLANA
            56, // CARIBE PLAZA 2
            93, // MALL PLAZA CARTAGENA
            58, // GRAN MANZANA
            9,  // MAYALES
            46, // GUATAPURI
            22, // ALAMEDAS
            19, // NUESTRO MONTERIA
            51, // UNICO CALI
            63, // NUESTRO CARTAGO
            49, // VENTURA PLAZA
            50, // FABRICATO
            57, // MAYORCA
            62, // NUESTRO URABÁ
            17, // OCEAN MALL
            66, // GUACARI SINCELEJO
            69, // NUESTRO BOGOTÁ
        ],

        // Tiendas que cambiaron de bodega: lo vendido en la anterior cuenta como historia de la nueva
        'moved_warehouses' => [
            27 => 56, // CARIBE PLAZA 1 => CARIBE PLAZA 2
        ],

        // Centros de costo que no son tiendas: el comparativo no cuenta sus documentos, salgan de la bodega que salgan
        'excluded_cost_centers' => array_map('intval', array_filter(array_map('trim', explode(',', env('SIIGO_SALES_EXCLUDED_COST_CENTERS', '189'))))), // 189 Administración

        // Porcentaje del presupuesto del día que se debe llevar a cada hora; entre una y otra sube en línea recta.
        // La última es la del cierre: ahí ya se debe llevar el 100%, pero lo que se venda después sigue sumando hasta la medianoche.
        'schedule' => [
            '07:00' => 0, // apertura de las tiendas
            '12:00' => 15,
            '14:00' => 30,
            '16:00' => 45,
            '18:00' => 70,
            '22:00' => 100,
        ],

        // Colores: qué tanto de lo esperado a esa hora se lleva: azul, verde, naranja, amarillo y, por debajo, rojo.
        // Para las 12 PM (meta 15%) equivale a 15%, 13,5%, 12,75% y 11,25%. El día completo usa 74% en el último.
        'levels' => [100, 90, 85, 75],
        'levels_day' => [100, 90, 85, 74],
    ],

    /*
    |--------------------------------------------------------------------------
    | Ventas contra inventario
    |--------------------------------------------------------------------------
    | periods    : días de venta con los que se calcula cuánto se debería tener (el primero es el de por defecto)
    | refresh_minutes : minutos que se usan el inventario (de todas las tiendas) y las ventas guardadas antes de volver a Siigo
    */
    'sales_inventory' => [
        'periods' => [30, 15, 7],
        'refresh_minutes' => 15,
    ],

    /*
    |--------------------------------------------------------------------------
    | Traslados por recepcionar
    |--------------------------------------------------------------------------
    | months          : meses de notas de traslado que se revisan
    | refresh_minutes : al abrir el tablero se vuelve a consultar Siigo si lo guardado tiene más de estos minutos
    | late_days       : días en tránsito desde los que una nota se marca en naranja y en rojo
    | pool            : consultas a Siigo al mismo tiempo
    */
    'pending_transfers' => [
        'months' => 3,
        'refresh_minutes' => 15,
        'late_days' => [4, 9],
        'pool' => 6,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pausas y reintentos al crear documentos (órdenes de compra, traslados)
    |--------------------------------------------------------------------------
    | Siigo marca como "duplicidad" dos peticiones de creación que llegan casi
    | al mismo tiempo (mismo segundo), aunque sean documentos distintos. Por eso
    | se espera entre documento y documento y, si aun así Siigo responde
    | duplicidad, se espera y se reintenta. NO acortar estos tiempos.
    */
    'retry' => [
        // Segundos de espera después de crear cada documento, antes de crear el siguiente.
        'document_pause_seconds' => 45,
        // Intentos totales ante un falso "duplicidad" y espera entre cada uno.
        'duplicate_max_attempts' => 3,
        'duplicate_wait_seconds' => 45,
        // Lectura de la orden de compra recién creada: intentos y espera (paso * nº de intento).
        'consult_max_attempts' => 3,
        'consult_wait_step_seconds' => 10,
    ],
];
