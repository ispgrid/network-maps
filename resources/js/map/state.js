// What the map page knows, and the few tools that every part of it uses.
const {canEdit, canSeeCustomers, basemap} = settings;
const root = document.querySelector('.nm');
const firstClass = root.className, firstContent = root.innerHTML;
const frame = root.querySelector('.nm-frame'), cardBox = root.querySelector('#nm-card'), pageBox = root.querySelector('#nm-page');
const sayBox = root.querySelector('#nm-say'), toastBox = root.querySelector('#nm-toast'), dialogBox = root.querySelector('#nm-dialog');
const DETAIL_ZOOM = 16;

let graph = null, map = null;
/**
 * What is open now. "card" is {place} or {cable}. "mode" is what taps on the map do: add, draw, route, cut or measure.
 * "form" is a form on the card, kept as it is while the map is drawn again, so typed text stays. "memo" is the same for
 * the notes on a page.
 */
const ui = {network: null, card: null, form: null, trace: null, found: null, cuts: null, mode: null, names: true, page: null, tab: 'work', memo: null, sel: null, ask: false, open: new Set()};

const ICONS = {
    back: 'M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18', x: 'M6 18 18 6M6 6l12 12', plus: 'M12 4.5v15m7.5-7.5h-15', more: 'M5 12h.01M12 12h.01M19 12h.01',
    cut: 'M6 9a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM6 21a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM20 4 8.1 15.9M14.5 14.5 20 20M8.1 8.1 12 12',
    move: 'M7.5 21 3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5',
    find: 'm21 21-5.2-5.2m0 0A7.5 7.5 0 1 0 5.2 5.2a7.5 7.5 0 0 0 10.6 10.6Z',
    path: 'M6 21a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5ZM18 8a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5ZM8.5 18.5H15a3.5 3.5 0 0 0 0-7H9a3.5 3.5 0 0 1 0-7h6.5',
    edit: 'm16.9 4.5 1.6-1.7a1.9 1.9 0 1 1 2.7 2.7L6.8 19.8l-4.5 1.9 1.9-4.6L16.9 4.5Zm0 0 2.6 2.6', up: 'm4.5 15.75 7.5-7.5 7.5 7.5',
    waves: 'M9.35 14.65a3.75 3.75 0 0 1 0-5.3m5.3 0a3.75 3.75 0 0 1 0 5.3m-7.42 2.12a6.75 6.75 0 0 1 0-9.54m9.54 0a6.75 6.75 0 0 1 0 9.54M5.1 18.9a9.75 9.75 0 0 1 0-13.8m13.8 0a9.75 9.75 0 0 1 0 13.8M12 12h.01',
    house: 'M3.75 21h16.5M5.25 21V3h13.5v18M9 6.75h1.5M9 9.75h1.5M9 12.75h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9.75 21v-4.5h4.5V21',
    note: 'M19.5 14.25v-2.6a3.4 3.4 0 0 0-3.4-3.4h-1.5a1.1 1.1 0 0 1-1.1-1.1V5.6a3.4 3.4 0 0 0-3.4-3.4H8.25m0 12.8h7.5m-7.5 3H12M10.5 2.25H5.6c-.6 0-1.1.5-1.1 1.1v17.3c0 .6.5 1.1 1.1 1.1h12.8c.6 0 1.1-.5 1.1-1.1V11.25a9 9 0 0 0-9-9Z',
    bin: 'm14.7 9-.3 9m-4.8 0L9.3 9m10-3.2-1.1 13.9a2.2 2.2 0 0 1-2.3 2H8.1a2.2 2.2 0 0 1-2.3-2L4.8 5.8m14.4 0a48 48 0 0 0-14.4 0m-1.1.2 1.1-.2m14.4 0 1.1.2M15.7 5.4v-.9c0-1.2-.9-2.2-2-2.2a52 52 0 0 0-3.4 0c-1.1 0-2 1-2 2.2v.9',
};
const KINDS = {pop: ['POP', 'POP'], pole: ['Pole', 'P'], chamber: ['Underground chamber', 'CH'], building: ['Apartment building', ''], tower: ['Tower', ''], closure: ['Joint closure', 'JC'], splitter: ['Splitter box', 'FDB'], customer: ['Customer', ''], end: ['Loose cable end', '']};
const CABLES = {feeder: 'Feeder', distribution: 'Distribution', drop: 'Drop'};
const STATUS = {1: 'Active', 2: 'Inactive', 3: 'Suspended', 4: 'Terminated'};
/** What a cable can pass, and what a closure or splitter box can be mounted on. */
const isHolder = place => ['pole', 'chamber'].includes(place?.kind);
const canHold = place => isHolder(place) || place?.kind === 'building';
const seat = place => `${place.kind === 'pole' ? 'on' : 'in'} ${place.name}`;
const HAS_PAGE = ['closure', 'splitter', 'pop', 'building', 'tower'];

/** Makes an element. Children that are text go in as text, never as HTML. Empty children are left out. */
function el(tag, props = {}, ...children) {
    const item = document.createElement(tag);
    Object.entries(props).forEach(([key, value]) => {
        if (value === null || value === undefined || value === false) return;
        if (key === 'class') item.className = value;
        else if (key === 'colour') Object.entries(value).forEach(([name, colour]) => item.style.setProperty(name, colour));
        else if (typeof value === 'function') item.addEventListener(key, value);
        else item.setAttribute(key, value === true ? '' : value);
    });
    item.append(...children.flat(Infinity).filter(child => child !== null && child !== undefined && child !== false && child !== ''));
    return item;
}
function icon(name) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg'), path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('class', `nm-i ${name}`);
    path.setAttribute('d', ICONS[name]);
    svg.append(path);
    return svg;
}
/** A button. "look" holds its classes: key (the main one), red, small. */
const button = (label, click, look = '', more = {}) => el('button', {type: 'button', class: `nm-btn ${look}`, click, ...more}, label);
const round = (name, label, click, look = '', more = {}) => el('button', {type: 'button', class: `nm-round ${look}`, 'aria-label': label, title: label, click, ...more}, icon(name));
const quiet = (...text) => el('span', {class: 'nm-quiet'}, text);
const alertBox = (text = '', look = '') => el('div', {class: `nm-alert ${look}`, role: 'alert', hidden: !text}, text);
const field = (label, value = '', more = {}) => { const input = el('input', {autocomplete: 'off', ...more}); input.value = value ?? ''; return {input, box: el('label', {class: 'nm-field'}, label, input)}; };
const chooser = (label, entries, value) => { const input = el('select', {}, entries.map(([id, text]) => el('option', {value: id}, text))); input.value = String(value); return {input, box: el('label', {class: 'nm-field'}, label, input)}; };

const tick = (label, on = false) => { const input = el('input', {type: 'checkbox'}); input.checked = !!Number(on); return {input, box: el('label', {class: 'nm-tick'}, input, label)}; };

/** The colour of a core. White and black get a ring, so they show in both themes. */
const ringOf = number => [6, 8].includes((number - 1) % 12 + 1) ? 'var(--nm-field)' : NetworkView.core(number, 1).hex;
const dot = number => el('i', {class: 'nm-dot', colour: {'--c': NetworkView.core(number, 1).hex, '--ring': ringOf(number)}});

const {plural} = Sockets;
const lower = text => text.replace(/^[A-Z](?=[a-z])/, letter => letter.toLowerCase()), upper = text => text.replace(/^./, letter => letter.toUpperCase());
const listNames = names => names.length < 3 ? names.join(' and ') : `${names.slice(0, -1).join(', ')} and ${names.at(-1)}`;
const byId = (items, id) => items.find(item => Number(item.id) === Number(id));
/** The same rows as in "graph", ready to look up. */
let index = null;
function indexGraph() {
    const groups = (rows, key) => { const found = new Map(); rows.forEach(row => { const id = Number(row[key] ?? 0); if (found.has(id)) found.get(id).push(row); else found.set(id, [row]); }); return found; };
    index = {places: new Map(graph.places.map(row => [Number(row.id), row])), cables: new Map(graph.cables.map(row => [Number(row.id), row])), mounted: groups(graph.places, 'mounted_on_id'), waypoints: groups(graph.waypoints, 'cable_id')};
    index.waypoints.forEach(rows => rows.sort((a, b) => a.position - b.position));
}
const placeOf = id => index.places.get(Number(id)), cableOf = id => index.cables.get(Number(id));
const point = place => [Number(place.latitude), Number(place.longitude)];
const isPhone = () => root.clientWidth <= 760;
const networkName = id => id === null ? 'Full network' : byId(graph.networks, id)?.name ?? 'Unknown network';
const isActive = place => Number(place.account?.status_id) === 1;
const mountedOn = pole => index.mounted.get(Number(pole.id)) ?? [];

/** Listens outside the page's own elements, and stops by itself when the page is left. */
function listen(target, type, run) {
    const heard = event => root.isConnected ? run(event) : target.removeEventListener(type, heard);
    target.addEventListener(type, heard);
}

/** Puts new content in, and keeps the keyboard where it was. */
function refill(box, ...content) {
    const key = box.contains(document.activeElement) ? document.activeElement.dataset.key : null;
    box.replaceChildren(...content.flat(3).filter(Boolean));
    if (key) box.querySelector(`[data-key="${CSS.escape(key)}"]`)?.focus({preventScroll: true});
}

let toastTimer = null;
function toast(text, {undo = null, word = 'Undo', bad = false} = {}) {
    clearTimeout(toastTimer);
    toastBox.className = `nm-toast${bad ? ' bad' : ''}`;
    toastBox.replaceChildren(el('span', {}, text), ...(undo ? [el('button', {type: 'button', click: undo}, word)] : []), ...(bad ? [round('x', 'Close this message', hideToast)] : []));
    toastBox.hidden = false;
    // A message about something that went wrong stays until it is closed or the next change.
    if (!bad) toastTimer = setTimeout(hideToast, undo ? 10000 : 6000);
}
function hideToast() { clearTimeout(toastTimer); toastBox.hidden = true; }

// "randomUUID" needs HTTPS, and some panels are opened over HTTP inside the network.
const newToken = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
/** A change whose answer never came, as {token, what}. It may be saved or not. */
let unanswered = null;
/** Before the next change: ask what became of the last one, so that nothing is saved twice. */
async function settle(what) {
    const state = await $wire.wasSaved(unanswered.token), same = unanswered.what === what;
    if (state === 'busy') throw Object.assign(new Error('Your last change is still being saved. Wait a moment and try again.'), {refused: true, plain: true});
    unanswered = null;
    if (state !== 'saved') return;
    if (same) {
        saved = true;
        await reload();
        throw Object.assign(new Error('The last change was saved.'), {before: true});
    }
    // Something else is being saved now, so what was typed for it stays.
    await reload();
    draw();
    throw Object.assign(new Error('Your change before this one was saved after all, and the map now shows it. This one is not saved yet: save it again if you still need it.'), {refused: true, plain: true});
}
const send = async (method, ...values) => {
    const what = JSON.stringify([method, values]);
    if (unanswered) await settle(what);
    unanswered = {token: newToken(), what};
    const answer = await $wire.saveOnce(unanswered.token, method, values);
    unanswered = null;
    if (answer?.error) throw Object.assign(new Error(answer.error), {refused: true, stale: answer.stale});
    saved = true;
    return answer?.result;
};
async function reload() {
    try {
        graph = await $wire.snapshot();
    } catch (error) {
        throw Object.assign(new Error('The map could not be refreshed.', {cause: error}), {late: true});
    }
    indexGraph();
    keepWhatExists();
}

/** An answer can name cables that someone else added since this map was read. */
const catchUp = async cables => { if (cables.some(id => !cableOf(id))) await reload(); };

let working = false, saved = false;
/** The change is stored, so the form goes. Saving once more would store it twice. */
function closeForm() {
    ui.sel = null;
    ui.ask = false;
    clearMode();
    draw();
}
/** Only the new map did not arrive. */
function savedWithoutMap() {
    closeForm();
    toast('Saved, but the map could not be refreshed. Check the signal.', {bad: true, word: 'Refresh', undo: () => attempt(async () => { await reload(); draw(); toast('The map is up to date'); })});
    return true;
}
/** Runs one thing at a time. When it fails, the reason is shown and nothing that was typed or chosen is lost. */
async function attempt(work, alert = null) {
    if (working) return false;
    working = true;
    saved = false;
    const slow = setTimeout(() => root.classList.add('nm-busy'), 300);
    if (alert) alert.hidden = true;
    else hideToast();
    try {
        await work();
        return true;
    } catch (error) {
        if (error.late && saved) return savedWithoutMap();
        if (error.before) {
            closeForm();
            toast('Your last change was already saved the first time. The map now shows it.');
            return true;
        }
        let text = 'This did not work. Check your connection and your permissions, then try again.';
        if (error.refused) text = error.plain ? error.message : error.stale ? 'Not saved. Someone else changed this just now. The map shows the latest, so look again and repeat.' : `Not saved. ${error.message}`;
        else console.error(error);
        if (error.refused && !error.plain) try { await reload(); draw(); } catch (failed) { console.error(failed); }
        if (alert) { alert.textContent = text; alert.hidden = false; alert.scrollIntoView({block: 'nearest'}); } else toast(text, {bad: true});
        return false;
    } finally {
        clearTimeout(slow);
        working = false;
        root.classList.remove('nm-busy');
    }
}

/**
 * Makes one change and offers to undo it. "undo" gets what the change returned. "after" runs on the new map,
 * before it is drawn.
 */
function change(text, action, undo = null, {after = null, alert = null} = {}) {
    return attempt(async () => {
        const result = await action();
        await reload();
        ui.sel = null;
        ui.ask = false;
        after?.(result);
        draw();
        const message = typeof text === 'function' ? text(result) : text;
        toast(message, {undo: undo && (() => attempt(async () => { await undo(result); await reload(); ui.sel = null; draw(); toast(`Undone: ${lower(message)}`); }))});
    }, alert);
}

/** After fresh data: forget what someone else deleted. */
function keepWhatExists() {
    if (ui.network !== null && !byId(graph.networks, ui.network)) {
        ui.network = null;
        rememberNetwork();
        setTimeout(() => toast('This network was deleted. Showing Full network.'));
    }
    if (ui.card && !(ui.card.place ? placeOf(ui.card.place) : cableOf(ui.card.cable))) ui.card = null;
    if (ui.trace && !placeOf(ui.trace.place)) ui.trace = null;
    // What was found stands on the record as it was then.
    if (ui.found && ![...ui.found.spots.map(spot => cableOf(spot.cable_id) && placeOf(spot.from_place_id)), placeOf(ui.found.reading.place)].every(Boolean)) ui.found = null;
    if (ui.page && !placeOf(ui.page)) closePage();
    if (ui.cuts) ui.cuts.cables = ui.cuts.cables.filter(cableOf);
}

function draw() {
    drawMap();
    drawHeader();
    drawCard();
    drawPage();
}
