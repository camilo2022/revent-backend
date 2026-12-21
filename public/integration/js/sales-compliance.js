/* Tablero de cumplimiento de ventas: pide los datos del día y los pinta. Si es hoy, se refresca solo. */
(() => {
    const root = document.getElementById('sc');
    const $ = (id) => document.getElementById(id);
    const date = $('scDate');
    const compare = $('scCompare');
    let today = root.dataset.today;
    let comparedFor = null;

    // Por defecto se compara con el mismo día de la semana pasada; la persona puede elegir otro
    const weekAgo = (value) => {
        const day = new Date(value + 'T12:00:00');
        day.setDate(day.getDate() - 7);
        return day.toISOString().slice(0, 10);
    };
    const LEVELS = { 1: 'Cumple la meta', 2: 'Cerca', 3: 'Atención', 4: 'Atrasada', 5: 'Crítica' };
    let timer = null;
    let current = 0;

    // Tiendas elegidas en el filtro (vacío = todas); se recuerdan en este navegador
    const STORAGE = 'sales-compliance-stores';
    let selected = new Set();
    try { selected = new Set(JSON.parse(localStorage.getItem(STORAGE)) || []); } catch (e) { /* sin filtro guardado */ }

    // Cómo ver los pesos: completos, en miles (159K) o en millones (1,39M; lo que no llega al millón va en miles)
    const UNIT = 'sales-compliance-unit';
    let unit = 'full';
    try { unit = localStorage.getItem(UNIT) || 'full'; } catch (e) { /* navegación privada */ }
    // Orden de las tiendas: el fijo del reporte diario o del mayor al menor porcentaje; se recuerda en este navegador
    const ORDER = 'sales-compliance-order';
    let order = 'fixed';
    try { order = localStorage.getItem(ORDER) || 'fixed'; } catch (e) { /* navegación privada */ }
    // Por porcentaje: primero las que tienen presupuesto y venta, luego las sin presupuesto y de últimas las que no han vendido
    const group = (store) => (store.invoices === 0 && !store.total ? 2 : store.budget === null ? 1 : 0);
    const sorted = (stores) => (order === 'percent'
        ? [...stores].sort((a, b) => group(a) - group(b) || (b.percent ?? 0) - (a.percent ?? 0) || (b.total || 0) - (a.total || 0))
        : stores);

    const full = (n) => (n < 0 ? '-$' : '$') + Math.abs(Math.round(n)).toLocaleString('es-CO');
    const money = (n) => {
        const value = Math.abs(n);
        if (unit === 'full' || value < 1000) return full(n);
        const short = unit === 'millions' && value >= 999500
            ? (value / 1e6).toLocaleString('es-CO', { maximumFractionDigits: value < 1e7 ? 2 : 1 }) + 'M'
            : Math.round(value / 1000).toLocaleString('es-CO') + 'K';
        return (n < 0 ? '-$' : '$') + short;
    };
    const pct = (n) => n.toLocaleString('es-CO', { maximumFractionDigits: 1 }) + '%';
    const capital = (text) => text.charAt(0).toUpperCase() + text.slice(1);
    const longDate = (value) => new Date(value + 'T12:00:00').toLocaleDateString('es-CO', { weekday: 'long', day: 'numeric', month: 'long' });

    const el = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    };

    const message = (text, type = '') => { $('scMessage').textContent = text; $('scMessage').className = 'sc-message ' + type; };

    const difference = (n) => el('small', 'sc-diff ' + (n >= 0 ? 'up' : 'down'), `${n >= 0 ? '+' : '−'}${money(Math.abs(n))}`);

    // Lo que falta para la meta completa del corte que va corriendo (solo hoy)
    const missing = (store, running) => (store.budget === null || !running ? null : Math.max(0, store.budget * running.goal / 100 - store.total));
    const missingText = (n) => (n > 0 ? money(n) : 'Cumplida');

    function cutCell(cell, cut, left) {
        const td = el('td', 'cut');
        td.dataset.label = cut.label; // en celular no hay encabezado: cada corte lleva su hora
        td.dataset.goal = `meta ${pct(cut.expected)}`;
        if (!cell) { td.classList.add('pending'); td.title = `Empieza a contar cuando cierre el corte anterior. Meta: ${pct(cut.expected)}`; return td; }
        if (cut.state === 'en curso') td.classList.add('running');
        if (cell.level) td.classList.add('l' + cell.level);
        const line = el('div', 'sc-cell');
        if (cell.percent !== null) line.append(el('strong', '', pct(cell.percent)));
        line.append(el('span', 'sc-money', money(cell.amount)));
        td.append(line);
        if (cut.state === 'en curso' && left !== null) td.append(el('small', 'sc-m', left > 0 ? 'Faltan ' + money(left) : 'Meta cumplida'));
        td.title = `Vendió ${full(cell.amount)}.` + (cell.percent === null ? '' : ` Lleva ${pct(cell.percent)} y debería llevar ${pct(cut.expected)}${cell.level ? ': ' + LEVELS[cell.level] : ''}.`);
        return td;
    }

    // Cada tienda va en una sola línea para que quepan todas. sc-d solo se ve en PC y sc-m solo en celular y tablet
    function row(store, cuts, position, data, running) {
        const tr = el('tr', store.invoices === 0 && !store.total ? 'idle' : '');
        const name = el('td', 'name', store.name);
        name.dataset.position = position;
        tr.append(el('td', '', position), name);
        const left = missing(store, running);
        store.cuts.forEach((cell, i) => {
            tr.append(cutCell(cell, cuts[i], left));
            if (running && cuts[i].label === running.label) {
                const td = el('td', 'sc-d sc-left' + (left === 0 ? ' done' : ''), left === null ? '—' : missingText(left));
                if (left) td.title = `Le faltan ${full(left)} para la meta del corte (${pct(running.goal)})`;
                tr.append(td);
            }
        });
        const sale = el('td', 'sc-sale', money(store.total || 0));
        sale.title = full(store.total || 0);
        const budget = el('td', 'sc-budget', store.budget === null ? 'Sin presupuesto' : money(store.budget));
        const gap = el('td', 'sc-d');
        if (store.difference !== null) { budget.append(difference(store.difference)); gap.append(difference(store.difference)); gap.title = full(store.difference); }
        if (store.budget !== null) budget.title = `Presupuesto ${full(store.budget)}` + (data.is_today && !data.opens_at ? `. A esta hora debería llevar ${full(store.budget_now)}` : '');
        const percent = el('td', 'sc-percent' + (store.level ? ' l' + store.level : ''), store.percent === null ? '—' : pct(store.percent));
        const invoices = el('td', 'sc-invoices', store.invoices ? store.invoices.toLocaleString('es-CO') : (store.total ? '0' : data.opens_at ? '—' : 'Sin ventas'));
        const ticket = el('td', 'sc-d', store.ticket ? money(store.ticket) : '—');
        if (store.ticket) { invoices.append(el('small', 'sc-money', money(store.ticket))); ticket.title = invoices.title = `Ticket promedio ${full(store.ticket)}`; }
        tr.append(sale, budget, gap, percent, invoices, ticket);
        return tr;
    }

    // Tabla de colores: desde y hasta qué porcentaje va cada color en cada corte
    let rangeTab = null; // corte que se ve en celular; sin elegir: el que va corriendo, o el cierre si es otro día
    function ranges(columns, running) {
        const number = (n) => n.toLocaleString('es-CO', { maximumFractionDigits: 2 });
        const head = el('tr');
        head.append(el('th', '', 'Color'), ...columns.map((c) => el('th', c.now ? 'now' : '', `${c.label}: ${number(c.goal)}%`)));
        $('scRangesHead').replaceChildren(head);
        $('scRanges').replaceChildren(...Object.entries(LEVELS).map(([level, name]) => {
            const tr = el('tr');
            const i = level - 1;
            tr.append(el('td', 'l' + level, name), ...columns.map(({ minimums: m }) => el('td', 'l' + level,
                i === 0 ? `${number(m[0])}% o más` : i === m.length ? `menos de ${number(m[i - 1])}%` : `${number(m[i])}% a ${number(Math.max(m[i], m[i - 1] - 0.01))}%`)));
            return tr;
        }));

        // En celular no caben todos los cortes: botones para elegir uno y sus colores en grande
        const key = (c) => (c.now ? 'now' : c.label);
        const show = () => {
            let selected = columns.findIndex((c) => key(c) === rangeTab);
            if (selected < 0) selected = columns.findIndex((c) => c.now);
            if (selected < 0 && running) selected = columns.findIndex((c) => c.label === running.label);
            if (selected < 0) selected = columns.length - 1;
            [...$('scRangeTabs').children].forEach((tab, i) => tab.setAttribute('aria-pressed', i === selected));
            document.querySelectorAll('.sc-ranges tr').forEach((tr) => [...tr.children].forEach((cell, i) => cell.classList.toggle('on', i === selected + 1)));
        };
        $('scRangeTabs').replaceChildren(...columns.map((c) => {
            const tab = el('button', '', c.now ? 'Ahora' : c.label);
            tab.type = 'button';
            tab.addEventListener('click', () => { rangeTab = key(c); show(); });
            return tab;
        }));
        show();
    }

    // Filtro de tiendas: una, varias o todas
    let options = [];
    function paintFilter() {
        const search = $('scFilterSearch').value.trim().toLowerCase();
        $('scFilterOptions').replaceChildren(...options.filter((o) => o.label.toLowerCase().includes(search)).map((o) => {
            const label = el('label');
            const box = el('input');
            box.type = 'checkbox';
            box.checked = selected.has(o.id);
            box.addEventListener('change', () => { box.checked ? selected.add(o.id) : selected.delete(o.id); applyFilter(); });
            label.append(box, o.label);
            return label;
        }));
        const names = options.filter((o) => selected.has(o.id)).map((o) => o.label);
        const button = $('scFilterButton');
        button.textContent = names.length === 0 ? 'Todas las tiendas' : names.length === 1 ? names[0] : `${names.length} tiendas`;
        button.title = names.join(', ');
        button.classList.toggle('active', names.length > 0);
    }

    let filterTimer = null;
    function applyFilter() {
        try { localStorage.setItem(STORAGE, JSON.stringify([...selected])); } catch (e) { /* navegación privada */ }
        paintFilter();
        clearTimeout(filterTimer);
        filterTimer = setTimeout(() => load(true), 350);
    }

    function togglePanel(open) {
        $('scFilterPanel').hidden = !open;
        $('scFilterButton').setAttribute('aria-expanded', open);
        if (open && matchMedia('(hover: hover)').matches) $('scFilterSearch').focus(); // en celular abriría el teclado
    }

    let last = null;
    function render(data) {
        last = data;
        root.classList.toggle('sc-short', unit !== 'full');
        $('scBody').classList.remove('loading');
        options = data.options;
        paintFilter();
        const { total, cuts } = data;
        const expected = data.opens_at ? 0 : data.is_today ? (cuts.find((cut) => cut.state === 'en curso') || cuts[cuts.length - 1]).expected : 100;

        $('scSubtitle').textContent = `${capital(longDate(data.date))}${data.is_today ? ' hasta las ' + data.clock : ''}. Ventas con IVA, menos notas crédito.`;
        $('kPercent').textContent = total.percent === null ? '—' : pct(total.percent);
        $('kLevel').textContent = total.level ? LEVELS[total.level] : '';
        $('kLevel').className = 'sc-chip' + (total.level ? ' l' + total.level : '');
        $('kMeter').className = total.level ? 'l' + total.level : '';
        $('kMeter').style.width = Math.min(100, Math.max(0, total.percent || 0)) + '%';
        $('kMark').style.left = `calc(${Math.min(100, expected)}% - 1px)`;
        $('kExpected').textContent = data.has_budget
            ? (data.opens_at ? `Empieza a las ${data.opens_at}. Meta del día: ${money(total.budget)}` : data.is_today ? `A esta hora deberían llevar ${pct(expected)} (la raya negra). Meta del día: ${money(total.budget)}` : `Meta del día: ${money(total.budget)}`)
            : 'No hay presupuesto cargado para este día';
        $('kTotal').textContent = money(total.total);
        $('kTotal').title = full(total.total);
        $('kWeek').title = full(data.last_week.total);
        $('kBudget').textContent = data.has_budget ? (data.opens_at ? `Las ventas empiezan a las ${data.opens_at}` : data.is_today ? `A esta hora deberían llevar ${money(total.budget_now)}` : `Presupuesto ${money(total.budget)}`) : '';
        if (total.difference !== null) $('kBudget').append(difference(total.difference));
        $('kWeekLabel').textContent = (data.last_week.is_week_ago ? 'Semana pasada' : 'Día de comparación') + (data.is_today ? ' a esta hora' : '');
        $('kWeek').textContent = money(data.last_week.total);
        const week = data.last_week.difference;
        $('kDifference').textContent = week === 0 ? `Igual que el ${longDate(data.last_week.date)}` : ` ${week > 0 ? 'más' : 'menos'} que el ${longDate(data.last_week.date)}`;
        if (week !== 0) $('kDifference').prepend(el('strong', 'sc-week ' + (week > 0 ? 'up' : 'down'), `${week > 0 ? '▲' : '▼'} ${money(Math.abs(week))}`));
        $('kTicket').textContent = total.ticket ? money(total.ticket) : '—';
        $('kInvoices').textContent = `${total.invoices.toLocaleString('es-CO')} facturas`;

        const head = el('tr');
        head.append(el('th', '', '#'), el('th', 'name', 'Tienda'));
        head.firstChild.style.textAlign = head.children[1].style.textAlign = 'left';
        // Corte que va corriendo hoy, con su meta completa
        const live = data.is_today && !data.opens_at && data.has_budget ? cuts.find((cut) => cut.state === 'en curso') : null;
        const goal = live && data.color_ranges.find((c) => !c.now && c.label === live.label);
        const running = goal ? { label: live.label, goal: goal.goal } : null;
        cuts.forEach((cut, i) => {
            const th = el('th', 'cut' + (cut.state === 'pendiente' ? ' pending' : ''), cut.label);
            if (cut.state === 'en curso') th.append(el('i', 'sc-live', 'En vivo'));
            if (i === 0 && data.opens_at) th.append(el('i', 'sc-live sc-soon', `Empieza ${data.opens_at}`));
            th.append(el('small', '', cut.state === 'en curso' ? `a esta hora ${pct(cut.expected)}` : cut.state === 'pendiente' ? `falta, meta ${pct(cut.expected)}` : 'meta ' + pct(cut.expected)));
            head.append(th);
            if (running && cut.label === running.label) {
                const left = el('th', '', 'Falta para');
                left.append(el('small', '', cut.label === 'Cierre' ? 'el cierre' : `las ${cut.label}, ${pct(running.goal)}`));
                head.append(left);
            }
        });
        const gap = el('th', '', 'Diferencia');
        if (running) gap.append(el('small', '', 'a esta hora'));
        head.append(el('th', '', 'Presupuesto'), gap, ...['% del día', 'Facturas', 'Ticket'].map((text) => el('th', '', text)));
        $('scHead').replaceChildren(head);
        ranges(data.color_ranges, cuts.find((cut) => cut.state === 'en curso'));
        $('scRows').replaceChildren(...sorted(data.stores).map((store, i) => row(store, cuts, i + 1, data, running)));
        $('scFoot').replaceChildren(row(total, cuts, '', data, running));
        $('scBody').hidden = false;

        const updated = new Date(data.updated_at.replace(' ', 'T')).toLocaleTimeString('es-CO', { hour: 'numeric', minute: '2-digit' });
        if (!data.has_budget) message('Este día no tiene presupuesto cargado: solo se muestran las ventas.', 'warn');
        else message('');
        $('scUpdated').textContent = data.is_today ? `Ventas hasta las ${updated}` : '';
    }

    // Cuenta regresiva visible: la página se actualiza sola, no hay que recargarla
    // Se actualiza en minutos exactos (4:00, 4:05…). Los segundos que faltan los da el servidor; si falló, se calculan aquí.
    function schedule(seconds) {
        const every = root.dataset.refresh * 60;
        const at = Date.now() + (seconds ?? every - (Date.now() / 1000) % every + 1) * 1000;
        clearInterval(timer);
        const tick = () => {
            const left = Math.max(0, Math.round((at - Date.now()) / 1000));
            $('scNextIn').textContent = `Se actualiza solo en ${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`;
            if (left === 0) load(true);
        };
        tick();
        timer = setInterval(tick, 1000);
    }

    async function load(silent = false) {
        clearInterval(timer);
        // Si la página queda abierta de un día para otro, pasa sola al nuevo día
        const now = new Date().toLocaleDateString('en-CA', { timeZone: 'America/Bogota' });
        if (now > today) {
            if (silent && date.value === today) date.value = now;
            today = date.max = now;
        }
        // Al cambiar de día la comparación vuelve a ser la semana pasada
        if (comparedFor !== date.value || !compare.value) {
            compare.value = weekAgo(date.value);
            comparedFor = date.value;
        }
        $('scNextIn').textContent = silent ? 'Actualizando…' : '';
        // Mientras llega otro día, lo que se ve es del anterior: se atenúa
        $('scBody').classList.toggle('loading', !silent);
        const id = ++current;
        $('scNext').disabled = date.value >= today;
        let nextIn = null;
        if (!silent) message('Consultando las ventas en Siigo. La primera vez de cada día puede tardar cerca de un minuto…');

        try {
            const response = await fetch(root.dataset.url + '&date=' + encodeURIComponent(date.value) + (compare.value && compare.value !== date.value ? '&compare=' + encodeURIComponent(compare.value) : '') + (selected.size ? '&stores=' + [...selected].join(',') : ''), { headers: { Accept: 'application/json' } });
            const data = await response.json();
            if (id !== current) return;
            if (!response.ok) throw new Error(response.status === 403 ? 'El enlace venció. Pide uno nuevo.' : data.message);
            nextIn = data.next_in;
            render(data);
        } catch (e) {
            if (id !== current) return;
            message(e.message || 'No se pudo cargar el tablero.', 'error');
        }

        if (date.value === today) schedule(nextIn);
        else $('scNextIn').textContent = $('scUpdated').textContent = '';
    }

    const move = (days) => {
        const next = new Date(date.value + 'T12:00:00');
        next.setDate(next.getDate() + days);
        const value = next.toISOString().slice(0, 10);
        if (value <= today) { date.value = value; load(); }
    };

    // Imagen con todas las tiendas: se arma aparte, para que salga igual desde PC o celular. Si en ese equipo la letra es más
    // ancha (Mac, iPhone) o hay ventas de más cifras, la imagen se ensancha lo necesario: ninguna columna queda por fuera.
    const CAPTURE_WIDTH = 1600;
    async function capture() {
        const sheets = await Promise.all([...document.querySelectorAll('link[rel=stylesheet]')].map((link) => fetch(link.href).then((r) => r.text())));
        const page = el('div', 'sc-shot' + (root.classList.contains('sc-short') ? ' sc-short' : ''));
        page.id = 'sc';
        const head = el('div', 'sc-shot-head');
        head.append(el('h1', '', 'Cumplimiento de ventas'), el('p', '', $('scSubtitle').textContent));
        page.append(head, root.querySelector('.sc-kpis').cloneNode(true), root.querySelector('.sc-table-card').cloneNode(true));

        const frame = el('iframe');
        frame.style.cssText = `position:fixed;left:-9999px;top:0;width:${CAPTURE_WIDTH}px;height:900px;border:0`;
        document.body.append(frame);
        try {
            const doc = frame.contentDocument;
            const style = doc.createElement('style');
            style.textContent = sheets.join('\n');
            doc.head.append(style);
            doc.body.style.margin = 0;
            doc.body.append(doc.adoptNode(page));
            const missing = page.querySelector('.sc-table').offsetWidth - page.querySelector('.sc-scroll').clientWidth;
            const width = CAPTURE_WIDTH + (missing > 0 ? missing + 24 : 0);
            frame.style.width = width + 'px';
            const height = Math.ceil(page.getBoundingClientRect().height);
            page.setAttribute('xmlns', 'http://www.w3.org/1999/xhtml');
            page.prepend(style);
            const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><foreignObject width="100%" height="100%">${new XMLSerializer().serializeToString(page)}</foreignObject></svg>`;
            const image = new Image();
            image.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
            await image.decode();
            const canvas = el('canvas');
            canvas.width = width * 2;
            canvas.height = height * 2;
            const context = canvas.getContext('2d');
            context.scale(2, 2);
            context.drawImage(image, 0, 0);
            return await new Promise((resolve, reject) => canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error())), 'image/png'));
        } finally {
            frame.remove();
        }
    }

    $('scCapture').addEventListener('click', async () => {
        const button = $('scCapture');
        if (!last || button.disabled) return;
        button.disabled = true;
        button.textContent = 'Creando…';
        let done = 'Imagen lista';
        try {
            const blob = await capture();
            const link = el('a');
            link.href = URL.createObjectURL(blob);
            link.download = `cumplimiento_ventas_${last.date}${last.is_today ? '_' + last.clock.replace(':', '') : ''}.png`;
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            // También queda copiada, para pegarla directo en el chat (si el navegador lo permite)
            try { await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]); done = 'Descargada y copiada'; } catch (e) { done = 'Descargada'; }
        } catch (e) {
            done = 'No se pudo crear';
        }
        button.textContent = done;
        setTimeout(() => { button.textContent = 'Crear imagen'; button.disabled = false; }, 3000);
    });
    $('scUnits').querySelectorAll('input').forEach((input) => {
        input.checked = input.value === unit;
        input.addEventListener('change', () => {
            unit = input.value;
            try { localStorage.setItem(UNIT, unit); } catch (e) { /* navegación privada */ }
            if (last) render(last);
        });
    });
    $('scOrder').querySelectorAll('input').forEach((input) => {
        input.checked = input.value === order;
        input.addEventListener('change', () => {
            order = input.value;
            try { localStorage.setItem(ORDER, order); } catch (e) { /* navegación privada */ }
            if (last) render(last);
        });
    });
    $('scFilterButton').addEventListener('click', () => togglePanel($('scFilterPanel').hidden));
    $('scFilterSearch').addEventListener('input', paintFilter);
    $('scFilterClear').addEventListener('click', () => { selected.clear(); $('scFilterSearch').value = ''; applyFilter(); togglePanel(false); });
    document.addEventListener('click', (event) => { if (!event.composedPath().includes($('scFilter'))) togglePanel(false); });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') togglePanel(false); });
    date.addEventListener('change', () => date.value && load());
    compare.addEventListener('change', () => load());
    $('scPrev').addEventListener('click', () => move(-1));
    $('scNext').addEventListener('click', () => move(1));
    load();
})();
