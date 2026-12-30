// The map itself: places, cables, names, networks, and what is being drawn.
const layers = {areas: null, sectors: null, cables: null, places: null, labels: null, draft: null, plates: null};
const LINES = {feeder: '#2563eb', distribution: '#ea850c', drop: '#0d9488'};
const PINS = {pop: 'POP', closure: 'JC', splitter: 'FDB', chamber: 'CH', building: '', tower: ''};
const isDark = () => document.documentElement.classList.contains('dark');
let shownPlaces = new Set(), drawnZoom = '', drawnArea = null;

/** Zoomed out, the Full network leaves out customers, drops, poles and chambers. */
const zoomedOut = () => ui.network === null && map.getZoom() < DETAIL_ZOOM;
const zoomLook = () => `${zoomedOut()} ${map.getZoom() >= SECTOR_ZOOM} ${map.getZoom() >= DETAIL_ZOOM} ${map.getZoom() >= 18}`;

const waypointsOf = cable => index.waypoints.get(Number(cable.id)) ?? [];
function cablePoints(cable) {
    const ends = [placeOf(cable.from_place_id), placeOf(cable.to_place_id)];
    if (ends.some(end => !end)) return [];
    return [ends[0], ...waypointsOf(cable).map(item => item.pole_id ? placeOf(item.pole_id) : item).filter(Boolean), ends[1]].map(point);
}
/** Along the route, with the loops and slack that were written down. */
function cableMetres(cable) {
    const points = cablePoints(cable), route = points.slice(1).reduce((sum, spot, index) => sum + L.latLng(points[index]).distanceTo(spot), 0);
    return route + [cable.slack_metres, cable.loop_from_metres, cable.loop_to_metres, ...waypointsOf(cable).map(item => item.loop_metres)].reduce((sum, metres) => sum + Number(metres ?? 0), 0);
}

function drawMap() {
    if (!map || !graph) return;
    Object.values(layers).forEach(layer => layer.clearLayers());
    shownPlaces = new Set();
    drawnZoom = zoomLook();
    // Only what is on the screen or close to it. The rest follows when the map moves.
    drawnArea = map.getBounds().pad(.6);
    const traced = new Set((ui.trace?.trace.hops ?? []).map(hop => Number(hop.cable_id))), cut = new Set(ui.cuts?.cables ?? []);
    const affected = new Set((ui.cuts?.affected ?? []).map(Number)), unknown = new Set((ui.cuts?.unknown ?? []).map(Number));
    const view = NetworkView.shown(graph, ui.network, [...traced]), far = zoomedOut(), kept = new Set([...affected, ...unknown, Number(ui.card?.place), ...(ui.found ? [ui.found.reading.place, ...ui.found.spots.flatMap(spot => [spot.from_place_id, spot.near_place_id, spot.customer_place_id])] : []).map(Number)]);
    graph.cables.filter(cable => traced.has(Number(cable.id)) || Number(cable.id) === Number(ui.card?.cable)).forEach(cable => kept.add(Number(cable.from_place_id)).add(Number(cable.to_place_id)));
    graph.cables.forEach(cable => drawCable(cable, {view, far, kept, traced: traced.has(Number(cable.id)), cut: cut.has(Number(cable.id)), dimmed: traced.size > 0 || ui.found?.spots.length > 0}));
    // A building shows what happens to the customers in it.
    const markOf = place => { const ids = place.kind === 'building' ? residentsOf(place).map(item => Number(item.id)) : [Number(place.id)]; return ids.some(id => affected.has(id)) ? 'affected' : ids.some(id => unknown.has(id)) ? 'unknown' : ''; };
    graph.places.forEach(place => drawPlace(place, {view, far, kept, mark: markOf(place), affected}));
    drawSectors(tower => view.fadedPlaces.has(Number(tower.id)));
    drawFound();
    drawNetworks();
    drawDraft();
}

function drawCable(cable, {view, far, kept, traced, cut, dimmed}) {
    const id = Number(cable.id), faded = view.fadedCables.has(id), chosen = Number(ui.card?.cable) === id;
    if (!faded && !view.cables.has(id)) return;
    const drop = cable.kind === 'drop' || isLine(cable), radio = isRadio(cable);
    if (far && drop && !cut && !traced && ![cable.from_place_id, cable.to_place_id].some(end => kept.has(Number(end)))) return;
    const points = cablePoints(cable), [from, to] = [cable.from_place_id, cable.to_place_id].map(placeOf);
    if (points.length && !drawnArea.intersects(L.latLngBounds(points))) return;
    // A drop inside a building has nothing to show on the map.
    if (points.length < 2 || (from.mounted_on_id && from.mounted_on_id === to.mounted_on_id && isInside(from))) return;
    if (chosen) L.polyline(points, {color: '#22c55e', weight: 15, opacity: .55, interactive: false}).addTo(layers.cables);
    if (Number(cable.underground)) L.polyline(points, {className: 'nm-under', weight: drop ? 10 : 12, opacity: faded || (dimmed && !traced) ? .35 : 1, interactive: false}).addTo(layers.cables);
    L.polyline(points, {className: radio && !cut && !traced ? `nm-radio ${drop ? 'line' : ''}` : '', color: cut ? '#dc2626' : traced ? '#a855f7' : LINES[cable.kind], opacity: faded || (dimmed && !traced) ? .35 : 1, weight: traced ? 8 : isLine(cable) ? 2.5 : drop ? 3.5 : 5, dashArray: cut ? '3 11' : radio ? (traced ? '1 14' : drop ? '1 8' : '1 10') : drop && !traced ? '6 6' : null, interactive: false}).addTo(layers.cables);
    // A wide line that is not seen, so a thumb can hit a thin cable.
    L.polyline(points, {className: 'nm-hit', weight: 24, opacity: 0, bubblingMouseEvents: false}).on('click', event => tapCable(cable, event.latlng)).addTo(layers.cables);
    if (ui.names && cable.name && !faded && !dimmed && map.getZoom() >= DETAIL_ZOOM) label(middle(points), cable.name, 'cable');
}
/** Halfway along the longest stretch, where a name has the most room. */
function middle(points) {
    const longest = points.slice(1).map((spot, index) => [L.latLng(points[index]).distanceTo(spot), index]).sort((a, b) => b[0] - a[0])[0][1];
    return [0, 1].map(axis => (points[longest][axis] + points[longest + 1][axis]) / 2);
}
const label = (spot, text, look) => L.marker(spot, {interactive: false, keyboard: false, icon: L.divIcon({className: '', html: el('span', {class: `nm-name ${look}`}, text), iconSize: [0, 0]})}).addTo(layers.labels);

function drawPlace(place, {view, far, kept, mark, affected}) {
    const id = Number(place.id), {kind} = place, faded = view.fadedPlaces.has(id), big = kind in PINS, zoom = map.getZoom();
    if (isInside(place) || (!faded && !view.places.has(id)) || !drawnArea.contains(point(place))) return;
    if (far && ['customer', 'pole', 'chamber'].includes(kind) && !kept.has(id)) return;
    // A pole or chamber with equipment is under it. Drawing a cable still finds it.
    if (isHolder(place) && mountedOn(place).length && !kept.has(id)) return;
    shownPlaces.add(id);
    const chosen = [ui.card?.place, ui.trace?.place, ui.found?.reading.place, ui.mode?.from].some(other => Number(other) === id || (kind === 'building' && Number(placeOf(other)?.mounted_on_id) === id));
    const residents = kind === 'building' ? residentsOf(place) : [], lost = residents.filter(item => affected.has(Number(item.id))).length;
    const pin = el('div', {class: `nm-pin ${kind} ${mark || (kind === 'customer' && !isActive(place) ? 'inactive' : '')} ${chosen ? 'chosen' : ''}`}, kind === 'building' ? [icon('house'), residents.length > 0 && el('b', {}, lost || residents.length)] : kind === 'tower' ? icon('waves') : PINS[kind] ?? '');
    const marker = L.marker(point(place), {icon: L.divIcon({className: 'nm-marker', html: pin, iconSize: [40, 40], iconAnchor: [20, 20]}), opacity: faded ? .5 : 1, zIndexOffset: chosen ? 900 : big ? 300 : 0});
    if (matchMedia('(hover:hover)').matches) marker.bindTooltip(el('span', {}, place.name), {direction: 'top', offset: [0, -16]});
    marker.on('click', event => { L.DomEvent.stopPropagation(event); tapPlace(place); }).addTo(layers.places);
    marker.getElement().setAttribute('aria-label', `${KINDS[kind]?.[0] ?? kind} ${place.name}`);
    if (ui.names && !faded && (big ? zoom >= DETAIL_ZOOM : kind === 'customer' && zoom >= 18)) label(point(place), place.name, big ? 'big' : '');
}

/** The spot that is being added, or the cable that is being drawn. */
function drawDraft() {
    if (!map) return;
    layers.draft.clearLayers();
    const {mode} = ui, draft = (spot, options) => L.circleMarker(spot, {className: 'nm-draft', weight: 4, fillOpacity: 1, interactive: false, ...options}).addTo(layers.draft);
    if (mode?.spot) draft(mode.spot, {radius: 11, fillColor: '#22c55e'});
    if (!mode?.points || !mode.from) return;
    const spots = [placeOf(mode.from), ...mode.points.map(item => item.pole_id ? placeOf(item.pole_id) : item), mode.to && placeOf(mode.to)].filter(Boolean).map(point);
    L.polyline(spots, {className: 'nm-draft', weight: 4, dashArray: '2 8', interactive: false}).addTo(layers.draft);
    spots.slice(1, mode.to ? -1 : undefined).forEach(spot => draft(spot, {radius: 6, fillColor: '#fff'}));
}

/** Tinted areas with name plates in the Full network, and signs where a cable leaves an open one. */
function drawNetworks() {
    layers.areas.clearLayers();
    layers.plates.clearLayers();
    const sign = (latlng, name, note, open) => {
        const plate = el('div', {class: 'nm-plate'}, el('b', {}, name), note && el('small', {}, note));
        L.marker(latlng, {icon: L.divIcon({className: '', html: plate, iconSize: [0, 0]}), zIndexOffset: 1000}).on('click', event => { L.DomEvent.stopPropagation(event); if (!ui.mode) open(); }).addTo(layers.plates);
    };
    if (ui.network !== null) {
        if (!ui.trace && !ui.found) NetworkView.exits(graph, ui.network).forEach(exit => {
            const spot = map.latLngToLayerPoint(point(placeOf(exit.placeId))).add([0, map.getZoom() >= DETAIL_ZOOM && ui.names ? 44 : 24]);
            sign(map.layerPointToLatLng(spot), `Continues in ${networkName(exit.networkId)}`, null, () => openNetwork(exit.networkId));
        });
        return;
    }
    const taken = [], meet = (a, b) => a[0] < b[2] && a[2] > b[0] && a[1] < b[3] && a[3] > b[1];
    const outlines = graph.networks.map(network => {
        const id = Number(network.id), spots = NetworkView.hull(graph.places.filter(place => Number(place.network_id) === id).map(place => { const spot = map.latLngToLayerPoint(point(place)); return [spot.x, spot.y]; }));
        return {network, id, spots, xs: spots.map(spot => spot[0]), ys: spots.map(spot => spot[1])};
    }).filter(outline => outline.spots.length).sort((a, b) => Math.min(...a.ys) - Math.min(...b.ys));
    // The outermost networks choose first: their names have open map above and below them.
    if (outlines.length > 2) outlines.splice(1, 0, outlines.pop());
    const pins = graph.places.filter(place => shownPlaces.has(Number(place.id))).map(place => { const {x, y} = map.latLngToLayerPoint(point(place)); return [x - 18, y - 18, x + 18, y + 18]; });
    outlines.forEach(({network, id, spots, xs, ys}) => {
        const inView = map.getBounds().intersects(L.latLngBounds(spots.map(spot => map.layerPointToLatLng(spot))));
        const outline = spots.map(spot => map.layerPointToLatLng(spot)), style = {pane: 'nm-areas', interactive: false, className: 'nm-area', weight: 46, opacity: 1, fillOpacity: 1};
        (spots.length === 1 ? L.circleMarker(outline[0], {...style, radius: 12, weight: 24}) : spots.length === 2 ? L.polyline(outline, {...style, className: 'nm-area line'}) : L.polygon(outline, style)).addTo(layers.areas);
        if (!inView || ui.trace || ui.found || ui.cuts || ui.mode) return;
        const note = networkSummary(id), middle = (Math.min(...xs) + Math.max(...xs)) / 2;
        const {x: edge, y: roof} = map.containerPointToLayerPoint([0, 0]), floor = roof + map.getSize().y - 95;
        const width = Math.min(244, Math.max(String(network.name).length * 9.5, note.length * 7) + 26);
        const left = Math.min(...xs) + width / 2, right = Math.max(...xs) - width / 2, above = Math.min(...ys) - 78, under = Math.max(...ys) + 30;
        const box = (x, top) => { const at = Math.max(edge + width / 2 + 6, Math.min(edge + map.getSize().x - width / 2 - 6, x)); return [at - width / 2, top, at + width / 2, top + 48]; };
        // Closest place that covers no other name and as little equipment as possible, inside the visible map.
        const cost = (area, away) => away + pins.filter(pin => meet(area, pin)).length * 40 + (area[1] < roof || area[3] > floor ? 400 : 0) + (taken.some(other => meet(area, other)) ? 1000 : 0);
        const choices = [0, 1, 2].flatMap(step => [middle, left, right].flatMap((x, side) => [above - step * 54, under + step * 54].map((top, below) => { const area = box(x, top); return {area, cost: cost(area, step * 54 + (side ? 12 : 0) + below * 6)}; })));
        const spot = choices.reduce((best, next) => next.cost < best.cost ? next : best).area;
        taken.push(spot);
        sign(map.layerPointToLatLng([(spot[0] + spot[2]) / 2, spot[1]]), network.name, note, () => openNetwork(id));
    });
}

/** How much of the map the card, the tools and the message at the top cover. */
function covered() {
    const phone = isPhone(), card = cardBox.hidden ? null : cardBox;
    return {paddingTopLeft: [50, sayBox.hidden ? 60 : sayBox.offsetHeight + 40], paddingBottomRight: [card && !phone ? card.offsetWidth + 50 : 50, phone ? (card ? card.offsetHeight + 45 : 105) : 100]};
}
function fitTo(points, maxZoom = 18) {
    if (points.length) map.fitBounds(points, {maxZoom, ...covered()});
}
/** Moves the map just enough to keep a spot clear of what lies on it. */
const keepVisible = spot => map.panInside(spot, covered());
function fitNetwork() {
    const ends = NetworkView.exits(graph, ui.network).map(exit => exit.placeId);
    fitTo(graph.places.filter(place => ui.network === null || Number(place.network_id) === ui.network || ends.includes(Number(place.id))).map(point));
}

function startMap() {
    map = L.map(root.querySelector('#nm-map'), {zoomControl: !isPhone()}).setView([20.5937, 78.9629], 5);
    map.attributionControl.setPrefix(`${map.attributionControl.options.prefix} | <a href="https://maplibre.org" target="_blank" rel="noopener">MapLibre</a>`);
    map.createPane('nm-areas').style.zIndex = 350;
    map.getPane('nm-areas').style.pointerEvents = 'none';
    Object.keys(layers).forEach(name => { layers[name] = L.layerGroup().addTo(map); });
    const unavailable = () => toast('The background map could not load. The network is still shown. Check your connection or the map provider.', {bad: true});
    const frameSize = new ResizeObserver(() => { if (root.isConnected) map.invalidateSize(); else frameSize.disconnect(); });
    frameSize.observe(frame);
    try {
        const gl = L.maplibreGL({style: basemap[isDark() ? 'dark' : 'light'], attributionControl: {customAttribution: basemap.attribution}}).addTo(map).getMaplibreMap();
        let dark = isDark(), told = false;
        const watcher = new MutationObserver(() => {
            if (!root.isConnected) return watcher.disconnect();
            if (dark === isDark()) return;
            dark = isDark();
            gl.setStyle(basemap[dark ? 'dark' : 'light']);
        });
        watcher.observe(document.documentElement, {attributes: true, attributeFilter: ['class']});
        gl.on('error', () => { if (!told) unavailable(); told = true; });
        gl.on('load', () => { if (told && toastBox.textContent.startsWith('The background map')) hideToast(); });
    } catch (error) {
        unavailable();
    }
    map.on('click', event => tapMap(event.latlng));
    const enough = () => zoomLook() === drawnZoom && drawnArea?.contains(map.getBounds());
    map.on('zoomend', () => { if (graph && !enough()) drawMap(); else if (graph) drawNetworks(); });
    map.on('moveend', () => { if (graph && !enough()) drawMap(); else if (graph && ui.network === null) drawNetworks(); });
}
