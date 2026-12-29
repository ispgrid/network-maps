import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const read = path => readFileSync(new URL(path, import.meta.url), 'utf8');
const Sockets = new Function(`${read('../../resources/js/networks.js')}; ${read('../../resources/js/sockets.js')}; return Sockets;`)();
const fixture = JSON.parse(read('../fixtures/joins.json'));
const POP = 1, CLOSURE = 2, BOX = 3;

/** The map of the fixture, with more joints as [place, socket, socket]. */
function map(joints = [], more = {}) {
    const graph = structuredClone(fixture.graph);
    Object.assign(graph, { customers_on: {}, busy: [] }, more);
    joints.forEach(([place, a, b]) => {
        const at = id => { const s = Sockets.parse(id); return s.type === 'c' ? { cable_id: s.id, core_number: s.number } : s.type === 's' ? { splitter_id: s.id } : { device_id: s.id, socket: s.name, socket_number: s.number }; };
        const end = (connection, id, extra = {}) => graph.core_ends.push({ id: graph.core_ends.length + 1, connection_id: connection, place_id: place, cable_id: null, core_number: null, role: null, port_number: null, device_id: null, socket: null, socket_number: null, splitter_id: null, ...at(id), ...extra });
        const port = [a, b].find(id => id[0] === 's' && !id.endsWith('.in')) ?? [a, b].find(id => id[0] === 's');
        if (port) { const s = Sockets.parse(port); return end(s.id, port === a ? b : a, { role: s.number ? 'output' : 'input', port_number: s.number }); }
        const id = 100 + graph.connections.length;
        graph.connections.push({ id, place_id: place, kind: 'splice', ratio: null });
        end(id, a); end(id, b);
    });
    return graph;
}
const group = (graph, place, key) => Sockets.groups(graph, place).find(item => item.key === key);
const cores = (graph, cable, count) => { graph.cables.find(item => item.id === cable).cores = count; return graph; };

test('joins what the server joins, from either side', () => {
    const graph = map();
    fixture.pairs.forEach(({ why, place, a, b, ok }) => {
        assert.equal(Sockets.canJoin(graph, place, a, b), ok, `${why}: ${a} with ${b}`);
        assert.equal(Sockets.canJoin(graph, place, b, a), ok, `${why}: ${b} with ${a}`);
    });
});

test('refuses splitters that feed each other in a circle', () => {
    const graph = map([[CLOSURE, 's1.1', 's2.in']]);
    assert.equal(Sockets.canJoin(graph, CLOSURE, 's2.3', 's1.in'), false);
    assert.equal(Sockets.canJoin(graph, CLOSURE, 's2.3', 'c3.1'), true);
});

test('reads ids that the server sends as text', () => {
    const graph = map([[CLOSURE, 'c1.2', 'c3.2']]);
    graph.core_ends.forEach(end => Object.keys(end).forEach(key => { if (typeof end[key] === 'number') end[key] = String(end[key]); }));
    graph.connections.forEach(item => { item.place_id = String(item.place_id); item.id = String(item.id); });
    assert.equal(Sockets.free(graph, CLOSURE, 'c1.2'), false);
    assert.deepEqual(Sockets.others(graph, CLOSURE, 'c1.2'), ['c3.2']);
});

test('shows used ports and two free ones', () => {
    const rows = [1, 2, 3, 4, 5, 6].map(number => ({ id: `s1.${number}`, state: number === 5 ? 'used' : number === 4 ? 'busy' : 'free' }));
    const { rows: shown, hidden } = Sockets.short({ rows }, false);
    assert.deepEqual(shown.map(row => row.id), ['s1.1', 's1.2', 's1.4', 's1.5']);
    assert.equal(hidden, 2);
    assert.equal(Sockets.short({ rows }, true).rows.length, 6);
    assert.equal(Sockets.short({ rows, full: true }, false).rows.length, 6);
    // The one that was just tapped stays in view when the list is shortened again.
    assert.deepEqual(Sockets.short({ rows }, false, ['s1.6']).rows.map(row => row.id), ['s1.1', 's1.2', 's1.4', 's1.5', 's1.6']);
});

test('shows a 1:32 splitter with nothing used as two rows and 30 hidden', () => {
    const graph = map();
    graph.connections[1].ratio = 32;
    const { rows, hidden } = Sockets.short(group(graph, CLOSURE, 's2'), false);
    assert.deepEqual([rows.length, hidden], [2, 30]);
});

test('never hides a used port 31', () => {
    const graph = map([[CLOSURE, 's2.31', 'c3.4']]);
    graph.connections[1].ratio = 32;
    const { rows } = Sockets.short(group(graph, CLOSURE, 's2'), false);
    assert.deepEqual(rows.map(row => row.number), [1, 2, 31]);
    assert.equal(rows[2].label, '4 Brown, Dist A');
});

test('shows all cores of a 12 core cable in a closure and shortens a 24 core one', () => {
    assert.equal(Sockets.short(group(map(), CLOSURE, 'c1'), false).hidden, 0);
    assert.equal(Sockets.short(group(cores(map(), 1, 24), CLOSURE, 'c1'), false).hidden, 22);
    assert.equal(Sockets.short(group(map(), POP, 'c1'), false).hidden, 9);
});

test('puts cables, LIU, OLT and switch in columns 0 to 3', () => {
    assert.deepEqual(Sockets.groups(map(), POP).map(item => [item.key, item.column]), [['c1', 0], ['c2', 0], ['d1', 1], ['d5', 1], ['d2', 2], ['d3', 3], ['d4', 3], ['links', 3]]);
});

test('puts the cable that comes in on the left of a closure', () => {
    assert.deepEqual(Sockets.groups(map(), CLOSURE).map(item => [item.key, item.column]), [['c1', 0], ['c3', 1], ['s1', 1], ['s2', 1]]);
});

test('gives an OLT its linked inputs, their VLANs and one free input', () => {
    const olt = group(map(), POP, 'd2');
    assert.deepEqual(olt.top.map(row => [row.id, row.state, row.vlans, row.partner]), [['d2.in.1', 'used', '100, 200', 'Switch 1 port 1'], ['d2.in.2', 'free', '', '']]);
    assert.equal(olt.note, 'Rack 1, 8 PONs');
});

test('says what is on each port of a splitter box', () => {
    const graph = map([[BOX, 'c4.1', 's3.2'], [BOX, 'c3.1', 's3.in']]);
    graph.places[3].account = { status_id: 3 };
    const box = group(graph, BOX, 's3');
    assert.equal(box.title, '1:8 splitter');
    assert.equal(box.note, '1 of 8 ports used');
    assert.equal(box.empty, false);
    assert.deepEqual(box.rows.slice(0, 2).map(({ label, state, customer }) => [label, state, customer?.id ?? null]), [['Free', 'free', null], ['Demo Asha', 'used', 4]]);
    assert.equal(box.top[0].sub, '1 Blue, Dist A');
});

test('lists a drop that is not on a port yet, first', () => {
    const [first] = Sockets.groups(map(), BOX);
    assert.deepEqual([first.key, first.kind, first.rows.map(row => [row.id, row.label])], ['wait', 'wait', [['c4.1', 'Demo Asha']]]);
    assert.equal(group(map([[BOX, 'c4.1', 's3.1']]), BOX, 'wait'), undefined);
});

test('shows a drop that is joined straight to a core', () => {
    const graph = map([[BOX, 'c4.1', 'c3.2']]);
    assert.equal(group(graph, BOX, 'wait'), undefined);
    assert.equal(group(graph, BOX, 'c4').title, 'Drop to Demo Asha');
});

test('shows a hidden customer as in use', () => {
    const graph = map([], { customers_on: null, busy: ['s3.1'] });
    graph.places = graph.places.filter(place => place.kind !== 'customer');
    graph.cables = graph.cables.filter(cable => cable.kind !== 'drop');
    const box = group(graph, BOX, 's3');
    assert.deepEqual([box.rows[0].label, box.rows[0].state, box.empty], ['In use', 'busy', false]);
    assert.equal(box.note, '1 of 8 ports used');
    assert.equal(Sockets.free(graph, BOX, 's3.1'), false);
    assert.equal(Sockets.canJoin(graph, BOX, 'c3.1', 's3.1'), false);
});

test('marks a core in use only at the end where a hidden customer is', () => {
    const graph = map([], { customers_on: null, busy: ['c3.2@3'] });
    assert.deepEqual([Sockets.free(graph, BOX, 'c3.2'), Sockets.free(graph, CLOSURE, 'c3.2')], [false, true]);
    assert.deepEqual([Sockets.usedCores(graph, 3, BOX), Sockets.usedCores(graph, 3, CLOSURE), Sockets.usedCores(graph, 3)], [[2], [], [2]]);
});

test('leaves counts out when there are none', () => {
    const joints = [[CLOSURE, 'c1.1', 'c3.1']];
    const row = more => group(map(joints, more), CLOSURE, 'c1').rows[0];
    assert.equal(row({ customers_on: { 'c1.1': 4, 'c3.1': 4 } }).sub, '4 customers');
    assert.equal(row({ customers_on: { 'c1.1': 1 } }).sub, '1 customer');
    assert.equal(row({ customers_on: null }).sub, '');
    assert.equal(row({ customers_on: [] }).sub, '');
});

test('gives each wire its core colour, also behind an LIU, and who depends on it', () => {
    const counts = { 'c1.1': 5, 'd1.port.1': 4, 'd2.pon.1': 4, 'd2.in.1': 9, 'd3.port.1': 9 };
    assert.deepEqual(Sockets.wires(map([], { customers_on: counts }), POP), [
        { a: 'c1.1', b: 'd1.port.1', core: 1, customers: 4 }, { a: 'd1.port.1', b: 'd2.pon.1', core: 1, customers: 4 }, { a: 'd2.in.1', b: 'd3.port.1', core: null, customers: 9 },
    ]);
    assert.equal(Sockets.wires(map([], { customers_on: null }), POP)[0].customers, null);
});

test('finds the cores that can be matched by number', () => {
    const graph = map([[CLOSURE, 'c1.1', 'c3.2']]);
    assert.deepEqual(Sockets.matching(graph, CLOSURE, 1, 3), [3, 4, 5, 6]);
});

test('counts the used cores of a cable at one end or both', () => {
    const graph = map([[CLOSURE, 'c1.2', 'c3.2']]);
    assert.deepEqual(Sockets.usedCores(graph, 1, CLOSURE), [2]);
    assert.deepEqual(Sockets.usedCores(graph, 1), [1, 2]);
    assert.deepEqual(Sockets.usedCores(graph, 4), [1]);
});

test('names sockets the way staff say them', () => {
    const say = id => Sockets.title(map(), id);
    assert.deepEqual(['d1.port.5', 'd2.pon.2', 'd2.in.1', 'c1.3', 's3.2', 's3.in', 'c4.1'].map(say),
        ['LIU 1 port 5', 'OLT 1 PON 2', 'OLT 1 input 1', '3 Green in Feeder A', 'port 2', 'the splitter input', 'Demo Asha']);
});

const TOWER = 7;

test('lets one radio link feed several sectors and the next link', () => {
    const fed = map([[TOWER, 'c5.1', 'd6.in.1']]);
    assert.equal(Sockets.canJoin(fed, TOWER, 'c5.1', 'd7.in.1'), true);
    assert.equal(Sockets.canJoin(fed, TOWER, 'c6.1', 'c5.1'), true);
    assert.equal(Sockets.canJoin(fed, TOWER, 'c6.1', 'd6.in.1'), false);
    const passed = map([[TOWER, 'c5.1', 'c6.1']]);
    assert.equal(Sockets.canJoin(passed, TOWER, 'c5.1', 'd6.in.1'), true);
    const switched = map([[POP, 'c5.1', 'd3.port.4']]);
    assert.equal(Sockets.canJoin(switched, POP, 'c5.1', 'd3.port.5'), false);
});

test('lets any number of customers on a sector, and a customer on one', () => {
    const graph = map([[TOWER, 'c7.1', 'd6.air']]);
    assert.equal(Sockets.free(graph, TOWER, 'd6.air'), true);
    assert.equal(Sockets.canJoin(graph, TOWER, 'c7.1', 'd7.air'), false);
});

test('lists radio links and sectors of a tower, and who is on no sector', () => {
    const list = graph => Sockets.groups(graph, TOWER).map(({ key, column, title }) => [key, column, title]);
    assert.deepEqual(list(map()), [['wait', 0, 'Not on a sector yet'], ['links', 0, 'Radio links'], ['d6', 1, 'Sector East'], ['d7', 1, 'Sector South']]);
    const graph = map([[TOWER, 'c5.1', 'd6.in.1'], [TOWER, 'c7.1', 'd6.air']]), sector = group(graph, TOWER, 'd6');
    assert.equal(group(graph, TOWER, 'wait'), undefined);
    assert.deepEqual([sector.note, sector.empty, group(graph, TOWER, 'd7').empty], ['5 GHz, faces east, 120° wide', false, true]);
    assert.deepEqual(sector.top.map(({ id, label, sub }) => [id, label, sub]), [['d6.in.1', 'Input', 'Radio from Demo POP']]);
    assert.deepEqual(sector.rows.map(({ id, label, customer }) => [id, label, customer?.name]), [['c7.1', 'Demo Qasim', 'Demo Qasim']]);
    assert.deepEqual(group(graph, TOWER, 'links').rows.map(({ id, label, sub, state }) => [id, label, sub, state]), [['c5.1', 'Demo POP', 'Feeds Sector East', 'used'], ['c6.1', 'Tower Lake', 'Not linked', 'free']]);
    assert.equal(Sockets.groups(graph, 8)[1].note, '60 GHz, all round');
});

test('names radio in a sentence', () => {
    const graph = map([[POP, 'c5.1', 'd3.port.4']]);
    assert.equal(Sockets.title(graph, 'c5.1'), 'the radio link Demo POP to Tower Hill');
    assert.equal(Sockets.title(graph, 'c7.1'), 'Demo Qasim');
    assert.equal(Sockets.title(graph, 'd6.air'), 'Sector East');
    assert.equal(Sockets.title(graph, 'd6.in.1'), 'Sector East input');
    assert.equal(Sockets.cableName(graph, graph.cables.find(cable => cable.id === 7)), 'Radio to Demo Qasim');
    assert.equal(group(graph, POP, 'links').rows[0].sub, 'Switch 1 port 4');
});

test('counts the sectors that a radio link feeds when there are more than two', () => {
    const graph = map([[TOWER, 'c5.1', 'd6.in.1']]), sector = graph.devices.find(device => device.id === 6), first = graph.core_ends.at(-1);
    [501, 502].forEach(id => {
        graph.devices.push({ ...sector, id, name: `Sector ${id}` });
        graph.core_ends.push({ ...first, id: id + 1000, device_id: id });
    });
    assert.equal(group(graph, TOWER, 'links').rows[0].sub, 'Feeds 3 sectors');
});

test('names the far site on a switch port with a radio link', () => {
    const rows = group(map([[POP, 'c5.1', 'd3.port.4']]), POP, 'd3').rows;
    assert.equal(rows.find(row => row.id === 'd3.port.4').sub, 'Radio to Tower Hill');
});
