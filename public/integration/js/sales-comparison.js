/* Comparativo de ventas: el mes al corte frente al mes comparado y al mismo mes del año anterior, por tienda. */
(() => {
    const root = document.getElementById('cv');
    const $ = (id) => document.getElementById(id);
    const today = root.dataset.today;
    const thisMonth = root.dataset.month;
    let data = null;
    let request = 0;

    // Cómo ver los pesos: completos, en miles (159K) o en millones (1,39M); se recuerda en este navegador
    const UNIT = 'sales-comparison-unit';
    let unit = 'full';
    try { unit = localStorage.getItem(UNIT) || 'full'; } catch (e) { /* navegación privada */ }
    document.querySelectorAll('input[name=cvUnit]').forEach((input) => { input.checked = input.value === unit; });

    const full = (n) => (n < 0 ? '-$' : '$') + Math.abs(Math.round(n)).toLocaleString('es-CO');
    const money = (n) => {
        const value = Math.abs(n);
        if (unit === 'full' || value < 1000) return full(n);
        const short = unit === 'millions' && value >= 999500
            ? (value / 1e6).toLocaleString('es-CO', { maximumFractionDigits: value < 1e7 ? 2 : 1 }) + 'M'
            : Math.round(value / 1000).toLocaleString('es-CO') + 'K';
        return (n < 0 ? '-$' : '$') + short;
    };
    const compact = (n) => (Math.abs(n) >= 1e9 ? (n / 1e9).toLocaleString('es-CO', { maximumFractionDigits: 2 }) + ' mil M' : Math.round(n / 1e6).toLocaleString('es-CO') + 'M');
    const pct = (n) => (n > 0 ? '+' : '') + n.toLocaleString('es-CO', { maximumFractionDigits: 1 }) + '%';
    const times = (n) => n.toLocaleString('es-CO', { minimumFractionDigits: 1, maximumFractionDigits: 2 });
    const capital = (text) => text.charAt(0).toUpperCase() + text.slice(1);
    const monthName = (value) => capital(new Date(value + '-15T12:00:00').toLocaleDateString('es-CO', { month: 'long', year: 'numeric' }));
    const shortMonth = (value) => capital(new Date(value + '-15T12:00:00').toLocaleDateString('es-CO', { month: 'short', year: 'numeric' }).replace('.', ''));
    const shift = (month, by) => { const d = new Date(month + '-15T12:00:00'); d.setMonth(d.getMonth() + by); return d.toISOString().slice(0, 7); };
    const lastDay = (month) => new Date(+month.slice(0, 4), +month.slice(5, 7), 0).getDate();

    const el = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = text;
        return node;
    };
    const message = (text, type = '') => { $('cvMessage').textContent = text; $('cvMessage').className = 'cv-message ' + type; };

    /* ------------------------------------------------------------ Filtros */

    const month = $('cvMonth');
    const cut = $('cvCut');
    const base = $('cvBase');
    const useBase = $('cvUseBase');
    base.value = shift(month.value, -1);

    // El corte va dentro del mes: el mes en curso hasta hoy, uno pasado hasta su último día
    function fitCut(reset) {
        const first = month.value + '-01';
        const last = month.value === thisMonth ? today : `${month.value}-${String(lastDay(month.value)).padStart(2, '0')}`;
        cut.min = first;
        cut.max = last;
        if (reset || cut.value < first || cut.value > last) cut.value = last;
    }
    fitCut(false);

    month.addEventListener('change', () => {
        if (!month.value) return;
        fitCut(true);
        base.value = shift(month.value, -1);
        load();
    });
    cut.addEventListener('change', () => { if (cut.value) load(); });
    base.addEventListener('change', () => { if (base.value) load(); });
    useBase.addEventListener('change', () => { base.disabled = !useBase.checked; load(); });
    document.querySelectorAll('input[name=cvUnit]').forEach((input) => input.addEventListener('change', () => {
        unit = input.value;
        try { localStorage.setItem(UNIT, unit); } catch (e) { /* navegación privada */ }
        if (data) render();
    }));

    /* ------------------------------------------------------------ Datos */

    async function load() {
        const id = ++request;
        const url = new URL(root.dataset.url);
        url.searchParams.set('month', month.value);
        url.searchParams.set('cut', cut.value);
        if (useBase.checked && base.value) url.searchParams.set('base', base.value);
        $('cvBody').classList.add('loading');
        message(data ? 'Actualizando…' : 'Consultando las ventas. La primera vez de un día puede tardar un poco.');
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            const json = await response.json().catch(() => ({}));
            if (id !== request) return;
            if (response.status === 403) throw new Error('El enlace venció. Pide uno nuevo desde la página de acceso.');
            if (!response.ok) throw new Error(json.message || (json.errors && Object.values(json.errors)[0][0]) || 'No se pudo consultar.');
            data = json;
            render();
        } catch (error) {
            if (id !== request) return;
            message(error.message, 'error');
        } finally {
            if (id === request) $('cvBody').classList.remove('loading');
        }
    }

    /* ------------------------------------------------------------ Pintar */

    const label = (period) => period && `${monthName(period.month)} al ${period.last_day}`;

    function render() {
        const { periods, total } = data;
        const hasBase = !!periods.previous;
        const warnings = [periods.previous, periods.last_year]
            .filter((period) => period && !period.available)
            .map((period) => period.reason === 'future'
                ? `${monthName(period.month)} todavía no ha empezado.`
                : `Las ventas de ${monthName(period.month)} todavía no están sincronizadas.`);
        message(warnings.join(' '), warnings.length ? 'warn' : '');

        const cutText = data.is_today && data.clock ? `hoy a las ${data.clock}` : `el ${data.cut_day} de ${monthName(data.month).toLowerCase()}`;
        $('cvSubtitle').textContent = `${monthName(data.month)} al corte de ${cutText}` + (data.is_today ? ', y los otros meses hasta la misma hora' : '');
        $('cvStatus').textContent = data.updated_at ? 'Actualizado ' + new Date(data.updated_at.replace(' ', 'T')).toLocaleString('es-CO', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }) : '';

        $('kSalesLabel').textContent = `Venta ${label(periods.current)}`;
        $('kSales').textContent = money(total.sales);
        $('kSales').title = full(total.sales);
        $('kInvoices').textContent = `${total.invoices.toLocaleString('es-CO')} facturas` + (total.invoices ? ` · ticket ${money(total.sales / total.invoices)}` : '');

        $('kMonthCard').hidden = !hasBase;
        if (hasBase) kpi('Month', 'month', periods.previous, total);
        kpi('Year', 'year', periods.last_year, total);

        // Tiendas que venden más que el año anterior, entre las que tenían venta ese mes
        const compared = data.stores.filter((store) => store.growth_year !== null);
        const growing = compared.filter((store) => store.growth_year > 0).length;
        $('kGrowing').textContent = compared.length ? `${growing} de ${compared.length}` : '—';
        $('kGrowingBar').style.width = compared.length ? `${(growing / compared.length) * 100}%` : '0';
        const fresh = data.stores.filter((store) => store.growth_year === null && store.sales > 0).length;
        $('kGrowingFoot').textContent = periods.last_year.available ? (fresh ? `${fresh} tiendas nuevas sin venta el año anterior` : 'Todas tenían venta el año anterior') : 'Sin datos del año anterior';

        chart();
        table();
        $('cvBody').hidden = false;
    }

    function kpi(key, suffix, period, total) {
        $(`k${key}Label`).textContent = `Frente a ${label(period).toLowerCase()}`;
        const growth = total[`growth_${suffix}`];
        const node = $(`k${key}Growth`);
        node.className = 'cv-value ' + (growth === null ? '' : growth >= 0 ? 'up' : 'down');
        node.textContent = growth === null ? '—' : pct(growth);
        $(`k${key}Foot`).textContent = growth === null
            ? (period.available ? 'No hubo venta para comparar' : 'Sin datos de ese mes')
            : `${money(total[`difference_${suffix}`])} · ${times(total[`times_${suffix}`])} veces · antes ${money(total[suffix === 'month' ? 'previous' : 'last_year'])}`;
    }

    /* ------------------------------------------------------------ Gráfica: venta acumulada por día */

    const SERIES = [
        { key: 'current', className: 's-current' },
        { key: 'previous', className: 's-previous' },
        { key: 'last_year', className: 's-year' },
    ];

    function chart() {
        const box = $('cvChart');
        const series = SERIES
            .map((s) => ({ ...s, period: data.periods[s.key] }))
            .filter((s) => s.period && s.period.available && Object.keys(s.period.daily).length);
        series.forEach((s) => {
            let sum = 0;
            s.points = Object.entries(s.period.daily).map(([day, amount]) => [+day, (sum += amount)]);
        });

        $('cvLegend').replaceChildren(...series.map((s) => {
            const item = el('span', 'cv-key ' + s.className);
            item.append(el('i'), el('span', '', `${shortMonth(s.period.month)}`), el('strong', '', money(s.points.length ? s.points[s.points.length - 1][1] : 0)));
            return item;
        }));

        if (!series.length) { box.replaceChildren(el('p', 'cv-empty', 'Sin ventas para mostrar.')); return; }

        const W = 1000; const H = 280; const L = 64; const R = 16; const T = 14; const B = 30;
        const days = Math.max(...series.map((s) => s.period.last_day), 2);
        const max = Math.max(...series.flatMap((s) => s.points.map((p) => p[1])), 1);
        const step = Math.pow(10, Math.floor(Math.log10(max)));
        const top = Math.ceil(max / step) * step;
        const x = (day) => L + ((day - 1) / (days - 1)) * (W - L - R);
        const y = (value) => T + (1 - value / top) * (H - T - B);
        const NS = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(NS, 'svg');
        svg.setAttribute('viewBox', `0 0 ${W} ${H}`);
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', 'Venta acumulada por día de cada mes');
        const add = (tag, attrs, text) => {
            const node = document.createElementNS(NS, tag);
            Object.entries(attrs).forEach(([k, v]) => node.setAttribute(k, v));
            if (text !== undefined) node.textContent = text;
            svg.append(node);
            return node;
        };

        for (let i = 0; i <= 4; i++) {
            const value = (top / 4) * i;
            add('line', { x1: L, x2: W - R, y1: y(value), y2: y(value), class: 'grid' });
            add('text', { x: L - 8, y: y(value) + 4, class: 'axis', 'text-anchor': 'end' }, i ? compact(value) : '0');
        }
        const every = days > 20 ? 5 : days > 10 ? 2 : 1;
        for (let day = 1; day <= days; day++) {
            if (day === 1 || day % every === 0 || day === days) add('text', { x: x(day), y: H - 8, class: 'axis', 'text-anchor': 'middle' }, day);
        }

        // Primero las de comparación, encima el mes que se mira
        [...series].reverse().forEach((s) => {
            add('path', { d: s.points.map(([d, v], i) => `${i ? 'L' : 'M'}${x(d).toFixed(1)},${y(v).toFixed(1)}`).join(' '), class: 'line ' + s.className });
            const [d, v] = s.points[s.points.length - 1];
            add('circle', { cx: x(d), cy: y(v), r: 5, class: 'dot ' + s.className });
        });

        // Al pasar el mouse: línea guía y lo acumulado de cada mes ese día
        const guide = add('line', { x1: 0, x2: 0, y1: T, y2: H - B, class: 'guide', visibility: 'hidden' });
        const marks = series.map((s) => add('circle', { r: 5, class: 'dot ' + s.className, visibility: 'hidden' }));
        const tip = el('div', 'cv-tip');
        tip.hidden = true;
        const hit = add('rect', { x: L, y: T, width: W - L - R, height: H - T - B, fill: 'transparent' });
        const move = (event) => {
            const rect = svg.getBoundingClientRect();
            const px = ((event.clientX - rect.left) / rect.width) * W;
            const day = Math.min(days, Math.max(1, Math.round(1 + ((px - L) / (W - L - R)) * (days - 1))));
            guide.setAttribute('x1', x(day)); guide.setAttribute('x2', x(day)); guide.setAttribute('visibility', 'visible');
            tip.replaceChildren(el('strong', '', `Día ${day}`));
            series.forEach((s, i) => {
                const point = s.points.find((p) => p[0] === day);
                marks[i].setAttribute('visibility', point ? 'visible' : 'hidden');
                if (!point) return;
                marks[i].setAttribute('cx', x(day)); marks[i].setAttribute('cy', y(point[1]));
                const line = el('div', 'cv-tip-row ' + s.className);
                line.append(el('i'), el('span', '', shortMonth(s.period.month)), el('b', '', money(point[1])));
                tip.append(line);
            });
            tip.hidden = false;
            const left = (x(day) / W) * rect.width;
            tip.style.left = `${Math.min(rect.width - tip.offsetWidth - 4, Math.max(4, left + 12))}px`;
        };
        hit.addEventListener('pointermove', move);
        hit.addEventListener('pointerleave', () => { tip.hidden = true; guide.setAttribute('visibility', 'hidden'); marks.forEach((m) => m.setAttribute('visibility', 'hidden')); });
        box.replaceChildren(svg, tip);
    }

    /* ------------------------------------------------------------ Tabla */

    // Orden: por defecto, de la que más crece frente al año anterior a la que menos (como el reporte de siempre)
    let sort = { key: 'growth_year', dir: -1 };

    function columns() {
        const { previous, last_year: year, current } = data.periods;
        const list = [
            { key: 'name', title: 'Tienda', className: 'name', text: true },
            previous && { key: 'previous', title: 'Venta', sub: shortMonth(previous.month), kind: 'money' },
            { key: 'last_year', title: 'Venta', sub: shortMonth(year.month), kind: 'money' },
            { key: 'sales', title: 'Venta', sub: shortMonth(current.month), kind: 'money', className: 'main' },
            previous && { key: 'difference_month', title: 'Diferencia', sub: 'mes', kind: 'diff' },
            { key: 'difference_year', title: 'Diferencia', sub: 'año', kind: 'diff' },
            previous && { key: 'growth_month', title: 'Crecimiento', sub: 'mes', kind: 'growth' },
            { key: 'growth_year', title: 'Crecimiento', sub: 'año', kind: 'growth' },
            previous && { key: 'times_month', title: 'Veces más', sub: 'mensual', kind: 'times' },
            { key: 'times_year', title: 'Veces más', sub: 'anual', kind: 'times' },
        ];
        return list.filter(Boolean);
    }

    function cell(column, row, isTotal) {
        const value = row[column.key];
        const td = el('td', column.className || '');
        if (column.text) { td.textContent = value; return td; }
        if (value === null || value === undefined) {
            td.textContent = column.kind === 'growth' && !isTotal && row.sales > 0 && column.key === 'growth_year' && data.periods.last_year.available ? 'Nueva' : '—';
            td.classList.add(td.textContent === 'Nueva' ? 'fresh' : 'none');
            return td;
        }
        if (column.kind === 'money') { td.textContent = money(value); td.title = full(value); }
        if (column.kind === 'diff') { td.textContent = money(value); td.title = full(value); td.classList.add(value >= 0 ? 'up' : 'down'); }
        if (column.kind === 'times') { td.textContent = times(value); }
        if (column.kind === 'growth') {
            td.classList.add('growth', value >= 0 ? 'up' : 'down');
            const bar = el('span', 'cv-bar');
            bar.style.width = `${Math.min(100, Math.abs(value) / 3)}%`; // 300% o más llena la barra (crece desde la derecha, bajo el número)
            td.append(bar, el('span', 'cv-num', pct(value)));
        }
        return td;
    }

    function table() {
        const cols = columns();
        const head = el('tr');
        head.append(el('th', 'pos', '#'));
        cols.forEach((column) => {
            const th = el('th', (column.className || '') + (sort.key === column.key ? ' sorted' : ''));
            const button = el('button', '', column.title);
            button.type = 'button';
            const sub = el('small', '', column.sub || '');
            if (sort.key === column.key) sub.append(el('em', '', sort.dir < 0 ? '↓' : '↑'));
            if (column.sub || sort.key === column.key) button.append(sub);
            button.addEventListener('click', () => {
                sort = sort.key === column.key ? { key: column.key, dir: -sort.dir } : { key: column.key, dir: column.text ? 1 : -1 };
                table();
            });
            th.append(button);
            head.append(th);
        });
        $('cvHead').replaceChildren(head);

        // Sin dato para comparar van al final, en cualquier sentido
        const rows = [...data.stores].sort((a, b) => {
            const [x, y] = [a[sort.key], b[sort.key]];
            if (x === null && y === null) return b.sales - a.sales;
            if (x === null) return 1;
            if (y === null) return -1;
            return (typeof x === 'string' ? x.localeCompare(y) : x - y) * sort.dir;
        });
        $('cvRows').replaceChildren(...rows.map((row, i) => {
            const tr = el('tr', row.sales === 0 ? 'idle' : '');
            tr.append(el('td', 'pos', i + 1), ...cols.map((column) => cell(column, row, false)));
            return tr;
        }));

        const foot = el('tr');
        foot.append(el('td', 'pos', ''), ...cols.map((column) => cell(column, column.key === 'name' ? { name: 'Total general' } : data.total, true)));
        $('cvFoot').replaceChildren(foot);
    }

    load();
})();
