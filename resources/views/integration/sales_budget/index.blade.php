@extends('layouts.integration')

@section('title', 'Presupuesto de ventas')

@push('styles')
<link rel="stylesheet" href="{{ asset('integration/css/sync-unico.css') }}">
<style>
    .sb-steps { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 1.2rem; }
    .sb-state { font-size: .84rem; color: #4b5563; min-height: 2.6rem; margin-top: .2rem; }
    .sb-bar { height: 8px; border-radius: 999px; background: #e5e7eb; overflow: hidden; margin-top: .5rem; }
    .sb-bar span { display: block; height: 100%; width: 0; background: #16a34a; border-radius: 999px; transition: width .4s ease; }
    .sb-errors { margin: .4rem 0 0; padding-left: 1.1rem; font-size: .84rem; color: #991b1b; }
    .sb-errors li { margin-bottom: .25rem; }
    .sb-total td { font-weight: 700; border-top: 2px solid #d1d5db; }
    .sb-list { font-size: .85rem; color: #374151; margin: .3rem 0 0; padding-left: 1.1rem; }
    .sb-list li { margin-bottom: .35rem; }
</style>
@endpush

@php
    $money = fn ($n) => '$' . number_format($n, 0, ',', '.');
    $label = fn ($id, $name) => \App\Services\Siigo\SiigoSalesWarehousesService::label((int) $id, $name);
    $percent = fn ($n) => number_format($n * 100, 2, ',', '.') . '%';
    $day = fn ($date) => \Carbon\Carbon::parse($date)->locale('es')->isoFormat('ddd D');
@endphp

@section('content')
<div class="su-wrap">

    @if (session('status'))
        <div class="excel-status" style="margin-bottom:0">{{ session('status') }}</div>
    @endif

    @if ($importErrors || $errors->any())
        <div class="su-card">
            <div class="excel-upload-title su-error">El presupuesto no se guardó</div>
            <div class="excel-upload-subtitle" style="margin-bottom:.4rem">Corrige esto en el Excel y vuelve a subirlo:</div>
            <ul class="sb-errors">
                @foreach ([...$importErrors, ...$errors->all()] as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($preview)
        @php $grandTotal = array_sum(array_column($preview['stores'], 'total')); @endphp
        <div class="su-card">
            <div class="excel-upload-title">Revisa el presupuesto de {{ $preview['month'] }}</div>
            <div class="excel-upload-subtitle">
                {{ count($preview['stores']) === 1 ? '1 tienda' : count($preview['stores']) . ' tiendas' }} por {{ $money($grandTotal) }}. Todavía no se ha guardado.
                @if ($preview['replaces'])
                    <strong>Reemplaza el presupuesto que ya tenía: {{ collect($preview['replaces'])->map(fn ($store, $id) => $label($id, $store['name']))->implode(', ') }}.</strong>
                @endif
                @if ($preview['keeps'])
                    {{ $preview['keeps'] === 1 ? 'La otra tienda' : "Las otras {$preview['keeps']} tiendas" }} de este mes no {{ $preview['keeps'] === 1 ? 'cambia' : 'cambian' }}.
                @endif
            </div>
            <div class="su-table-wrap">
                <table class="su-table">
                    <thead><tr><th>Tienda</th><th class="num">Presupuesto del mes</th><th class="num">Promedio por día</th><th>Día más bajo</th><th>Día más alto</th></tr></thead>
                    <tbody>
                        @foreach ($preview['stores'] as $id => $store)
                            @php
                                $amounts = array_column($store['days'], 'amount');
                                $low = array_keys($store['days'])[array_search(min($amounts), $amounts)];
                                $high = array_keys($store['days'])[array_search(max($amounts), $amounts)];
                            @endphp
                            <tr>
                                <td>{{ $label($id, $store['name']) }}</td>
                                <td class="num">{{ $money($store['total']) }}</td>
                                <td class="num">{{ $money($store['total'] / count($amounts)) }}</td>
                                <td>{{ $day($low) }}: {{ $money(min($amounts)) }} ({{ $percent($store['days'][$low]['percent']) }})</td>
                                <td>{{ $day($high) }}: {{ $money(max($amounts)) }} ({{ $percent($store['days'][$high]['percent']) }})</td>
                            </tr>
                        @endforeach
                        <tr class="sb-total"><td>Total</td><td class="num">{{ $money($grandTotal) }}</td><td colspan="3"></td></tr>
                    </tbody>
                </table>
            </div>
            <form action="{{ $urls['confirm'] }}" method="POST">
                @csrf
                <input type="hidden" name="key" value="{{ $preview['key'] }}">
                <button type="submit" class="excel-submit-btn">Guardar presupuesto de {{ $preview['month'] }}</button>
            </form>
        </div>
    @endif

    <div class="sb-steps">
        <div class="su-card">
            <div class="excel-upload-title">1. Descarga la plantilla</div>
            <div class="excel-upload-subtitle">Trae las ventas del mismo mes del año anterior, por tienda y por día.</div>
            <label for="month" class="excel-field-label">Mes del presupuesto <span class="required-mark">*</span></label>
            <input type="month" id="month" class="excel-field-input" value="{{ $preview['month'] ?? $defaultMonth }}" required>
            <label for="warehouse" class="excel-field-label" style="margin-top:.9rem">Tienda</label>
            <select id="warehouse" class="excel-field-select">
                <option value="">Todas las tiendas</option>
                @foreach ($warehouses as $id => $name)
                    <option value="{{ $id }}">{{ $label($id, $name) }}</option>
                @endforeach
            </select>
            <div class="sb-state" id="sbState" role="status">Revisando…</div>
            <div class="sb-bar" id="sbBar" hidden><span></span></div>
            <div id="sbEmailBox" style="margin-top:.8rem" hidden>
                <label for="email" class="excel-field-label">Correo para enviarte la plantilla <span class="required-mark">*</span></label>
                <input type="email" id="email" class="excel-field-input" placeholder="nombre{{ '@' . config('siigo.mail.domain') }}" autocomplete="email">
            </div>
            <button type="button" class="excel-submit-btn" id="sbAction" disabled>Descargar plantilla</button>
        </div>

        <div class="su-card">
            <div class="excel-upload-title">2. Sube el presupuesto</div>
            <div class="excel-upload-subtitle">Puede traer una tienda o varias: las que no vengan en el archivo no cambian. Antes de guardar verás un resumen.</div>
            <form action="{{ $urls['preview'] }}" method="POST" enctype="multipart/form-data" id="sbUpload">
                @csrf
                <label for="file" class="excel-field-label">Archivo Excel <span class="required-mark">*</span></label>
                <input type="file" id="file" name="file" class="excel-field-input" accept=".xlsx" required>
                <div class="sb-state"></div>
                <button type="submit" class="excel-submit-btn excel-submit-btn--ghost">Revisar archivo</button>
            </form>
        </div>
    </div>

    <div class="su-card">
        <div class="excel-upload-title">Cómo llenarla</div>
        <ul class="sb-list">
            <li>Solo se escribe en las columnas <strong>amarillas</strong>.</li>
            <li><strong>Hoja presupuesto:</strong> escribe el total del mes de cada tienda. Si una no lleva presupuesto, borra su fila.</li>
            <li><strong>Hoja dias:</strong> escribe "porcentaje_nuevo" solo en los días que quieras cambiar. Los demás se ajustan solos para sumar 100%.</li>
            <li>"porcentaje_mismo_dia_semana" es una ayuda: compara sábado con sábado y domingo con domingo.</li>
        </ul>
    </div>

    <div class="su-card">
        <div class="excel-upload-title">Ventas sincronizadas de Siigo</div>
        <div class="excel-upload-subtitle">
            Si el mes ya está sincronizado, la plantilla se descarga de una vez. Si no, se sincroniza y te llega por correo.
        </div>
        <div class="su-table-wrap">
            <table class="su-table">
                <thead><tr><th>Ventas de</th><th>Sirve para el presupuesto de</th><th>Estado</th><th class="num">Venta del mes</th><th>Sincronizado</th></tr></thead>
                <tbody>
                    @foreach ($syncedMonths as $row)
                        @php $state = $row['job']['state'] ?? null; @endphp
                        <tr>
                            <td>{{ $row['month'] }}</td>
                            <td>{{ $row['budget_month'] }}</td>
                            <td>
                                @if ($row['synced'])
                                    <span class="su-badge success">Sincronizado</span>
                                @elseif (in_array($state, ['en cola', 'consultando'], true))
                                    <span class="su-badge running">{{ $state === 'en cola' ? 'En cola' : 'Sincronizando ' . $row['job']['percent'] . '%' }}</span>
                                @elseif ($state === 'error')
                                    <span class="su-badge failed">Falló</span>
                                @else
                                    <span class="su-badge stale">Sin sincronizar</span>
                                @endif
                            </td>
                            <td class="num">{{ $row['synced'] ? $money($row['synced']['total']) : '—' }}</td>
                            <td>{{ $row['synced'] ? \Carbon\Carbon::parse($row['synced']['saved_at'])->format('d/m/Y g:i a') : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="su-card">
        <div class="excel-upload-title">Presupuestos cargados</div>
        @if ($budgets->isEmpty())
            <div class="su-empty">Todavía no hay ninguno.</div>
        @else
            <div class="su-table-wrap">
                <table class="su-table">
                    <thead><tr><th>Mes</th><th class="num">Tiendas</th><th class="num">Total</th><th>Último cambio</th></tr></thead>
                    <tbody>
                        @foreach ($budgets as $budget)
                            <tr>
                                <td>{{ $budget['month'] }}</td>
                                <td class="num">{{ count($budget['stores']) }}{{ $warehouses ? ' de ' . count($warehouses) : '' }}</td>
                                <td class="num">{{ $money(array_sum(array_column($budget['stores'], 'total'))) }}</td>
                                <td>{{ \Carbon\Carbon::parse($budget['saved_at'])->format('d/m/Y g:i a') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

</div>
@endsection

@push('scripts')
<script>
(() => {
    const urls = @json($urls);
    const month = document.getElementById('month');
    const state = document.getElementById('sbState');
    const bar = document.getElementById('sbBar');
    const button = document.getElementById('sbAction');
    let timer = null;
    let mode = null;

    const withMonth = (url) => url + '&month=' + encodeURIComponent(month.value);

    const emailBox = document.getElementById('sbEmailBox');
    const email = document.getElementById('email');

    const show = (data) => {
        clearTimeout(timer);
        const running = !data.ready && data.job && ['en cola', 'consultando'].includes(data.job.state);
        const base = data.base_month;
        bar.hidden = !running;
        button.disabled = false;
        mode = data.ready ? 'download' : data.closed ? 'sync' : null;
        emailBox.hidden = mode !== 'sync';
        button.textContent = mode === 'sync' ? 'Enviarme la plantilla por correo' : 'Descargar plantilla';

        if (data.ready) {
            state.textContent = `Las ventas de ${base} están sincronizadas. Se descarga de una vez.`;
        } else if (!data.closed) {
            state.textContent = `El mes ${base} todavía no termina: sus ventas no están completas.`;
            button.disabled = true;
        } else if (running) {
            const progress = data.job.state === 'en cola' ? `Las ventas de ${base} están en cola.` : `Sincronizando las ventas de ${base}: ${data.job.percent}%.`;
            state.textContent = `${data.requested || progress} Puedes cerrar esta página.`;
            bar.firstElementChild.style.width = data.job.percent + '%';
            timer = setTimeout(check, 5000);
        } else {
            state.textContent = (data.job?.state === 'error' ? 'La última sincronización falló. ' : '') + `Las ventas de ${base} no están sincronizadas. Tarda varios minutos: te enviamos la plantilla por correo cuando termine.`;
        }
    };

    const request = async (url, options = {}) => {
        const response = await fetch(withMonth(url), { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, ...options });
        const data = await response.json();
        if (!response.ok) throw new Error(response.status === 403 ? 'El enlace venció. Pide uno nuevo.' : data.message);
        return data;
    };

    const run = async (url, options) => {
        clearTimeout(timer);
        button.disabled = true;
        if (!month.value) { state.textContent = 'Elige un mes.'; return; }
        try { show(await request(url, options)); } catch (e) { bar.hidden = true; button.disabled = false; state.textContent = e.message; }
    };

    const check = () => run(urls.status);

    button.addEventListener('click', () => {
        if (mode === 'download') window.location = withMonth(urls.template) + '&warehouse=' + document.getElementById('warehouse').value;
        if (mode === 'sync') {
            if (!email.value || !email.checkValidity()) { email.reportValidity(); email.focus(); state.textContent = 'Escribe el correo al que enviamos la plantilla.'; return; }
            const body = new FormData();
            body.append('email', email.value);
            body.append('warehouse', document.getElementById('warehouse').value);
            run(urls.sync, { method: 'POST', body });
        }
    });
    month.addEventListener('change', check);
    document.getElementById('sbUpload').addEventListener('submit', (event) => {
        const submit = event.target.querySelector('button');
        submit.disabled = true;
        submit.textContent = 'Revisando…';
    });
    check();
})();
</script>
@endpush
