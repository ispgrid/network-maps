// The page of a closure, a splitter box or a POP. Both ends of every joint are in view: tap one, then the other.
const revisionOf = placeId => Number(placeOf(placeId).revision);

/** The address gets "#place-12", so the back button of the phone closes the page and the map is as it was. */
function openPage(id) {
    const place = placeOf(id);
    if (!place || !HAS_PAGE.includes(place.kind)) return;
    clearMode();
    ui.cuts = null;
    ui.trace = null;
    ui.found = null;
    ui.sel = null;
    ui.ask = false;
    ui.card = {place: Number(id)};
    ui.tab = 'work';
    ui.memo = null;
    if (ui.page === null) window.history.pushState({networkMaps: Number(id)}, '', `#place-${Number(id)}`);
    ui.page = Number(id);
    draw();
    pageBox.querySelector('.nm-scroll').scrollTop = 0;
    pageBox.querySelector('[data-key=back]').focus({preventScroll: true});
}
const pageInAddress = () => Number(window.location.hash.match(/^#place-(\d+)$/)?.[1] ?? 0);
function closePage() {
    ui.page = null;
    ui.sel = null;
    ui.ask = false;
    if (pageInAddress()) window.history.state?.networkMaps ? window.history.back() : window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
}
function goBack() { closePage(); draw(); }
/** The person used the back or forward button. */
function followAddress() {
    const id = pageInAddress();
    if (!graph || id === (ui.page ?? 0)) return;
    ui.tab = 'work';
    ui.memo = null;
    if (id && placeOf(id)) { ui.page = id; ui.card = {place: id}; } else ui.page = null;
    ui.sel = null;
    ui.ask = false;
    closeDialog();
    draw();
}

const TABS = {closure: 'Splices', splitter: 'Ports', pop: 'Connections', building: 'Floors', tower: 'Sectors'};
function showTab(tab) { ui.tab = tab; ui.sel = null; ui.ask = false; drawPage(); }
/** The notes stay as they are while the page is drawn again, so typed text is kept. */
function pageNotes(place) {
    if (ui.memo?.place !== Number(place.id) || !canEdit) ui.memo = {place: Number(place.id), box: notesBox({place: Number(place.id)})};
    ui.memo.box.follow();
    return ui.memo.box;
}

const samePair = (pair, a, b) => !!pair && ((pair[0] === a && pair[1] === b) || (pair[0] === b && pair[1] === a));
/** Whether a socket is chosen, or fits what is chosen. */
function lookOf(id) {
    const {sel, page} = ui;
    if (!sel) return '';
    if (sel.id === id || sel.move === id || sel.pair?.includes(id)) return 'sel';
    if (sel.move?.[0] === 'c') return id.endsWith('.air') && !Sockets.others(graph, page, sel.move).includes(id) ? 'can' : '';
    if (sel.move) return Sockets.parse(id).id === Sockets.parse(sel.move).id && id[0] === 's' && !id.endsWith('.in') ? 'can' : '';
    return sel.id && canEdit && Sockets.canJoin(graph, page, sel.id, id) ? 'can' : '';
}
function socketButton(row, mark, look = '') {
    return el('button', {type: 'button', class: `nm-sock ${look} ${row.state} ${lookOf(row.id)}`, 'data-key': row.id, click: () => tapSocket(row.id)}, mark, el('span', {}, row.label, row.sub && el('small', {}, row.sub)));
}
const numbered = text => el('b', {class: 'nm-n'}, text);
function portRow(row) {
    const {customer} = row;
    return socketButton({...row, sub: customer && !customer.active ? STATUS[customer.account?.status_id] ?? 'Unknown' : ''}, [numbered(row.number), customer && el('i', {class: `nm-live ${customer.active ? '' : 'off'}`})], 'port');
}

function groupBox(group) {
    const place = ui.page, open = ui.open.has(`${place}.${group.key}`), chosen = [ui.sel?.id, ui.sel?.move, ...(ui.sel?.pair ?? [])], {rows, hidden} = Sockets.short(group, open, chosen), least = Sockets.short(group, false, chosen).hidden;
    const row = item => group.kind === 'splitter' ? portRow(item) : socketButton(item, item.core ? dot(item.core) : ['links', 'wait'].includes(group.kind) ? icon('waves') : null);
    const top = item => socketButton({...item, sub: item.sub || (item.state === 'free' && group.kind === 'splitter' ? 'Nothing comes in yet' : '')}, ['splitter', 'sector'].includes(group.kind) ? [numbered('In'), item.core && dot(item.core)] : null, 'top');
    const more = least > 0 && el('button', {type: 'button', class: 'nm-more-rows', 'data-key': `more-${group.key}`, 'aria-expanded': String(open), click: () => { const key = `${place}.${group.key}`; if (open) ui.open.delete(key); else ui.open.add(key); drawPage(); }}, open ? 'Show fewer' : `Show all ${group.rows.length} ${{cable: 'cores', olt: 'PONs'}[group.kind] ?? 'ports'}`);
    return el('section', {class: `nm-group ${group.kind}`, 'data-group': group.key}, el('header', {}, el('div', {}, el('h3', {}, group.title), group.note && el('p', {}, group.note)), groupTools(group)), group.top.map(top), el('div', {class: ['splitter', 'sector'].includes(group.kind) ? 'nm-ports' : ''}, group.kind === 'sector' ? sectorRows(group) : rows.map(row), more));
}
function groupTools(group) {
    if (!canEdit) return null;
    const place = ui.page;
    if (group.kind === 'splitter') return group.empty && round('bin', `Remove ${group.title}`, () => change('Splitter removed', () => send('removeSplitter', place, group.item, revisionOf(place)), () => send('addSplitter', place, Number(group.title.match(/1:(\d+)/)[1]), revisionOf(place))), 'red');
    if (['liu', 'olt', 'switch', 'sector'].includes(group.kind)) {
        const device = byId(graph.devices, group.item);
        return [round('edit', `Edit ${device.name}`, () => group.kind === 'sector' ? sectorDialog(place, device) : deviceDialog(place, device)), group.empty && (!isPhone() || group.kind === 'sector') && round('bin', `Remove ${device.name}`, () => removeDevice(place, device), 'red')];
    }
    if (group.kind !== 'cable' || group.column !== 1) return null;
    // The cable that comes in stands at the left. Same numbers can be joined in one go.
    const first = Sockets.groups(graph, place).find(other => other.kind === 'cable' && other.column === 0), numbers = first ? Sockets.matching(graph, place, first.item, group.item) : [];
    if (!numbers.length) return null;
    return button(`Join ${numbers.length} matching`, () => change(result => `${plural(Number(result.added), 'core')} joined by number`, () => send('matchCores', place, first.item, group.item, revisionOf(place)), result => send('disconnect', place, result.pairs, revisionOf(place))), 'small');
}

function tapSocket(id) {
    const {sel, page} = ui, used = Sockets.others(graph, page, id), free = Sockets.free(graph, page, id), name = socket => upper(Sockets.title(graph, socket));
    ui.ask = false;
    if (sel?.id === id || sel?.move === id) return choose(null);
    if (sel?.move?.[0] === 'c') return lookOf(id) === 'can' ? moveCustomer(sel.move, id) : toast('Tap + Customer in another sector.');
    if (sel?.move) return lookOf(id) === 'can' ? movePort(sel.move, id) : toast('Tap a port of the same splitter.');
    if (sel?.id && canEdit) {
        if (Sockets.canJoin(graph, page, sel.id, id)) return joinSockets(sel.id, id);
        if (free) return toast(`${name(sel.id)} cannot be joined to that.`);
    }
    if (!used.length || free || feedsMore(id)) return choose({id});
    // A port of an LIU has a fibre and a patch cord. Tapping it again shows the other one.
    const shown = used.findIndex(other => samePair(sel?.pair, id, other));
    if (shown === used.length - 1 && shown >= 0) return choose(used.length === 1 ? null : {pair: [id, used[0]]});
    choose({pair: [id, used[shown + 1]]});
}
function choose(sel) { ui.sel = sel; ui.ask = false; drawPage(); }

function joinSockets(a, b) {
    const place = ui.page;
    // After the fibre is on a port of an LIU, its patch cord is next.
    const next = [a, b].find(id => Sockets.others(graph, place, id).length === 0 && byId(graph.devices, Sockets.parse(id).id)?.kind === 'liu' && id[0] === 'd');
    return change(`${upper(Sockets.title(graph, a))} joined to ${Sockets.title(graph, b)}`, () => send('connect', place, [[a, b]], revisionOf(place)), () => send('disconnect', place, [[a, b]], revisionOf(place)),
        {after: () => { if (next && ui.page === place && Sockets.free(graph, place, next)) ui.sel = {id: next}; }});
}
function movePort(from, to) {
    const place = ui.page, [who, other] = [from, to].map(port => Sockets.others(graph, place, port)[0]), title = socket => upper(Sockets.title(graph, socket)), swap = () => send('swapPorts', place, from, to, revisionOf(place));
    return change(other ? `${title(who)} and ${Sockets.title(graph, other)} swapped` : `${title(who)} is now on ${Sockets.title(graph, to)}`, swap, () => send('swapPorts', place, to, from, revisionOf(place)));
}
function removeJoint(pair) {
    const place = ui.page;
    return change('Joint removed', () => send('disconnect', place, [pair], revisionOf(place)), () => send('connect', place, [pair], revisionOf(place)));
}

/** The line at the bottom: what is chosen, and what can be done with it. */
function pageBar(place, groups) {
    const {sel, page} = ui, box = place.kind === 'splitter', title = id => Sockets.title(graph, id), waiting = groups.some(group => group.kind === 'wait'), cancel = button('Cancel', () => choose(null));
    const mark = id => id[0] !== 'c' ? null : isRadio(cableOf(Sockets.parse(id).id)) ? icon('waves') : dot(Sockets.parse(id).number), own = place.kind === 'tower' && towerBar(place, groups);
    if (own) return own;
    if (sel?.move) return ['on', el('div', {}, `Tap the port to move ${title(Sockets.others(graph, page, sel.move)[0])} to.`, quiet('A used port swaps the two.')), cancel];
    if (sel?.id) {
        const {type, name, number} = Sockets.parse(sel.id), port = type === 's' && number;
        if (!Sockets.free(graph, page, sel.id)) return ['', el('div', {}, mark(sel.id), ` ${upper(title(sel.id))} is in use. `, !canSeeCustomers && quiet('You may not see which customer it is.')), round('x', 'Close', () => choose(null))];
        if (!canEdit) return ['', el('div', {}, mark(sel.id), ` ${upper(title(sel.id))} is free.`), round('x', 'Close', () => choose(null))];
        const link = type === 'c' && isRadio(cableOf(Sockets.parse(sel.id).id)), drop = box && port && canSeeCustomers && !waiting, noSwitch = place.kind === 'pop' && (name === 'in' && type === 'd' || link) && !groups.some(group => group.kind === 'switch');
        return ['on', el('div', {}, mark(sel.id), ` ${upper(title(sel.id))}. `, quiet(noSwitch ? 'Add a switch first, with the Equipment button.' : drop ? 'Now tap what it connects to, or draw a drop cable from it.' : link ? 'Now tap a port of a switch.' : 'Now tap what it connects to.')),
            name === 'in' && type === 'd' && place.kind === 'pop' && button('VLANs', () => vlanDialog(page, sel.id)), drop && button('Draw a drop', () => startDrawing(place, sel.id), 'key'), cancel];
    }
    if (sel?.pair) {
        const [a, b] = sel.pair, wire = Sockets.wires(graph, page).find(item => samePair(sel.pair, item.a, item.b)), count = wire?.customers ?? 0, input = place.kind === 'pop' && sel.pair.find(id => /^d\d+\.in\./.test(id));
        const port = sel.pair.find(id => /^s\d+\.\d/.test(id)), drop = sel.pair.find(id => id[0] === 'c' && (cableOf(Sockets.parse(id).id)?.kind === 'drop' || isLine(cableOf(Sockets.parse(id).id))));
        const who = count === 1 && drop ? title(drop) : plural(count, 'customer');
        if (ui.ask) return ['bad', el('div', {}, !count ? 'Remove this joint?' : input ? `${who} ${count === 1 ? 'is' : 'are'} behind this link.` : `${who} will lose the path to the POP.`), button('Keep', () => choose(sel)), button('Remove', () => removeJoint(sel.pair), 'red')];
        const list = input && Sockets.vlans(byId(graph.devices, Sockets.parse(input).id), Sockets.parse(input).number);
        return ['', el('div', {}, port && drop ? `${upper(title(port))}: ${title(drop)}` : [upper(title(a)), quiet(' joined to '), title(b)], input ? el('small', {}, list ? `VLAN ${list}` : 'No VLAN written down') : count > 0 && !(port && drop) && el('small', {}, `Carries ${who}`)),
            canEdit && [input && button('VLANs', () => vlanDialog(page, input)), port && button([icon('move'), 'Move'], () => choose({move: port})), round('bin', 'Remove this joint', () => { ui.ask = true; drawPage(); }, 'red')], round('x', 'Close', () => choose(null))];
    }
    const hint = !canEdit ? 'Tap a line or a port to see what it is.' : box ? waiting ? 'Tap the customer without a port, then a free port.' : canSeeCustomers ? 'Tap a customer to move or remove them. Tap a free port to connect one.' : 'Tap a port to see, move or connect it.'
        : place.kind === 'pop' ? 'Join a core to an LIU port, then to a PON. Join a switch port to an OLT input.' : 'Tap a free core, then the core to join it to. Tap a line to see it or remove it.';
    return ['', el('div', {class: 'nm-quiet'}, hint)];
}

/** What to say while there is nothing to join yet. */
function emptyPage(place, groups) {
    const cables = groups.filter(group => group.kind === 'cable'), draws = canEdit && button('Draw a cable from here', () => startDrawing(place), 'key');
    if (place.kind === 'closure' && groups.length < 2) return el('div', {class: 'nm-empty-page'}, el('h3', {}, cables.length ? 'Only one fibre ends here' : 'No fibre ends here yet'), el('p', {}, cables.length ? `${cables[0].title} stops at this closure. Draw a second cable to join them, or add a splitter.` : 'Draw a cable to this closure, or cut it into one that passes.'), passingRows(place), draws);
    if (place.kind === 'tower' && !groups.length) return emptyTower(place);
    if (place.kind === 'pop' && !groups.length) return el('div', {class: 'nm-empty-page'}, el('h3', {}, 'Nothing in this POP yet'), el('p', {}, 'Write down its OLT, LIU and switch with the Equipment button, and draw the cables that leave it.'), draws);
    if (place.kind === 'splitter' && !groups.some(group => group.kind === 'splitter')) return el('div', {class: 'nm-empty-page'}, el('h3', {}, 'No splitter in this box yet'), el('p', {}, canEdit ? 'Add one with the Splitter button to give customers a port.' : 'Someone with edit permission can add one.'));
    return null;
}

function drawPage() {
    const place = ui.page && placeOf(ui.page);
    pageBox.hidden = !place;
    root.classList.toggle('nm-paged', !!place);
    if (!place) return pageBox.replaceChildren();
    const same = Number(pageBox.dataset.place) === ui.page, top = same ? pageBox.querySelector('.nm-scroll')?.scrollTop ?? 0 : 0, house = place.kind === 'building', groups = house ? [] : Sockets.groups(graph, ui.page), empty = emptyPage(place, groups);
    // On a phone the switch stands under the OLT, so three columns fit.
    const columns = [0, 1, 2, 3].map(number => groups.filter(group => (isPhone() ? Math.min(group.column, 2) : group.column) === number)).filter((list, number) => list.length || (place.kind !== 'pop' && number < 2));
    const [tone, ...bar] = house ? buildingBar(place) : pageBar(place, groups), add = place.kind === 'pop' ? ['Equipment', () => deviceDialog(ui.page)] : place.kind === 'tower' ? ['Sector', () => sectorDialog(ui.page)] : ['Splitter', () => splitterDialog(ui.page)];
    const marked = !!place.notes || photosOf({place: Number(place.id)}).length > 0;
    pageBox.dataset.place = ui.page;
    refill(pageBox,
        el('div', {class: 'nm-title'}, round('back', 'Back to the map', goBack, '', {'data-key': 'back'}), badge(place.kind), el('div', {}, el('h2', {}, place.name), el('p', {}, about(place))), house ? mayMove(place) && button('Change size', () => sizeDialog(place), 'small', {'data-key': 'add'}) : canEdit && button([icon('plus'), add[0]], add[1], 'small', {'data-key': 'add'}), moreButton(place.name, placeMenu(place))),
        el('div', {class: 'nm-tabs', role: 'tablist'}, [['work', TABS[place.kind]], ['notes', 'Notes and photos']].map(([tab, text]) => el('button', {type: 'button', role: 'tab', 'aria-selected': String(ui.tab === tab), 'data-key': `tab-${tab}`, click: () => showTab(tab)}, text, tab === 'notes' && marked && el('i', {class: 'nm-has', title: 'There is something here'})))),
        ui.tab === 'notes' ? el('div', {class: 'nm-scroll'}, pageNotes(place)) : house ? el('div', {class: 'nm-scroll'}, buildingBoard(place)) : el('div', {class: 'nm-scroll'}, empty, groups.length > 0 && !(empty && place.kind === 'closure') && el('div', {class: `nm-board c${columns.length} ${place.kind} ${ui.sel?.id || ui.sel?.move ? 'picking' : ''}`}, svgLayer(), columns.map(list => el('div', {class: 'nm-col'}, list.map(groupBox))))),
        ui.tab === 'work' && el('div', {class: `nm-bar ${tone}`, 'aria-live': 'polite'}, bar));
    pageBox.querySelector('.nm-scroll').scrollTop = top;
    drawWires();
}
function svgLayer() { const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg'); svg.setAttribute('class', 'nm-wires'); return svg; }

/** The lines between joined ends, in the colour of the core. A thumb can hit them. */
function drawWires() {
    const board = pageBox.querySelector('.nm-board'), svg = board?.querySelector('.nm-wires');
    if (!svg) return;
    const box = board.getBoundingClientRect(), spot = id => board.querySelector(`[data-key="${CSS.escape(id)}"]`)?.getBoundingClientRect();
    const line = (d, look) => { const path = document.createElementNS('http://www.w3.org/2000/svg', 'path'); path.setAttribute('d', d); Object.entries(look).forEach(([key, value]) => path.setAttribute(key, value)); return path; };
    svg.replaceChildren(...Sockets.wires(graph, ui.page).filter(wire => !wire.a.endsWith('.air') && !wire.b.endsWith('.air')).flatMap(wire => {
        let [a, b] = [spot(wire.a), spot(wire.b)];
        if (!a || !b) return [];
        if (a.left > b.left + 5) [a, b] = [b, a];
        const same = Math.abs(a.left - b.left) < 20, y1 = a.top + a.height / 2 - box.top, y2 = b.top + b.height / 2 - box.top, x1 = a.right - box.left, x2 = (same ? b.right : b.left) - box.left, half = (x2 - x1) / 2, bend = Math.min(5, Math.abs(y2 - y1) / 2) * Math.sign(y2 - y1);
        const d = same ? `M${x1} ${y1}h4q5 0 5 ${bend}V${y2 - bend}q0 ${bend} -5 ${bend}h-4` : `M${x1} ${y1}C${x1 + half} ${y1} ${x2 - half} ${y2} ${x2} ${y2}`, chosen = samePair(ui.sel?.pair, wire.a, wire.b);
        const group = document.createElementNS('http://www.w3.org/2000/svg', 'g'), hit = line(d, {class: 'hit'});
        if (ui.sel && !chosen) group.setAttribute('opacity', '.3');
        hit.addEventListener('click', () => choose(chosen ? null : {pair: [wire.a, wire.b]}));
        group.append(line(d, {class: chosen ? 'edge on' : 'edge'}), line(d, {class: 'core', style: `stroke:${wire.core ? NetworkView.core(wire.core, 1).hex : 'var(--nm-muted)'}`}), hit);
        return [group];
    }));
}
