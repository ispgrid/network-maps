// Where a fibre is broken, from the reading of an OTDR.
function breaksDialog() {
    if (ui.mode && ['cut', 'measure'].includes(ui.mode.type)) return closeCard();
    if (!canSeeCustomers) return startMeasure();
    const tile = (sign, title, text, run) => el('button', {type: 'button', click: () => { closeDialog(); run(); }}, badge(sign), title, el('small', {}, text));
    dialog('Breaks', el('div', {class: 'nm-tiles two'}, tile('cut', 'Find a break', 'You have an OTDR reading', startMeasure), tile('cable', 'Test a cut', 'See who would lose service', startCuts)));
}
function startMeasure() {
    clearMode();
    ui.mode = {type: 'measure'};
    ui.card = ui.trace = ui.cuts = ui.found = null;
    draw();
}
const canMeasure = place => fibresAt(place.id).length > 0;
/** An OTDR only measures fibre, so radio is left out. */
const fibresAt = id => Sockets.ending(graph, id).filter(cable => !isRadio(cable));
/** Where the person measured. Without a fibre there is nothing to measure. */
function measureAt(place) {
    if (!canMeasure(place) && Sockets.ending(graph, place.id).length) return toast(`An OTDR only measures fibre. ${place.name} is on radio.`);
    if (!canMeasure(place)) return toast(`No fibre ends at ${place.name}. Tap a POP, a closure, a box${canSeeCustomers ? ' or a customer' : ''}.`);
    readingDialog({place: Number(place.id)});
}

/** Cores that are joined here come first, the one with the most customers at the top. */
function coresAt(placeId) {
    const list = fibresAt(placeId).flatMap(cable => {
        const used = new Set(Sockets.usedCores(graph, cable.id, placeId));
        return Array.from({length: Number(cable.cores)}, (_, index) => ({cable, core: index + 1, used: used.has(index + 1), customers: Sockets.customersOn(graph, `c${cable.id}.${index + 1}`) ?? 0}));
    });
    return list.sort((a, b) => b.used - a.used || b.customers - a.customers);
}

/** Asks for the core and the metres. "reading" is {place, cable, core, metres}, as far as it is known. */
function readingDialog(reading) {
    const all = coresAt(reading.place), first = Math.max(1, Math.min(5, all.filter(item => item.used).length)), same = item => Number(item.cable.id) === reading.cable && item.core === reading.core;
    if (all.length === 1) reading = {...reading, cable: Number(all[0].cable.id), core: all[0].core};
    const metres = field('Distance on the OTDR, in metres', reading.metres ?? '', {type: 'number', inputmode: 'decimal', min: 1, step: 'any', required: true}), list = el('div', {class: 'nm-cores', role: 'group', 'aria-label': 'Which core?'}), alert = alertBox();
    let open = all.length <= 6;
    const paint = () => {
        const chosen = all.find(same), rows = open ? all : [...new Set([...all.slice(0, first), chosen].filter(Boolean))];
        list.replaceChildren(...rows.map(item => el('button', {type: 'button', class: `nm-sock ${same(item) ? 'sel' : ''}`, 'aria-pressed': String(same(item)), click: () => { reading.cable = Number(item.cable.id); reading.core = item.core; alert.hidden = true; paint(); if (!metres.input.value) metres.input.focus(); }},
            dot(item.core), el('span', {}, `${NetworkView.core(item.core, item.cable.cores).label}, ${Sockets.cableName(graph, item.cable)}`, el('small', {}, item.customers ? plural(item.customers, 'customer') : item.used ? 'In use' : 'Not joined here')))),
        ...(rows.length < all.length ? [el('button', {type: 'button', class: 'nm-more-rows', click: () => { open = true; paint(); }}, `Show all ${all.length} cores`)] : []));
    };
    paint();
    dialog('Find a break', el('p', {class: 'nm-quiet'}, `Measured from ${placeOf(reading.place).name}`), el('form', {submit: async event => {
        event.preventDefault();
        if (!reading.cable) { alert.textContent = 'Choose the core that you measured.'; alert.hidden = false; return; }
        if (await findBreak({...reading, metres: Number(metres.input.value)}, alert)) closeDialog();
    }}, el('div', {class: 'nm-field'}, 'Which core?', list), metres.box, alert, button('Show on the map', null, 'wide key', {type: 'submit'})));
    if (reading.cable) metres.input.select();
}

function findBreak(reading, alert) {
    return attempt(async () => {
        const answer = await $wire.findBreak(reading.place, reading.cable, reading.core, reading.metres);
        if (answer.error) throw Object.assign(refusal(answer.error), {plain: true});
        await catchUp(answer.result.spots.map(spot => spot.cable_id));
        if (ui.page) closePage();
        clearMode();
        ui.card = ui.trace = ui.cuts = null;
        ui.found = {...answer.result, reading};
        draw();
        const {spots, stoppedAtPlaceId} = ui.found, spot = item => [Number(item.latitude), Number(item.longitude)];
        // Several drops are shown close by, so their numbers stand apart.
        fitTo(spots.length > 1 ? [...spots.map(spot), point(placeOf(stoppedAtPlaceId))] : spots.length ? spots[0].stretch.map(spot) : [placeOf(reading.place), placeOf(stoppedAtPlaceId)].filter(Boolean).map(point), spots.length > 1 ? 20 : 18);
    }, alert);
}

/** The way that was measured, the stretch to look in, and the spot. */
function drawFound() {
    if (!ui.found) return;
    const {spots} = ui.found, line = (points, look) => points.length > 1 && L.polyline(points.map(spot => [Number(spot.latitude), Number(spot.longitude)]), {interactive: false, ...look}).addTo(layers.cables);
    spots.forEach(spot => line(spot.line, {color: '#a855f7', weight: 8}));
    spots.forEach(spot => line(spot.stretch, {color: '#dc2626', weight: 20, opacity: .45}));
    spots.forEach((spot, index) => L.marker([Number(spot.latitude), Number(spot.longitude)], {interactive: false, keyboard: false, zIndexOffset: 1200, icon: L.divIcon({className: '', html: el('div', {class: 'nm-spot'}, spots.length > 1 ? String(index + 1) : ui.found.hidden ? '?' : icon('x')), iconSize: [30, 30], iconAnchor: [15, 15]})}).addTo(layers.places));
}

const metresText = value => `${Math.round(value).toLocaleString('en-US')} m`;
function foundCard() {
    const {spots, reading, over, total, splitterId, stoppedAtPlaceId, near, wide, hidden} = ui.found, stop = placeOf(stoppedAtPlaceId), one = spots[0], from = `${metresText(reading.metres)} from ${placeOf(reading.place).name}`, title = text => cardTitle('cut', text, from);
    const again = button('Change reading', () => readingDialog(reading)), after = spot => `${metresText(spot.into_metres)} after ${placeOf(spot.from_place_id)?.name ?? 'the last joint'}`;
    const ask = el('div', {class: 'nm-quiet'}, 'You may not see the customers on the map. Ask someone who may.');
    if (!one && hidden) return [title(splitterId ? 'Behind a splitter' : 'In a drop'), el('div', {class: 'nm-facts'}, el('div', {}, splitterId ? `The break is in one of the drops after the splitter in ${stop.name}.` : `The break is in the drop that starts at ${stop.name}.`), ask), actions(again)];
    // The spots that can be seen are not all there is, so none of them is sure.
    if (hidden) return [title('Behind a splitter'), el('div', {class: 'nm-facts'}, el('div', {}, `The reading goes past the splitter in ${stop.name}. The break is in a drop that you may not see, or here:`),
        spots.map(spot => el('div', {class: 'nm-row'}, el('span', {}, Sockets.cableName(graph, cableOf(spot.cable_id)), quiet(` ${after(spot)}`)))), ask), actions(again)];
    if (!one) return [title('The reading does not fit'), el('div', {class: 'nm-facts'}, el('div', {class: 'nm-alert'}, splitterId ? `Every fibre after the splitter in ${stop.name} is shorter than this.` : `On the map this fibre ends at ${stop?.name ?? 'the place you measured from'}, ${metresText(total)} away. The reading is ${metresText(over)} longer.`), el('div', {class: 'nm-quiet'}, 'Check the reading and the core.')), actions(again)];
    const way = el('a', {class: 'nm-btn key', href: `https://www.google.com/maps/dir/?api=1&destination=${Number(one.latitude).toFixed(6)},${Number(one.longitude).toFixed(6)}`, target: '_blank', rel: 'noopener noreferrer'}, 'Directions');
    const look = el('div', {}, `Look within ${near} m first, then up to ${wide} m each way.`);
    if (one.port) return [title(spots.length > 1 ? `One of ${spots.length} drops` : 'Break in a drop'), el('div', {class: 'nm-facts'},
        el('div', {}, `The reading goes past the splitter in ${stop.name}${spots.length > 1 ? ', so it can be any of these' : ''}:`),
        spots.map((spot, index) => { const customer = spot.customer_place_id && placeOf(spot.customer_place_id); return el('div', {class: 'nm-row'}, spots.length > 1 && el('b', {class: 'nm-spot'}, index + 1), el('span', {}, customer?.name ?? Sockets.cableName(graph, cableOf(spot.cable_id)), quiet(` ${after(spot)}`))); }),
        spots.length > 1 ? el('div', {class: 'nm-alert'}, 'To be sure, measure again from the customer who is down.') : look), actions(spots.length === 1 && way, again)];
    const cable = cableOf(one.cable_id), last = placeOf(one.from_place_id), closer = Math.max(10, Math.round(one.into_metres * .08)), place = one.near_place_id && placeOf(one.near_place_id), coils = one.coils.map(coil => `${metresText(coil.metres)} of spare cable at ${placeOf(coil.place_id)?.name ?? 'a place'}`), count = Sockets.customersOn(graph, `c${cable.id}.${one.core}`);
    return [title(place ? `Break near ${place.name}` : 'Break found'), el('div', {class: 'nm-facts'},
        el('div', {class: 'nm-row'}, dot(one.core), el('span', {}, `${NetworkView.core(one.core, cable.cores).label} in ${Sockets.cableName(graph, cable)}, ${after(one)}`)),
        place && (one.coil || place !== last) && el('div', {}, one.coil ? `In the spare cable coiled at ${place.name}.` : one.near_metres < 1 ? `At ${place.name}.` : `${metresText(one.near_metres)} from ${place.name}.`), look,
        coils.length > 0 && el('div', {class: 'nm-quiet'}, `Counts ${listNames(coils)}.`),
        count > 0 && el('div', {class: 'nm-alert bad'}, `${plural(count, 'customer')} ${count === 1 ? 'is' : 'are'} on this core`),
        last && Number(last.id) !== reading.place && closer < wide / 1.5 && [el('div', {class: 'nm-quiet'}, `Measuring again from ${last.name} gets you within ${closer} m.`), button(`Measure again from ${last.name}`, () => readingDialog({place: Number(last.id), cable: Number(cable.id), core: one.core}), 'small')]),
    actions(way, again)];
}
