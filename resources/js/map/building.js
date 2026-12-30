// Apartment buildings: one pin on the map, with floors and flats on its own page.
const sizeOf = building => JSON.parse(building.attributes ?? '{}');
const isInside = place => placeOf(place.mounted_on_id)?.kind === 'building';
const residentsOf = building => mountedOn(building).filter(place => place.kind === 'customer');
/** Boxes, closures and loose ends in a building. */
const equipmentIn = building => mountedOn(building).filter(place => place.kind !== 'customer');
const flatName = place => `Flat ${place.flat}, ${placeOf(place.mounted_on_id).name}`;
const isTaken = (building, flat) => graph.taken_flats.includes(`${building.id}.${flat}`);
/** A change to a building is a change for the customers in it, also those that this person may not see. */
const mayMove = place => canEdit && (canSeeCustomers || !graph.taken_flats.some(flat => flat.startsWith(`${place.id}.`)));

function equipmentNote(place) {
    const splitters = Sockets.groups(graph, place.id).filter(group => group.kind === 'splitter');
    return splitters.length ? splitters.map(group => group.note).join(', ') : place.kind === 'splitter' ? 'No splitter yet' : KINDS[place.kind][0];
}
function buildingCard(place, title) {
    const {floors, flats} = sizeOf(place);
    return [title(), el('div', {class: 'nm-facts'},
        el('div', {class: 'nm-quiet'}, [plural(floors, 'floor'), `${plural(flats, 'flat')} on each`, canSeeCustomers && plural(residentsOf(place).length, 'customer')].filter(Boolean).join(', ')),
        equipmentIn(place).map(item => el('div', {}, item.name, quiet(` ${equipmentNote(item)}`))), noteLine({place: Number(place.id)})),
    actions(button('Open building', () => openPage(Number(place.id)), 'key'))];
}

function flatTile(building, floor, number, residents) {
    const flat = `${floor}${String(number).padStart(2, '0')}`, customer = residents.get(flat), taken = !!customer || isTaken(building, flat);
    return el('button', {type: 'button', class: `nm-sock port ${taken ? 'used' : 'free'} ${ui.sel?.flat === flat ? 'sel' : ''}`, 'data-key': `flat-${flat}`, click: () => choose(ui.sel?.flat === flat ? null : {flat, floor})},
        numbered(flat), customer && el('i', {class: `nm-live ${isActive(customer) ? '' : 'off'}`}), el('span', {}, customer ? customer.name : taken ? 'In use' : 'Free', customer && graph.stops?.[customer.id] && el('small', {}, 'No path yet')));
}
function buildingBoard(place) {
    const {floors, flats} = sizeOf(place), residents = new Map(residentsOf(place).map(customer => [customer.flat, customer])), equipment = equipmentIn(place);
    const on = floor => equipment.filter(item => Number(item.floor ?? 0) === floor).map(item => el('button', {type: 'button', class: 'nm-sock', click: () => HAS_PAGE.includes(item.kind) ? openPage(Number(item.id)) : (closePage(), openCard({place: Number(item.id)}))}, badge(item.kind), el('span', {}, item.name, el('small', {}, equipmentNote(item)))));
    const row = (title, ...tiles) => el('section', {class: 'nm-floor'}, el('h3', {}, title), el('div', {class: 'nm-flats'}, tiles));
    return el('div', {class: 'nm-house'}, Array.from({length: floors}, (_, index) => floors - index).map(floor => row(`Floor ${floor}`, on(floor), Array.from({length: flats}, (_, index) => flatTile(place, floor, index + 1, residents)))),
        row('Ground', on(0), canEdit && button([icon('plus'), 'Splitter box'], () => { closePage(); startMount('splitter', place); }), !canEdit && !on(0).length && quiet('Nothing here.')));
}
function buildingBar(place) {
    const {sel} = ui, close = round('x', 'Close', () => choose(null));
    if (!sel?.flat) return ['', el('div', {class: 'nm-quiet'}, canSeeCustomers ? canEdit ? 'Tap a flat to trace its customer, or to add one.' : 'Tap a flat to trace its customer.' : 'Tap a flat to see if it is in use.')];
    const customer = residentsOf(place).find(item => item.flat === sel.flat);
    if (customer) return ['', el('div', {}, `Flat ${sel.flat}: ${customer.name}`), button('Details', () => { closePage(); openCard({place: Number(customer.id)}); }), !graph.stops?.[customer.id] && button([icon('path'), 'Trace'], () => traceCustomer(customer), 'key'), close];
    if (isTaken(place, sel.flat)) return ['', el('div', {}, `Flat ${sel.flat} is in use. `, quiet('You may not see which customer it is.')), close];
    return [canEdit && canSeeCustomers ? 'on' : '', el('div', {}, `Flat ${sel.flat} is free.`), canEdit && canSeeCustomers && button('Add customer', () => flatDialog(place, sel), 'key'), close];
}

function sizeDialog(building) {
    const before = sizeOf(building), id = Number(building.id), floors = countField('Floors', before.floors, 60), flats = countField('Flats on each floor', before.flats, 20), save = size => send('resizeBuilding', id, Number(size.floors), Number(size.flats), Number(placeOf(id).revision));
    formDialog(`Size of ${building.name}`, [floors.box, flats.box], 'Save', alert => change('Size saved', () => save({floors: floors.input.value, flats: flats.input.value}), () => save(before), {alert}));
}
const countField = (label, value, max, min = 1) => field(label, value, {type: 'number', inputmode: 'numeric', min, max, step: 1, required: true});

/** Finds the customer for a flat. Those who are on the map without a cable are offered first. */
function flatDialog(building, {flat, floor}) {
    const waiting = graph.places.filter(place => place.kind === 'customer' && !Sockets.ending(graph, place.id).length).slice(0, 6), alert = alertBox();
    const query = field('Name or username', '', {type: 'search', required: true, minlength: 2}), found = el('div', {class: 'nm-list', 'aria-live': 'polite'});
    const row = (id, name, username) => button(el('span', {}, name, el('small', {}, username)), async () => { if (await addToFlat(building, floor, flat, {id, name}, alert)) closeDialog(); });
    if (waiting.length) found.append(el('p', {class: 'nm-quiet'}, 'On the map without a cable'), ...waiting.map(place => row(Number(place.account_id), place.name, place.account?.username ?? '')));
    dialog(`Flat ${flat}`, el('form', {submit: event => {
        event.preventDefault();
        return attempt(async () => {
            const matches = await $wire.findCustomers(query.input.value);
            found.replaceChildren(...(matches.length ? matches.map(customer => row(Number(customer.id), customer.name, customer.username)) : [el('p', {class: 'nm-quiet'}, 'No customer has this name.')]));
        }, alert);
    }}, query.box, alert, button('Search', null, 'wide', {type: 'submit'}), found));
}
function addToFlat(building, floor, flat, customer, alert) {
    const before = graph.places.find(place => Number(place.account_id) === customer.id);
    const undo = async added => {
        await send('deleteCable', added.cable, Number(cableOf(added.cable).revision));
        await reload();
        const {revision} = placeOf(added.place);
        if (!before) return send('deletePlace', added.place, Number(revision));
        const {kind, name, latitude, longitude, account_id, mounted_on_id, floor, flat} = before, back = await send('savePlace', {kind, name, latitude, longitude, account_id, mounted_on_id, floor, flat}, added.place, Number(revision));
        if (!mounted_on_id && Number(back.network_id) !== Number(before.network_id)) await send('movePlace', added.place, Number(before.network_id), Number(back.revision));
    };
    return change(added => `${customer.name} is in flat ${flat}, on port ${Sockets.parse(added.socket).number}`, () => send('addCustomer', Number(building.id), floor, flat, customer.id, Number(placeOf(building.id).revision)), undo, {alert});
}
