@extends('layouts.integration')

@section('title', 'Conversión por hora')

@push('styles')
<link rel="stylesheet" href="{{ asset('integration/css/sales-inventory.css') }}?v={{ filemtime(public_path('integration/css/sales-inventory.css')) }}">
@endpush

@section('content')
<div class="vi-wrap" id="cv" data-url="{{ $dataUrl }}">
    <div class="vi-head">
        <div>
            <h1>Conversión por hora</h1>
            <p>De cada 100 grupos que entran a la tienda, cuántas compran</p>
        </div>
    </div>

    <div class="vi-toolbar">
        <label class="vi-field">
            <span>Día</span>
            <input type="date" id="cvDate" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}">
        </label>
        <label class="vi-field">
            <span>Tienda</span>
            <select id="cvStore"><option value="">Todas las tiendas</option></select>
        </label>
    </div>

    <div class="vi-message" id="cvMessage" role="status"></div>

    <div id="viBody" hidden>
        <div class="vi-kpis">
            <div class="vi-card"><div class="vi-label">Conversión</div><div class="vi-value" id="kConversion"></div></div>
            <div class="vi-card"><div class="vi-label">Grupos que entraron</div><div class="vi-value" id="kVisitors"></div></div>
            <div class="vi-card"><div class="vi-label">Facturas</div><div class="vi-value" id="kInvoices"></div></div>
        </div>
        <div class="vi-card vi-section">
            <div class="vi-section-head"><h2 id="cvTitle"></h2></div>
            <div class="vi-scroll"><table class="vi-table" id="cvTable"></table></div>
        </div>
        <p class="vi-note" id="cvNote"></p>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('integration/js/conversion.js') }}?v={{ filemtime(public_path('integration/js/conversion.js')) }}"></script>
@endpush
