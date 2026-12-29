// What a tap on the map does, and everything that is put on the map: places, cables and routes.
const PLACE_TEXT = {
    pole: 'Tap the map where the pole is.', chamber: 'Tap the map or a cable where the chamber is.', closure: 'Tap the map, a pole, a chamber or a cable where the closure is.',
    building: 'Tap the map where the building is.', splitter: 'Tap the map, a pole, a chamber or a building where the splitter box is.', pop: 'Tap the map where the POP is.', tower: 'Tap the map where the tower is.',
};
/** The customer page sent the person here to set one location. They go back there afterwards. */
let returnTo = null;

function clearMode() {
    ui.mode = null;
    ui.form = null;
}
function stopMode() {
    if (returnTo) return window.location.assign(returnTo);
    const from = ui.mode?.join ? ui.mode.from : null, route = ui.mode?.type === 'route' ? ui.mode.cable : null;
    clearMode();
    ui.cuts = null;
    if (route) ui.card = {cable: route};
    draw();
    // A drop that was started from a port goes back to the ports.
    if (from) openPage(from);
}

/** The line at the top of the map that says what to tap next. */
function drawSay() {
    const {mode} = ui, [text, ...buttons] = !mode || mode.spot || mode.to || (mode.type === 'cut' && ui.cuts?.cables.length) ? [] : sayMode(mode);
    sayBox.hidden = !text;
    if (text) refill(sayBox, el('span', {}, text), ...buttons, button('Cancel', stopMode, 'small'));
}
function sayMode(mode) {
    if (mode.type === 'cut') return ['Tap a cable to test a cut.'];
    if (mode.type === 'measure') return [`Tap the place you measured from.${zoomedOut() && canSeeCustomers ? ' Zoom in to see customers.' : ''}`];
    if (mode.type === 'add') return [mode.account ? `Tap the map where ${mode.account.name} is.` : PLACE_TEXT[mode.kind]];
    if (mode.radio) return sayRadio(mode);
    if (!mode.from) return [zoomedOut() ? 'Tap where the cable starts. Zoom in to see poles and customers.' : 'Tap where the cable starts.'];
    const last = mode.points.at(-1), pole = last?.pole_id && placeOf(last.pole_id), undo = mode.points.length > 0 && button('Undo point', () => { mode.points.pop(); draw(); }, 'small');
    return [`${mode.points.length ? `${plural(mode.points.length, 'point')} from` : 'From'} ${placeOf(mode.from).name}. Tap the next pole, chamber or bend, or where it ends.`, pole && button(`End at ${pole.name}`, () => { mode.points.pop(); finishCable(pole); }, 'small key'), undo];
}

/** The question which of two things was meant goes away with the next tap. */
function dropQuestion() { if (ui.form?.question) ui.form = null; }

function tapMap(latlng) {
    dropQuestion();
    const {mode} = ui, spot = {latitude: Number(latlng.lat.toFixed(7)), longitude: Number(latlng.lng.toFixed(7))};
    if (!mode) { if (ui.card || ui.trace || ui.found) closeCard(); return; }
    if (mode.type === 'add') return placeForm(spot);
    if (mode.type === 'measure') return toast('Tap the place, not the map or a cable.');
    if (mode.radio) return toast(mode.join ? 'Tap a customer.' : 'Tap a POP or a tower.');
    if (mode.type === 'draw' && !mode.from) return toast('Tap the equipment where the cable starts.');
    if (mode.type === 'draw' && !mode.to) { mode.points.push({...spot, loop_metres: 0}); draw(); }
    if (mode.type === 'route') addRoutePoint({...spot, loop_metres: 0});
}
function tapCable(cable, latlng) {
    dropQuestion();
    const {mode} = ui;
    if (!mode) return openCard({cable: Number(cable.id)});
    if (mode.type === 'cut') return toggleCut(Number(cable.id));
    if (mode.type === 'add' && ['closure', 'splitter', 'pole', 'chamber'].includes(mode.kind)) return placeForm(nearestOnRoute(cablePoints(cable), latlng));
    tapMap(latlng);
}
function tapPlace(place) {
    dropQuestion();
    const {mode} = ui, drawing = ['draw', 'route'].includes(mode?.type);
    if (mode?.type === 'cut') return toast('Tap a cable, not a place.');
    // A pole under its equipment can carry the cable on, so it can be chosen while drawing.
    const spot = map.latLngToContainerPoint(point(place)), underneath = drawing && !mode.radio && !(mode.type === 'draw' && !mode.from);
    // What a cable ends at, or what is measured, is inside the building.
    const open = other => other.kind !== 'building' || !['draw', 'measure'].includes(mode?.type) ? other : equipmentIn(other).length || mode.type === 'measure' ? equipmentIn(other) : other;
    const near = graph.places.filter(other => (shownPlaces.has(Number(other.id)) || (underneath && isHolder(other))) && map.latLngToContainerPoint(point(other)).distanceTo(spot) <= 24).flatMap(open);
    const poles = near.filter(isHolder), pole = canHold(place) ? place : poles[0], choices = mode?.type === 'measure' ? near.filter(canMeasure) : mode?.radio ? near.filter(other => radioFits(mode.from && placeOf(mode.from), other)) : mode && mode.type !== 'draw' ? [pole].filter(Boolean) : near;
    if (mode?.to && mode.type === 'draw') return;
    if (mode?.type === 'route' && !isHolder(pole)) return tapMap({lat: Number(place.latitude), lng: Number(place.longitude)});
    if (choices.length < 2) return usePlace(choices[0] ?? place);
    const pick = other => { ui.form = null; usePlace(other); };
    ui.form = {question: true, box: el('div', {}, cardTitleOnly('Which one?', () => { ui.form = null; draw(); }), el('div', {class: 'nm-list'}, choices.map(other => button([badge(other.kind, other.kind === 'customer' && !isActive(other)), el('span', {}, other.name, el('small', {}, drawing && isHolder(other) ? mode.from ? 'The cable goes on from here' : 'The cable starts here' : KINDS[other.kind][0]))], () => pick(other)))))};
    draw();
}
const cardTitleOnly = (title, close) => el('div', {class: 'nm-title'}, el('div', {}, el('h2', {}, title)), round('x', 'Close', close));
function usePlace(place) {
    const {mode} = ui, id = Number(place.id);
    if (!mode) return openCard({place: id});
    if (mode.type === 'measure') return measureAt(place);
    if (mode.type === 'add' && mode.kind === 'customer' && place.kind === 'building') return toast(`To put ${mode.account.name} in a flat, open ${place.name} and tap the flat.`);
    if (mode.type === 'add') return placeForm({latitude: Number(place.latitude), longitude: Number(place.longitude)}, canHold(place) && ['closure', 'splitter'].includes(mode.kind) ? place : null);
    if (mode.type === 'route') return addRoutePoint({pole_id: id, loop_metres: 0});
    if (mode.to) return;
    if (mode.radio && !mode.from && !isSite(place)) return toast('A radio link joins two sites. Tap a POP or a tower.');
    if (!mode.from && place.kind === 'tower') mode.radio = true;
    if (!mode.from) { mode.from = id; return draw(); }
    if (id === Number(mode.from)) return toast(mode.radio ? 'It starts here. Tap the other end.' : 'The cable starts here. Tap the next pole, chamber or bend, or where it ends.');
    if (mode.radio) return radioTo(place);
    if (place.kind === 'tower') return placeOf(mode.from).kind === 'customer' ? radioTo(place) : toast('Fibre to a tower is not supported yet. Use Add, Radio link.');
    if (!isHolder(place)) return finishCable(place);
    if (mode.points.some(item => Number(item.pole_id) === id)) return toast(`${place.name} is already on this route.`);
    mode.points.push({pole_id: id, loop_metres: 0});
    draw();
    keepVisible(point(place));
}

/** The spot on a route that is closest to a tap. */
function nearestOnRoute(points, latlng) {
    const cos = Math.cos(latlng.lat * Math.PI / 180);
    let best = null;
    points.slice(1).forEach((b, index) => {
        const a = points[index], dx = (b[1] - a[1]) * cos, dy = b[0] - a[0], along = Math.max(0, Math.min(1, ((latlng.lng - a[1]) * cos * dx + (latlng.lat - a[0]) * dy) / (dx * dx + dy * dy || 1)));
        const lat = a[0] + along * dy, lng = a[1] + along * (b[1] - a[1]), gap = Math.hypot((latlng.lng - lng) * cos, latlng.lat - lat);
        if (!best || gap < best.gap) best = {gap, lat, lng};
    });
    return {latitude: Number(best.lat.toFixed(7)), longitude: Number(best.lng.toFixed(7))};
}

/* Places */

function startPlace(kind, account = null) {
    clearMode();
    ui.mode = {type: 'add', kind, account};
    ui.card = null;
    ui.trace = null;
    ui.found = null;
    ui.cuts = null;
    draw();
}
function startMount(kind, pole) {
    startPlace(kind);
    placeForm({latitude: Number(pole.latitude), longitude: Number(pole.longitude)}, pole);
}

/** A tap on another spot moves the new place. What was typed stays. */
function placeForm(spot, pole = null) {
    const {mode} = ui;
    mode.spot = [spot.latitude, spot.longitude];
    mode.pole = pole;
    if (ui.form) ui.form.move(); else ui.form = newPlaceForm(mode);
    draw();
    keepVisible(mode.spot);
}
function newPlaceForm(mode) {
    const {kind, account} = mode, alert = alertBox(), where = el('p', {class: 'nm-quiet'}), several = graph.networks.length > 1;
    const name = field('Name', '', {maxlength: 120, required: true}), latitude = field('Latitude', '', {inputmode: 'decimal'}), longitude = field('Longitude', '', {inputmode: 'decimal'});
    const size = kind === 'building' ? [countField('Floors', 4, 60), countField('Flats on each floor', 4, 20)] : [], floor = countField('Floor (0 is the ground)', 0, 60, 0);
    const network = networkChooser(ui.network ?? NetworkView.nearest(graph, ...mode.spot));
    const move = () => {
        [latitude.input.value, longitude.input.value] = mode.spot;
        where.textContent = mode.pole ? `${upper(seat(mode.pole))}. It is in the same network.` : 'Tap another spot to move it.';
        floor.box.hidden = mode.pole?.kind !== 'building';
        network.box.hidden = !several || !!mode.pole || !!account?.place;
    };
    const save = event => {
        event.preventDefault();
        const existing = account?.place;
        attempt(async () => {
            const saved = await send('savePlace', {
                network_id: Number(network.input.value), kind, name: account ? account.name : name.input.value, latitude: latitude.input.value, longitude: longitude.input.value,
                account_id: account?.id ?? null, mounted_on_id: mode.pole ? Number(mode.pole.id) : null,
                ...(size.length ? {floors: Number(size[0].input.value), flats: Number(size[1].input.value)} : {}), ...(mode.pole?.kind === 'building' ? {floor: Number(floor.input.value)} : {}),
            }, existing?.id ?? null, existing?.revision ?? null);
            if (returnTo) return window.location.assign(returnTo);
            await reload();
            clearMode();
            ui.card = {place: Number(saved.id)};
            draw();
            keepVisible(point(placeOf(saved.id)));
            toast(`${placeOf(saved.id).name} saved`);
        }, alert);
    };
    const box = el('form', {submit: save}, el('div', {class: 'nm-title'}, badge(kind), el('div', {}, el('h2', {}, account ? account.name : `New ${lower(KINDS[kind][0])}`), where), round('x', 'Cancel', stopMode)),
        !account && name.box, size.map(item => item.box), floor.box, network.box, el('details', {class: 'nm-details'}, el('summary', {}, 'Exact position'), latitude.box, longitude.box), alert, actions(button('Save', null, 'key', {type: 'submit'})));
    move();
    return {box, move};
}
/** The network to put something in. Never falls back to another one by itself: the person chooses. */
function networkChooser(wanted) {
    const known = byId(graph.networks, wanted);
    return chooser('Network', [...(known ? [] : [['', 'Choose a network']]), ...sortedNetworks().map(network => [network.id, network.name])], known ? known.id : '');
}

/* Cables */

function startDrawing(from = null, join = null) {
    if (ui.page) closePage();
    clearMode();
    ui.mode = {type: 'draw', from: from && Number(from.id), join, points: [], to: null};
    ui.card = null;
    ui.trace = null;
    ui.found = null;
    ui.cuts = null;
    draw();
    if (from) map.setView(point(from), Math.max(map.getZoom(), 18), {animate: false});
}
const choices = (label, entries, value) => {
    const picked = {value}, box = el('div', {class: 'nm-field'}, label, el('div', {class: 'nm-chips', role: 'group', 'aria-label': label}, entries.map(([id, text]) => el('button', {type: 'button', 'aria-pressed': String(id === value), click: () => picked.set(id), 'data-value': id}, text))));
    picked.box = box;
    picked.set = next => { picked.value = next; box.querySelectorAll('button').forEach(item => item.setAttribute('aria-pressed', String(item.dataset.value === String(next)))); };
    return picked;
};
function finishCable(end) {
    const {mode} = ui, from = placeOf(mode.from), ends = [from.kind, end.kind], crossing = NetworkView.linkName(graph, from.id, end.id), alert = alertBox();
    mode.to = Number(end.id);
    const usual = ends.includes('customer') ? 'drop' : ends.includes('pop') ? 'feeder' : 'distribution';
    const name = field('Name, if you want', crossing.slice(0, 120), {maxlength: 120}), kind = choices('Type', Object.entries(CABLES), usual), cores = field('Number of cores', usual === 'drop' ? 1 : 12, {type: 'number', min: 1, max: 288, required: true}), under = tick('Underground');
    const back = () => { mode.to = null; ui.form = null; draw(); };
    const save = event => {
        event.preventDefault();
        attempt(async () => {
            const saved = await send('saveCableWithPoleEnds', {name: name.input.value, kind: kind.value, from_place_id: Number(from.id), to_place_id: Number(end.id), cores: Number(cores.input.value), underground: under.input.checked, waypoints: mode.points, ...(mode.join ? {join: mode.join} : {})});
            await reload();
            clearMode();
            if (mode.join) { openPage(Number(from.id)); return toast(`${end.name} is on ${Sockets.title(graph, mode.join)}`); }
            ui.card = {cable: Number(saved.id)};
            draw();
            toast('Cable saved');
        }, alert);
    };
    ui.form = {box: el('form', {submit: save}, el('div', {class: 'nm-title'}, badge('cable'), el('div', {}, el('h2', {}, 'New cable'), el('p', {}, `${from.name} to ${end.name}`)), round('x', 'Cancel', stopMode)),
        crossing && el('div', {class: 'nm-alert'}, `This cable runs between ${networkName(Number(from.network_id))} and ${networkName(Number(end.network_id))}. It will show in both.`),
        kind.box, cores.box, name.box, under.box, alert, actions(button('Back to drawing', back), button('Save', null, 'key', {type: 'submit'})))};
    draw();
}

function startRoute(cable) {
    clearMode();
    ui.card = null;
    ui.mode = {type: 'route', cable: Number(cable.id), revision: Number(cable.revision), from: Number(cable.from_place_id), to: Number(cable.to_place_id),
        points: waypointsOf(cable).map(item => ({pole_id: item.pole_id ? Number(item.pole_id) : null, latitude: item.latitude, longitude: item.longitude, loop_metres: Number(item.loop_metres)}))};
    ui.form = {box: el('div')};
    drawRoute();
    fitTo(cablePoints(cable));
}
/** A new point goes where it makes the route least longer. */
function addRoutePoint(item) {
    const {mode} = ui, spot = other => L.latLng(point(other.pole_id ? placeOf(other.pole_id) : other));
    if (item.pole_id && mode.points.some(other => Number(other.pole_id) === item.pole_id)) return toast(`${placeOf(item.pole_id).name} is already on this route.`);
    const line = [placeOf(mode.from), ...mode.points, placeOf(mode.to)].map(spot), here = spot(item);
    const extra = line.slice(1).map((next, index) => line[index].distanceTo(here) + here.distanceTo(next) - line[index].distanceTo(next));
    mode.points.splice(extra.indexOf(Math.min(...extra)), 0, item);
    drawRoute();
}
function drawRoute() {
    const {mode} = ui, cable = cableOf(mode.cable), alert = alertBox(), swap = index => { [mode.points[index - 1], mode.points[index]] = [mode.points[index], mode.points[index - 1]]; drawRoute(); };
    const save = () => attempt(async () => {
        await send('saveCable', {name: cable.name, kind: cable.kind, from_place_id: Number(cable.from_place_id), to_place_id: Number(cable.to_place_id), cores: Number(cable.cores), waypoints: mode.points}, mode.cable, mode.revision);
        await reload();
        clearMode();
        ui.card = {cable: Number(cable.id)};
        draw();
        toast('Route saved');
    }, alert);
    ui.form.box.replaceChildren(el('div', {class: 'nm-title'}, badge('cable'), el('div', {}, el('h2', {}, 'Route'), el('p', {}, Sockets.cableName(graph, cable))), round('x', 'Cancel', stopMode)),
        el('p', {class: 'nm-quiet'}, 'Tap a pole, a chamber or the map to add a point. The number is the spare cable coiled there, in metres.'),
        ...mode.points.map((item, index) => {
            const name = item.pole_id ? placeOf(item.pole_id)?.name ?? 'Place' : `Bend ${index + 1}`, loop = el('input', {type: 'number', min: 0, step: '0.01', 'aria-label': `Spare cable at ${name}, metres`, input: event => { item.loop_metres = event.target.value; }});
            loop.value = item.loop_metres;
            return el('div', {class: 'nm-step'}, el('span', {}, name), loop, index > 0 && round('up', `Move ${name} up`, () => swap(index)), round('bin', `Take ${name} off`, () => { mode.points.splice(index, 1); drawRoute(); }, 'red'));
        }), alert, actions(button('Save route', save, 'key')));
    draw();
}

/* Cutting a closure into a cable that passes */

function passingCables(place) {
    const nearBy = (spot, a, b) => {
        const scale = 111320, cos = Math.cos(spot[0] * Math.PI / 180), x = (spot[1] - a[1]) * cos * scale, y = (spot[0] - a[0]) * scale, dx = (b[1] - a[1]) * cos * scale, dy = (b[0] - a[0]) * scale, along = Math.max(0, Math.min(1, (x * dx + y * dy) / (dx * dx + dy * dy || 1)));
        return Math.hypot(x - along * dx, y - along * dy) <= 3;
    };
    return graph.cables.filter(cable => {
        if (cable.kind === 'drop' || isRadio(cable) || [cable.from_place_id, cable.to_place_id].some(id => Number(id) === Number(place.id))) return false;
        if (place.mounted_on_id) return graph.waypoints.some(item => Number(item.cable_id) === Number(cable.id) && Number(item.pole_id) === Number(place.mounted_on_id));
        const points = cablePoints(cable);
        return points.slice(1).some((next, index) => nearBy(point(place), points[index], next));
    });
}
const passingRows = place => canEdit ? passingCables(place).map(cable => el('div', {class: 'nm-row nm-alert'}, el('span', {class: 'grow'}, `${Sockets.cableName(graph, cable)} passes here.`), button([icon('cut'), 'Cut in'], () => cutInDialog(place, cable), 'small'))) : [];
