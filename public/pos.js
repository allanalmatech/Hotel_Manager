'use strict';

const root = document.getElementById('pos');
const $ = (id) => document.getElementById(id);
if (root) {
    const decimals = Number(root.dataset.decimals);
    const scale = 10 ** decimals;
    const storeKey = `hms-order-${root.dataset.user}-${root.dataset.outlet}`;
    const tiles = new Map([...document.querySelectorAll('.item')].map((tile) => [tile.dataset.id, tile]));
    const newKey = () => [...crypto.getRandomValues(new Uint8Array(16))].map((n) => n.toString(16).padStart(2, '0')).join('');
    const emptyOrder = () => ({ key: newKey(), items: {}, destination: '', stay: '' });

    // Amounts are whole minor units, the same as on the server.
    const show = (minor) => {
        const text = String(minor).padStart(decimals + 1, '0');
        const whole = (decimals ? text.slice(0, -decimals) : text).replace(/\B(?=(\d{3})+$)/g, ',');
        return decimals ? `${whole}.${text.slice(-decimals)}` : whole;
    };
    const plain = (minor) => show(minor).replaceAll(',', '');

    let order = emptyOrder();
    try {
        const saved = JSON.parse(sessionStorage.getItem(storeKey));
        if (saved && /^[0-9a-f]{32}$/.test(saved.key) && saved.items) {
            order = saved;
            for (const id of Object.keys(order.items)) {
                if (!tiles.has(id) || tiles.get(id).disabled) delete order.items[id];
            }
        }
    } catch { /* A damaged draft is replaced by an empty order. */ }

    const guests = new Map([...document.querySelectorAll('#for-guests [data-stay]')].map((button) => [button.dataset.stay, button]));
    const laterText = $('later-text').textContent;
    const phoneText = $('phone-text').textContent;
    const giveTo = (id) => {
        order.stay = id;
        order.destination = guests.get(id).textContent.replace(/\s+/, ', ').replace(/^/, 'Room ');
    };
    if (guests.has(root.dataset.stay)) giveTo(root.dataset.stay);
    // The guest may have checked out since this draft was saved.
    if (order.stay && !guests.has(order.stay)) { order.stay = ''; order.destination = ''; }

    let category = document.querySelector('.cats button')?.dataset.cat;
    let method = 'cash';
    let typed = '';
    let sending = false;

    const total = () => Object.entries(order.items).reduce((sum, [id, n]) => sum + Number(tiles.get(id).dataset.price) * n, 0);
    const problem = (text) => {
        for (const id of ['problem', 'pay-problem']) {
            if ($(id)) { $(id).textContent = text; $(id).hidden = !text; }
        }
    };
    const element = (tag, text, className) => {
        const node = document.createElement(tag);
        if (text !== undefined) node.textContent = text;
        if (className) node.className = className;
        return node;
    };

    function change(id, by) {
        const tile = tiles.get(id);
        const limit = tile.dataset.stock === undefined ? 999 : Math.min(999, Number(tile.dataset.stock));
        const wanted = (order.items[id] || 0) + by;
        if (wanted > limit) {
            problem(`Only ${limit} left of ${tile.dataset.name}.`);
            return;
        }
        problem('');
        if (wanted < 1) delete order.items[id]; else order.items[id] = wanted;
        draw();
    }

    function stepper(id, label, by) {
        const button = element('button', by < 0 ? '−' : '+');
        button.type = 'button';
        button.setAttribute('aria-label', `${label} ${tiles.get(id).dataset.name}`);
        button.dataset.step = `${id}:${by}`;
        button.addEventListener('click', () => {
            change(id, by);
            document.querySelector(`[data-step="${id}:${by}"]`)?.focus();
        });
        return button;
    }

    // On a phone the order sits below the items, so a short bar follows the screen until the order is in view.
    let panelInView = false;
    const showPhoneBar = (count) => { $('phone-bar').hidden = panelInView || count === 0; };
    new IntersectionObserver(([entry]) => { panelInView = entry.isIntersecting; showPhoneBar(Object.keys(order.items).length); }, { rootMargin: '0px 0px -120px' }).observe($('order'));

    function draw() {
        sessionStorage.setItem(storeKey, JSON.stringify(order));
        const entries = Object.entries(order.items);
        const count = entries.reduce((sum, [, n]) => sum + n, 0);
        $('count').textContent = count === 1 ? '1 item' : `${count} items`;
        $('for-name').textContent = order.destination || 'Walk-in guest';
        $('later-text').textContent = order.stay ? `Put on the bill of room ${guests.get(order.stay).dataset.room}` : laterText;
        if ($('pay')) {
            $('pay').classList.toggle('gold', !order.stay); $('pay').classList.toggle('quiet', !!order.stay);
            $('later').classList.toggle('gold', !!order.stay); $('later').classList.toggle('quiet', !order.stay);
        }
        $('phone-text').textContent = order.stay ? 'Put on the room bill' : phoneText;
        $('total').textContent = $('phone-total').textContent = show(total());
        $('phone-count').textContent = count === 1 ? 'See 1 item' : `See ${count} items`;
        showPhoneBar(count);
        $('clear').hidden = $('later').disabled = count === 0;
        if ($('pay')) $('pay').disabled = count === 0 || total() === 0;
        const lines = entries.map(([id, n]) => {
            const { name, price, unit } = tiles.get(id).dataset;
            const row = element('div', undefined, 'line');
            const title = element('div');
            title.append(element('b', name), element('small', `${show(Number(price))} ${unit === 'each' ? 'each' : `per ${unit}`}`));
            const steps = element('div', undefined, 'steps');
            steps.append(stepper(id, 'One less', -1), element('strong', n), stepper(id, 'One more', 1));
            row.append(title, steps, element('span', show(Number(price) * n), 'number'));
            return row;
        });
        $('lines').replaceChildren(...(lines.length ? lines : [element('p', 'Tap an item to start.', 'empty')]));
        for (const [id, tile] of tiles) {
            const n = order.items[id] || 0;
            tile.classList.toggle('picked', n > 0);
            tile.querySelector('em').hidden = n === 0;
            tile.querySelector('em').textContent = n;
        }
    }

    function filter() {
        const words = $('find').value.trim().toLowerCase();
        let shown = 0;
        for (const tile of tiles.values()) {
            const match = words
                ? tile.dataset.name.toLowerCase().includes(words) || tile.dataset.sku.toLowerCase().includes(words)
                : category === 'popular' ? tile.dataset.popular === '1' : tile.dataset.cat === category;
            tile.hidden = !match;
            shown += match ? 1 : 0;
        }
        $('nothing').hidden = !words || shown > 0;
        for (const button of document.querySelectorAll('.cats button')) {
            button.setAttribute('aria-pressed', String(!words && button.dataset.cat === category));
        }
    }

    async function send(paid, splitting = false) {
        if (sending) return;
        sending = true;
        problem('');
        document.body.classList.add('busy');
        const body = new URLSearchParams({ csrf: root.dataset.csrf, action: 'place-order', request_key: order.key,
            outlet_id: root.dataset.outlet, destination: order.destination, expected_total: plain(total()) });
        for (const [id, n] of Object.entries(order.items)) body.set(`items[${id}]`, n);
        if (order.stay && !paid && !splitting) body.set('booking_id', order.stay);
        if (paid) {
            body.set('method', method);
            if (method === 'cash') body.set('tendered', plain(received()));
            else body.set('reference', $('reference').value);
        }
        try {
            const response = await fetch('?page=pos', { method: 'POST', body, headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(20000) });
            const answer = await response.json();
            if (answer.next) {
                sessionStorage.removeItem(storeKey);
                location.assign(answer.next + (splitting ? '#pay' : ''));
                return;
            }
            problem(answer.error || 'Something went wrong. Try again.');
        } catch {
            // The same request key is sent again, so a retry can never create a second order.
            problem('No connection. Your order is safe here. Check the network and press the button again.');
        }
        sending = false;
        document.body.classList.remove('busy');
    }

    const received = () => {
        if (typed === '') return total();
        const [whole, part = ''] = typed.split('.');
        return Number(whole || 0) * scale + Number(part.padEnd(decimals, '0') || 0);
    };

    function drawPayment() {
        const due = total();
        const steps = 10 ** Math.max(0, String(Math.floor(due / scale)).length - 2) * scale;
        const offers = [5, 10, 20, 50, 100].map((n) => Math.ceil(due / (n * steps)) * n * steps).filter((n) => n > due);
        const choices = [due, ...[...new Set(offers)].sort((a, b) => a - b).slice(0, 3)];
        $('quick').replaceChildren(...choices.map((value, index) => {
            const button = element('button', index ? show(value) : `Exact, ${show(value)}`, value === received() ? '' : 'quiet');
            button.type = 'button';
            button.addEventListener('click', () => { typed = plain(value); drawPayment(); });
            return button;
        }));
        const short = received() < due;
        $('received').textContent = show(received());
        $('change').textContent = show(Math.abs(received() - due));
        $('change-label').textContent = short ? 'Still missing' : 'Change to give';
        $('cash').hidden = method !== 'cash';
        $('other').hidden = method === 'cash';
        $('confirm').disabled = method === 'cash' && short;
        $('confirm-text').textContent = `Confirm ${show(due)} and print receipt`;
        for (const button of document.querySelectorAll('[data-method]')) button.setAttribute('aria-checked', String(button.dataset.method === method));
    }

    function pay(open) {
        root.hidden = open;
        $('paying').hidden = !open;
        problem('');
        if (!open) return;
        typed = '';
        method = 'cash';
        $('pay-for').textContent = order.destination || 'Walk-in guest';
        $('pay-total').textContent = show(total());
        $('pay-lines').replaceChildren(...Object.entries(order.items).map(([id, n]) => {
            const row = element('li');
            row.append(element('span', `${n} ${tiles.get(id).dataset.name}`), element('b', show(Number(tiles.get(id).dataset.price) * n)));
            return row;
        }));
        drawPayment();
        scrollTo(0, 0);
    }

    for (const [id, tile] of tiles) tile.addEventListener('click', () => change(id, 1));
    for (const button of document.querySelectorAll('.cats button')) {
        button.addEventListener('click', () => { category = button.dataset.cat; $('find').value = ''; filter(); });
    }
    $('find').addEventListener('input', filter);
    $('find').addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        const code = $('find').value.trim().toLowerCase();
        const match = [...tiles.values()].find((tile) => code && tile.dataset.sku.toLowerCase() === code);
        const only = [...tiles.values()].filter((tile) => !tile.hidden);
        const tile = match || (only.length === 1 && code ? only[0] : null);
        if (!tile) return;
        if (tile.disabled) problem(`${tile.dataset.name} is finished.`); else change(tile.dataset.id, 1);
        $('find').value = '';
        filter();
    });
    $('later').addEventListener('click', () => send(false));
    $('clear').addEventListener('click', () => { order = emptyOrder(); problem(''); draw(); });

    $('phone-go').addEventListener('click', () => (order.stay ? $('later') : $('pay') || $('later')).click());

    if ($('pay')) {
        $('pay').addEventListener('click', () => pay(true));
        $('back').addEventListener('click', () => pay(false));
        $('confirm').addEventListener('click', () => send(true));
        $('split').addEventListener('click', () => send(false, true));
        for (const button of document.querySelectorAll('[data-method]')) {
            button.addEventListener('click', () => { method = button.dataset.method; drawPayment(); });
        }
        $('pad').addEventListener('click', (event) => {
            const key = event.target.closest('button')?.dataset.key;
            if (!key) return;
            const next = key === 'back' ? typed.slice(0, -1) : typed + key;
            if (next === '' || (new RegExp(`^\\d{0,12}${decimals ? `(\\.\\d{0,${decimals}})?` : ''}$`)).test(next)) typed = next;
            drawPayment();
        });
    }

    const dialog = $('for-dialog');
    let place = '';
    $('for').addEventListener('click', () => { $('for-number').hidden = $('for-save').hidden = true; if ($('for-guests')) $('for-guests').hidden = true; dialog.showModal(); });
    $('for-close').addEventListener('click', () => dialog.close());
    for (const button of dialog.querySelectorAll('[data-for]')) {
        button.addEventListener('click', () => {
            place = button.dataset.for;
            if (!place) { order.destination = order.stay = ''; draw(); dialog.close(); return; }
            $('for-number').hidden = $('for-save').hidden = false;
            if ($('for-guests')) $('for-guests').hidden = place !== 'Room';
            $('for-label').textContent = place === 'Room' && guests.size ? 'Or a room that pays now' : `${place} number or name`;
            $('for-input').value = '';
            $('for-input').focus();
        });
    }
    for (const [id, button] of guests) button.addEventListener('click', () => { giveTo(id); draw(); dialog.close(); });
    dialog.addEventListener('close', () => {
        if (dialog.returnValue === 'save' && place && $('for-input').value.trim()) {
            order.stay = '';
            order.destination = `${place} ${$('for-input').value.trim()}`;
            draw();
        }
        dialog.returnValue = '';
    });

    filter();
    draw();
}
