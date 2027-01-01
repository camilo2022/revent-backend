@extends('layouts.integration')

@section('title', 'Acciones disponibles')

@push('styles')
<style>
        * { box-sizing: border-box; }


        .wrapper {
            max-width: 90%;
            margin: 0 auto;
        }

        .page-header {
            margin-bottom: 1.6rem;
        }

        .page-title {
            font-size: 1.1rem;
            font-weight: 700;
            color: #1f2937;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .page-subtitle {
            font-size: 0.85rem;
            color: #6b7280;
            margin-top: 0.3rem;
        }

        .reports-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
            gap: 1rem;
        }

        .report-card {
            background: #ffffff;
            border: 1px solid #eef0f2;
            border-radius: 16px;
            padding: 1.4rem 1.3rem;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.04);
            text-decoration: none;
            display: flex;
            flex-direction: column;
            gap: 0.9rem;
            transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
        }

        .report-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 18px rgba(0, 0, 0, 0.08);
        }

        .report-icon {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .report-icon svg {
            width: 22px;
            height: 22px;
            stroke: #fff;
        }

        /* Colores por tipo de reporte */
        .icon-sync { background: #0284c7; }
        .icon-inventario { background: #4f46e5; }
        .icon-facturacion { background: #16a34a; }
        .icon-facturacion360 { background: #d97706; }
        .icon-compra { background: #dc2626; }
        .icon-traslado { background: #7c3aed; }
        .icon-trazabilidad { background: #0891b2; }
        .icon-orden-compra { background: #db2777; }
        .icon-fotos { background: #1f2937; }
        .icon-cuentas-pagar { background: #059669; }
        .icon-tienda { background: #2563eb; }
        .icon-recepcion { background: #ea580c; }
        .icon-pendientes { background: #0d9488; }
        .icon-documentos { background: #65a30d; }
        .icon-clientes { background: #0d9488; }
        .icon-cumplimiento { background: #15803d; }
        .icon-presupuesto { background: #b45309; }
        .icon-traslado-recepcion { background: #a21caf; }
        .icon-traslado-pendiente { background: #be123c; }
        .icon-ventas-inventario { background: #334155; }

        .report-body {
            flex: 1;
        }

        .report-title {
            font-size: 0.95rem;
            font-weight: 600;
            color: #1f2937;
            margin-bottom: 0.25rem;
        }

        .report-desc {
            font-size: 0.78rem;
            color: #9ca3af;
            line-height: 1.4;
        }

        .report-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding-top: 0.8rem;
            border-top: 1px solid #f1f3f5;
        }

        .report-action {
            font-size: 0.8rem;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 0.35rem;
            color: #1f2937;
        }

        /* Color del texto/flecha según el ícono de la tarjeta (no depende de la posición) */
        .report-card:has(.icon-sync) .report-action { color: #0284c7; }
        .report-card:has(.icon-inventario) .report-action { color: #4f46e5; }
        .report-card:has(.icon-facturacion) .report-action { color: #16a34a; }
        .report-card:has(.icon-facturacion360) .report-action { color: #d97706; }
        .report-card:has(.icon-compra) .report-action { color: #dc2626; }
        .report-card:has(.icon-traslado) .report-action { color: #7c3aed; }
        .report-card:has(.icon-trazabilidad) .report-action { color: #0891b2; }
        .report-card:has(.icon-orden-compra) .report-action { color: #db2777; }
        .report-card:has(.icon-fotos) .report-action { color: #1f2937; }
        .report-card:has(.icon-cuentas-pagar) .report-action { color: #059669; }
        .report-card:has(.icon-tienda) .report-action { color: #2563eb; }
        .report-card:has(.icon-recepcion) .report-action { color: #ea580c; }
        .report-card:has(.icon-pendientes) .report-action { color: #0d9488; }
        .report-card:has(.icon-documentos) .report-action { color: #65a30d; }
        .report-card:has(.icon-clientes) .report-action { color: #0d9488; }
        .report-card:has(.icon-cumplimiento) .report-action { color: #15803d; }
        .report-card:has(.icon-presupuesto) .report-action { color: #b45309; }
        .report-card:has(.icon-traslado-recepcion) .report-action { color: #a21caf; }
        .report-card:has(.icon-traslado-pendiente) .report-action { color: #be123c; }
        .report-card:has(.icon-ventas-inventario) .report-action { color: #334155; }

        .report-action svg {
            width: 14px;
            height: 14px;
            transition: transform 0.15s ease;
        }

        .report-card:hover .report-action svg {
            transform: translateX(2px);
        }
</style>
@endpush

@section('content')
<div class="wrapper">

    <div class="page-header">
        <div class="page-title">⚙️ Acciones disponibles</div>
        <div class="page-subtitle">Acciones desarrolladas por el equipo de tecnología de Revent para integración con Siigo.</div>
    </div>

    <div class="reports-grid">

        <a href="{{ route('siigo.sync_unico_manual') }}" class="report-card">
            <div class="report-icon icon-sync">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="23 4 23 10 17 10"/>
                    <polyline points="1 20 1 14 7 14"/>
                    <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Sincronizar ventas con Único</div>
                <div class="report-desc">Lanza a mano la sincronización de ventas de Siigo con Único si la automática falla, y revisa cómo salieron las últimas.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Sincronizar ahora
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.effi_sync') }}" class="report-card">
            <div class="report-icon icon-sync">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                    <polyline points="3.27 6.96 12 12.01 20.73 6.96"/>
                    <line x1="12" y1="22.08" x2="12" y2="12"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Sincronizar Effi con Siigo</div>
                <div class="report-desc">Compara el inventario de la bodega WEB de Siigo con Effi, código por código, y muestra las diferencias.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Ver cuadre
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.export_inventory') }}" class="report-card">
            <div class="report-icon icon-inventario">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                    <polyline points="3.27 6.96 12 12.01 20.73 6.96"/>
                    <line x1="12" y1="22.08" x2="12" y2="12"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Reporte de Inventario</div>
                <div class="report-desc">Consulta existencias y movimientos de productos por bodega.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Generar reporte
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.export_invoice') }}" class="report-card">
            <div class="report-icon icon-facturacion">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14 2 14 8 20 8"/>
                    <line x1="16" y1="13" x2="8" y2="13"/>
                    <line x1="16" y1="17" x2="8" y2="17"/>
                    <polyline points="10 9 9 9 8 9"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Reporte de Facturación</div>
                <div class="report-desc">Detalle de facturas emitidas en un rango de fechas.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Generar reporte
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.export_invoice_360') }}" class="report-card">
            <div class="report-icon icon-facturacion360">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="2" y1="12" x2="22" y2="12"/>
                    <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Reporte de Facturación 360</div>
                <div class="report-desc">Vista integral de facturación con indicadores y cruces por cliente.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Generar reporte
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.export_purchase') }}" class="report-card">
            <div class="report-icon icon-compra">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="9" cy="21" r="1"/>
                    <circle cx="20" cy="21" r="1"/>
                    <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Reporte de Compra</div>
                <div class="report-desc">Resumen de compras realizadas a proveedores por periodo.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Generar reporte
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.masive_transfer') }}" class="report-card">
            <div class="report-icon icon-traslado">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="17 1 21 5 17 9"/>
                    <path d="M3 11V9a4 4 0 0 1 4-4h14"/>
                    <polyline points="7 23 3 19 7 15"/>
                    <path d="M21 13v2a4 4 0 0 1-4 4H3"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Carga de Traslados de inventario Masivos</div>
                <div class="report-desc">Sube un archivo Excel para generar múltiples traslados entre bodegas.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Cargar traslados
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.product_traceability') }}" class="report-card">
            <div class="report-icon icon-trazabilidad">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="11" cy="11" r="8"/>
                    <line x1="21" y1="21" x2="16.65" y2="16.65"/>
                    <path d="M11 8v3l2 2"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Trazabilidad de Producto</div>
                <div class="report-desc">Movimientos con saldo acumulado y auditoría de traslados directos entre bodegas.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Consultar trazabilidad
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.masive_purchase_order') }}" class="report-card">
            <div class="report-icon icon-orden-compra">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/>
                    <rect x="8" y="2" width="8" height="4" rx="1"/>
                    <path d="M9 14l2 2 4-4"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Carga de Ordenes de compra Masivos</div>
                <div class="report-desc">Sube un archivo Excel para generar múltiples órdenes de compra por bodega.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Cargar ordenes de compra
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.product_photo') }}" class="report-card">
            <div class="report-icon icon-fotos">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                    <circle cx="12" cy="13" r="4"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Carga Fotos de Productos</div>
                <div class="report-desc">Sube archivos JPG, PNG.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Cargar fotos
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.account_payable_access') }}" class="report-card">
            <div class="report-icon icon-cuentas-pagar">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="2" y="5" width="20" height="14" rx="2"/>
                    <line x1="2" y1="10" x2="22" y2="10"/>
                    <line x1="6" y1="15" x2="10" y2="15"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Cuentas por Pagar</div>
                <div class="report-desc">Consulta el saldo de proveedores y registra recibos de pago en Siigo.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Ir a cuentas por pagar
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.inventory_filter') }}" class="report-card">
            <div class="report-icon icon-tienda">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M3 9l1-5h16l1 5"/>
                    <path d="M3 9a2 2 0 0 0 4 0 2 2 0 0 0 4 0 2 2 0 0 0 4 0 2 2 0 0 0 4 0"/>
                    <path d="M5 9v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9"/>
                    <path d="M9 21v-6h6v6"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Inventario por Tienda</div>
                <div class="report-desc">Elige tu punto de venta y busca disponibilidad por referencia, color y talla en segundos.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Consultar inventario
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

                <a href="{{ route('siigo.invoice_purchase_order_reception') }}" class="report-card">
            <div class="report-icon icon-recepcion">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                    <path d="M9 12l2 2 4-4"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Recepción de Orden de Compra</div>
                <div class="report-desc">Busca una orden de compra y registra la recepción de mercancía con evidencia fotográfica.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Recepcionar orden
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.invoice_purchase_order_access') }}" class="report-card">
            <div class="report-icon icon-pendientes">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 7h-9"/>
                    <path d="M14 17H5"/>
                    <circle cx="17" cy="17" r="3"/>
                    <circle cx="7" cy="7" r="3"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Compras por Recepcionar</div>
                <div class="report-desc">Consulta qué órdenes de compra siguen pendientes de recibir mercancía, agrupadas por proveedor.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Ver pendientes
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>
        
        <a href="{{ route('siigo.search_document') }}" class="report-card">
            <div class="report-icon icon-documentos">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h6"/>
                    <polyline points="14 2 14 8 20 8"/>
                    <circle cx="17" cy="17" r="3"/>
                    <line x1="21" y1="21" x2="19.1" y2="19.1"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Consulta de Documentos</div>
                <div class="report-desc">Busca un documento de Siigo por tipo y código, y descarga el PDF de las notas de traslado con fotos.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Consultar documento
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.transfer_approval') }}" class="report-card">
            <div class="report-icon icon-traslado-recepcion">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="1" y="3" width="15" height="13"/>
                    <polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/>
                    <circle cx="5.5" cy="18.5" r="2.5"/>
                    <circle cx="18.5" cy="18.5" r="2.5"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Recepción de Traslados</div>
                <div class="report-desc">Busca una nota de traslado en tránsito, revisa lo disponible y aprueba las unidades recibidas para crear el traslado a la bodega final.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Recepcionar traslado
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.pending_transfers_access') }}" class="report-card">
            <div class="report-icon icon-traslado-pendiente">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 21H4a1 1 0 0 1-1-1V8l3-5h12l3 5v3"/>
                    <path d="M3 8h18"/>
                    <circle cx="17.5" cy="17.5" r="4.5"/>
                    <path d="M17.5 15.5v2l1.5 1"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Traslados por Recepcionar</div>
                <div class="report-desc">Consulta qué notas de traslado en tránsito siguen sin recibir, del todo o en parte, y cuántas unidades faltan.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Ver pendientes
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.customer_sales') }}" class="report-card">
            <div class="report-icon icon-clientes">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
                    <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Clientes por Venta</div>
                <div class="report-desc">Consulta qué clientes compraron en una fecha y centro de costo, con su teléfono y lo que compraron.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Consultar clientes
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.sales_compliance_access') }}" class="report-card">
            <div class="report-icon icon-cumplimiento">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M3 3v18h18"/>
                    <path d="M7 15l4-4 3 3 5-6"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Cumplimiento de Ventas</div>
                <div class="report-desc">Mira cómo va cada tienda frente a su presupuesto del día, con los cortes de 12, 2, 4, 6 y cierre.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Ver cumplimiento
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.sales_comparison_access') }}" class="report-card">
            <div class="report-icon icon-cumplimiento">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M4 20V10"/>
                    <path d="M10 20V4"/>
                    <path d="M16 20v-7"/>
                    <path d="M22 20H2"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Comparativo de Ventas</div>
                <div class="report-desc">Compara la venta de cada tienda al corte con el mes anterior y con el mismo mes del año pasado.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Ver comparativo
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.sales_inventory_access') }}" class="report-card">
            <div class="report-icon icon-ventas-inventario">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 3v18"/>
                    <path d="M7 21h10"/>
                    <path d="M4 6h16"/>
                    <path d="M5 6l-3 7a3 3 0 0 0 6 0z"/>
                    <path d="M19 6l-3 7a3 3 0 0 0 6 0z"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Inventario vs. Ventas</div>
                <div class="report-desc">Mira cuánto deberías tener de cada categoría y talla según lo que vende cada tienda, frente a lo que tienes.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Ver tablero
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>

        <a href="{{ route('siigo.sales_budget_access') }}" class="report-card">
            <div class="report-icon icon-presupuesto">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="4" width="18" height="17" rx="2"/>
                    <path d="M3 10h18"/>
                    <path d="M8 2v4"/>
                    <path d="M16 2v4"/>
                    <path d="M12 13v5"/>
                    <path d="M9.5 15.5h5"/>
                </svg>
            </div>
            <div class="report-body">
                <div class="report-title">Presupuesto de Ventas</div>
                <div class="report-desc">Descarga la plantilla con las ventas del año anterior y carga el presupuesto del mes por tienda.</div>
            </div>
            <div class="report-footer">
                <span class="report-action">
                    Cargar presupuesto
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </span>
            </div>
        </a>
    </div>

</div>
@endsection
