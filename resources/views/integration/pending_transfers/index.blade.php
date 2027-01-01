@extends('layouts.integration')

@section('title', 'Traslados por recepcionar')

@push('styles')
<link rel="stylesheet" href="{{ asset('integration/css/pending-transfers.css') }}?v={{ filemtime(public_path('integration/css/pending-transfers.css')) }}">
@endpush

@section('content')
<div class="pt-wrap" id="pt" data-url="{{ $dataUrl }}">
    <div class="pt-card">
        <div class="pt-head">
            <div>
                <h1>Traslados por recepcionar</h1>
                <p>Notas de traslado que siguen en tránsito, con las unidades que faltan por recibir y las recepciones que ya se hicieron.</p>
            </div>
            <div class="pt-status" id="ptStatus" role="status"></div>
        </div>

        <div class="pt-summary">
            <div><strong id="sumNotes">–</strong><span>Notas por recepcionar</span></div>
            <div><strong id="sumSent">–</strong><span>Unidades enviadas</span></div>
            <div><strong id="sumReceived">–</strong><span>Unidades recibidas</span></div>
            <div><strong id="sumPending">–</strong><span>Unidades pendientes</span></div>
        </div>

        <div class="pt-toolbar">
            <div class="pt-search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true">
                    <circle cx="10.5" cy="10.5" r="6.5"/><line x1="15.5" y1="15.5" x2="21" y2="21"/>
                </svg>
                <input type="search" id="fSearch" placeholder="Busca por nota, recepción, usuario, referencia, código, color u observación…" aria-label="Buscar" autocomplete="off">
            </div>
            <button type="button" class="pt-filters" id="ptFilters" aria-haspopup="dialog" aria-controls="ptModal">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true">
                    <line x1="4" y1="6" x2="20" y2="6"/><line x1="7" y1="12" x2="17" y2="12"/><line x1="10" y1="18" x2="14" y2="18"/>
                </svg>
                Filtros <span id="ptFiltersCount" hidden></span>
            </button>
            <select id="ptSize" title="Registros por página" aria-label="Registros por página">
                <option value="10">10</option>
                <option value="25">25</option>
                <option value="50">50</option>
                <option value="100">100</option>
            </select>
            <button type="button" class="pt-toggle" id="ptToggle">Expandir todo</button>
        </div>

        <div class="pt-message" id="ptMessage" role="alert"></div>
        <div class="pt-loading" id="ptLoading"><i></i>Cargando traslados…</div>

        <div class="pt-scroll" id="ptScroll" hidden>
            <table class="pt-table pt-main">
                <thead>
                    <tr>
                        <th rowspan="2"></th>
                        <th rowspan="2">N° nota</th>
                        <th rowspan="2">Fecha</th>
                        <th rowspan="2">Días</th>
                        <th rowspan="2">Usuario</th>
                        <th colspan="2">Bodega</th>
                        <th rowspan="2">Observación</th>
                        <th colspan="3">Cantidad</th>
                        <th colspan="3">Recepciones</th>
                    </tr>
                    <tr>
                        <th>Origen</th><th>Destino</th>
                        <th>Enviada</th><th>Recibida</th><th>Pendiente</th>
                        <th>N° nota</th><th>Fecha</th><th>Cantidad</th>
                    </tr>
                </thead>
            </table>
        </div>

        <div class="pt-pages" id="ptPages" hidden>
            <span id="ptPagesInfo"></span>
            <div id="ptPagesList"></div>
        </div>

        <p class="pt-note" id="ptNote" hidden></p>
    </div>

    <a href="{{ route('home') }}" class="pt-back">← Volver a acciones disponibles</a>

    <dialog class="pt-modal" id="ptModal" aria-labelledby="ptModalTitle">
        <header>
            <h2 id="ptModalTitle">Filtros avanzados</h2>
            <button type="button" id="ptModalClose" aria-label="Cerrar">✕</button>
        </header>
        <div class="pt-modal-body">
            <label>Estado de recepción
                <select id="fState">
                    <option value="">Sin recibir y parciales</option>
                    <option value="none">Sin recibir nada</option>
                    <option value="partial">Recibidas en parte</option>
                </select>
            </label>
            <label>Días en tránsito
                <select id="fAge">
                    <option value="">Cualquier antigüedad</option>
                    <option value="green">Menos de {{ $lateDays[0] }} días</option>
                    <option value="orange">De {{ $lateDays[0] }} a {{ $lateDays[1] - 1 }} días</option>
                    <option value="red">{{ $lateDays[1] }} días o más</option>
                </select>
            </label>
            <label>Bodega de origen
                <select id="fOrigin"><option value="">Todos los orígenes</option></select>
            </label>
            <label>Bodega de destino
                <select id="fDestination"><option value="">Todos los destinos</option></select>
            </label>
            <label>Fecha de la nota desde <input type="date" id="fFrom"></label>
            <label>Fecha de la nota hasta <input type="date" id="fTo"></label>
        </div>
        <footer>
            <button type="button" id="fClear">Limpiar</button>
            <button type="button" class="primary" id="ptModalApply">Ver resultados</button>
        </footer>
    </dialog>
</div>
@endsection

@push('scripts')
<script src="{{ asset('integration/js/pending-transfers.js') }}?v={{ filemtime(public_path('integration/js/pending-transfers.js')) }}"></script>
@endpush
