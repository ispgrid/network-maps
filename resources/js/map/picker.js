// The bar above the map: which network is open, and search.
const switcher = root.querySelector('#nm-switch'), networkMenu = root.querySelector('#nm-networks'), networkEdit = root.querySelector('#nm-network-edit');
const searchBox = root.querySelector('.nm-search'), search = root.querySelector('#nm-search'), results = root.querySelector('#nm-results'), emptyNote = root.querySelector('#nm-empty');
const sortedNetworks = () => [...graph.networks].sort((a, b) => String(a.name).localeCompare(String(b.name)));

/** What a network holds. Staff who may not see customers are not told how many there are. */
function networkSummary(id) {
    const {pops, customers} = NetworkView.counts(graph, id, canSeeCustomers);
    if (id === null) return [plural(graph.networks.length, 'network'), customers === null ? null : plural(customers, 'customer')].filter(Boolean).join(', ');
    if (customers !== null && !graph.places.some(place => Number(place.network_id) === id)) return 'Empty';
    return [plural(pops, 'POP'), customers === null ? null : plural(customers, 'customer')].filter(Boolean).join(', ');
}

function drawHeader() {
    root.querySelector('#nm-network').textContent = networkName(ui.network);
    root.querySelector('#nm-counts').textContent = networkSummary(ui.network);
    if (networkEdit) networkEdit.hidden = ui.network === null;
    root.querySelector('#nm-names').setAttribute('aria-pressed', String(ui.names));
    root.querySelector('#nm-breaks')?.classList.toggle('on', ui.mode?.type === 'cut');
    root.querySelector('#nm-add')?.classList.toggle('on', ['add', 'draw', 'route'].includes(ui.mode?.type));
    const empty = !graph.places.some(place => ui.network === null || Number(place.network_id) === ui.network);
    emptyNote.hidden = !empty || !!ui.mode || !!ui.card;
    if (emptyNote.hidden) return;
    refill(emptyNote, el('strong', {}, !canSeeCustomers ? 'No equipment to show here' : ui.network === null ? 'Nothing on the map yet' : `Nothing in ${networkName(ui.network)} yet`),
        el('span', {}, canEdit ? canSeeCustomers ? 'Add its first POP or pole to begin.' : 'You can add a POP or pole.' : 'Someone with edit permission can add equipment.'),
        canEdit && button([icon('plus'), 'Add'], addDialog, 'key'));
}

function rememberNetwork() {
    const address = new URL(window.location.href);
    if (ui.network === null) address.searchParams.delete('network'); else address.searchParams.set('network', ui.network);
    window.history.replaceState(window.history.state, '', address);
}

/** Opens one network, or the Full network for null. A drawing, a form and a test cut are kept. */
function openNetwork(id, {fit = true} = {}) {
    ui.network = id === null ? null : Number(id);
    ui.card = null;
    ui.trace = null;
    ui.found = null;
    closeMenus();
    rememberNetwork();
    draw();
    if (fit) fitNetwork();
}

function closeMenus() {
    networkMenu.hidden = true;
    results.hidden = true;
    searchBox.classList.remove('open');
    switcher.setAttribute('aria-expanded', 'false');
}
function openNetworkMenu() {
    if (!graph) return;
    closeMenus();
    const row = id => el('button', {type: 'button', 'aria-current': String(ui.network === id), click: () => { openNetwork(id); switcher.focus(); }}, el('b', {}, networkName(id)), el('small', {}, id === null ? 'Every network together' : networkSummary(id)));
    networkMenu.replaceChildren(row(null), ...sortedNetworks().map(network => row(Number(network.id))));
    if (canEdit) networkMenu.append(el('button', {type: 'button', class: 'nm-new', click: () => { closeMenus(); networkDialog(); }}, '+ New network'));
    networkMenu.hidden = false;
    switcher.setAttribute('aria-expanded', 'true');
    networkMenu.querySelector('[aria-current=true]').focus();
}

function searchMap() {
    if (!graph) return;
    const {here, other} = NetworkView.search(graph, search.value, ui.network);
    networkMenu.hidden = true;
    results.hidden = !search.value.trim();
    const rows = list => list.slice(0, 10).map(result => el('button', {type: 'button', click: () => openResult(result)}, el('b', {}, result.item.name), el('small', {}, `${result.type === 'cable' ? 'Cable' : KINDS[result.item.kind]?.[0] ?? result.item.kind} in ${listNames(result.networkIds.map(networkName))}`)));
    results.replaceChildren(...rows(here));
    if (other.length) results.append(el('p', {}, 'In other networks'), ...rows(other));
    if (!here.length && !other.length) results.append(el('p', {}, 'Nothing with this name.'));
}
function openResult({type, item, networkIds}) {
    closeMenus();
    search.value = '';
    if (ui.network !== null && networkIds.length && !networkIds.includes(ui.network)) openNetwork(networkIds[0], {fit: false});
    if (type === 'place') map.setView(point(item), 18, {animate: false}); else fitTo(cablePoints(item));
    // While something is added, drawn or cut, a result only moves the map, so nothing is lost.
    if (ui.mode) return;
    openCard({[type]: Number(item.id)});
    if (type === 'place') keepVisible(point(item)); else fitTo(cablePoints(item));
}

function startPicker() {
    switcher.addEventListener('click', () => networkMenu.hidden ? openNetworkMenu() : closeMenus());
    networkEdit?.addEventListener('click', () => networkDialog(byId(graph.networks, ui.network)));
    root.querySelector('#nm-find').addEventListener('click', () => { searchBox.classList.add('open'); search.focus(); });
    search.addEventListener('input', searchMap);
    search.addEventListener('focus', searchMap);
    root.addEventListener('pointerdown', event => { if (!event.target.closest('.nm-header')) closeMenus(); if (!event.target.closest('.nm-more')) closeMore(); });
}
