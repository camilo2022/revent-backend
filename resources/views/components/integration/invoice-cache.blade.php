{{-- Facturación y facturación 360: lo ya guardado se usa sin volver a Siigo, salvo que se pida consultar todo de nuevo. --}}
<div class="invoice-cache" id="invoiceCache" data-status-url="{{ route('siigo.export_invoice_cache_status') }}">
    <div class="section-title">Origen de los datos</div>
    <div class="excel-field-hint" id="invoiceCacheStatus" role="status">Revisando qué días del periodo ya están guardados…</div>
    <label class="invoice-cache-refresh">
        <input type="checkbox" name="refresh" value="1" @checked(old('refresh'))>
        <span>Volver a consultar todo en Siigo. Tarda más, pero trae los cambios hechos en Siigo y actualiza lo guardado.</span>
    </label>
    @error('refresh')
        <div class="excel-error show">{{ $message }}</div>
    @enderror
    <hr class="section-divider">
</div>

@push('scripts')
    <script src="{{ asset('integration/js/invoice-cache.js') }}?v={{ filemtime(public_path('integration/js/invoice-cache.js')) }}"></script>
@endpush
