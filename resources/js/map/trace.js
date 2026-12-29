// The path of a customer to the POP, and test cuts.
function traceCustomer(place) {
    return attempt(async () => {
        const answer = await $wire.traceCustomer(Number(place.id));
        await catchUp(answer.trace.hops.map(hop => hop.cable_id));
        if (ui.page) closePage();
        ui.trace = {...answer, place: Number(place.id)};
        ui.card = null;
        ui.found = null;
        ui.cuts = null;
        ui.mode = null;
        draw();
        fitTo(answer.trace.hops.flatMap(hop => cableOf(hop.cable_id) ? cablePoints(cableOf(hop.cable_id)) : []));
    });
}

/** What the fibre goes through where a cable ends, such as "Port 1 of the 1:8 splitter". */
function passed(socket) {
    const {type, id, name, number} = Sockets.parse(socket);
    if (type === 's') return quiet(name === 'in' ? 'The input of a splitter' : `Port ${number} of the 1:${byId(graph.connections, id)?.ratio ?? '?'} splitter`);
    if (type !== 'd') return quiet(Sockets.title(graph, socket));
    const olt = byId(graph.devices, id);
    if (olt?.kind === 'switch') return el('span', {class: 'nm-end'}, Sockets.title(graph, socket));
    if (name !== 'pon' || !olt) return quiet(Sockets.title(graph, socket));
    const feeds = Array.from({length: Number(olt.inputs ?? 0)}, (_, index) => Sockets.others(graph, olt.place_id, `d${id}.in.${index + 1}`)[0]).filter(Boolean).map(other => Sockets.title(graph, other));
    return [el('span', {class: 'nm-end'}, `${olt.name}, PON ${number}`), feeds.length > 0 && quiet(`Fed by ${listNames(feeds)}`)];
}

function traceCard() {
    const {trace, power, place: id} = ui.trace, place = placeOf(id), {hops} = trace;
    // The next fibre starts at the stop where the last one ended, so its colour hangs from that stop.
    const paint = hop => ({'--c': hop && isRadio(cableOf(hop.cable_id)) ? 'var(--nm-field)' : hop ? NetworkView.core(hop.core, 1).hex : 'transparent'});
    const leg = hop => { if (!hop) return null; const cable = cableOf(hop.cable_id); if (isRadio(cable)) return el('span', {class: 'nm-leg'}, `By radio, ${Math.round(hop.length_metres)} m`); return el('span', {class: 'nm-leg'}, `${NetworkView.core(hop.core, cable?.cores ?? 1).label} in ${cable?.kind === 'drop' && !cable.name ? 'the drop fibre' : cable ? Sockets.cableName(graph, cable) : 'a fibre'}, ${Math.round(hop.length_metres)} m`); };
    const crossed = [...new Set(hops.flatMap(hop => cableOf(hop.cable_id) ? NetworkView.cableNetworks(graph, cableOf(hop.cable_id)) : []))], stopped = placeOf(trace.lastPlaceId);
    return [cardTitle('customer', place.name, 'Path to the POP', {off: !isActive(place)}),
        el('ol', {class: 'nm-path'}, el('li', {colour: paint(hops[0])}, el('b', {}, place.name), place.flat && quiet(flatName(place)), leg(hops[0])),
            hops.map((hop, index) => el('li', {colour: paint(hops[index + 1])}, el('b', {}, placeOf(hop.to_place_id)?.name ?? 'Unknown place'), hop.via.map(passed), leg(hops[index + 1])))),
        trace.status !== 'complete' && el('div', {class: 'nm-alert'}, trace.reason ?? 'The path is not complete.'),
        crossed.length > 1 && el('p', {class: 'nm-quiet'}, `Crosses ${listNames(crossed.map(networkName))}.`),
        power && el('details', {class: 'nm-details'}, el('summary', {}, `Expected signal about ${Number(power.estimatedReceiveDbm).toFixed(1)} dBm (estimate)`),
            el('p', {class: 'nm-quiet'}, `OLT ${Number(power.oltTransmitDbm).toFixed(1)} dBm, less ${Number(power.fibreLossDb).toFixed(2)} dB for ${Math.round(power.lengthMetres)} m of fibre, ${Number(power.splitterLossDb).toFixed(2)} dB for splitters, ${Number(power.spliceLossDb).toFixed(2)} dB for splices and ${Number(power.connectorLossDb).toFixed(2)} dB for connectors.`)),
        trace.status !== 'complete' && HAS_PAGE.includes(stopped?.kind) && actions(button(`Open ${stopped.name}`, () => openPage(Number(stopped.id)), 'key'))];
}

/** Turns test cuts on. Nothing is saved by them. */
function startCuts() {
    clearMode();
    ui.mode = {type: 'cut'};
    ui.cuts = {cables: [], affected: [], unknown: []};
    ui.card = null;
    ui.trace = null;
    ui.found = null;
    draw();
}
function testCut(cable) { startCuts(); return setCuts([Number(cable.id)]); }
const toggleCut = id => setCuts(ui.cuts.cables.includes(id) ? ui.cuts.cables.filter(other => other !== id) : [...ui.cuts.cables, id]);
function setCuts(cables) {
    return attempt(async () => {
        const result = cables.length ? await $wire.simulateCuts(cables) : {affected: [], unknown: []};
        if (ui.mode?.type !== 'cut') return;
        const first = !ui.cuts.cables.length;
        ui.cuts = {cables, affected: result.affected, unknown: result.unknown};
        draw();
        if (first && cables.length) fitTo([...cables.flatMap(id => cablePoints(cableOf(id))), ...result.affected.map(placeOf).filter(Boolean).map(point)]);
    });
}

/** Customers of a result, under their network when there are several. */
function customerList(ids, tone) {
    const row = name => el('div', {class: 'nm-who'}, el('i', {class: tone}), name);
    const gone = ids.filter(id => !placeOf(id)).length;
    return [NetworkView.group(graph, ids).map(({network, placeIds}) => [graph.networks.length > 1 && el('h3', {}, network.name, quiet(` ${placeIds.length}`)), placeIds.map(id => row(placeOf(id).name))]), gone > 0 && row(plural(gone, 'other customer'))];
}
function cutCard() {
    const {cables, affected, unknown} = ui.cuts, outside = ui.network === null ? [] : NetworkView.group(graph, affected).filter(entry => Number(entry.network.id) !== ui.network), count = outside.reduce((sum, entry) => sum + entry.placeIds.length, 0);
    return [cardTitle('cut', 'Test cut', 'Only a test. Nothing is saved.'), el('div', {class: 'nm-facts'},
        el('div', {class: `nm-alert ${affected.length ? 'bad' : 'good'}`}, !affected.length ? 'No customer loses service' : affected.length === 1 ? '1 customer loses service' : `${affected.length} customers lose service`),
        affected.length > 0 && el('div', {}, customerList(affected, 'bad')),
        count > 0 && [el('div', {class: 'nm-alert'}, `${count} of these ${count === 1 ? 'is' : 'are'} in ${listNames(outside.map(entry => entry.network.name))}, outside the network you have open.`), button('Show Full network', () => openNetwork(null), 'small')],
        unknown.length > 0 && el('div', {}, el('div', {class: 'nm-quiet'}, 'Cannot be checked, their path is not complete:'), customerList(unknown, 'warn')),
        el('div', {}, cables.map(id => el('div', {class: 'nm-who'}, icon('cut'), el('span', {class: 'grow'}, Sockets.cableName(graph, cableOf(id))), button('Undo cut', () => toggleCut(id), 'small'))))),
    el('p', {class: 'nm-quiet'}, 'Tap another cable to cut it as well.')];
}
