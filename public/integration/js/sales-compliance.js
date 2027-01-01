/* Tablero de cumplimiento de ventas: el del día y el acumulado del mes. Pide los datos y los pinta; si es hoy, se refresca solo. */
(() => {
    const root = document.getElementById('sc');
    const $ = (id) => document.getElementById(id);
    const date = $('scDate');
    const compare = $('scCompare');
    let today = root.dataset.today;
    let comparedFor = null;
    const base = $('scBase');
    let baseFor = null;

    // Pestaña que se ve: el día o el acumulado del mes; se recuerda en este navegador
    const VIEW = 'sales-compliance-view';
    let view = 'day';
    try { view = ['month', 'cuts'].includes(localStorage.getItem(VIEW)) ? localStorage.getItem(VIEW) : 'day'; } catch (e) { /* navegación privada */ }
    // Por defecto el acumulado se proyecta con el mismo mes del año pasado
    const lastYearMonth = (value) => `${Number(value.slice(0, 4)) - 1}${value.slice(4, 7)}`;
    const monthName = (value) => new Date(value + '-15T12:00:00').toLocaleDateString('es-CO', { month: 'long', year: 'numeric' });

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
    const sold = (store) => store.total ?? store.sales ?? 0;
    const group = (store) => (store.invoices === 0 && !sold(store) ? 2 : store.budget === null ? 1 : 0);
    const sorted = (stores) => (order === 'percent'
        ? [...stores].sort((a, b) => group(a) - group(b) || (b.percent ?? 0) - (a.percent ?? 0) || sold(b) - sold(a))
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
    // Productos por factura (pares); sin dato, una raya
    const units = (n) => (n === null || n === undefined ? '—' : n.toLocaleString('es-CO', { minimumFractionDigits: 1, maximumFractionDigits: 1 }));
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
        const perTicket = el('td', 'sc-d', units(store.units_per_ticket));
        if (store.units_per_ticket !== null && store.units_per_ticket !== undefined) { invoices.append(el('small', '', `${units(store.units_per_ticket)} prod.`)); perTicket.title = `${units(store.units_per_ticket)} productos por factura, en promedio`; }
        tr.append(sale, budget, gap, percent, invoices, ticket, perTicket);
        if (visitors && visitors.date === data.date) {
            const cells = visitorCells(store, data);
            invoices.after(...cells);
            if (!cells[0].classList.contains('none')) invoices.append(el('small', 'sc-m', `De ${cells[0].firstChild.textContent}`), el('small', 'sc-m', `compró el ${cells[3].textContent}`));
        }
        return tr;
    }

    // Personas que entraron según AlterVision. Se piden aparte del cumplimiento: si no llegan, el tablero queda como siempre
    let visitors = null; // { date, stores: { bodega: { people, groups } } }
    const count = (n) => n.toLocaleString('es-CO');
    // Como en el panel de AlterVision: facturas ÷ grupos (una familia que compra junta es una sola oportunidad de venta)
    const conversion = (invoices, groups) => (groups > 0 ? pct(invoices / groups * 100) : '—');
    async function loadVisitors(day) {
        if (!root.dataset.visitorsUrl) return;
        try {
            const response = await fetch(root.dataset.visitorsUrl + '&date=' + encodeURIComponent(day), { headers: { Accept: 'application/json' } });
            if (!response.ok) return;
            const data = await response.json();
            if (day !== date.value) return;
            visitors = data;
            if (view === 'day' && last && last.date === day) render(last);
        } catch (e) { /* sin visitas: el cumplimiento se ve igual */ }
    }

    // Las tiendas con contador que se están viendo; las otras no entran en la conversión del total
    function visitorsTotal(stores) {
        const counted = stores.filter((store) => visitors.stores[store.id]);
        const sum = (value) => counted.reduce((total, store) => total + value(store), 0);
        return { people: sum((store) => visitors.stores[store.id].people), groups: sum((store) => visitors.stores[store.id].groups), invoices: sum((store) => store.invoices) };
    }

    function visitorCells(store, data) {
        const own = store.id === undefined ? visitorsTotal(data.stores) : { invoices: store.invoices, ...visitors.stores[store.id] };
        if (!own.people) return ['Sin contador', '—', '—', '—'].map((text) => el('td', 'sc-d sc-visitors none', text));
        const entered = el('td', 'sc-d sc-visitors', `${count(own.groups)} grupos`);
        entered.append(el('small', '', `${count(own.people)} personas`));
        const bought = el('td', 'sc-d sc-visitors', count(own.invoices));
        bought.title = 'Cada factura se cuenta como un grupo que compró';
        const rate = el('td', 'sc-d sc-visitors rate', conversion(own.invoices, own.groups));
        rate.title = `${count(own.invoices)} de ${count(own.groups)} grupos compraron`;
        return [entered, bought, el('td', 'sc-d sc-visitors', count(Math.max(0, own.groups - own.invoices))), rate];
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

    // Cambia de pestaña: muestra lo que ya tenía y vuelve a pedir los datos
    function switchView(next) {
        if (next === view) return;
        view = next;
        try { localStorage.setItem(VIEW, view); } catch (e) { /* navegación privada */ }
        // Lo último de esa pestaña, con su propio título, mientras llega lo nuevo
        rerender();
        showView();
        load();
    }
    const rerender = () => {
        if (view === 'day' && last) render(last);
        if (view === 'month' && lastMonth) renderMonth(lastMonth);
        if (view === 'cuts' && lastCuts) renderCuts(lastCuts);
    };
    // Panel y datos de cada pestaña
    const panelOf = (v) => $({ day: 'scBody', month: 'scMonth', cuts: 'scCuts' }[v]);
    const dataOf = (v) => ({ day: last, month: lastMonth, cuts: lastCuts }[v]);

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
        $('kInvoices').textContent = `${total.invoices.toLocaleString('es-CO')} facturas` + (total.units_per_ticket === null || total.units_per_ticket === undefined ? '' : ` · ${units(total.units_per_ticket)} productos por ticket`);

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
        const perTicketHead = el('th', '', 'Productos');
        perTicketHead.append(el('small', '', 'por ticket'));
        head.append(el('th', '', 'Presupuesto'), gap, ...['% del día', 'Facturas', 'Ticket'].map((text) => el('th', '', text)), perTicketHead);
        const withVisitors = visitors !== null && visitors.date === data.date;
        $('kVisitorsCard').hidden = !withVisitors;
        root.classList.toggle('sc-with-visitors', withVisitors);
        if (withVisitors) {
            const heads = [['Entraron', 'grupos'], ['Compraron', 'facturas'], ['No compraron', 'grupos'], ['Conversión', 'compraron ÷ entraron']].map(([text, note]) => { const th = el('th', '', text); th.append(el('small', '', note)); return th; });
            [...head.children].find((th) => th.textContent === 'Facturas').after(...heads);
            const all = visitorsTotal(data.stores);
            $('kConversion').textContent = conversion(all.invoices, all.groups);
            $('kVisitors').textContent = `De ${count(all.groups)} grupos que entraron (${count(all.people)} personas), compraron ${count(all.invoices)}`;
        }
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

    // Acumulado del mes: lo vendido del 1 a hoy frente al presupuesto de esos días, y la proyección del cierre
    let lastMonth = null;
    function renderMonth(data) {
        lastMonth = data;
        root.classList.toggle('sc-short', unit !== 'full');
        $('scMonth').classList.remove('loading');
        options = data.options;
        paintFilter();
        const { total } = data;
        const b = data.base;
        const baseText = b.is_last_year ? 'el año pasado' : monthName(b.month);
        const until = data.is_today ? `hoy a las ${data.clock}` : `el ${data.day}`;
        const signed = (n) => `${n >= 0 ? '+' : '−'}${money(Math.abs(n))}`;
        const tone = (n) => (n === null ? '' : n >= 0 ? 'up' : 'down');

        $('scSubtitle').textContent = `${capital(monthName(data.month))}, del 1 al ${data.day}${data.is_today ? ' hasta las ' + data.clock : ''}. Ventas con IVA, menos notas crédito.`;
        $('mPercent').textContent = total.percent === null ? '—' : pct(total.percent);
        $('mMeter').className = total.percent === null ? '' : total.percent >= 100 ? 'l2' : 'l5';
        $('mMeter').style.width = Math.min(100, Math.max(0, total.percent || 0)) + '%';
        $('mExpected').textContent = data.has_budget
            ? `Del presupuesto acumulado a ${until}.` + (total.percent_month === null ? '' : ` Del mes completo lleva ${pct(total.percent_month)} de ${money(total.budget_month)}`)
            : 'No hay presupuesto cargado para este mes';
        $('mTotal').textContent = money(total.sales);
        $('mTotal').title = full(total.sales);
        $('mBudget').textContent = data.has_budget ? `Presupuesto a la fecha ${money(total.budget)}` : '';
        if (total.difference !== null) $('mBudget').append(el('span', 'sc-diff ' + tone(total.difference), `Balance ${signed(total.difference)}`));
        $('mBaseLabel').textContent = `${capital(monthName(b.month))} al ${b.last_day}` + (data.is_today ? ' a esta hora' : '');
        $('mLastYear').textContent = total.last_year === null ? '—' : money(total.last_year);
        $('mGrowth').textContent = total.growth === null ? (b.available ? '' : 'Ese mes no está sincronizado') : '';
        if (total.growth !== null) $('mGrowth').append(el('strong', 'sc-week ' + tone(total.growth), `${total.growth >= 0 ? '▲' : '▼'} ${pct(Math.abs(total.growth))}`), ` ${total.growth >= 0 ? 'más' : 'menos'} que ${baseText}`);
        $('mProjection').textContent = total.projection === null ? '—' : money(total.projection);
        $('mProjection').title = total.projection === null ? '' : full(total.projection);
        $('mProjection').className = 'sc-value ' + (total.projection_percent === null ? '' : total.projection_percent >= 100 ? 'up' : 'down');
        $('mProjectionFoot').textContent = total.projection_percent === null ? (b.available ? 'Sin presupuesto o sin venta para proyectar' : 'Sin mes para comparar') : `${pct(total.projection_percent)} del presupuesto del mes`;
        $('mHow').textContent = `El presupuesto a la fecha suma los días del 1 al ${data.day}` + (data.is_today ? `; el de hoy, solo lo que toca a esta hora (${pct(data.today_share)} del día).` : '.')
            + ` La proyección no usa promedios: a esta misma fecha${data.is_today && b.until_clock ? ' y hora' : ''}, ${baseText} llevaba ${data.combined_share === null ? '—' : pct(data.combined_share)} de lo que vendió en todo el mes; cada tienda se lleva al cierre con su propia proporción, y las que no vendían ese mes (o abrieron a mitad de mes), con la de todas.`;

        const th = (text, sub, className = '') => { const cell = el('th', className, text); if (sub) cell.append(el('small', '', sub)); return cell; };
        const head = el('tr');
        head.append(th('#'), th('Tienda', '', 'name'), th('Venta acumulada', `1 al ${data.day}`), th('Presupuesto', 'a la fecha'), th('Balance', 'a la fecha'), th('% cumpl.', 'acumulado'),
            th('Presupuesto', 'del mes', 'group'), th('% del mes'), th('Ticket', 'promedio', 'group'), th('Productos', 'por ticket'), th(capital(monthName(b.month)), `al ${b.last_day}`, 'group'), th('Crecimiento'), th(capital(monthName(b.month)), 'mes completo'),
            th('Llevaba', 'de su venta del mes'), th('Proyección', 'al cierre', 'group'), th('% proyección', 'del presupuesto'));
        head.children[0].style.textAlign = head.children[1].style.textAlign = 'left';
        $('mHead').replaceChildren(head);

        const cell = (value, format, className = '') => { const td = el('td', className, value === null || value === undefined ? '—' : format(value)); if (value !== null && value !== undefined && format === money) td.title = full(value); return td; };
        const line = (store, position) => {
            const tr = el('tr', store.invoices === 0 && !store.sales ? 'muted' : '');
            const name = el('td', 'name', store.name);
            const diff = cell(store.difference, signed, tone(store.difference));
            const projection = cell(store.projection, money, 'split strong');
            if (store.projection_basis === 'total') { projection.append(el('small', '', 'con la de todas')); projection.title = `Sin venta en ${monthName(b.month)}: se proyecta con la proporción de todas las tiendas`; }
            const percent = cell(store.percent, pct, 'strong ' + tone(store.percent === null ? null : store.percent - 100));
            const projectionPercent = cell(store.projection_percent, pct, 'strong ' + tone(store.projection_percent === null ? null : store.projection_percent - 100));
            tr.append(el('td', '', position), name, cell(store.sales, money, 'strong'), cell(store.budget, money), diff, percent,
                cell(store.budget_month, money, 'split'), cell(store.percent_month, pct), cell(store.ticket, money, 'split'), cell(store.units_per_ticket, units), cell(store.last_year, money, 'split'), cell(store.growth, (n) => (n >= 0 ? '+' : '') + pct(n), tone(store.growth)),
                cell(store.last_year_month, money), cell(store.share, pct), projection, projectionPercent);
            return tr;
        };
        $('mRows').replaceChildren(...sorted(data.stores).map((store, i) => line(store, i + 1)));
        $('mFoot').replaceChildren(line(total, ''));
        $('scMonth').hidden = false;

        const updated = data.updated_at ? new Date(data.updated_at.replace(' ', 'T')).toLocaleTimeString('es-CO', { hour: 'numeric', minute: '2-digit' }) : '';
        if (!data.has_budget) message('Este mes no tiene presupuesto cargado: solo se muestran las ventas.', 'warn');
        else if (!b.available) message(`${capital(monthName(b.month))} no está sincronizado: no hay proyección. Elige otro mes en "Proyectar con".`, 'warn');
        else message('');
        $('scUpdated').textContent = data.is_today ? `Ventas hasta las ${updated}` : '';
    }

    // Cortes 360: facturas 360 por tienda en cada corte semanal del mes; el corte en curso va marcado como en el día
    let lastCuts = null;
    function renderCuts(data) {
        lastCuts = data;
        root.classList.toggle('sc-short', unit !== 'full');
        $('scCuts').classList.remove('loading');
        options = data.options;
        paintFilter();
        const { total, cuts } = data;
        const day = (value) => Number(value.slice(8, 10));
        const range = (c) => `${day(c.from)} al ${day(c.to)}`;
        const score = (n) => n.toLocaleString('es-CO', { maximumFractionDigits: 1 });
        const running = cuts.find((c) => c.state === 'en curso');
        const runningIndex = running ? cuts.indexOf(running) : -1;

        $('scSubtitle').textContent = `${capital(monthName(data.month))}, cortes 360${data.clock ? ' hasta las ' + data.clock : ''}. Facturas con 3 pares o más y $200.000 o más.`;
        $('cCurrentLabel').textContent = running ? 'Corte en curso' : 'Cortes del mes';
        $('cCurrent').textContent = running ? `Corte ${running.number}` : `${cuts.length} cortes`;
        $('cCurrentFoot').textContent = running
            ? `Del ${range(running)} · ${score(total.cuts[runningIndex]?.score ?? 0)} de 360 hasta ahora`
            : cuts.map((c) => `${c.number}: ${range(c)}`).join(' · ');
        $('cScore').textContent = score(total.score);
        $('cScoreFoot').textContent = 'Suma del valor 360 de las facturas';
        $('cCount').textContent = total.count360.toLocaleString('es-CO');
        $('cCountFoot').textContent = total.percent === null ? '' : `${pct(total.percent)} de las facturas`;
        $('cInvoices').textContent = total.invoices.toLocaleString('es-CO');
        $('cInvoicesFoot').textContent = 'Todas las tiendas mostradas';

        const head = el('tr');
        head.append(el('th', '', '#'), el('th', 'name', 'Tienda'));
        head.children[0].style.textAlign = head.children[1].style.textAlign = 'left';
        cuts.forEach((c) => {
            const th = el('th', 'cut' + (c.state === 'pendiente' ? ' pending' : ''), `Corte ${c.number}`);
            if (c.state === 'en curso') th.append(el('i', 'sc-live', 'En curso'));
            th.append(el('small', '', `${range(c)} · ${c.days} días`));
            head.append(th);
        });
        const totalHead = el('th', '', 'Total del mes');
        totalHead.append(el('small', '', '360 · facturas'));
        head.append(totalHead);
        $('cHead').replaceChildren(head);

        const line = (store, position) => {
            const tr = el('tr', store.invoices === 0 ? 'muted' : '');
            tr.append(el('td', '', position), el('td', 'name', store.name));
            store.cuts.forEach((cell, i) => {
                const td = el('td', 'cut' + (cuts[i].state === 'en curso' ? ' running' : ''));
                if (!cell) { td.classList.add('pending'); td.textContent = '—'; td.title = 'Este corte todavía no empieza'; tr.append(td); return; }
                td.append(el('strong', '', score(cell.score)));
                td.append(el('small', '', `${cell.count360} de ${cell.invoices} facturas` + (cell.percent === null ? '' : ` · ${pct(cell.percent)}`)));
                td.title = `${cell.count360} facturas 360 que suman ${score(cell.score)}, de ${cell.invoices} facturas`;
                tr.append(td);
            });
            const sum = el('td', 'strong split');
            sum.append(el('strong', '', score(store.score)), el('small', '', `${store.count360} de ${store.invoices}` + (store.percent === null ? '' : ` · ${pct(store.percent)}`)));
            tr.append(sum);
            return tr;
        };
        const rows = order === 'percent' ? [...data.stores].sort((a, b) => b.score - a.score || (b.percent ?? 0) - (a.percent ?? 0)) : data.stores;
        $('cRows').replaceChildren(...rows.map((store, i) => line(store, i + 1)));
        $('cFoot').replaceChildren(line(total, ''));
        $('scCuts').hidden = false;

        renderTop(data);

        const updated = data.updated_at ? new Date(data.updated_at.replace(' ', 'T')).toLocaleTimeString('es-CO', { hour: 'numeric', minute: '2-digit' }) : '';
        message(data.complete ? '' : 'Algunos días de este mes se guardaron antes de que se calculara el 360: esos días no cuentan todavía.', data.complete ? '' : 'warn');
        $('scUpdated').textContent = data.is_current && updated ? `Ventas hasta las ${updated}` : '';
    }

    // Top 10 de asesoras del corte elegido (por defecto el que va corriendo, o el último cerrado); también el mes completo
    let topKey = null;
    function renderTop(data) {
        const { cuts } = data;
        const running = cuts.findIndex((c) => c.state === 'en curso');
        const closed = cuts.map((c, i) => (c.state === 'cerrado' ? i : -1)).filter((i) => i >= 0);
        const keys = [...cuts.map((c, i) => String(i)).filter((i) => cuts[i].state !== 'pendiente'), 'month'];
        if (!keys.includes(topKey)) topKey = String(running >= 0 ? running : closed.length ? closed[closed.length - 1] : 'month');
        const day = (value) => Number(value.slice(8, 10));
        const label = (key) => (key === 'month' ? 'Mes completo' : `Corte ${cuts[key].number}`);

        $('tTabs').replaceChildren(...keys.map((key) => {
            const tab = el('button', '', label(key));
            tab.type = 'button';
            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-selected', key === topKey);
            tab.addEventListener('click', () => { topKey = key; renderTop(data); });
            return tab;
        }));
        $('tSubtitle').textContent = topKey === 'month'
            ? 'Suma 360 de todo el mes, de cada asesora.'
            : `Corte ${cuts[topKey].number}: del ${day(cuts[topKey].from)} al ${day(cuts[topKey].to)}${cuts[topKey].state === 'en curso' ? ' (en curso)' : ''}. Las 10 primeras ganan su premio.`;

        const list = data.rankings?.[topKey] ?? [];
        const ties = list.slice(0, 10).some((r) => r.tie);
        const tMessage = $('tMessage');
        if (!data.sellers_complete) { tMessage.textContent = 'Algunos días de este mes se guardaron antes de que se registrara la asesora de cada factura: el Top 10 aparece cuando terminen de actualizarse.'; tMessage.className = 'sc-message warn'; }
        else if (ties) { tMessage.textContent = 'Hay empates en el Top 10 (misma suma 360). El desempate es por el % de cumplimiento del presupuesto individual; mientras no esté cargado, se muestra la venta del mes de cada una.'; tMessage.className = 'sc-message warn'; }
        else { tMessage.textContent = ''; tMessage.className = 'sc-message'; }

        const score = (n) => n.toLocaleString('es-CO', { maximumFractionDigits: 1 });
        $('tRows').replaceChildren(...(list.length ? list.slice(0, 15).map((r) => {
            const tr = el('tr', r.position <= 10 ? 'top' : 'muted');
            const position = el('td', 'sc-pos', String(r.position));
            if (r.position <= 3) position.classList.add('p' + r.position);
            const name = el('td', 'name', r.name);
            if (r.tie) name.append(el('i', 'sc-live sc-soon', 'Empate'));
            tr.append(position, name, el('td', '', r.store ?? '—'), el('td', 'strong', score(r.score)),
                el('td', '', `${r.count360} de ${r.invoices}`), el('td', 'strong', r.prize ? money(r.prize) : '—'), el('td', '', money(r.month_sales)));
            return tr;
        }) : [(() => { const tr = el('tr'); const td = el('td', 'muted', 'Todavía no hay ventas 360 en este corte.'); td.colSpan = 7; tr.append(td); return tr; })()]));
    }

    // Muestra una pestaña u otra; los controles del día solo sirven en la del día
    function showView() {
        $('scTabDay').setAttribute('aria-selected', view === 'day');
        $('scTabMonth').setAttribute('aria-selected', view === 'month');
        $('scTabCuts').setAttribute('aria-selected', view === 'cuts');
        ['day', 'month', 'cuts'].forEach((v) => { panelOf(v).hidden = view !== v || !dataOf(v); });
        $('scCompareDay').hidden = view !== 'day';
        $('scCompareMonth').hidden = view !== 'month';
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
        // Solo se proyecta con meses anteriores al que se mira; al cambiar de mes vuelve a ser el mismo del año pasado
        const viewed = date.value.slice(0, 7);
        [...base.options].forEach((option) => { option.disabled = option.value >= viewed; });
        if (baseFor !== viewed || !base.value || base.value >= viewed) {
            const wanted = lastYearMonth(date.value);
            if (![...base.options].some((option) => option.value === wanted)) {
                // Sin sincronizar: igual se ofrece, y el tablero avisa que no hay con qué proyectar
                const option = el('option', '', capital(monthName(wanted)));
                option.value = wanted;
                base.prepend(option);
            }
            base.value = wanted;
            baseFor = viewed;
        }
        $('scNextIn').textContent = silent ? 'Actualizando…' : '';
        // Mientras llega otro día, lo que se ve es del anterior: se atenúa
        const isDay = view === 'day';
        panelOf(view).classList.toggle('loading', !silent);
        const id = ++current;
        $('scNext').disabled = date.value >= today;
        let nextIn = null;
        if (!silent) message(isDay ? 'Consultando las ventas en Siigo. La primera vez de cada día puede tardar cerca de un minuto…' : 'Sumando las ventas del mes. Los días que no estén guardados se consultan en Siigo y pueden tardar…');

        try {
            const stores = selected.size ? '&stores=' + [...selected].join(',') : '';
            const url = isDay
                ? root.dataset.url + '&date=' + encodeURIComponent(date.value) + (compare.value && compare.value !== date.value ? '&compare=' + encodeURIComponent(compare.value) : '') + stores
                : view === 'cuts'
                    ? root.dataset.cutsUrl + '&date=' + encodeURIComponent(date.value) + stores
                    : root.dataset.accumulatedUrl + '&date=' + encodeURIComponent(date.value) + (base.value && base.value < viewed ? '&base=' + encodeURIComponent(base.value) : '') + stores;
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            const data = await response.json();
            if (id !== current) return;
            if (!response.ok) throw new Error(response.status === 403 ? 'El enlace venció. Pide uno nuevo.' : (data.errors ? Object.values(data.errors)[0][0] : data.message));
            nextIn = data.next_in;
            if (isDay) { render(data); loadVisitors(data.date); } else if (view === 'cuts') renderCuts(data); else renderMonth(data);
            showView();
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
        const panel = panelOf(view);
        head.append(el('h1', '', { day: 'Cumplimiento de ventas', month: 'Cumplimiento acumulado del mes', cuts: 'Cortes 360' }[view]), el('p', '', $('scSubtitle').textContent));
        page.append(head, panel.querySelector('.sc-kpis').cloneNode(true), panel.querySelector('.sc-table-card').cloneNode(true));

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
            const missing = page.querySelector('.sc-table, .sc-mtable').offsetWidth - page.querySelector('.sc-scroll').clientWidth;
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
        const shown = dataOf(view);
        if (!shown || button.disabled) return;
        button.disabled = true;
        button.textContent = 'Creando…';
        let done = 'Imagen lista';
        try {
            const blob = await capture();
            const link = el('a');
            link.href = URL.createObjectURL(blob);
            link.download = `cumplimiento_${{ day: 'ventas', month: 'acumulado', cuts: 'cortes_360' }[view]}_${shown.date}${shown.is_today && shown.clock ? '_' + shown.clock.replace(':', '') : ''}.png`;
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
            rerender();
        });
    });
    $('scOrder').querySelectorAll('input').forEach((input) => {
        input.checked = input.value === order;
        input.addEventListener('change', () => {
            order = input.value;
            try { localStorage.setItem(ORDER, order); } catch (e) { /* navegación privada */ }
            rerender();
        });
    });
    $('scTabDay').addEventListener('click', () => switchView('day'));
    $('scTabMonth').addEventListener('click', () => switchView('month'));
    $('scTabCuts').addEventListener('click', () => switchView('cuts'));
    base.addEventListener('change', () => view === 'month' && load());
    $('scFilterButton').addEventListener('click', () => togglePanel($('scFilterPanel').hidden));
    $('scFilterSearch').addEventListener('input', paintFilter);
    $('scFilterClear').addEventListener('click', () => { selected.clear(); $('scFilterSearch').value = ''; applyFilter(); togglePanel(false); });
    document.addEventListener('click', (event) => { if (!event.composedPath().includes($('scFilter'))) togglePanel(false); });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') togglePanel(false); });
    date.addEventListener('change', () => date.value && load());
    compare.addEventListener('change', () => load());
    $('scPrev').addEventListener('click', () => move(-1));
    $('scNext').addEventListener('click', () => move(1));
    showView();
    load();
})();
