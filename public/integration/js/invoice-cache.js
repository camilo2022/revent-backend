/* Facturación y facturación 360: dice qué parte del periodo elegido ya está guardada y qué se consultará en Siigo. */
(function () {
    var box = document.getElementById('invoiceCache');
    if (!box) return;

    var status = document.getElementById('invoiceCacheStatus');
    var refresh = box.querySelector('input[name=refresh]');
    var month = document.getElementById('monthInput');
    var start = document.getElementById('createdStart');
    var end = document.getElementById('createdEnd');
    var current = 0;
    var last = null;

    var date = function (value) {
        return new Date(value + 'T12:00:00').toLocaleDateString('es-CO', { day: 'numeric', month: 'short' });
    };

    function paint() {
        if (!last) return;
        if (refresh.checked) {
            status.textContent = 'Se consultará todo el periodo en Siigo (' + last.days + ' días) y se actualizará lo guardado. Puede tardar bastante.';
            return;
        }
        var text;
        if (last.days === 0) text = 'El periodo todavía no empieza.';
        else if (last.cached === last.days) text = 'Los ' + last.days + ' días del periodo ya están guardados: las facturas y notas crédito salen de ahí.';
        else if (last.cached === 0) text = 'Ningún día del periodo está guardado todavía: se consultará en Siigo (' + last.days + ' días) y quedará guardado para la próxima vez.';
        else text = last.cached + ' de ' + last.days + ' días ya están guardados. Los otros ' + last.missing.length + ' se consultan en Siigo'
            + (last.missing.length <= 6 ? ' (' + last.missing.map(date).join(', ') + ')' : '') + ' y quedan guardados.';
        if (last.always_fetched) text += ' Hoy y los últimos ' + last.recent_days + ' días se consultan siempre en Siigo, porque ahí todavía se corrigen facturas.';
        var catalogs = last.catalogs.purchases && last.catalogs.products ? (last.catalogs.purchases < last.catalogs.products ? last.catalogs.purchases : last.catalogs.products) : null;
        text += catalogs && (Date.now() - new Date(catalogs.replace(' ', 'T'))) < last.catalog_hours * 3600000
            ? ' Compras y productos: los guardados el ' + new Date(catalogs.replace(' ', 'T')).toLocaleString('es-CO', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }) + '.'
            : ' Compras y productos se consultan en Siigo.';
        status.textContent = text;
    }

    function check() {
        var params = new URLSearchParams();
        var range = document.getElementById('rangePanel');
        if (range && range.classList.contains('active')) {
            if (!start.value || !end.value) {
                status.textContent = 'Elige las dos fechas del rango para ver qué ya está guardado.';
                last = null;
                return;
            }
            params.set('created_start', start.value);
            params.set('created_end', end.value);
        } else if (month && month.value) {
            params.set('month', month.value);
        } // sin mes: el del servidor, el mes en curso
        var id = ++current;
        status.textContent = 'Revisando qué días del periodo ya están guardados…';
        fetch(box.dataset.statusUrl + '?' + params.toString(), { headers: { Accept: 'application/json' } })
            .then(function (response) { return response.ok ? response.json() : response.json().then(function (data) { return Promise.reject(data.message); }); })
            .then(function (data) { if (id === current) { last = data; paint(); } })
            .catch(function (reason) { if (id === current) status.textContent = typeof reason === 'string' ? reason : 'No se pudo revisar lo guardado; el reporte igual se genera.'; });
    }

    [month, start, end].forEach(function (input) { if (input) input.addEventListener('change', check); });
    document.querySelectorAll('.mode-tab').forEach(function (tab) { tab.addEventListener('click', function () { setTimeout(check, 0); }); });
    refresh.addEventListener('change', paint);
    // Después de que el formulario elija su pestaña
    if (document.readyState === 'complete') setTimeout(check, 0);
    else window.addEventListener('load', check);
})();
