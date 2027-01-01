/* Conversión por hora: facturas de Siigo ÷ grupos que entraron según AlterVision. */
(() => {
    const root = document.getElementById('cv');
    const $ = (id) => document.getElementById(id);
    let data = null;
    let request = 0;

    const number = (n) => n.toLocaleString('es-CO');
    const percent = (n) => (n === null ? '—' : n.toLocaleString('es-CO', { maximumFractionDigits: 1 }) + '%');
    const hourText = (hour) => `${hour % 12 || 12} ${hour < 12 ? 'a. m.' : 'p. m.'}`;
    const el = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    };
    const message = (text, type = '') => { $('cvMessage').textContent = text; $('cvMessage').className = 'vi-message ' + type; };

    async function load() {
        const id = ++request;
        const url = new URL(root.dataset.url);
        url.searchParams.set('date', $('cvDate').value);
        $('viBody').classList.add('loading');
        message('Consultando visitas y ventas…');
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            const json = await response.json().catch(() => ({}));
            if (id !== request) return;
            if (response.status === 403) throw new Error('El enlace venció. Pide uno nuevo desde la página de acceso.');
            if (!response.ok) throw new Error((json.errors && Object.values(json.errors)[0][0]) || json.message || 'No se pudo consultar.');
            data = json;
            message('');
            render();
        } catch (error) {
            if (id !== request) return;
            // Sin datos del día elegido no se deja en pantalla el anterior
            data = null;
            $('viBody').hidden = true;
            message(error.message, 'error');
        } finally {
            if (id === request) $('viBody').classList.remove('loading');
        }
    }

    function table(titles, rows) {
        const head = el('thead');
        const line = el('tr');
        titles.forEach((title, index) => line.append(el('th', index ? '' : 'name', title)));
        head.append(line);
        const body = el('tbody');
        rows.forEach((values) => {
            const row = el('tr');
            values.forEach((value, index) => row.append(el('td', index ? '' : 'name', value)));
            body.append(row);
        });
        $('cvTable').replaceChildren(head, body);
    }

    function render() {
        const select = $('cvStore');
        const current = select.value;
        select.replaceChildren(select.options[0], ...data.stores.map((store) => new Option(store.name, store.id)));
        select.value = current;
        if (select.selectedIndex < 0) select.value = '';

        const store = data.stores.find((item) => String(item.id) === select.value);
        const shown = store || data.total;
        $('kConversion').textContent = percent(shown.conversion);
        $('kVisitors').textContent = number(shown.visitors);
        $('kInvoices').textContent = number(shown.invoices);

        if (store) {
            $('cvTitle').textContent = `${store.name} por hora`;
            table(['Hora', 'Grupos', 'Facturas', 'Conversión'], data.hours.filter((hour) => store.hours[hour])
                .map((hour) => [hourText(hour), number(store.hours[hour].visitors), number(store.hours[hour].invoices), percent(store.hours[hour].conversion)]));
        } else {
            $('cvTitle').textContent = 'Conversión de cada tienda por hora';
            table(['Tienda', ...data.hours.map(hourText), 'Grupos', 'Facturas', 'Conversión'], [...data.stores]
                .sort((a, b) => (b.conversion ?? -1) - (a.conversion ?? -1))
                .map((item) => [item.name, ...data.hours.map((hour) => percent(item.hours[hour]?.conversion ?? null)), number(item.visitors), number(item.invoices), percent(item.conversion)]));
        }

        $('cvNote').textContent = 'Conversión = facturas ÷ grupos que entraron (una familia cuenta una vez). No cuenta notas crédito. '
            + (data.without_counter.length ? `Sin datos de AlterVision este día: ${data.without_counter.join(', ')}. ` : '')
            + (data.unmatched.length ? `Tiendas de AlterVision sin bodega de Siigo asociada: ${data.unmatched.join(', ')}.` : '');
        $('viBody').hidden = false;
    }

    $('cvDate').addEventListener('change', load);
    $('cvStore').addEventListener('change', () => { if (data) render(); });
    load();
})();
