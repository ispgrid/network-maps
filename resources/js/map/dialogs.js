// Small windows for things that need a few answers first.
function dialog(title, ...body) {
    dialogBox.replaceChildren(el('div', {class: 'nm-row'}, el('h2', {class: 'grow'}, title), round('x', 'Close', () => dialogBox.close())), ...body.flat().filter(Boolean));
    if (!dialogBox.open) dialogBox.showModal();
}
const closeDialog = () => dialogBox.close();
/** A dialog with one main button. "run" gets the place for a refusal, and the dialog closes when it returns true. */
function formDialog(title, fields, label, run, {danger = false} = {}) {
    const alert = alertBox();
    dialog(title, el('form', {submit: async event => { event.preventDefault(); if (await run(alert)) closeDialog(); }}, fields, alert, button(label, null, `wide ${danger ? 'red' : 'key'}`, {type: 'submit'})));
    dialogBox.querySelector('form input:not([type=hidden])')?.focus();
}

function addDialog() {
    const tile = (kind, text, run) => el('button', {type: 'button', click: () => { closeDialog(); run(); }}, badge(kind), el('small', {}, text));
    dialog('Add to the map', el('div', {class: 'nm-tiles'}, ['pole', 'chamber', 'closure', 'splitter', 'pop', 'tower', 'building'].map(kind => tile(kind, KINDS[kind][0], () => startPlace(kind))), canSeeCustomers && tile('customer', 'Customer', customerDialog), tile('cable', 'Cable', () => startDrawing()), tile('radio', 'Radio link', () => startRadio())));
}

/** Finds the account that is to be put on the map. */
function customerDialog() {
    const query = field('Name or username', '', {type: 'search', required: true, minlength: 2}), found = el('div', {class: 'nm-list', 'aria-live': 'polite'});
    const choose = customer => async () => {
        if (await attempt(async () => { startPlace('customer', await $wire.customer(Number(customer.id))); }, dialogBox.querySelector('.nm-alert'))) closeDialog();
    };
    formDialog('Find the customer', [query.box, found], 'Search', async alert => {
        await attempt(async () => {
            const matches = await $wire.findCustomers(query.input.value);
            found.replaceChildren(...(matches.length ? matches.map(customer => button(el('span', {}, customer.name, el('small', {}, customer.username)), choose(customer))) : [el('p', {class: 'nm-quiet'}, 'No customer has this name.')]));
        }, alert);
        return false;
    });
}

function placeDialog(place) {
    const customer = place.kind === 'customer', name = field('Name', place.name, {maxlength: 120, required: true}), latitude = field('Latitude', place.latitude, {inputmode: 'decimal'}), longitude = field('Longitude', place.longitude, {inputmode: 'decimal'}), mounted = place.mounted_on_id, floor = isInside(place) && !customer ? countField('Floor (0 is the ground)', place.floor ?? 0, sizeOf(placeOf(mounted)).floors, 0) : null;
    formDialog(`Edit ${lower(KINDS[place.kind][0])}`, [customer ? el('p', {class: 'nm-quiet'}, `${place.name}. The name comes from the customer's account.`) : name.box, floor?.box,
        mounted ? el('p', {class: 'nm-quiet'}, `It is where ${placeOf(mounted)?.name ?? 'its pole'} is.`) : el('details', {class: 'nm-details', open: customer}, el('summary', {}, 'Position'), latitude.box, longitude.box)], 'Save',
    alert => change('Saved', () => send('savePlace', {kind: place.kind, name: customer ? place.name : name.input.value, latitude: latitude.input.value, longitude: longitude.input.value, account_id: place.account_id, mounted_on_id: mounted, ...(floor ? {floor: Number(floor.input.value)} : {})}, Number(place.id), Number(place.revision)), null, {alert}));
}
function moveDialog(place) {
    const others = sortedNetworks().filter(network => Number(network.id) !== Number(place.network_id)), network = chooser('Network', others.map(item => [item.id, item.name]), others[0].id);
    formDialog(`Move ${place.name}`, [network.box, el('p', {class: 'nm-quiet'}, mountedOn(place).length || place.kind === 'building' ? `What is ${place.kind === 'pole' ? 'mounted on' : 'in'} it moves too. Cables stay connected.` : 'Its cables stay connected.')], 'Move',
        alert => { const before = Number(place.network_id), id = Number(place.id); return change(() => `${place.name} moved to ${networkName(Number(placeOf(id).network_id))}`, () => send('movePlace', id, Number(network.input.value), Number(place.revision)), () => send('movePlace', id, before, Number(placeOf(id).revision)), {alert}); });
}
/** Customers whose path goes through a closure or splitter box. Each comes in over one fibre and leaves over another. */
function customersThrough(place) {
    if (!canSeeCustomers || !['closure', 'splitter'].includes(place.kind)) return 0;
    return Math.round(Sockets.ending(graph, place.id).reduce((sum, cable) => sum + (Sockets.customersOn(graph, `k${cable.id}`) ?? 0), 0) / 2);
}
function deletePlaceDialog(place) {
    const lost = customersThrough(place);
    const ends = Sockets.ending(graph, place.id).length, inside = graph.connections.filter(item => Number(item.place_id) === Number(place.id)).length, devices = graph.devices.filter(item => Number(item.place_id) === Number(place.id)).length;
    formDialog(`Delete ${place.name}?`, [lost > 0 && el('p', {class: 'nm-alert bad'}, `${plural(lost, 'customer')} will lose the path to the POP.`), el('p', {class: 'nm-quiet'}, [ends && ['closure', 'splitter'].includes(place.kind) ? `${plural(ends, 'fibre')} will stay on the map with a loose end.` : '', inside || devices ? 'Everything that is written down inside it goes too.' : '', place.notes || photosOf({place: place.id}).length ? 'Its note and photos go too.' : '', 'This cannot be undone.'].filter(Boolean).join(' '))], 'Delete',
        alert => change(`${place.name} deleted`, () => send('deletePlace', Number(place.id), Number(place.revision)), null, {alert}), {danger: true});
}

function cableDialog(cable) {
    const name = field('Name', cable.name, {maxlength: 120}), kind = choices('Type', Object.entries(CABLES), cable.kind), metres = {type: 'number', min: 0, step: '0.01'}, cores = field('Number of cores', cable.cores, {type: 'number', min: 1, max: 288, required: true});
    const slack = field('Extra slack, metres', cable.slack_metres, metres), under = tick('Underground', cable.underground), from = field(`Loop at ${placeOf(cable.from_place_id)?.name}, metres`, cable.loop_from_metres, metres), to = field(`Loop at ${placeOf(cable.to_place_id)?.name}, metres`, cable.loop_to_metres, metres);
    formDialog('Edit cable', [name.box, kind.box, cores.box, under.box, el('details', {class: 'nm-details'}, el('summary', {}, 'Loops and slack'), from.box, to.box, slack.box)], 'Save',
        alert => change('Cable saved', () => send('saveCable', {name: name.input.value, kind: kind.value, from_place_id: Number(cable.from_place_id), to_place_id: Number(cable.to_place_id), cores: Number(cores.input.value), underground: under.input.checked, slack_metres: slack.input.value || 0, loop_from_metres: from.input.value || 0, loop_to_metres: to.input.value || 0}, Number(cable.id), Number(cable.revision)), null, {alert}));
}
function spareDialog(cable, place) {
    const before = spareAt(cable, place), metres = field('Spare cable coiled here, metres', before || '', {type: 'number', inputmode: 'decimal', min: 0, step: '0.01'}), save = value => send('saveSpare', Number(cable.id), Number(place.id), value, Number(cableOf(cable.id).revision));
    formDialog(Sockets.cableName(graph, cable), [el('p', {class: 'nm-quiet'}, `${upper(seat(place))}. It counts when you look for a break.`), metres.box], 'Save', alert => change('Spare cable saved', () => save(Number(metres.input.value)), () => save(before), {alert}));
}
function deleteCableDialog(cable) {
    const count = Sockets.customersOn(graph, `k${cable.id}`), word = isLine(cable) ? 'Radio line' : isRadio(cable) ? 'Radio link' : 'Cable';
    formDialog(`Delete ${lower(Sockets.cableName(graph, cable))}?`, [count > 0 && el('div', {class: 'nm-alert bad'}, `${plural(count, 'customer')} will lose the path to the POP.`), el('p', {class: 'nm-quiet'}, `Its joints${cable.notes || photosOf({cable: cable.id}).length ? ', note and photos' : ''} go too. Other cables stay. This cannot be undone.`)], 'Delete',
        alert => change(`${word} deleted`, () => send('deleteCable', Number(cable.id), Number(cable.revision)), null, {alert}), {danger: true});
}
function cutInDialog(place, cable) {
    const first = field('First part', cable.name ? `${cable.name} (1)` : '', {maxlength: 120}), second = field('Second part', cable.name ? `${cable.name} (2)` : '', {maxlength: 120});
    formDialog(`Cut ${place.name} into ${Sockets.cableName(graph, cable)}`, [el('p', {class: 'nm-quiet'}, 'The cable becomes two. Cores in use are joined straight through, so nobody loses their path.'), first.box, second.box], 'Cut in',
        alert => change(result => `Cut in. ${plural(Number(result.spliced), 'core')} joined through.`, () => send('cutIn', Number(cable.id), Number(place.id), first.input.value, second.input.value, Number(cable.revision), Number(place.revision)), null, {alert}));
}

function networkDialog(network = null) {
    const name = field('Name', network?.name ?? '', {maxlength: 120, required: true, placeholder: 'For example, Market Area'});
    formDialog(network ? 'Edit network' : 'New network', [name.box], network ? 'Save' : 'Create', alert => attempt(async () => {
        const saved = network ? await send('renameNetwork', Number(network.id), name.input.value, Number(network.revision)) : await send('createNetwork', name.input.value);
        await reload();
        openNetwork(Number(saved.id), {fit: !network && !ui.mode});
        toast(network ? 'Name saved' : `${saved.name} created`);
    }, alert));
    if (!network) return;
    const used = graph.places.some(place => Number(place.network_id) === Number(network.id)), last = graph.networks.length === 1, alert = alertBox();
    dialogBox.append(el('p', {class: 'nm-quiet'}, last ? 'Keep at least one network.' : used ? 'To delete it, move or delete everything in it first.' : canSeeCustomers ? 'This network is empty and can be deleted.' : 'Only an empty network can be deleted.'), alert,
        button([icon('bin'), 'Delete network'], async () => {
            if (await attempt(async () => { await send('deleteNetwork', Number(network.id), Number(network.revision)); ui.network = null; await reload(); openNetwork(null); toast(`${network.name} deleted`); }, alert)) closeDialog();
        }, 'red wide', {disabled: used || last}));
}

function splitterDialog(placeId) {
    const alert = alertBox(), add = ratio => async () => {
        const done = await change(`1:${ratio} splitter added`, () => send('addSplitter', placeId, ratio, Number(placeOf(placeId).revision)), id => send('removeSplitter', placeId, Number(id), Number(placeOf(placeId).revision)), {alert});
        if (done) { closeDialog(); pageBox.querySelector('.nm-group.splitter:last-of-type')?.scrollIntoView({block: 'nearest'}); }
    };
    dialog('Add a splitter', el('p', {class: 'nm-quiet'}, 'Choose its size.'), el('div', {class: 'nm-tiles'}, [2, 4, 8, 16, 32, 64].map(ratio => el('button', {type: 'button', click: add(ratio)}, `1:${ratio}`))), alert);
}

const DEVICES = {olt: ['OLT', 'Feeds the PONs', [4, 8, 16], 8], liu: ['LIU', 'Where fibre comes in', [6, 12, 24, 48, 96], 24], switch: ['Switch', 'Feeds the OLT', [8, 16, 24, 48], 24]};
/** Adds an OLT, LIU or switch, or changes one. */
function deviceDialog(placeId, device = null) {
    const here = graph.devices.filter(item => Number(item.place_id) === Number(placeId)), free = device && !graph.core_ends.some(end => Number(end.device_id) === Number(device.id));
    const suggest = kind => { for (let number = here.filter(item => item.kind === kind).length + 1; ; number++) { const name = `${DEVICES[kind][0]} ${number}`; if (!here.some(item => item.name.toLowerCase() === name.toLowerCase())) return name; } };
    const state = {kind: device?.kind ?? 'olt'}, name = field('Name', device?.name ?? suggest('olt'), {maxlength: 120, required: true}), rack = field('Rack, if you want', device ? device.rack : here.at(-1)?.rack, {maxlength: 60}), sizes = el('div');
    const paint = () => {
        const [, , ports, usual] = DEVICES[state.kind], own = Number(device?.ports), list = own && !ports.includes(own) ? [...ports, own].sort((a, b) => a - b) : ports;
        state.ports = choices(state.kind === 'olt' ? 'PONs' : 'Ports', list.map(size => [size, String(size)]), own || usual);
        state.inputs = state.kind === 'olt' ? choices('Inputs from a switch', [1, 2, 4, 8].map(size => [size, String(size)]), Number(device?.inputs) || 4) : null;
        sizes.replaceChildren(state.ports.box, ...(state.inputs ? [state.inputs.box] : []));
    };
    const tiles = !device && el('div', {class: 'nm-tiles'}, Object.entries(DEVICES).map(([kind, [title, text]]) => el('button', {type: 'button', 'aria-pressed': String(kind === state.kind), click: event => {
        if (name.input.value === suggest(state.kind)) name.input.value = suggest(kind);
        state.kind = kind;
        tiles.querySelectorAll('button').forEach(item => item.setAttribute('aria-pressed', String(item === event.currentTarget)));
        paint();
    }}, title, el('small', {}, text))));
    paint();
    const revision = () => Number(placeOf(placeId).revision);
    formDialog(device ? `Edit ${device.name}` : 'Add equipment', [tiles, name.box, sizes, rack.box], device ? 'Save' : 'Add', alert => {
        const input = {kind: state.kind, name: name.input.value, rack: rack.input.value, ports: Number(state.ports.value), inputs: Number(state.inputs?.value ?? 0)};
        return device ? change(`${input.name} saved`, () => send('saveDevice', placeId, input, Number(device.id), revision()), () => putBack(placeId, device, Number(device.id)), {alert})
            : change(`${input.name} added`, () => send('saveDevice', placeId, input, null, revision()), saved => send('removeDevice', placeId, Number(saved.id), revision()), {alert});
    });
    if (free) dialogBox.append(button([icon('bin'), `Remove ${device.name}`], async () => { if (await removeDevice(placeId, device)) closeDialog(); }, 'red wide'));
}
/** What was written down about equipment, to put it back. */
const deviceValues = device => ({kind: device.kind, name: device.name, rack: device.rack ?? '', ports: Number(device.ports), inputs: Number(device.inputs ?? 0), ...(device.kind === 'sector' ? Sockets.sectorOf(device) : {})});
function removeDevice(placeId, device) {
    return change(`${device.name} removed`, () => send('removeDevice', placeId, Number(device.id), Number(placeOf(placeId).revision)), () => putBack(placeId, device));
}
/** Equipment as it was, with the VLANs on its inputs. Without an id it was removed, and is added again. */
async function putBack(placeId, device, id = null) {
    const revision = () => Number(placeOf(placeId).revision), stored = await send('saveDevice', placeId, deviceValues(device), id, revision());
    for (let input = 1; device.kind === 'olt' && input <= Number(device.inputs ?? 0); input++) {
        if (Sockets.vlans(device, input) === Sockets.vlans(stored, input)) continue;
        await reload();
        await send('saveVlans', placeId, Number(stored.id), input, Sockets.vlans(device, input), revision());
    }
}
function vlanDialog(placeId, socket) {
    const {id, number} = Sockets.parse(socket), before = Sockets.vlans(byId(graph.devices, id), number), list = field('VLAN numbers', before, {placeholder: '100, 200', inputmode: 'text'});
    const save = text => send('saveVlans', placeId, id, number, text, Number(placeOf(placeId).revision));
    formDialog(`VLANs on ${Sockets.title(graph, socket)}`, [list.box, el('p', {class: 'nm-quiet'}, 'Put commas between them. Leave it empty if there are none.')], 'Save', alert => change('VLANs saved', () => save(list.input.value), () => save(before), {alert}));
}
