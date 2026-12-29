// The card on the map: what something is, how full it is, and one main button.
const SIGNS = {cable: 'path', cut: 'cut', building: 'house', tower: 'waves', radio: 'waves'};
const badge = (kind, off = false) => el('span', {class: `nm-badge ${kind} ${off ? 'off' : ''}`}, SIGNS[kind] ? icon(SIGNS[kind]) : KINDS[kind]?.[1] ?? '');

/** Badge, name and what it is, with the three dots and the cross. */
const cardTitle = (kind, name, about, {menu = null, off = false, close = closeCard} = {}) => el('div', {class: 'nm-title'}, badge(kind, off), el('div', {}, el('h2', {}, name), about && el('p', {}, about)), menu && moreButton(name, menu), round('x', 'Close', close));

/** The three dots. "entries" gives rows of [icon, text, action, red]. */
function moreButton(name, entries) {
    const box = el('div', {class: 'nm-more'}), dots = round('more', `More for ${name}`, () => {
        if (box.querySelector('.nm-menu')) return closeMore();
        closeMore();
        dots.setAttribute('aria-expanded', 'true');
        box.append(el('div', {class: 'nm-menu'}, entries().filter(Boolean).map(([sign, text, run, red]) => el('button', {type: 'button', class: red ? 'red' : '', click: () => { closeMore(); run(); }}, icon(sign), text))));
        box.querySelector('.nm-menu button')?.focus();
    }, '', {'aria-haspopup': 'true', 'aria-expanded': 'false', 'data-key': 'more'});
    box.append(dots);
    return box;
}
function closeMore() { root.querySelectorAll('.nm-more .nm-menu').forEach(menu => { menu.previousElementSibling?.setAttribute('aria-expanded', 'false'); menu.remove(); }); }

const about = place => KINDS[place.kind][0] + (place.flat ? ` in flat ${place.flat} of ${placeOf(place.mounted_on_id).name}` : place.mounted_on_id && placeOf(place.mounted_on_id) ? ` ${seat(placeOf(place.mounted_on_id))}` : '') + (ui.network === Number(place.network_id) ? '' : `, ${networkName(Number(place.network_id))}`);

function openCard(card) {
    ui.card = card;
    ui.trace = null;
    ui.found = null;
    ui.form = null;
    closeMore();
    draw();
}
function closeCard() {
    ui.card = null;
    ui.trace = null;
    ui.found = null;
    ui.form = null;
    ui.mode = null;
    ui.cuts = null;
    draw();
}

/** Every core as a dot: filled when it is used. */
function strip(cable, placeId = null) {
    const used = new Set(Sockets.usedCores(graph, cable.id, placeId));
    return el('div', {class: 'nm-strip', role: 'img', 'aria-label': `${used.size} of ${cable.cores} cores used`}, Array.from({length: Number(cable.cores)}, (_, index) => used.has(index + 1) ? dot(index + 1) : el('i', {class: 'nm-dot open', colour: {'--ring': ringOf(index + 1)}})));
}
function fibreLine(cable, placeId = null) {
    const used = Sockets.usedCores(graph, cable.id, placeId).length, all = Number(cable.cores);
    return el('div', {class: 'nm-fibre'}, el('strong', {}, Sockets.cableName(graph, cable), el('span', {}, all === 1 ? used ? 'in use' : 'not joined' : used === all ? `all ${all} used` : `${used} of ${all} used`)), strip(cable, placeId));
}

function placeMenu(place) {
    const pole = place.mounted_on_id && placeOf(place.mounted_on_id);
    return () => [
        mayMove(place) && ['edit', 'Rename or edit', () => placeDialog(place)],
        noteEntry({place: Number(place.id)}),
        canMeasure(place) && ['find', 'Find a break from here', () => readingDialog({place: Number(place.id)})],
        mayMove(place) && !pole && graph.networks.length > 1 && ['move', 'Move to another network', () => moveDialog(place)],
        pole && ['path', `Show ${pole.name}`, () => { closePage(); openCard({place: Number(pole.id)}); }],
        ...mountedOn(place).filter(item => item.kind !== 'customer').map(item => ['path', `Show ${item.name}`, () => openCard({place: Number(item.id)})]),
        ui.network !== Number(place.network_id) && ['path', `Open ${networkName(Number(place.network_id))}`, () => { closePage(); openNetwork(Number(place.network_id)); }],
        mayMove(place) && ['bin', 'Delete', () => deletePlaceDialog(place), true],
    ];
}

function placeCard(place) {
    const id = Number(place.id), ends = Sockets.ending(graph, id), wide = ends.filter(cable => cable.kind !== 'drop').sort((a, b) => (Number(b.to_place_id) === id) - (Number(a.to_place_id) === id));
    const title = more => cardTitle(place.kind, place.name, about(place), {menu: placeMenu(place), ...more});
    if (place.kind === 'customer') return customerCard(place, title);
    if (place.kind === 'splitter') {
        const groups = Sockets.groups(graph, id), boxes = groups.filter(group => group.kind === 'splitter'), wait = groups.find(group => group.kind === 'wait');
        return [title(), el('div', {class: 'nm-facts'},
            boxes.map(group => [
                el('div', {class: 'nm-fibre'}, el('strong', {}, group.title, el('span', {}, group.note)), el('div', {class: 'nm-strip', role: 'img', 'aria-label': group.note}, group.rows.map(row => el('b', {class: row.state === 'free' ? '' : row.customer && !row.customer.active ? 'full off' : 'full', title: row.label}, row.number)))),
                group.top[0].state === 'free' ? el('div', {class: 'nm-alert'}, 'Nothing feeds this splitter yet.') : el('div', {class: 'nm-row'}, group.top[0].core && dot(group.top[0].core), el('span', {}, group.top[0].sub, quiet(' comes in'))),
            ]),
            !boxes.length && el('div', {class: 'nm-alert'}, 'There is no splitter in this box yet.'),
            wait && el('div', {class: 'nm-alert'}, `${listNames(wait.rows.map(row => row.label))} ${wait.rows.length === 1 ? 'is' : 'are'} not on a port.`), noteLine({place: id})),
        actions(button('Open ports', () => openPage(id), 'key'))];
    }
    if (place.kind === 'closure') return [title(), el('div', {class: 'nm-facts'}, el('div', {class: 'nm-quiet'}, `${plural(ends.length, 'fibre')} ${ends.length === 1 ? 'ends' : 'end'} here`), wide.map(cable => fibreLine(cable, id)), passingRows(place), noteLine({place: id})), actions(button('Open splices', () => openPage(id), 'key'))];
    if (place.kind === 'pop') {
        const devices = graph.devices.filter(device => Number(device.place_id) === id), pons = devices.filter(device => device.kind === 'olt').flatMap(device => Array.from({length: Number(device.ports)}, (_, index) => `d${device.id}.pon.${index + 1}`));
        const used = pons.filter(pon => Sockets.others(graph, id, pon).length).length, customers = pons.reduce((sum, pon) => sum + (Sockets.customersOn(graph, pon) ?? 0), 0);
        return [title(), el('div', {class: 'nm-facts'},
            devices.length ? el('div', {}, devices.map(device => el('div', {}, device.name, quiet(device.rack ? ` in ${device.rack}` : ' in no rack')))) : el('div', {class: 'nm-alert'}, 'No OLT, LIU or switch is written down yet.'),
            el('div', {class: 'nm-quiet'}, [`${plural(ends.filter(cable => !isRadio(cable)).length, 'fibre')} out`, ends.some(isRadio) && plural(ends.filter(isRadio).length, 'radio link'), `${plural(used, 'PON')} in use`, canSeeCustomers && plural(customers, 'customer')].filter(Boolean).join(', ')), noteLine({place: id})),
        actions(button('Open POP', () => openPage(id), 'key'))];
    }
    if (place.kind === 'tower') return towerCard(place, title);
    if (place.kind === 'building') return buildingCard(place, title);
    if (isHolder(place)) {
        const passing = graph.cables.filter(cable => waypointsOf(cable).some(item => Number(item.pole_id) === id)), key = `pass.${id}`, few = passing.length > 4 && !ui.open.has(key);
        return [title(), el('div', {class: 'nm-facts'}, el('div', {class: 'nm-quiet'}, `${plural(passing.length, 'fibre')} ${passing.length === 1 ? 'passes' : 'pass'} ${place.kind === 'pole' ? 'this pole' : 'through this chamber'}.`),
            (few ? passing.slice(0, 3) : passing).map(cable => el('div', {class: 'nm-row'}, el('span', {class: 'grow'}, Sockets.cableName(graph, cable), el('small', {class: 'nm-quiet'}, spareAt(cable, place) ? `${metresText(spareAt(cable, place))} of spare cable here` : 'No spare cable here')), canEdit && round('edit', `Spare cable of ${Sockets.cableName(graph, cable)}`, () => spareDialog(cable, place)))),
            few && button(`Show all ${passing.length}`, () => { ui.open.add(key); drawCard(); }, 'small'), noteLine({place: id})),
            canEdit && actions(button('Add closure', () => startMount('closure', place)), button('Add splitter box', () => startMount('splitter', place)))];
    }
    return [title(), el('div', {class: 'nm-facts'}, ends.map(cable => fibreLine(cable, id)), noteLine({place: id})), canEdit && actions(button('Continue this cable', () => startDrawing(place), 'key'))];
}
const spareAt = (cable, place) => Number(waypointsOf(cable).find(item => Number(item.pole_id) === Number(place.id))?.loop_metres ?? 0);
const actions = (...buttons) => el('div', {class: 'nm-big'}, buttons);

function customerCard(place, title) {
    const {account} = place, stop = graph.stops?.[place.id], drop = Sockets.ending(graph, place.id)[0], box = drop && placeOf(Number(drop.from_place_id) === Number(place.id) ? drop.to_place_id : drop.from_place_id);
    const port = box && Sockets.others(graph, box.id, `c${drop.id}.${drop.customer_core}`)[0], stopped = stop && placeOf(stop.at);
    return [title({off: !isActive(place)}), el('div', {class: 'nm-facts'},
        account ? el('div', {class: 'nm-row'}, el('span', {class: `nm-tag ${isActive(place) ? 'good' : ''}`}, STATUS[account.status_id] ?? 'Unknown'), account.expiry && quiet(`until ${readDate(account.expiry)}`)) : null,
        account && el('div', {class: 'nm-quiet'}, account.username),
        box && el('div', {}, `${box.name}${port ? `, ${Sockets.title(graph, port)}` : ''}`),
        stop && el('div', {class: 'nm-alert'}, stop.reason), noteLine({place: Number(place.id)})),
    !stop ? actions(button([icon('path'), 'Trace to POP'], () => traceCustomer(place), 'key'))
        : !drop ? canEdit && actions(button('Draw a cable', () => startDrawing(place), 'key'))
            : actions(HAS_PAGE.includes(stopped?.kind) && button(`Open ${stopped.name}`, () => openPage(Number(stopped.id)), 'key'), button([icon('path'), 'Show the path'], () => traceCustomer(place)))];
}
const readDate = text => { const date = new Date(String(text).replace(' ', 'T')); return Number.isNaN(date.getTime()) ? String(text) : date.toLocaleDateString('en-GB', {day: 'numeric', month: 'short', year: 'numeric'}); };

function cableMenu(cable) {
    return () => [
        canEdit && (isRadio(cable) ? ['edit', 'Rename', () => radioDialog(cable)] : ['edit', 'Edit cable', () => cableDialog(cable)]),
        noteEntry({cable: Number(cable.id)}),
        canEdit && !isRadio(cable) && ['path', 'Change the route', () => startRoute(cable)],
        ...NetworkView.cableNetworks(graph, cable).filter(id => id !== ui.network).map(id => ['path', `Open ${networkName(id)}`, () => openNetwork(id)]),
        canEdit && ['bin', 'Delete', () => deleteCableDialog(cable), true],
    ];
}
function cableCard(cable) {
    if (isRadio(cable)) return radioCard(cable);
    const ends = [cable.from_place_id, cable.to_place_id].map(placeOf), inside = NetworkView.cableNetworks(graph, cable);
    const carrying = Array.from({length: Number(cable.cores)}, (_, index) => index + 1).map(number => [number, Sockets.customersOn(graph, `c${cable.id}.${number}`)]).filter(([, count]) => count);
    return [cardTitle('cable', Sockets.cableName(graph, cable), `${CABLES[cable.kind]}, ${Math.round(cableMetres(cable))} m${Number(cable.underground) ? ', underground' : ''}`, {menu: cableMenu(cable)}),
        el('div', {class: 'nm-facts'},
            el('div', {}, ends[0]?.name ?? 'Unknown', quiet(' to '), ends[1]?.name ?? 'Unknown'),
            inside.length > 1 && el('div', {class: 'nm-alert'}, `Runs between ${listNames(inside.map(networkName))}. It is one cable, shown in both.`),
            fibreLine(cable),
            carrying.slice(0, 5).map(([number, count]) => el('div', {class: 'nm-row'}, dot(number), el('span', {}, NetworkView.core(number, cable.cores).label, quiet(` ${plural(count, 'customer')}`)))),
            carrying.length > 5 && el('div', {class: 'nm-quiet'}, `and ${carrying.length - 5} more cores with customers`), noteLine({cable: Number(cable.id)})),
        canSeeCustomers && actions(button([icon('cut'), 'Test a cut here'], () => testCut(cable)))];
}

let shownCard = '';
function drawCard() {
    drawSay();
    const {card, form} = ui, place = card?.place && placeOf(card.place), cable = card?.cable && cableOf(card.cable);
    const [key, content] = form ? ['form', [form.box]] : ui.cuts?.cables.length ? ['cut', cutCard()] : ui.trace ? ['trace', traceCard()] : ui.found ? ['found', foundCard()] : ui.mode ? ['', null] : place ? [`p${card.place}`, placeCard(place)] : cable ? [`k${card.cable}`, cableCard(cable)] : ['', null];
    cardBox.hidden = !content;
    cardBox.classList.toggle('low', ['draw', 'route'].includes(ui.mode?.type));
    // A form that is already shown stays as it is, with the keyboard in it.
    if (form && cardBox.firstChild === form.box) return;
    const top = shownCard === key ? cardBox.scrollTop : 0;
    refill(cardBox, content ?? []);
    cardBox.scrollTop = top;
    shownCard = key;
}
