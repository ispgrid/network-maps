// Towers: sectors that serve customers, and radio links between sites.
const isRadio = cable => cable?.kind === 'radio';
const isSite = place => ['pop', 'tower'].includes(place?.kind);
/** A radio line to a customer. Any other radio joins two sites. */
const isLine = cable => isRadio(cable) && !!Sockets.customerOf(graph, cable);
const radioMetres = cable => metresText(cableMetres(cable));

/* On the map */

const SECTOR_ZOOM = 15, SECTOR_METRES = 300;
/** What a sector looks at: a slice of 300 m, or a circle when it looks all round. */
function drawSectors(faded) {
    if (map.getZoom() < SECTOR_ZOOM) return;
    graph.devices.filter(device => device.kind === 'sector').forEach(device => {
        const tower = placeOf(device.place_id), [lat, lng] = point(tower), {direction, width} = Sockets.sectorOf(device), style = {pane: 'nm-areas', interactive: false, className: `nm-sector ${faded(tower) ? 'faded' : ''}`, weight: 1.5};
        if (!shownPlaces.has(Number(tower.id))) return;
        const edge = degrees => { const angle = degrees * Math.PI / 180; return [lat + SECTOR_METRES * Math.cos(angle) / 111320, lng + SECTOR_METRES * Math.sin(angle) / (111320 * Math.cos(lat * Math.PI / 180))]; };
        if (width === 360) return L.circle([lat, lng], {...style, radius: SECTOR_METRES}).addTo(layers.sectors);
        L.polygon([[lat, lng], ...Array.from({length: 13}, (_, step) => edge(direction - width / 2 + width * step / 12))], style).addTo(layers.sectors);
    });
}

/** Taps two sites, or a tower and a customer. "join" is the sector that the customer goes on. */
function startRadio(from = null, join = null) {
    startDrawing(from, join);
    ui.mode.radio = true;
    if (from && !join) map.setView(point(from), Math.min(map.getZoom(), 15), {animate: false});
    draw();
}
function sayRadio(mode) {
    if (!mode.from) return ['Tap the first site, a POP or a tower.'];
    return [mode.join ? `Tap the customer for ${Sockets.title(graph, mode.join)}.${zoomedOut() ? ' Zoom in to see customers.' : ''}` : `From ${placeOf(mode.from).name}. Now tap ${placeOf(mode.from).kind === 'tower' ? 'the other site, or a customer' : 'the other site'}.`];
}
/** Whether radio can go from the first place to this one. The first tap has no "from" yet. */
function radioFits(from, place) {
    if (!from) return isSite(place);
    if ([from, place].some(end => end.kind === 'customer')) return [from, place].some(end => end.kind === 'tower');
    return isSite(from) && isSite(place);
}
function radioTo(end) {
    const {mode} = ui, from = placeOf(mode.from);
    if (!radioFits(from, end)) return toast(mode.join ? 'Tap a customer.' : 'A radio link joins two sites. Tap a POP or a tower.');
    const [tower, customer] = from.kind === 'customer' ? [end, from] : [from, end], line = customer.kind === 'customer';
    // On a tower with one sector there is nothing to choose.
    const sectors = line ? graph.devices.filter(device => Number(device.place_id) === Number(tower.id) && device.kind === 'sector') : [], join = mode.join ?? (sectors.length === 1 ? `d${sectors[0].id}.air` : null);
    const text = join ? `${customer.name} is on ${Sockets.title(graph, join)}` : line ? `Radio line to ${customer.name} added` : `Radio link from ${tower.name} to ${customer.name} added`;
    return change(text, () => send('saveCable', {name: '', kind: 'radio', from_place_id: Number(tower.id), to_place_id: Number(customer.id), cores: 1, ...(join ? {join} : {})}),
        cable => send('deleteCable', Number(cable.id), Number(cableOf(cable.id).revision)),
        {after: cable => { clearMode(); if (mode.join) return setTimeout(() => openTower(tower.id)); ui.card = {cable: Number(cable.id)}; }});
}
/** Opens the page and leaves the message with its Undo where it is. */
const openTower = id => { if (placeOf(id)) openPage(Number(id)); };

/* Cards */

function towerCard(place, title) {
    const id = Number(place.id), groups = Sockets.groups(graph, id), wait = groups.find(group => group.kind === 'wait'), links = groups.find(group => group.kind === 'links'), sectors = groups.filter(group => group.kind === 'sector');
    return [title(), el('div', {class: 'nm-facts'},
        links?.rows.map(row => el('div', {class: 'nm-row'}, icon('waves'), el('span', {}, `Radio link to ${row.label}`, quiet(` ${radioMetres(cableOf(Sockets.parse(row.id).id))}`)))),
        sectors.map(group => el('div', {}, group.title, quiet(` ${canSeeCustomers ? plural(group.rows.length, 'customer') : group.note}`))),
        !sectors.length && el('div', {class: 'nm-alert'}, 'No sector is written down yet.'),
        wait && el('div', {class: 'nm-alert'}, `${listNames(wait.rows.map(row => row.label))} ${wait.rows.length === 1 ? 'is' : 'are'} not on a sector.`), noteLine({place: id})),
    actions(button('Open tower', () => openPage(id), 'key'))];
}
function radioCard(cable) {
    const ends = [cable.from_place_id, cable.to_place_id].map(placeOf), count = Sockets.customersOn(graph, `k${cable.id}`), inside = NetworkView.cableNetworks(graph, cable), line = isLine(cable);
    return [cardTitle('radio', Sockets.cableName(graph, cable), `${line ? 'Radio to a customer' : 'Radio link'}, ${radioMetres(cable)}`, {menu: cableMenu(cable)}), el('div', {class: 'nm-facts'},
        el('div', {}, ends[0]?.name ?? 'Unknown', quiet(' to '), ends[1]?.name ?? 'Unknown'),
        inside.length > 1 && el('div', {class: 'nm-alert'}, `Runs between ${listNames(inside.map(networkName))}. It is shown in both.`),
        !line && count !== null && el('div', {class: 'nm-quiet'}, `${plural(count, 'customer')} ${count === 1 ? 'uses' : 'use'} it`),
        !line && ends.filter(end => !Sockets.others(graph, end.id, `c${cable.id}.1`).length).map(end => el('div', {class: 'nm-alert'}, `It is not joined to anything at ${end.name}.`)), noteLine({cable: Number(cable.id)})),
    canSeeCustomers && actions(button([icon('cut'), line ? 'Test without this line' : 'Test without this link'], () => testCut(cable)))];
}
function radioDialog(cable) {
    const name = field('Name, if you want', cable.name, {maxlength: 120});
    formDialog(isLine(cable) ? 'Edit radio line' : 'Edit radio link', [name.box], 'Save', alert => change('Saved', () => send('saveCable', {name: name.input.value, kind: 'radio', from_place_id: Number(cable.from_place_id), to_place_id: Number(cable.to_place_id), cores: 1}, Number(cable.id), Number(cable.revision)), null, {alert}));
}

/* The page of a tower */

function sectorDialog(placeId, sector = null) {
    const here = graph.devices.filter(device => Number(device.place_id) === Number(placeId)), revision = () => revisionOf(placeId), before = sector ? Sockets.sectorOf(sector) : {direction: 0, width: 90, band: '5'};
    let number = here.length + 1;
    while (here.some(device => device.name.toLowerCase() === `sector ${number}`)) number++;
    const name = field('Name', sector?.name ?? `Sector ${number}`, {maxlength: 120, required: true}), width = choices('Width', [[60, '60°'], [90, '90°'], [120, '120°'], [360, 'All round']], before.width), band = choices('Band', ['2.4', '5', '6', '60'].map(ghz => [ghz, `${ghz} GHz`]), before.band);
    const faces = choices('Faces', Array.from({length: 8}, (_, index) => [index * 45, upper(Sockets.faces(index * 45))]), before.direction);
    faces.box.lastChild.classList.add('four');
    formDialog(sector ? `Edit ${sector.name}` : 'Add a sector', [name.box, faces.box, width.box, band.box], sector ? 'Save' : 'Add sector', alert => {
        const input = {kind: 'sector', name: name.input.value, direction: Number(faces.value), width: Number(width.value), band: band.value};
        return sector ? change(`${input.name} saved`, () => send('saveDevice', placeId, input, Number(sector.id), revision()), () => send('saveDevice', placeId, deviceValues(sector), Number(sector.id), revision()), {alert})
            : change(`${input.name} added`, () => send('saveDevice', placeId, input, null, revision()), saved => send('removeDevice', placeId, Number(saved.id), revision()), {alert});
    });
}

/** A sector: its input, the customers it serves, and a place for one more. */
function sectorRows(group) {
    const rows = group.rows.map(row => socketButton({...row, sub: [radioMetres(cableOf(Sockets.parse(row.id).id)), row.customer && !row.customer.active && (STATUS[row.customer.account?.status_id] ?? 'Unknown')].filter(Boolean).join(', ')}, el('i', {class: `nm-live ${row.customer?.active ? '' : 'off'}`}), 'port'));
    if (!canSeeCustomers) return rows;
    return [rows, canEdit && socketButton({id: group.air, label: 'Customer', state: 'free'}, numbered('+'), 'port')];
}
/** Whether a radio link that is in use can feed one more sector or link here. What it feeds already is under the lines. */
function feedsMore(id) {
    if (!canEdit || id[0] !== 'c' || !isRadio(cableOf(Sockets.parse(id).id))) return false;
    return Sockets.groups(graph, ui.page).flatMap(group => [...group.top, ...(group.kind === 'links' ? group.rows : [])]).some(row => Sockets.canJoin(graph, ui.page, id, row.id));
}
function moveCustomer(line, air) {
    const place = ui.page, before = Sockets.others(graph, place, line)[0], move = to => send('moveToSector', place, line, to, revisionOf(place));
    return change(`${upper(Sockets.title(graph, line))} moved to ${Sockets.title(graph, air)}`, () => move(air), () => move(before));
}
/** The line at the bottom of a tower's page, or null where it is the same as on other pages. */
function towerBar(place, groups) {
    const {sel} = ui, title = id => Sockets.title(graph, id), cancel = button('Cancel', () => choose(null)), sectors = groups.filter(group => group.kind === 'sector');
    if (sel?.move) return ['on', el('div', {}, `Tap + Customer in the sector to move ${title(sel.move)} to.`), cancel];
    if (sel?.id && canEdit) {
        const {type, name} = Sockets.parse(sel.id), line = type === 'c' && isLine(cableOf(Sockets.parse(sel.id).id));
        if (name === 'air') return ['on', el('div', {}, `${upper(title(sel.id))}. `, quiet('Tap a customer who is on no sector, or draw a line to one on the map.')), button('Draw a line', () => startRadio(place, sel.id), 'key'), cancel];
        if (line) return ['on', el('div', {}, `${upper(title(sel.id))}. `, quiet(sectors.length ? 'Now tap + Customer in their sector.' : 'Add a sector first, with the Sector button.')), cancel];
        if (type === 'c') return ['on', el('div', {}, `${upper(title(sel.id))}. `, quiet(sectors.length ? 'Now tap the input of a sector, or another radio link.' : 'Add a sector first, with the Sector button.')), cancel];
        if (name === 'in' && !groups.some(group => group.kind === 'links')) return ['on', el('div', {}, `${upper(title(sel.id))}. `, quiet('No radio link comes to this tower yet.')), button('Add a radio link', () => startRadio(place), 'key'), cancel];
    }
    const line = sel?.pair?.find(id => id[0] === 'c' && isLine(cableOf(Sockets.parse(id).id)));
    if (line && !ui.ask) return ['', el('div', {}, title(line), el('small', {}, title(sel.pair.find(id => id !== line)))), canEdit && [sectors.length > 1 && button([icon('move'), 'Move'], () => choose({move: line})), round('bin', 'Take off this sector', () => { ui.ask = true; drawPage(); }, 'red')], round('x', 'Close', () => choose(null))];
    if (sel) return null;
    const wait = groups.some(group => group.kind === 'wait');
    return ['', el('div', {class: 'nm-quiet'}, !canEdit ? 'Tap a line or a customer to see what it is.' : wait ? 'Tap the customer without a sector, then + Customer in the sector.' : `${canSeeCustomers ? 'Tap a customer to move or remove them. ' : ''}Join a radio link to the input of a sector.`)];
}
function emptyTower(place) {
    return el('div', {class: 'nm-empty-page'}, el('h3', {}, 'Nothing on this tower yet'), el('p', {}, canEdit ? 'Add a sector for the customers it serves. To feed it, add a radio link to a POP or another tower.' : 'Someone with edit permission can add its sectors.'), canEdit && button('Add a radio link', () => startRadio(place), 'key'));
}
