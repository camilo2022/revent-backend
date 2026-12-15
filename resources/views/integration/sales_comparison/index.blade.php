@extends('layouts.integration')

@section('title', 'Comparativo de ventas')

@push('styles')
<link rel="stylesheet" href="{{ asset('integration/css/sales-comparison.css') }}?v={{ filemtime(public_path('integration/css/sales-comparison.css')) }}">
@endpush

@section('content')
<div class="cv-wrap" id="cv" data-url="{{ $dataUrl }}" data-today="{{ $today }}" data-month="{{ $month }}">

    <div class="cv-head">
        <div class="cv-title">
            <h1>Comparativo de ventas</h1>
            <p id="cvSubtitle">Ventas de Siigo con IVA, menos notas crédito, por tienda</p>
        </div>
        <div class="cv-status" id="cvStatus"></div>
    </div>

    <div class="cv-toolbar">
        <label class="cv-field">
            <span>Mes</span>
            <input type="month" id="cvMonth" value="{{ $month }}" max="{{ $month }}">
        </label>
        <label class="cv-field">
            <span>Corte</span>
            <input type="date" id="cvCut" value="{{ $today }}" max="{{ $today }}">
        </label>
        <div class="cv-field cv-base">
            <label class="cv-check"><input type="checkbox" id="cvUseBase" checked><span>Comparar también con</span></label>
            <input type="month" id="cvBase" max="{{ $month }}" aria-label="Mes con el que se compara">
        </div>
        <div class="cv-units" role="radiogroup" aria-label="Cómo ver los valores">
            <label><input type="radio" name="cvUnit" value="full" checked><span>Completo</span></label>
            <label><input type="radio" name="cvUnit" value="thousands"><span>Miles</span></label>
            <label><input type="radio" name="cvUnit" value="millions"><span>Millones</span></label>
        </div>
    </div>

    <div class="cv-message" id="cvMessage" role="status"></div>

    <div id="cvBody" hidden>
        <div class="cv-kpis">
            <div class="cv-card cv-hero">
                <div class="cv-label" id="kSalesLabel"></div>
                <div class="cv-hero-value" id="kSales"></div>
                <div class="cv-foot" id="kInvoices"></div>
            </div>
            <div class="cv-card" id="kMonthCard">
                <div class="cv-label" id="kMonthLabel"></div>
                <div class="cv-value" id="kMonthGrowth"></div>
                <div class="cv-foot" id="kMonthFoot"></div>
            </div>
            <div class="cv-card">
                <div class="cv-label" id="kYearLabel"></div>
                <div class="cv-value" id="kYearGrowth"></div>
                <div class="cv-foot" id="kYearFoot"></div>
            </div>
            <div class="cv-card">
                <div class="cv-label">Tiendas que crecen frente al año anterior</div>
                <div class="cv-value" id="kGrowing"></div>
                <div class="cv-meter"><span id="kGrowingBar"></span></div>
                <div class="cv-foot" id="kGrowingFoot"></div>
            </div>
        </div>

        <div class="cv-card cv-chart-card">
            <div class="cv-chart-head">
                <div>
                    <h2>Venta acumulada día a día</h2>
                    <p>Todas las tiendas, del día 1 al corte</p>
                </div>
                <div class="cv-legend" id="cvLegend"></div>
            </div>
            <div class="cv-chart" id="cvChart"></div>
        </div>

        <div class="cv-card cv-table-card">
            <div class="cv-table-head">
                <h2>Por tienda</h2>
                <p>Toca un encabezado para ordenar</p>
            </div>
            <div class="cv-scroll">
                <table class="cv-table">
                    <thead id="cvHead"></thead>
                    <tbody id="cvRows"></tbody>
                    <tfoot id="cvFoot"></tfoot>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('integration/js/sales-comparison.js') }}?v={{ filemtime(public_path('integration/js/sales-comparison.js')) }}"></script>
@endpush
