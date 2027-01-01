/* Traslados por recepcionar: notas en tránsito con unidades pendientes y las recepciones asociadas. */
(() => {
    const root = document.getElementById('pt');
    const $ = (id) => document.getElementById(id);
    const filters = ['fSearch', 'fState', 'fDestination', 'fOrigin', 'fAge', 'fFrom', 'fTo'];
    const table = document.querySelector('.pt-main');
    const opened = new Set();
    let data = null;
    let page = 1;
    let size = Number($('ptSize').value);

    const number = (n) => n.toLocaleString('es-CO');
    const day = (value) => value.split('-').reverse().join('/');
    const plain = (text) => String(text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const sum = (rows, key) => rows.reduce((total, row) => total + row[key], 0);
    const el = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = text;
        return node;
    };
    const link = (url, text) => {
        const node = el(url ? 'a' : 'span', '', text);
        if (url) { node.href = url; node.target = '_blank'; node.rel = 'noopener noreferrer'; node.title = 'Abrir en Siigo'; }
        return node;
    };
    const quantity = (received, sent) => (received === 0 ? 'q none' : received < sent ? 'q partial' : 'q full');

    /* ------------------------------------------------------------ Datos */

    async function request(refresh) {
        const url = new URL(root.dataset.url);
        if (refresh) url.searchParams.set('refresh', '1');
        const response = await fetch(url, { headers: { Accept: 'application/json' } });
        const json = await response.json().catch(() => ({}));
        if (response.status === 403) throw new Error('El enlace venció. Pide uno nuevo desde la página de acceso.');
        if (!response.ok) throw new Error(json.message || 'No se pudieron consultar los traslados.');
        return json;
    }

    // Primero se muestra lo guardado; si ya tiene varios minutos, se actualiza sin quitarlo de la pantalla
    async function load() {
        try {
            show(await request(false));
            if (!data.fresh) {
                status('Actualizando con Siigo…');
                show(await request(true));
            }
        } catch (error) {
            $('ptMessage').textContent = error.message;
            if (data) status();
        } finally {
            $('ptLoading').hidden = true;
        }
    }

    function status(extra) {
        const at = new Date(data.updated_at.replace(' ', 'T')).toLocaleString('es-CO', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
        $('ptStatus').textContent = `Datos de Siigo: ${at}${extra ? ' · ' + extra : ''}`;
    }

    function show(json) {
        data = json;
        data.transfers.forEach((note) => {
            note.search = plain([note.voucher, note.user, note.origin, note.destination, note.observation,
                ...note.receptions.map((reception) => reception.voucher), ...note.items.map((item) => `${item.code} ${item.name}`)].join(' '));
        });
        options('fDestination', 'destination');
        options('fOrigin', 'origin');
        status();
        $('ptMessage').textContent = data.error ? 'Siigo no está respondiendo: estos son los últimos datos guardados.' : '';
        $('ptNote').textContent = `Se revisan las notas desde el ${day(data.since)}. La recepción se reconoce por la observación “APROBACION DE TRASLADO DE TRANSITO”. `
            + 'Las marcadas “Sin observación” se recibieron directo en Siigo y se asociaron por producto, así que pueden corresponder a otra nota. '
            + 'Las marcadas “Entró a…” salieron de tránsito hacia una bodega distinta a la de destino y no cuentan como recibidas.'
            + (data.older_units ? ` Hay además ${number(data.older_units)} unidades en tránsito que vienen de antes de esa fecha.` : '');
        $('ptNote').hidden = false;
        $('ptLoading').hidden = true;
        $('ptScroll').hidden = false;
        render();
    }

    function options(id, key) {
        const select = $(id);
        const current = select.value;
        select.replaceChildren(select.options[0], ...[...new Set(data.transfers.map((note) => note[key]))].sort().map((name) => new Option(name, name)));
        select.value = current;
        if (select.selectedIndex < 0) select.value = '';
    }

    /* ------------------------------------------------------------ Pintar */

    function filtered() {
        const words = plain($('fSearch').value).split(/\s+/).filter(Boolean);
        const state = $('fState').value;
        return data.transfers.filter((note) => words.every((word) => note.search.includes(word))
            && (!state || (state === 'none') === (note.received === 0))
            && (!$('fDestination').value || note.destination === $('fDestination').value)
            && (!$('fOrigin').value || note.origin === $('fOrigin').value)
            && (!$('fAge').value || note.age === $('fAge').value)
            && (!$('fFrom').value || note.date >= $('fFrom').value)
            && (!$('fTo').value || note.date <= $('fTo').value));
    }

    function tag(node, item) {
        if (item.elsewhere) node.append(el('span', 'pt-tag other', `Entró a ${item.elsewhere}`));
        else if (item.estimated) node.append(el('span', 'pt-tag', 'Sin observación'));
    }

    function reception(row, item) {
        if (!item) {
            const cell = el('td', 'empty', 'Sin recibir');
            cell.colSpan = 3;
            row.append(cell);
            return;
        }
        const name = el('td', 'nowrap');
        name.append(link(item.url, item.voucher));
        tag(name, item);
        row.append(name, el('td', 'nowrap', day(item.date)), el('td', 'q', number(item.quantity)));
    }

    function group(note) {
        const body = el('tbody', note.age);
        const rows = Math.max(1, note.receptions.length);
        const first = el('tr');
        const cell = (className, content) => {
            const node = el('td', className);
            node.rowSpan = rows;
            node.append(content ?? '');
            first.append(node);
        };
        const button = el('button', 'expand');
        button.type = 'button';
        button.setAttribute('aria-label', `Productos de ${note.voucher}`);
        button.append(el('span', '', '›'));
        cell('', button);
        cell('', link(note.url, note.voucher));
        cell('nowrap', day(note.date));
        cell('q', number(note.days));
        cell('', note.user || '-');
        cell('', note.origin);
        cell('', note.destination);
        cell('', note.observation ? el('div', 'pt-obs', note.observation) : '-');
        cell('q', number(note.sent));
        cell(quantity(note.received, note.sent), number(note.received));
        cell('q missing', number(note.pending));
        reception(first, note.receptions[0]);
        body.append(first);
        note.receptions.slice(1).forEach((item) => { const row = el('tr'); reception(row, item); body.append(row); });

        let details = null;
        const toggle = (open) => {
            open ? opened.add(note.id) : opened.delete(note.id);
            button.setAttribute('aria-expanded', String(open));
            if (open && !details) body.append(details = items(note));
            if (details) details.hidden = !open;
        };
        button.addEventListener('click', () => toggle(!opened.has(note.id)));
        toggle(opened.has(note.id));
        return body;
    }

    function items(note) {
        const row = el('tr', 'items');
        const cell = el('td');
        cell.colSpan = 14;
        const inner = el('table', 'pt-table');
        const head = el('tr');
        ['Referencia', 'Código', 'Color', 'Categoría', 'Talla', 'Enviada', 'Recibida', 'Pendiente', 'Recepciones'].forEach((title) => head.append(el('th', '', title)));
        inner.append(el('thead'), el('tbody'));
        inner.tHead.append(head);
        note.items.forEach((item) => {
            const line = el('tr');
            const receptions = el('td', 'left');
            item.receptions.forEach((entry) => {
                const part = el('div');
                part.append(link(entry.url, entry.voucher), ` · ${number(entry.quantity)}`);
                tag(part, entry);
                receptions.append(part);
            });
            if (!item.receptions.length) receptions.append('-');
            line.append(el('td', '', item.reference || item.name), el('td', '', item.code), el('td', '', item.color || '-'), el('td', '', item.category || '-'), el('td', '', item.size || '-'),
                el('td', 'q', number(item.sent)), el('td', quantity(item.received, item.sent), number(item.received)), el('td', item.pending ? 'q missing' : 'q none', number(item.pending)), receptions);
            inner.tBodies[0].append(line);
        });
        cell.append(inner);
        row.append(cell);
        return row;
    }

    function render() {
        const notes = filtered();
        const pages = Math.max(1, Math.ceil(notes.length / size));
        page = Math.min(page, pages);
        $('sumNotes').textContent = number(notes.length);
        $('sumSent').textContent = number(sum(notes, 'sent'));
        $('sumReceived').textContent = number(sum(notes, 'received'));
        $('sumPending').textContent = number(sum(notes, 'pending'));

        const visible = notes.slice((page - 1) * size, page * size);
        [...table.tBodies].forEach((body) => body.remove());
        if (visible.length) {
            table.append(...visible.map(group));
        } else {
            const cell = el('td', 'empty', data.transfers.length ? 'Ninguna nota cumple con los filtros.' : 'No hay traslados por recepcionar.');
            cell.colSpan = 14;
            const body = el('tbody');
            body.append(el('tr'));
            body.rows[0].append(cell);
            table.append(body);
        }
        $('ptPages').hidden = false;
        $('ptPagesInfo').textContent = notes.length
            ? `Mostrando ${number((page - 1) * size + 1)}-${number((page - 1) * size + visible.length)} de ${number(notes.length)}`
            : '0 resultados';
        pagination(pages);
        const active = ['fState', 'fAge', 'fOrigin', 'fDestination'].filter((id) => $(id).value).length + ($('fFrom').value || $('fTo').value ? 1 : 0);
        $('ptFiltersCount').textContent = active;
        $('ptFiltersCount').hidden = !active;
        $('ptModalApply').textContent = `Ver ${number(notes.length)} ${notes.length === 1 ? 'resultado' : 'resultados'}`;
        $('ptToggle').textContent = visible.some((note) => opened.has(note.id)) ? 'Contraer todo' : 'Expandir todo';
    }

    // Primera, última y las dos vecinas de la página actual
    function pagination(pages) {
        const button = (text, target, label) => {
            const node = el('button', target === page && !label ? 'active' : '', text);
            node.type = 'button';
            node.disabled = target < 1 || target > pages;
            node.setAttribute('aria-label', label || `Página ${target}`);
            if (target === page && !label) node.setAttribute('aria-current', 'page');
            node.addEventListener('click', () => { page = target; render(); $('ptScroll').scrollTop = 0; });
            return node;
        };
        const list = [button('‹', page - 1, 'Página anterior')];
        let last = 0;
        for (let i = 1; i <= pages; i++) {
            if (i !== 1 && i !== pages && Math.abs(i - page) > 2) continue;
            if (i - last > 1) list.push(el('span', '', '…'));
            list.push(button(i, i));
            last = i;
        }
        list.push(button('›', page + 1, 'Página siguiente'));
        $('ptPagesList').replaceChildren(...list);
    }

    const restart = () => { page = 1; if (data) render(); };
    filters.forEach((id) => $(id).addEventListener($(id).tagName === 'INPUT' ? 'input' : 'change', restart));
    $('fClear').addEventListener('click', () => { filters.forEach((id) => { $(id).value = ''; }); restart(); });
    $('ptSize').addEventListener('change', () => { size = Number($('ptSize').value); restart(); });
    $('ptFilters').addEventListener('click', () => $('ptModal').showModal());
    ['ptModalClose', 'ptModalApply'].forEach((id) => $(id).addEventListener('click', () => $('ptModal').close()));
    $('ptModal').addEventListener('click', (event) => { if (event.target === $('ptModal')) $('ptModal').close(); });
    $('ptToggle').addEventListener('click', () => {
        if (!data) return;
        const visible = filtered().slice((page - 1) * size, page * size);
        const close = visible.some((note) => opened.has(note.id));
        visible.forEach((note) => (close ? opened.delete(note.id) : opened.add(note.id)));
        render();
    });

    load();
})();
