/* Ventas contra inventario: lo que se tiene de cada categoría y talla frente a lo que pide la venta. */
(() => {
    const root = document.getElementById('vi');
    const $ = (id) => document.getElementById(id);
    const REFRESH = 15 * 60 * 1000;
    let data = null;
    let request = 0;

    const number = (n) => Math.round(n).toLocaleString('es-CO');
    const percent = (n) => n.toLocaleString('es-CO', { maximumFractionDigits: 1 }) + '%';
    const daysText = (n) => (n === null ? 'Sin venta' : `${number(n)} ${n === 1 ? 'día' : 'días'}`);
    const time = (value) => new Date(value.replace(' ', 'T')).toLocaleString('es-CO', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
    const el = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = text;
        return node;
    };
    const message = (text, type = '') => { $('viMessage').textContent = text; $('viMessage').className = 'vi-message ' + type; };

    /* ------------------------------------------------------------ Datos */

    // Primero se muestra lo guardado; si no está al día, se actualiza sin quitarlo de la pantalla
    async function load(refresh = false) {
        const id = ++request;
        const url = new URL(root.dataset.url);
        url.searchParams.set('days', document.querySelector('input[name=viDays]:checked').value);
        if ($('viStore').value) url.searchParams.set('store', $('viStore').value);
        if (refresh) {
            url.searchParams.set('refresh', '1');
            if (data) status('Actualizando con Siigo…');
        } else {
            $('viBody').classList.add('loading');
            message(data ? 'Actualizando…' : 'Consultando el inventario y las ventas en Siigo. La primera vez puede tardar un minuto.');
        }
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            const json = await response.json().catch(() => ({}));
            if (id !== request) return;
            if (response.status === 403) throw new Error('El enlace venció. Pide uno nuevo desde la página de acceso.');
            if (!response.ok) throw new Error((json.errors && Object.values(json.errors)[0][0]) || json.message || 'No se pudo consultar.');
            data = json;
            render();
            if (!data.fresh && !refresh) load(true);
        } catch (error) {
            if (id !== request) return;
            // Si falla la actualización, queda en pantalla lo guardado con su hora
            if (data) status();
            message(error.message, 'error');
        } finally {
            if (id === request) $('viBody').classList.remove('loading');
        }
    }

    $('viStore').addEventListener('change', () => load());
    document.querySelectorAll('input[name=viDays]').forEach((input) => input.addEventListener('change', () => load()));
    setInterval(() => { if (!document.hidden) load(true); }, REFRESH);

    $('viCategory').addEventListener('change', () => { if (data) render(); });

    /* ------------------------------------------------------------ Pintar */

    const TOP = 10;
    const cell = (value, className = '') => {
        const node = el('td', className);
        node.append(value);
        return node;
    };
    const target = (item) => (item.target === null ? '—' : number(item.target));

    function gap(value) {
        if (value === null) return cell('—', 'even');
        if (value === 0) return cell('Justo', 'even');
        return value < 0 ? cell(`Faltan ${number(-value)}`, 'short') : cell(`Sobran ${number(value)}`, 'over');
    }

    // De lo que debería tener, cuánto tiene: la barra llega al tope en 100%
    function fill(item) {
        if (!item.target) return cell(item.stock ? 'No se vende' : '—', 'even');
        const share = (item.stock / item.target) * 100;
        const node = el('div', 'vi-fill');
        const track = el('i');
        const level = el('b');
        level.style.width = `${Math.min(100, share)}%`;
        track.append(level);
        node.append(track, el('span', '', `${number(share)}%`));
        return cell(node);
    }

    function table(id, titles, rows, empty) {
        const head = el('thead');
        const line = el('tr');
        titles.forEach((title, index) => line.append(el('th', index ? '' : 'name', title)));
        head.append(line);
        const body = el('tbody');
        if (rows.length) {
            body.append(...rows);
        } else {
            const node = cell(empty || 'Sin datos', 'even name');
            node.colSpan = titles.length;
            body.append(el('tr'));
            body.rows[0].append(node);
        }
        $(id).replaceChildren(head, body);
    }

    function choice(name, selected, onPick) {
        const row = el('tr', selected ? 'selected' : '');
        const button = el('button', '', name);
        button.type = 'button';
        row.append(cell(button, 'name'));
        row.addEventListener('click', onPick);
        return row;
    }

    // Suma de varias tallas o categorías
    function total(items) {
        const sum = (key) => items.reduce((all, item) => all + (item[key] || 0), 0);
        const known = items.some((item) => item.target !== null);
        const stock = sum('stock');
        const sold = sum('sold');
        return {
            stock, sold,
            target: known ? sum('target') : null,
            difference: known ? stock - sum('target') : null,
            stock_share: data.total.stock ? (stock / data.total.stock) * 100 : 0,
            sold_share: data.total.sold ? (sold / data.total.sold) * 100 : 0,
        };
    }

    function render() {
        const store = data.stores.find((item) => item.id === data.store);
        options($('viStore'), data.stores.map((item) => [item.name, item.id]), data.store || '');
        options($('viCategory'), data.categories.map((item) => [item.name, item.code]), $('viCategory').value);

        const category = data.categories.find((item) => item.code === $('viCategory').value);
        const shown = category ? [category] : data.categories;
        const where = store ? store.name : 'todas las tiendas';

        message(data.stock_stale ? `Siigo no está respondiendo: este es el inventario del ${time(data.stock_updated_at)}.` : '', 'warn');
        status();

        summary(category);
        $('viCurveTitle').textContent = `Curva de tallas · ${category ? category.name : 'todas las categorías'} · ${where}`;
        curve(shown);
        decisions(shown);

        table('viCategories', ['Categoría', 'Vendí', '% de la venta', '% del inventario', 'Tengo', 'Debería tener', 'Desfase', 'Tengo de lo que debería', 'Alcanza para'],
            data.categories.map((item) => {
                const row = choice(item.name, item === category, () => pick('viCategory', item === category ? '' : item.code));
                row.append(cell(number(item.sold)), cell(percent(item.sold_share)), cell(percent(item.stock_share)), cell(number(item.stock)),
                    cell(target(item), 'main'), gap(item.difference), fill(item), cell(daysText(item.coverage)));
                return row;
            }));

        stores(category);
        $('viBody').hidden = false;
    }

    function status(extra) {
        $('viStatus').textContent = `Inventario: ${time(data.stock_updated_at)} · Ventas: ${time(data.sales_updated_at)}${extra ? ' · ' + extra : ''}`;
    }

    function options(select, items, value) {
        select.replaceChildren(select.options[0], ...items.map(([name, id]) => new Option(name, id)));
        select.value = value;
        if (select.selectedIndex < 0) select.value = '';
    }

    function pick(id, value) {
        $(id).value = value;
        $(id).dispatchEvent(new Event('change'));
        root.scrollIntoView({ behavior: 'smooth' });
    }

    function summary(category) {
        const item = category || data.total;
        $('kStock').textContent = number(item.stock);
        $('kStockFoot').textContent = category ? `${percent(item.stock_share)} del inventario` : 'unidades hoy en tienda';
        $('kTarget').textContent = category ? target(item) : number(item.stock);
        $('kTargetFoot').textContent = category ? `porque es el ${percent(item.sold_share)} de la venta` : 'las mismas unidades, pero mejor repartidas';
        $('kCoverage').textContent = daysText(item.coverage);
        $('kCoverageFoot').textContent = `vendí ${number(item.sold)} en ${data.days} días`;

        const value = category ? item.difference : -data.total.missing;
        $('kGap').className = 'vi-value' + (value < 0 ? ' short' : value > 0 ? ' over' : '');
        $('kGap').textContent = category ? gap(value).textContent : number(data.total.missing);
        $('kGapFoot').textContent = !category
            ? (item.stock ? `${percent((data.total.missing / item.stock) * 100)} del inventario está en lo que menos se vende` : '')
            : (item.target ? `tengo el ${number((item.stock / item.target) * 100)}% de lo que debería` : 'no se vendió en el periodo');
    }

    // Una columna por talla: arriba las barras y debajo sus números
    function curve(categories) {
        const bySize = new Map();
        categories.forEach((item) => item.sizes.forEach((size) => bySize.set(size.size, [...(bySize.get(size.size) || []), size])));
        let sizes = [...bySize].map(([size, items]) => ({ size, ...total(items) }))
            .sort((a, b) => a.size.localeCompare(b.size, 'es', { numeric: true }));
        // Con todas las categorías hay muchas tallas casi sin peso (las de niña): van juntas para que se vea la curva
        if (sizes.length > 12) {
            const small = (size) => size.sold_share < 1 && size.stock_share < 1;
            const others = sizes.filter(small);
            sizes = sizes.filter((size) => !small(size));
            if (others.length) sizes.push({ size: `Otras ${others.length}`, ...total(others) });
        }
        const all = total(sizes);
        const max = Math.max(1, ...sizes.flatMap((size) => [size.stock, size.target || 0]));

        const head = el('thead');
        const bars = el('tr', 'bars');
        const names = el('tr');
        bars.append(el('td', 'name'));
        names.append(el('th', 'name', 'Talla'));
        sizes.forEach((size) => {
            const plot = el('div', 'vi-plot');
            [['sold', size.target || 0], ['stock', size.stock]].forEach(([type, value]) => {
                const bar = el('i', type);
                bar.style.height = `${(value / max) * 100}%`;
                plot.append(bar);
            });
            plot.title = `Talla ${size.size}: tengo ${number(size.stock)}, debería tener ${target(size)}`;
            bars.append(cell(plot));
            names.append(el('th', '', size.size));
        });
        bars.append(el('td'));
        names.append(el('th', '', 'Total'));
        head.append(bars, names);

        const body = el('tbody');
        const columns = [...sizes, all];
        const line = (title, content) => {
            const row = el('tr');
            row.append(el('td', 'name', title), ...columns.map(content));
            body.append(row);
        };
        line('Vendí', (item) => cell(number(item.sold)));
        line('% de la venta', (item) => cell(percent(item.sold_share)));
        line('% del inventario', (item) => cell(percent(item.stock_share)));
        line('Tengo', (item) => cell(number(item.stock)));
        line('Debería tener', (item) => cell(target(item), 'main'));
        line('Desfase', (item) => gap(item.difference));
        $('viCurve').replaceChildren(head, body);
    }

    function decisions(categories) {
        const items = categories.flatMap((item) => item.sizes.map((size) => ({ ...size, name: item.name })));
        const list = (id, rows, empty) => table(id, ['Categoría y talla', 'Vendí', 'Tengo', 'Debería tener', 'Desfase'], rows.slice(0, TOP).map((item) => {
            const row = el('tr');
            row.append(cell(`${item.name} ${item.size}`, 'name'), cell(number(item.sold)), cell(number(item.stock)), cell(target(item), 'main'), gap(item.difference));
            return row;
        }), empty);
        list('viShort', items.filter((item) => item.difference < 0).sort((a, b) => a.difference - b.difference), 'No falta nada');
        list('viOver', items.filter((item) => item.difference > 0).sort((a, b) => b.difference - a.difference), 'No sobra nada');
    }

    function stores(category) {
        $('viStoresTitle').textContent = category ? `${category.name} en cada tienda` : 'Por tienda';
        const row = (store) => choice(store.name, store.id === data.store, () => pick('viStore', store.id === data.store ? '' : store.id));

        if (category) {
            table('viStores', ['Tienda', 'Vendí', 'Tengo', 'Debería tener', 'Desfase', 'Tengo de lo que debería', 'Alcanza para'], data.stores
                .filter((store) => store.categories[category.code])
                .map((store) => ({ store, item: store.categories[category.code] }))
                .sort((a, b) => (a.item.difference ?? 0) - (b.item.difference ?? 0))
                .map(({ store, item }) => {
                    const line = row(store);
                    line.append(cell(number(item.sold)), cell(number(item.stock)), cell(target(item), 'main'), gap(item.difference), fill(item), cell(daysText(item.coverage)));
                    return line;
                }));
            return;
        }

        const share = (store) => (store.stock ? (store.missing / store.stock) * 100 : 0);
        table('viStores', ['Tienda', 'Vendí', 'Tengo', 'Unidades desfasadas', '% del inventario', 'Alcanza para'], [...data.stores]
            .sort((a, b) => share(b) - share(a))
            .map((store) => {
                const line = row(store);
                line.append(cell(number(store.sold)), cell(number(store.stock)), cell(number(store.missing), 'main'), cell(percent(share(store))), cell(daysText(store.coverage)));
                return line;
            }));
    }

    load();
})();
