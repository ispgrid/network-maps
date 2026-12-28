// Decides what the map shows when one network, or the Full network, is open.
// Plain functions only: no page, no map. tests/js/networks.test.mjs runs this file on its own.
const NetworkView = (() => {
    const placesById = graph => new Map(graph.places.map(place => [Number(place.id), place]));
    const endNetworks = (places, cable) => [...new Set([cable.from_place_id, cable.to_place_id]
        .map(id => places.get(Number(id))).filter(Boolean).map(place => Number(place.network_id)))];

    const cableNetworks = (graph, cable) => endNetworks(placesById(graph), cable);

    /** Every place each cable touches: both ends and the poles between them. */
    function routes(graph) {
        const byCable = new Map(graph.cables.map(cable => [Number(cable.id), [Number(cable.from_place_id), Number(cable.to_place_id)]]));
        graph.waypoints.forEach(point => { if (point.pole_id) byCable.get(Number(point.cable_id))?.push(Number(point.pole_id)); });
        return byCable;
    }

    function shown(graph, networkId, tracedCableIds = []) {
        const view = {places: new Set(), cables: new Set(), fadedPlaces: new Set(), fadedCables: new Set()};
        const places = placesById(graph), traced = new Set(tracedCableIds.map(Number)), routeOf = routes(graph);
        graph.places.forEach(place => { if (networkId === null || Number(place.network_id) === networkId) view.places.add(Number(place.id)); });
        const near = [];
        graph.cables.forEach(cable => {
            const id = Number(cable.id), route = routeOf.get(id);
            if (networkId === null || traced.has(id)) { view.cables.add(id); route.forEach(placeId => { if (places.has(placeId)) view.places.add(placeId); }); }
            else if (endNetworks(places, cable).includes(networkId)) { view.cables.add(id); near.push(...route); }
            else if (route.some(placeId => Number(places.get(placeId)?.network_id) === networkId)) { view.fadedCables.add(id); near.push(...route); }
        });
        near.forEach(id => { if (places.has(id) && !view.places.has(id)) view.fadedPlaces.add(id); });
        return view;
    }

    /** The far end of each cable that leaves the open network. */
    function exits(graph, networkId) {
        if (networkId === null) return [];
        const places = placesById(graph), found = new Map();
        graph.cables.forEach(cable => {
            const ends = [cable.from_place_id, cable.to_place_id].map(id => places.get(Number(id))).filter(Boolean);
            if (!ends.some(place => Number(place.network_id) === networkId)) return;
            ends.filter(place => Number(place.network_id) !== networkId).forEach(place => found.set(Number(place.id), {placeId: Number(place.id), networkId: Number(place.network_id)}));
        });
        return [...found.values()];
    }

    function counts(graph, networkId, canSeeCustomers) {
        const inside = graph.places.filter(place => networkId === null || Number(place.network_id) === networkId);
        const count = kind => inside.filter(place => place.kind === kind).length;
        return {pops: count('pop'), customers: canSeeCustomers ? count('customer') : null};
    }

    function nearest(graph, lat, lng) {
        const cos = Math.cos(lat * Math.PI / 180);
        let best = null, gap = Infinity;
        graph.places.forEach(place => {
            const distance = Math.hypot(Number(place.latitude) - lat, (Number(place.longitude) - lng) * cos);
            if (distance < gap) { gap = distance; best = Number(place.network_id); }
        });
        return best;
    }

    /** The outer corners of a set of points, in order. */
    function hull(points) {
        const sorted = [...new Map(points.map(point => [point.join(), point])).values()].sort((a, b) => a[0] - b[0] || a[1] - b[1]);
        if (sorted.length < 3) return sorted;
        const side = list => {
            const kept = [];
            list.forEach(point => {
                while (kept.length > 1) {
                    const [a, b] = kept.slice(-2);
                    if ((b[0] - a[0]) * (point[1] - a[1]) - (b[1] - a[1]) * (point[0] - a[0]) > 0) break;
                    kept.pop();
                }
                kept.push(point);
            });
            return kept.slice(0, -1);
        };
        return [...side(sorted), ...side(sorted.reverse())];
    }

    function group(graph, placeIds) {
        const places = placesById(graph);
        return [...graph.networks].sort((a, b) => String(a.name).localeCompare(String(b.name)))
            .map(network => ({network, placeIds: placeIds.map(Number).filter(id => Number(places.get(id)?.network_id) === Number(network.id))}))
            .filter(entry => entry.placeIds.length);
    }

    function search(graph, text, networkId) {
        const wanted = text.trim().toLowerCase(), result = {here: [], other: []}, places = placesById(graph);
        if (!wanted) return result;
        const add = (type, item, networkIds) => {
            if (String(item.name).toLowerCase().includes(wanted)) result[networkId === null || networkIds.includes(networkId) ? 'here' : 'other'].push({type, item, networkIds});
        };
        graph.places.forEach(place => add('place', place, [Number(place.network_id)]));
        graph.cables.forEach(cable => add('cable', cable, endNetworks(places, cable)));
        return result;
    }

    function linkName(graph, fromPlaceId, toPlaceId) {
        const ids = [fromPlaceId, toPlaceId].map(id => Number(graph.places.find(place => Number(place.id) === Number(id))?.network_id));
        const [from, to] = ids.map(id => graph.networks.find(network => Number(network.id) === id)?.name);
        return ids[0] !== ids[1] && from && to ? `Link ${from} to ${to}` : '';
    }

    // The standard fibre order. It starts again in each tube of twelve.
    const colours = [['Blue', '#1d6fe0'], ['Orange', '#f97316'], ['Green', '#16a34a'], ['Brown', '#8b4513'], ['Slate', '#7c8794'], ['White', '#ffffff'],
        ['Red', '#dc2626'], ['Black', '#000000'], ['Yellow', '#facc15'], ['Violet', '#7c3aed'], ['Rose', '#f9a8d4'], ['Aqua', '#22d3ee']];
    function core(number, cores) {
        const index = Number(number) - 1, [name, hex] = colours[index % 12];
        return {name, hex, label: `${index + 1} ${name}${Number(cores) > 12 ? `, tube ${Math.floor(index / 12) + 1}` : ''}`};
    }

    /** Cores of a cable that nothing is joined to yet at this place, by a splice or a splitter. */
    function freeCores(graph, placeId, cable) {
        const taken = new Set(graph.core_ends.filter(end => Number(end.place_id) === Number(placeId) && Number(end.cable_id) === Number(cable.id)).map(end => Number(end.core_number)));
        return Array.from({length: Number(cable.cores)}, (_, index) => index + 1).filter(number => !taken.has(number));
    }

    return {core, freeCores, cableNetworks, shown, exits, counts, nearest, hull, group, search, linkName};
})();
