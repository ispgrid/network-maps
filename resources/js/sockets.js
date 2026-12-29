// What can be joined inside a place, and how it is listed. Plain functions only: no page, no map.
// Everything that can be joined is a socket: core "c12.3", splitter "s7.in" or "s7.2", LIU or switch "d4.port.5",
// OLT "d5.pon.1" or "d5.in.2". Socket.php and JoinService.php follow the same rules; tests/fixtures/joins.json checks both.
const Sockets = (() => {
    const parse = id => {
        const [, type, item, name, number] = String(id).match(/^([csd])(\d+)\.(?:(port|pon|in)\.?)?(\d+)?$/) ?? [];
        return {type, id: Number(item), name: type === 'c' ? 'core' : name ?? 'port', number: number ? Number(number) : null};
    };
    const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;
    const find = (items, id) => items.find(item => Number(item.id) === Number(id));
    const range = count => Array.from({length: Number(count)}, (_, index) => index + 1);

    const read = new WeakMap();
    /** Which sockets are joined in each place. Read once for each snapshot. */
    function index(graph) {
        if (read.has(graph)) return read.get(graph);
        const places = new Map(), rows = new Map(), busy = new Set(graph.busy ?? []);
        const socketOf = end => end.cable_id ? `c${end.cable_id}.${end.core_number}` : end.device_id ? `d${end.device_id}.${['back', 'front'].includes(end.socket) ? 'port' : end.socket}.${end.socket_number}` : `s${end.splitter_id}.in`;
        graph.core_ends.forEach(end => { const id = Number(end.connection_id); rows.set(id, [...(rows.get(id) ?? []), end]); });
        graph.connections.forEach(connection => {
            const id = Number(connection.id), ends = rows.get(id) ?? [], place = Number(connection.place_id);
            const pairs = connection.kind === 'splitter' ? ends.map(end => [`s${id}.${end.role === 'input' ? 'in' : end.port_number}`, socketOf(end)]) : ends.slice(1).map(end => [socketOf(ends[0]), socketOf(end)]);
            const at = places.get(place) ?? {joints: [], others: new Map()};
            pairs.forEach(([a, b]) => { at.joints.push([a, b]); at.others.set(a, [...(at.others.get(a) ?? []), b]); at.others.set(b, [...(at.others.get(b) ?? []), a]); });
            places.set(place, at);
        });
        read.set(graph, {places, busy});
        return read.get(graph);
    }
    const joints = (graph, placeId) => index(graph).places.get(Number(placeId))?.joints ?? [];
    const others = (graph, placeId, id) => index(graph).places.get(Number(placeId))?.others.get(id) ?? [];
    /** Used by something this person may not see. A core has two ends, so its place is written with it: "c3.2@7". */
    const isBusy = (graph, placeId, id) => index(graph).busy.has(id[0] === 'c' ? `${id}@${Number(placeId)}` : id);

    /** What a socket belongs to, or null when this place does not have it. */
    function owner(graph, placeId, id) {
        const socket = parse(id), here = Number(placeId);
        if (socket.type === 'c') {
            const cable = find(graph.cables, socket.id);
            return cable && [cable.from_place_id, cable.to_place_id].some(end => Number(end) === here) && socket.number >= 1 && socket.number <= Number(cable.cores) ? {kind: 'core', item: cable} : null;
        }
        if (socket.type === 's') {
            const splitter = find(graph.connections, socket.id);
            return splitter?.kind === 'splitter' && Number(splitter.place_id) === here && (socket.name === 'in' || socket.number >= 1 && socket.number <= Number(splitter.ratio)) ? {kind: 'splitter', item: splitter} : null;
        }
        const device = find(graph.devices, socket.id);
        const most = device && Number(device.place_id) === here ? {'liu.port': device.ports, 'switch.port': device.ports, 'olt.pon': device.ports, 'olt.in': device.inputs}[`${device.kind}.${socket.name}`] : 0;
        return socket.number >= 1 && socket.number <= Number(most ?? 0) ? {kind: device.kind, item: device} : null;
    }

    /** An LIU port holds two: its fibre at the back and a patch cord at the front. */
    function free(graph, placeId, id) {
        const joined = others(graph, placeId, id);
        return !isBusy(graph, placeId, id) && joined.length < (owner(graph, placeId, id)?.kind === 'liu' ? 2 : 1);
    }
    const hasFibre = (graph, placeId, id) => others(graph, placeId, id).some(other => other[0] === 'c');

    /** Whether the first splitter feeds the second, straight or through others. */
    function feeds(graph, placeId, first, second) {
        for (let id = second, steps = 0; id && steps < 100; steps++) {
            if (id === first) return true;
            const above = others(graph, placeId, `s${id}.in`)[0];
            id = above?.[0] === 's' ? parse(above).id : null;
        }
        return false;
    }

    function canJoin(graph, placeId, a, b) {
        if (a === b || !free(graph, placeId, a) || !free(graph, placeId, b)) return false;
        const [x, y] = [a, b].map(id => ({...parse(id), text: id, kind: owner(graph, placeId, id)?.kind})).sort((m, n) => 'csd'.indexOf(m.type) - 'csd'.indexOf(n.type));
        if (!x.kind || !y.kind) return false;
        if (x.type === 'c' && y.type === 'c') return x.id !== y.id && ['closure', 'splitter', 'pop'].includes(find(graph.places, placeId)?.kind);
        if (x.type === 'c' && y.type === 's') return true;
        if (x.type === 's' && y.type === 's') {
            const [port, input] = x.name === 'in' ? [y, x] : [x, y];
            return port.name !== 'in' && input.name === 'in' && !feeds(graph, placeId, input.id, port.id);
        }
        const pair = [`${x.kind}.${x.name}`, `${y.kind}.${y.name}`].sort().join(' ');
        if (!['core.core liu.port', 'core.core olt.pon', 'liu.port olt.pon', 'liu.port switch.port', 'olt.in switch.port', 'switch.port switch.port'].includes(pair)) return false;
        if (x.type === 'd' && x.id === y.id) return false;
        const liu = [x, y].find(socket => socket.kind === 'liu');
        if (!liu) return true;
        const back = hasFibre(graph, placeId, liu.text);
        return x.type === 'c' ? !back : others(graph, placeId, liu.text).length === (back ? 1 : 0);
    }

    const account = place => ({...place, active: Number(place.account?.status_id) === 1});
    const customerOf = (graph, cable) => cable.kind === 'drop' ? [cable.from_place_id, cable.to_place_id].map(id => find(graph.places, id)).find(place => place?.kind === 'customer') : undefined;
    function cableName(graph, cable) {
        if (cable.name) return cable.name;
        const customer = customerOf(graph, cable);
        return customer ? `Drop to ${customer.name}` : [cable.from_place_id, cable.to_place_id].map(id => find(graph.places, id)?.name ?? '?').join(' to ');
    }
    const coreName = (graph, id) => { const socket = parse(id), cable = find(graph.cables, socket.id); return NetworkView.core(socket.number, cable?.cores).label; };

    /** A socket the way staff say it, inside a sentence. */
    function title(graph, id) {
        const socket = parse(id);
        if (socket.type === 'c') {
            const cable = find(graph.cables, socket.id), customer = cable && customerOf(graph, cable);
            return customer ? customer.name : cable ? `${coreName(graph, id)} in ${cableName(graph, cable)}` : 'a fibre';
        }
        if (socket.type === 's') return socket.name === 'in' ? 'the splitter input' : `port ${socket.number}`;
        return `${find(graph.devices, socket.id)?.name ?? '?'} ${{port: 'port', pon: 'PON', in: 'input'}[socket.name]} ${socket.number}`;
    }

    const customersOn = (graph, id) => graph.customers_on ? Number(graph.customers_on[id] ?? 0) : null;
    const people = (graph, id) => { const count = customersOn(graph, id); return count ? plural(count, 'customer') : ''; };
    const state = (graph, placeId, id) => isBusy(graph, placeId, id) ? 'busy' : others(graph, placeId, id).length ? 'used' : 'free';
    const ending = (graph, placeId) => graph.cables.filter(cable => [cable.from_place_id, cable.to_place_id].some(id => Number(id) === Number(placeId)));

    /** Cores in use at one place, or at either end of the cable. */
    function usedCores(graph, cableId, placeId = null) {
        const cable = find(graph.cables, cableId), ends = placeId === null ? [cable.from_place_id, cable.to_place_id] : [placeId];
        return range(cable.cores).filter(number => {
            const id = `c${cable.id}.${number}`;
            return ends.some(end => isBusy(graph, end, id) || others(graph, end, id).length || find(graph.places, end)?.kind === 'customer' && number === Number(cable.customer_core));
        });
    }

    function vlans(device, input) {
        try { return String((typeof device.settings === 'string' ? JSON.parse(device.settings) : device.settings)?.vlans?.[input] ?? ''); } catch (error) { return ''; }
    }

    function cableGroup(graph, placeId, cable, column, full) {
        const id = Number(cable.id), used = usedCores(graph, id, placeId).length;
        const rows = range(cable.cores).map(number => { const core = `c${id}.${number}`, taken = state(graph, placeId, core); return {id: core, number, core: number, label: coreName(graph, core), sub: taken === 'busy' ? 'In use' : people(graph, core), state: taken}; });
        return {key: `c${id}`, kind: 'cable', item: id, column, title: cableName(graph, cable), note: `${plural(cable.cores, 'core')}, ${used} used`, full, empty: false, top: [], rows};
    }

    function splitterGroup(graph, placeId, splitter, column, position, several) {
        const id = Number(splitter.id), input = `s${id}.in`, from = others(graph, placeId, input)[0];
        const on = other => {
            const socket = parse(other), cable = socket.type === 'c' && find(graph.cables, socket.id);
            return cable ? customerOf(graph, cable)?.name ?? `${coreName(graph, other)}, ${cableName(graph, cable)}` : 'Another splitter';
        };
        const rows = range(splitter.ratio).map(number => {
            const port = `s${id}.${number}`, taken = state(graph, placeId, port), other = others(graph, placeId, port)[0], socket = other && parse(other);
            const cable = socket?.type === 'c' ? find(graph.cables, socket.id) : null, customer = cable && customerOf(graph, cable);
            return {id: port, number, label: taken === 'busy' ? 'In use' : other ? on(other) : 'Free', sub: '', state: taken, customer: customer ? account(customer) : null};
        });
        const used = rows.filter(row => row.state !== 'free').length;
        const top = [{id: input, label: 'Input', core: from?.[0] === 'c' ? parse(from).number : null, sub: from ? on(from) : isBusy(graph, placeId, input) ? 'In use' : '', state: state(graph, placeId, input)}];
        return {key: `s${id}`, kind: 'splitter', item: id, column, title: `1:${splitter.ratio} splitter${several ? ` ${position}` : ''}`, note: `${used} of ${splitter.ratio} ports used`, full: false, empty: !used && top[0].state === 'free', top, rows};
    }

    function deviceGroup(graph, placeId, device, column) {
        const id = Number(device.id), socket = device.kind === 'olt' ? 'pon' : 'port', word = device.kind === 'olt' ? 'PON' : 'Port';
        const row = (key, label) => { const other = others(graph, placeId, key).find(name => name[0] === 'd'); return {id: key, number: parse(key).number, label, state: state(graph, placeId, key), partner: other ? title(graph, other) : ''}; };
        const rows = range(device.ports).map(number => { const key = `d${id}.${socket}.${number}`, port = row(key, `${word} ${number}`); return {...port, sub: device.kind === 'olt' ? people(graph, key) : device.kind === 'switch' ? port.partner : ''}; });
        const inputs = range(device.inputs ?? 0).map(number => { const input = row(`d${id}.in.${number}`, `Input ${number}`), list = vlans(device, number); return {...input, vlans: list, sub: list ? `VLAN ${list}` : input.partner || 'Not linked'}; });
        const spare = inputs.find(input => input.state === 'free');
        return {key: `d${id}`, kind: device.kind, item: id, column, title: device.name, note: `${device.rack || 'No rack'}, ${plural(device.ports, word === 'PON' ? 'PON' : 'port')}`, full: false,
            empty: ![...rows, ...inputs].some(port => port.state !== 'free'), top: inputs.filter(input => input.state !== 'free' || input.vlans || input === spare), rows};
    }

    /** What a place holds, as lists of sockets in columns. */
    function groups(graph, placeId) {
        const place = find(graph.places, placeId), cables = ending(graph, placeId), here = Number(placeId);
        const drops = cables.filter(cable => cable.kind === 'drop'), wide = cables.filter(cable => cable.kind !== 'drop');
        const joinedTo = drop => range(drop.cores).flatMap(number => others(graph, here, `c${drop.id}.${number}`));
        const waiting = drops.filter(drop => !joinedTo(drop).length), direct = drops.filter(drop => joinedTo(drop).some(id => id[0] !== 's'));
        const wait = waiting.length ? [{key: 'wait', kind: 'wait', item: null, column: 0, title: place.kind === 'splitter' ? 'Not on a port yet' : 'Not joined yet', note: '', full: true, empty: false, top: [],
            rows: waiting.map(drop => ({id: `c${drop.id}.${drop.customer_core}`, number: null, core: Number(drop.customer_core), label: customerOf(graph, drop)?.name ?? cableName(graph, drop), sub: '', state: 'free'}))}] : [];
        const own = graph.connections.filter(connection => connection.kind === 'splitter' && Number(connection.place_id) === here);
        const splitters = own.map((splitter, position) => splitterGroup(graph, here, splitter, 1, position + 1, own.length > 1));
        if (place.kind === 'closure') {
            // The cable that comes in stands at the left, everything it can go to at the right.
            const first = wide.find(cable => Number(cable.to_place_id) === here) ?? wide[0], list = cable => cableGroup(graph, here, cable, cable === first ? 0 : 1, Number(cable.cores) <= 12);
            return [...wait, ...(first ? [list(first)] : []), ...[...wide.filter(cable => cable !== first), ...direct].map(list), ...splitters];
        }
        const devices = (graph.devices ?? []).filter(device => Number(device.place_id) === here), kinds = ['liu', 'olt', 'switch'];
        return [...wait, ...[...wide, ...direct].map(cable => cableGroup(graph, here, cable, 0, false)), ...splitters,
            ...kinds.flatMap((kind, position) => devices.filter(device => device.kind === kind).map(device => deviceGroup(graph, here, device, position + 1)))];
    }

    /** What is used and the first two that are free. "keep" holds what must stay in view, such as the chosen one. */
    function short(group, open, keep = []) {
        if (open || group.full) return {rows: group.rows, hidden: 0};
        const spare = group.rows.filter(row => row.state === 'free').slice(0, 2), rows = group.rows.filter(row => row.state !== 'free' || spare.includes(row) || keep.includes(row.id));
        return {rows, hidden: group.rows.length - rows.length};
    }

    /** The joints of a place. A patch cord takes the colour of the fibre behind its LIU port. */
    function wires(graph, placeId) {
        return joints(graph, placeId).map(([a, b]) => {
            const core = [a, b].find(id => id[0] === 'c') ?? [a, b].flatMap(id => owner(graph, placeId, id)?.kind === 'liu' ? others(graph, placeId, id) : []).find(id => id[0] === 'c');
            return {a, b, core: core ? parse(core).number : null, customers: graph.customers_on ? Math.min(customersOn(graph, a), customersOn(graph, b)) : null};
        });
    }

    /** Numbers of the cores that are free on both cables. */
    const matching = (graph, placeId, cableA, cableB) => range(Math.min(...[cableA, cableB].map(id => Number(find(graph.cables, id).cores))))
        .filter(number => [cableA, cableB].every(id => free(graph, placeId, `c${id}.${number}`)));

    return {parse, others, free, canJoin, groups, short, wires, title, matching, usedCores, vlans, cableName, customerOf, customersOn, ending, plural};
})();
