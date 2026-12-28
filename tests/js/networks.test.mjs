import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../resources/js/networks.js', import.meta.url), 'utf8');
const NetworkView = new Function(`${source}; return NetworkView;`)();

const NORTH = 1, SOUTH = 2, WEST = 3, EAST = 4;
const place = (id, network_id, kind, name, latitude, longitude) => ({ id, network_id, kind, name, latitude, longitude });
const graph = {
    networks: [{ id: SOUTH, name: 'South' }, { id: NORTH, name: 'North' }, { id: WEST, name: 'West' }, { id: EAST, name: 'East' }],
    places: [
        place(10, NORTH, 'pop', 'POP North', 25, 81), place(11, NORTH, 'pole', 'Pole N', 25.001, 81), place(12, NORTH, 'closure', 'JC North', 25.002, 81),
        place(13, NORTH, 'customer', 'Asha', 25.002, 81.001), place(20, SOUTH, 'closure', 'JC South', 25.02, 81), place(21, SOUTH, 'customer', 'Dev', 25.021, 81),
        place(30, WEST, 'pop', 'POP West', 25.01, 80.9), place(31, WEST, 'pole', 'Pole W', 25.01, 81),
    ],
    // The server may send ids as text, so some are written that way here.
    cables: [
        { id: 1, name: 'Feeder', from_place_id: 10, to_place_id: 12 }, { id: 2, name: '', from_place_id: 12, to_place_id: 13 },
        { id: 3, name: 'Link JC', from_place_id: '12', to_place_id: '20' }, { id: 4, name: '', from_place_id: 20, to_place_id: 21 },
    ],
    waypoints: [{ cable_id: 1, pole_id: 11, position: 0 }, { cable_id: '3', pole_id: '31', position: 0 }],
};
const cable = id => graph.cables.find(item => item.id === id);
const ids = set => [...set].sort((a, b) => a - b);

test('a cable belongs to the networks of its two ends', () => {
    assert.deepEqual(NetworkView.cableNetworks(graph, cable(1)), [NORTH]);
    assert.deepEqual(NetworkView.cableNetworks(graph, cable(3)), [NORTH, SOUTH]);
    assert.equal(NetworkView.linkName(graph, 12, 20), 'Link North to South');
    assert.equal(NetworkView.linkName(graph, 10, 12), '');
});

test('one network shows its own items and fades what a crossing cable touches', () => {
    const view = NetworkView.shown(graph, NORTH);
    assert.deepEqual(ids(view.places), [10, 11, 12, 13]);
    assert.deepEqual(ids(view.cables), [1, 2, 3]);
    assert.deepEqual(ids(view.fadedPlaces), [20, 31]);
    assert.deepEqual(ids(view.fadedCables), []);
    assert.deepEqual(NetworkView.exits(graph, NORTH), [{ placeId: 20, networkId: SOUTH }]);
});

test('a cable that only uses a pole of the open network is faded', () => {
    const view = NetworkView.shown(graph, WEST);
    assert.deepEqual(ids(view.places), [30, 31]);
    assert.deepEqual(ids(view.cables), []);
    assert.deepEqual(ids(view.fadedCables), [3]);
    assert.deepEqual(ids(view.fadedPlaces), [12, 20]);
    assert.deepEqual(NetworkView.exits(graph, WEST), []);
});

test('a traced path is shown in full, whatever network is open', () => {
    const view = NetworkView.shown(graph, NORTH, [4, 3, 1]);
    assert.deepEqual(ids(view.cables), [1, 2, 3, 4]);
    assert.deepEqual(ids(view.places), [10, 11, 12, 13, 20, 21, 31]);
    assert.deepEqual(ids(view.fadedPlaces), []);
});

test('the Full network shows everything and fades nothing', () => {
    const view = NetworkView.shown(graph, null);
    assert.equal(view.places.size, graph.places.length);
    assert.equal(view.cables.size, graph.cables.length);
    assert.equal(view.fadedPlaces.size + view.fadedCables.size, 0);
    assert.deepEqual(NetworkView.exits(graph, null), []);
});

test('counts leave customers out for staff who may not see them', () => {
    assert.deepEqual(NetworkView.counts(graph, NORTH, true), { pops: 1, customers: 1 });
    assert.deepEqual(NetworkView.counts(graph, null, true), { pops: 2, customers: 2 });
    assert.deepEqual(NetworkView.counts(graph, SOUTH, false), { pops: 0, customers: null });
    assert.deepEqual(NetworkView.counts(graph, EAST, true), { pops: 0, customers: 0 });
});

test('the nearest network is found by real distance', () => {
    const far = { places: [place(1, NORTH, 'pole', 'A', 60, 10.0015), place(2, SOUTH, 'pole', 'B', 60.001, 10)] };
    assert.equal(NetworkView.nearest(far, 60, 10), NORTH);
    assert.equal(NetworkView.nearest({ places: [] }, 60, 10), null);
});

test('an outline works for any number of points', () => {
    assert.deepEqual(NetworkView.hull([]), []);
    assert.deepEqual(NetworkView.hull([[1, 1]]), [[1, 1]]);
    assert.deepEqual(NetworkView.hull([[1, 1], [2, 2]]), [[1, 1], [2, 2]]);
    assert.deepEqual(NetworkView.hull(Array(5).fill([3, 3])), [[3, 3]]);
    assert.equal(NetworkView.hull([[0, 0], [4, 0], [4, 4], [0, 4], [2, 2], [2, 0]]).length, 4);
});

test('search puts the open network first', () => {
    const names = list => list.map(found => found.item.name);
    const north = NetworkView.search(graph, ' jc ', NORTH);
    assert.deepEqual(names(north.here), ['JC North', 'Link JC']);
    assert.deepEqual(names(north.other), ['JC South']);
    const south = NetworkView.search(graph, 'jc', SOUTH);
    assert.deepEqual(names(south.here), ['JC South', 'Link JC']);
    assert.deepEqual(south.here[1].networkIds, [NORTH, SOUTH]);
    assert.deepEqual(names(NetworkView.search(graph, 'jc', null).here), ['JC North', 'JC South', 'Link JC']);
    assert.deepEqual(NetworkView.search(graph, '  ', NORTH), { here: [], other: [] });
});

test('customers are grouped by network, in name order', () => {
    const groups = NetworkView.group(graph, [21, 13]);
    assert.deepEqual(groups.map(entry => [entry.network.name, entry.placeIds]), [['North', [13]], ['South', [21]]]);
});

test('a core has its standard colour, and a tube in larger cables', () => {
    const names = Array.from({ length: 12 }, (_, index) => NetworkView.core(index + 1, 12).name);
    assert.deepEqual(names, ['Blue', 'Orange', 'Green', 'Brown', 'Slate', 'White', 'Red', 'Black', 'Yellow', 'Violet', 'Rose', 'Aqua']);
    assert.equal(new Set(Array.from({ length: 12 }, (_, index) => NetworkView.core(index + 1, 12).hex)).size, 12);
    assert.equal(NetworkView.core(1, 12).label, '1 Blue');
    assert.equal(NetworkView.core('13', '24').label, '13 Blue, tube 2');
    assert.equal(NetworkView.core(24, 24).label, '24 Aqua, tube 2');
    assert.equal(NetworkView.core(13, 24).hex, NetworkView.core(1, 24).hex);
});

test('free cores leave out every core already joined at that place', () => {
    const cable = { id: 5, cores: 4 }, joined = { core_ends: [
        { place_id: '9', cable_id: '5', core_number: '1' }, { place_id: 9, cable_id: 5, core_number: 3, role: 'input' },
        { place_id: 8, cable_id: 5, core_number: 2 }, { place_id: 9, cable_id: 6, core_number: 4 },
    ] };
    assert.deepEqual(NetworkView.freeCores(joined, 9, cable), [2, 4]);
    assert.deepEqual(NetworkView.freeCores({ core_ends: [1, 2, 3, 4].map(core_number => ({ place_id: 9, cable_id: 5, core_number })) }, 9, cable), []);
});
