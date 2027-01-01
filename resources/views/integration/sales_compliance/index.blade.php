@extends('layouts.integration')

@section('title', 'Cumplimiento de ventas')

@push('styles')
<link rel="stylesheet" href="{{ asset('integration/css/sales-compliance.css') }}?v={{ filemtime(public_path('integration/css/sales-compliance.css')) }}">
@endpush

@section('content')
<div class="sc-wrap" id="sc" data-url="{{ $dataUrl }}" data-accumulated-url="{{ $accumulatedUrl }}" data-cuts-url="{{ $cutsUrl }}" data-visitors-url="{{ $visitorsUrl }}" data-refresh="{{ $refreshMinutes }}" data-today="{{ $today }}">

    <div class="sc-head">
        <div>
            <h1>Cumplimiento de ventas</h1>
            <p id="scSubtitle">Ventas de Siigo con IVA, menos notas crédito</p>
        </div>
        <div class="sc-status"><span id="scUpdated"></span><span id="scNextIn"></span></div>
        <div class="sc-filter" id="scFilter">
            <button type="button" id="scFilterButton" aria-expanded="false" aria-controls="scFilterPanel">Todas las tiendas</button>
            <div class="sc-panel" id="scFilterPanel" hidden>
                <input type="search" id="scFilterSearch" placeholder="Buscar tienda" aria-label="Buscar tienda">
                <div class="sc-options" id="scFilterOptions"></div>
                <button type="button" class="sc-clear" id="scFilterClear">Ver todas</button>
            </div>
        </div>
        <div class="sc-units" id="scUnits" role="radiogroup" aria-label="Cómo ver los valores">
            <label><input type="radio" name="scUnit" value="full" checked><span>Completo</span></label>
            <label><input type="radio" name="scUnit" value="thousands"><span>Miles</span></label>
            <label><input type="radio" name="scUnit" value="millions"><span>Millones</span></label>
        </div>
        <div class="sc-units" id="scOrder" role="radiogroup" aria-label="Orden de las tiendas">
            <label><input type="radio" name="scOrder" value="fixed" checked><span>Orden fijo</span></label>
            <label><input type="radio" name="scOrder" value="percent"><span>Mayor %</span></label>
        </div>
        <div class="sc-controls">
            <button type="button" id="scPrev" aria-label="Día anterior">‹</button>
            <input type="date" id="scDate" value="{{ $today }}" max="{{ $today }}" aria-label="Día">
            <button type="button" id="scNext" aria-label="Día siguiente">›</button>
        </div>
        <div class="sc-compare" id="scCompareDay" title="Por defecto es el mismo día de la semana pasada">
            <label for="scCompare">Comparar con</label>
            <input type="date" id="scCompare" max="{{ $today }}" aria-label="Día contra el que se compara">
        </div>
        <div class="sc-compare" id="scCompareMonth" title="Por defecto es el mismo mes del año pasado" hidden>
            <label for="scBase">Proyectar con</label>
            <select id="scBase" aria-label="Mes con el que se proyecta el cierre">
                @foreach ($baseMonths as $month)
                    <option value="{{ $month }}">{{ ucfirst(\Carbon\Carbon::createFromFormat('!Y-m', $month)->locale('es')->isoFormat('MMMM YYYY')) }}</option>
                @endforeach
            </select>
        </div>
        <button type="button" class="sc-capture" id="scCapture" title="Arma una imagen con todas las tiendas, la descarga y la deja copiada">Crear imagen</button>
    </div>

    <div class="sc-views" role="tablist" aria-label="Qué ver">
        <button type="button" role="tab" id="scTabDay" aria-selected="true" aria-controls="scBody">Cumplimiento del día</button>
        <button type="button" role="tab" id="scTabMonth" aria-selected="false" aria-controls="scMonth">Acumulado del mes</button>
        <button type="button" role="tab" id="scTabCuts" aria-selected="false" aria-controls="scCuts">Cortes 360</button>
    </div>

    <div class="sc-message" id="scMessage" role="status"></div>

    <div id="scBody" hidden>
        <div class="sc-kpis">
            <div class="sc-card sc-hero">
                <div class="sc-label">Cumplimiento del día</div>
                <div class="sc-hero-value"><span id="kPercent"></span><span class="sc-chip" id="kLevel"></span></div>
                <div class="sc-meter"><span id="kMeter"></span><i id="kMark"></i></div>
                <div class="sc-foot" id="kExpected"></div>
            </div>
            <div class="sc-card"><div class="sc-label">Venta total</div><div class="sc-value" id="kTotal"></div><div class="sc-foot" id="kBudget"></div></div>
            <div class="sc-card"><div class="sc-label" id="kWeekLabel"></div><div class="sc-value" id="kWeek"></div><div class="sc-foot" id="kDifference"></div></div>
            <div class="sc-card"><div class="sc-label">Ticket promedio</div><div class="sc-value" id="kTicket"></div><div class="sc-foot" id="kInvoices"></div></div>
            <div class="sc-card" id="kVisitorsCard" hidden><div class="sc-label">Conversión</div><div class="sc-value" id="kConversion"></div><div class="sc-foot" id="kVisitors"></div></div>
        </div>

        <div class="sc-card sc-guide">
            <div>
                <h2>Qué significa cada color</h2>
                <p>Porcentaje del presupuesto del día que debe llevar la tienda a cada hora.</p>
                <div class="sc-tabs" id="scRangeTabs"></div>
                <div class="sc-scroll"><table class="sc-ranges"><thead id="scRangesHead"></thead><tbody id="scRanges"></tbody></table></div>
            </div>
        </div>

        <div class="sc-card sc-table-card">
            <div class="sc-scroll">
                <table class="sc-table">
                    <thead id="scHead"></thead>
                    <tbody id="scRows"></tbody>
                    <tfoot id="scFoot"></tfoot>
                </table>
            </div>
        </div>
    </div>

    <div id="scMonth" hidden>
        <div class="sc-kpis">
            <div class="sc-card sc-hero">
                <div class="sc-label">Cumplimiento acumulado</div>
                <div class="sc-hero-value"><span id="mPercent"></span></div>
                <div class="sc-meter"><span id="mMeter"></span></div>
                <div class="sc-foot" id="mExpected"></div>
            </div>
            <div class="sc-card"><div class="sc-label">Venta acumulada</div><div class="sc-value" id="mTotal"></div><div class="sc-foot" id="mBudget"></div></div>
            <div class="sc-card"><div class="sc-label" id="mBaseLabel"></div><div class="sc-value" id="mLastYear"></div><div class="sc-foot" id="mGrowth"></div></div>
            <div class="sc-card"><div class="sc-label">Proyección del mes</div><div class="sc-value" id="mProjection"></div><div class="sc-foot" id="mProjectionFoot"></div></div>
        </div>

        <div class="sc-card sc-guide">
            <div>
                <h2>Cómo se calcula</h2>
                <p id="mHow"></p>
            </div>
        </div>

        <div class="sc-card sc-table-card">
            <div class="sc-scroll">
                <table class="sc-mtable">
                    <thead id="mHead"></thead>
                    <tbody id="mRows"></tbody>
                    <tfoot id="mFoot"></tfoot>
                </table>
            </div>
        </div>
    </div>

    <div id="scCuts" hidden>
        <div class="sc-kpis">
            <div class="sc-card sc-hero">
                <div class="sc-label" id="cCurrentLabel">Corte en curso</div>
                <div class="sc-hero-value"><span id="cCurrent"></span></div>
                <div class="sc-foot" id="cCurrentFoot"></div>
            </div>
            <div class="sc-card"><div class="sc-label">360 del mes</div><div class="sc-value" id="cScore"></div><div class="sc-foot" id="cScoreFoot"></div></div>
            <div class="sc-card"><div class="sc-label">Facturas 360</div><div class="sc-value" id="cCount"></div><div class="sc-foot" id="cCountFoot"></div></div>
            <div class="sc-card"><div class="sc-label">Facturas del mes</div><div class="sc-value" id="cInvoices"></div><div class="sc-foot" id="cInvoicesFoot"></div></div>
        </div>

        <div class="sc-card sc-table-card sc-top">
            <div class="sc-top-head">
                <div>
                    <h2>Top 10 asesoras</h2>
                    <p id="tSubtitle">Las 10 asesoras con más ventas 360 del corte ganan su premio.</p>
                </div>
                <div class="sc-tabs-inline" id="tTabs" role="tablist" aria-label="Corte del Top 10"></div>
            </div>
            <div class="sc-message" id="tMessage" role="status"></div>
            <div class="sc-scroll">
                <table class="sc-mtable sc-top-table">
                    <thead><tr><th>Puesto</th><th class="name">Asesora</th><th>Tienda</th><th>360<small>suma</small></th><th>Facturas 360<small>de sus facturas</small></th><th>Premio</th><th>Venta del mes<small>para desempatar</small></th></tr></thead>
                    <tbody id="tRows"></tbody>
                </table>
            </div>
        </div>

        <div class="sc-card sc-guide">
            <div>
                <h2>Cómo se cuenta</h2>
                <p>Una factura es 360 si tiene 3 pares o más y vale $200.000 o más (sin bolsas). Cada 3 pares y cada $200.000 más sube un nivel, hasta 6, y la factura vale el promedio de los dos niveles: igual que el reporte de facturación 360. Los cortes terminan el mismo día de la semana en que termina el mes; el primero dura al menos 7 días.</p>
            </div>
        </div>

        <div class="sc-card sc-table-card">
            <div class="sc-scroll">
                <table class="sc-mtable sc-cuts-table">
                    <thead id="cHead"></thead>
                    <tbody id="cRows"></tbody>
                    <tfoot id="cFoot"></tfoot>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('integration/js/sales-compliance.js') }}?v={{ filemtime(public_path('integration/js/sales-compliance.js')) }}"></script>
@endpush
