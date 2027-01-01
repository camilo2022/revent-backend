@extends('layouts.integration')

@section('title', 'Ventas contra inventario')

@push('styles')
<link rel="stylesheet" href="{{ asset('integration/css/sales-inventory.css') }}?v={{ filemtime(public_path('integration/css/sales-inventory.css')) }}">
@endpush

@section('content')
<div class="vi-wrap" id="vi" data-url="{{ $dataUrl }}">

    <div class="vi-head">
        <div>
            <h1>Ventas contra inventario</h1>
            <p>Lo que tienes frente a lo que deberías tener según lo que vendes</p>
        </div>
        <div class="vi-status" id="viStatus"></div>
    </div>

    <div class="vi-toolbar">
        <label class="vi-field">
            <span>Tienda</span>
            <select id="viStore"><option value="">Todas las tiendas</option></select>
        </label>
        <label class="vi-field">
            <span>Categoría</span>
            <select id="viCategory"><option value="">Todas las categorías</option></select>
        </label>
        <div class="vi-field">
            <span id="viDaysLabel">Según la venta de los últimos</span>
            <div class="vi-units" role="radiogroup" aria-labelledby="viDaysLabel">
                @foreach ($periods as $period)
                    <label><input type="radio" name="viDays" value="{{ $period }}" @checked($loop->first)><span>{{ $period }} días</span></label>
                @endforeach
            </div>
        </div>
    </div>

    <div class="vi-message" id="viMessage" role="status"></div>

    <div id="viBody" hidden>
        <div class="vi-kpis">
            <div class="vi-card"><div class="vi-label">Tengo</div><div class="vi-value" id="kStock"></div><div class="vi-foot" id="kStockFoot"></div></div>
            <div class="vi-card"><div class="vi-label">Debería tener</div><div class="vi-value" id="kTarget"></div><div class="vi-foot" id="kTargetFoot"></div></div>
            <div class="vi-card"><div class="vi-label">Desfase</div><div class="vi-value" id="kGap"></div><div class="vi-foot" id="kGapFoot"></div></div>
            <div class="vi-card"><div class="vi-label">Alcanza para</div><div class="vi-value" id="kCoverage"></div><div class="vi-foot" id="kCoverageFoot"></div></div>
        </div>

        <div class="vi-card vi-section">
            <div class="vi-section-head">
                <h2 id="viCurveTitle"></h2>
                <div class="vi-legend"><span><i class="k-sold"></i>Debería tener</span><span><i class="k-stock"></i>Tengo</span></div>
            </div>
            <div class="vi-scroll"><table class="vi-table vi-curve" id="viCurve"></table></div>
        </div>

        <div class="vi-grid">
            <div class="vi-card vi-section">
                <div class="vi-section-head"><h2>Lo que más falta</h2></div>
                <div class="vi-scroll"><table class="vi-table" id="viShort"></table></div>
            </div>
            <div class="vi-card vi-section">
                <div class="vi-section-head"><h2>Lo que más sobra</h2></div>
                <div class="vi-scroll"><table class="vi-table" id="viOver"></table></div>
            </div>
        </div>

        <div class="vi-card vi-section">
            <div class="vi-section-head"><h2>Por categoría</h2><p>Toca una para ver su curva</p></div>
            <div class="vi-scroll"><table class="vi-table vi-pick" id="viCategories"></table></div>
        </div>

        <div class="vi-card vi-section">
            <div class="vi-section-head"><h2 id="viStoresTitle"></h2><p>Toca una para analizarla</p></div>
            <div class="vi-scroll"><table class="vi-table vi-pick" id="viStores"></table></div>
        </div>

        <p class="vi-note">“Debería tener” reparte las unidades que hoy hay en la tienda según el peso de cada categoría y talla en la venta.
            No incluye bolsas de empaque, muestras ni productos inactivos, ni lo que está en tránsito.
            Una talla agotada vende menos de lo que podría: puede necesitar más de lo que aquí se ve.</p>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('integration/js/sales-inventory.js') }}?v={{ filemtime(public_path('integration/js/sales-inventory.js')) }}"></script>
@endpush
