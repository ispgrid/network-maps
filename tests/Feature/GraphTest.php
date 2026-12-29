<?php

use Ispgrid\NetworkMaps\Topology\CutSimulationService;
use Ispgrid\NetworkMaps\Topology\Graph;
use Ispgrid\NetworkMaps\Topology\JoinService;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;

require_once __DIR__.'/../support.php';

beforeEach(function () {
    $this->database = mapDatabase();
    fillFromFixture($this->database);
    $this->store = new TopologyStore($this->database->getConnection());
    $this->joins = new JoinService($this->database->getConnection());
    $this->tracer = new TraceService($this->store);
    $this->join = fn (int $place, string ...$pair) => $this->joins->join($place, [$pair], (int) $this->database->table('network_map_places')->where('id', $place)->value('revision'));
    $this->off = fn (int $place, string ...$pair) => $this->joins->disconnect($place, [$pair], (int) $this->database->table('network_map_places')->where('id', $place)->value('revision'));
    // Demo Asha, on port 1 of the box, core 1 of both cables, LIU port 1, PON 1.
    ($this->join)(3, 'c4.1', 's3.1');
    ($this->join)(3, 'c3.1', 's3.in');
    ($this->join)(2, 'c3.1', 'c1.1');
});

it('traces through an LIU to a PON', function () {
    $trace = $this->tracer->trace(4);

    expect($trace->status)->toBe('complete')->and($trace->end)->toBe('d2.pon.1')->and($trace->lastPlaceId)->toBe(1)
        ->and(array_column($trace->hops, 'cable_id'))->toBe([4, 3, 1])
        ->and(array_column($trace->hops, 'via'))->toBe([['s3.1'], [], ['d1.port.1', 'd2.pon.1']])
        ->and($trace->splitterRatios)->toBe([8])->and($trace->splices)->toBe(1);
});

it('says what is missing', function (Closure $change, int $place, string $reason) {
    $change->call($this);
    $trace = $this->tracer->trace(4);

    expect([$trace->status, $trace->lastPlaceId, $trace->end, $trace->reason])->toBe(['incomplete', $place, null, $reason]);
})->with([
    'no patch cord' => [fn () => ($this->off)(1, 'd1.port.1', 'd2.pon.1'), 1, 'LIU 1 port 1 is not joined to a PON.'],
    'patched to a switch' => [function () {
        ($this->off)(1, 'd1.port.1', 'd2.pon.1');
        ($this->join)(1, 'd1.port.1', 'd3.port.2');
    }, 1, 'This core goes to Switch 1, not to a PON.'],
    'nothing at the POP' => [fn () => ($this->off)(1, 'c1.1', 'd1.port.1'), 1, 'Core 1 of Feeder A is not joined to anything here.'],
    'no splice' => [fn () => ($this->off)(2, 'c1.1', 'c3.1'), 2, 'Core 1 of Dist A is not joined to anything here.'],
    'no splitter input' => [fn () => ($this->off)(3, 'c3.1', 's3.in'), 3, 'Nothing is joined to the input of the 1:8 splitter.'],
    'no port, and a cable without a name' => [fn () => ($this->off)(3, 'c4.1', 's3.1'), 3, 'The fibre reaches FDB-01, but it is not on a port.'],
    'the wrong side of a splitter' => [function () {
        ($this->off)(2, 'c1.1', 'c3.1');
        ($this->join)(2, 'c3.1', 's1.in');
    }, 2, 'This core feeds a splitter, so it does not lead to a PON.'],
    'no drop' => [fn () => $this->store->deleteCable(4, 1), 4, 'No fibre is drawn to this customer.'],
]);

it('passes a splitter that feeds another splitter, and a joint inside a POP', function () {
    ($this->off)(2, 'c1.1', 'c3.1');
    ($this->join)(2, 'c3.1', 's2.3');
    ($this->join)(2, 's2.in', 's1.2');
    ($this->join)(2, 's1.in', 'c1.2');
    // The feeder comes in on one cable and goes out on another at the POP, to a PON recorded at the next one.
    $this->database->table('network_map_places')->where('id', 6)->update(['kind' => 'pop']);
    $this->database->table('network_map_devices')->insert(['id' => 9, 'place_id' => 6, 'kind' => 'olt', 'name' => 'OLT 9', 'ports' => 8, 'inputs' => 4]);
    ($this->join)(1, 'c1.2', 'c2.5');
    ($this->join)(6, 'c2.5', 'd9.pon.4');

    $trace = $this->tracer->trace(4);

    expect($trace->status)->toBe('complete')->and($trace->end)->toBe('d9.pon.4')
        ->and(array_column($trace->hops, 'via'))->toBe([['s3.1'], ['s2.3', 's1.2'], [], ['d9.pon.4']])
        ->and($trace->splitterRatios)->toBe([8, 8, 4])
        // Three joints in the closure and one in the POP. Splitter boxes use connectors.
        ->and($trace->splices)->toBe(4);
});

it('stops with a reason when joints go round in a circle', function () {
    ($this->off)(2, 'c1.1', 'c3.1');
    $this->database->table('network_map_places')->where('id', 6)->update(['name' => 'JC-02']);
    foreach ([[17, 2, 6], [18, 6, 2]] as [$id, $from, $to]) {
        $this->database->table('network_map_cables')->insert(['id' => $id, 'kind' => 'feeder', 'name' => "Ring {$id}", 'from_place_id' => $from, 'to_place_id' => $to, 'cores' => 2]);
    }
    ($this->join)(2, 'c3.1', 'c17.1');
    ($this->join)(6, 'c17.1', 'c18.1');
    // The database allows one joint on a core, so a circle can only come from a damaged record.
    $graph = $this->store->snapshot();
    foreach ([[90, 18], [91, 17]] as [$end, $cable]) {
        $graph['core_ends'][] = ['id' => $end, 'connection_id' => 99, 'place_id' => 2, 'cable_id' => $cable, 'core_number' => 1, 'role' => null, 'port_number' => null, 'device_id' => null, 'socket' => null, 'socket_number' => null, 'splitter_id' => null];
    }
    $graph['connections'][] = ['id' => 99, 'place_id' => 2, 'kind' => 'splice', 'ratio' => null];

    $trace = $this->tracer->trace(4, [], Graph::from($graph));

    expect($trace->status)->toBe('incomplete')->and($trace->reason)->toBe('The record goes round in a loop.');
});

it('finds everyone who loses service when a feeder behind an LIU is cut', function () {
    $result = (new CutSimulationService($this->tracer, $this->store))->simulate([1]);
    // Customer 9 is a radio customer who is on no sector yet.
    expect($result->affected)->toBe([4])->and($result->unknown)->toBe([9]);
    expect($this->tracer->trace(4, [1])->status)->toBe('cut');

    expect((new CutSimulationService($this->tracer, $this->store))->simulate([2])->affected)->toBe([]);
});

it('traces the same way after the update as before', function () {
    $database = mapDatabase(2);
    foreach ([[1, 'pop'], [2, 'closure'], [3, 'splitter'], [4, 'customer'], [5, 'customer']] as [$id, $kind]) {
        $database->table('network_map_places')->insert(['id' => $id, 'network_id' => 1, 'kind' => $kind, 'name' => "P{$id}", 'latitude' => 21 + $id / 1000, 'longitude' => 79]);
    }
    foreach ([[1, 'feeder', 1, 2, ['pon_cores' => '{"3":5}', 'slack_metres' => 10]], [2, 'distribution', 2, 3, []], [3, 'drop', 3, 4, ['port' => 2]], [4, 'drop', 3, 5, ['port' => 7]]] as [$id, $kind, $from, $to, $more]) {
        $database->table('network_map_cables')->insert(['id' => $id, 'kind' => $kind, 'name' => "C{$id}", 'from_place_id' => $from, 'to_place_id' => $to, 'cores' => 12] + $more);
    }
    $database->table('network_map_connections')->insert([['id' => 1, 'kind' => 'splice', 'place_id' => 2, 'ratio' => null], ['id' => 2, 'kind' => 'splitter', 'place_id' => 3, 'ratio' => 8]]);
    foreach ([[1, 2, 1, 5, null, null], [1, 2, 2, 1, null, null], [2, 3, 2, 1, 'input', null], [2, 3, 3, 1, 'output', 2]] as [$connection, $place, $cable, $core, $role, $port]) {
        $database->table('network_map_core_ends')->insert(['connection_id' => $connection, 'place_id' => $place, 'cable_id' => $cable, 'core_number' => $core, 'role' => $role, 'port_number' => $port]);
    }

    (require mapMigrations()[2])->up();
    $tracer = new TraceService(new TopologyStore($database->getConnection()));

    foreach ([4 => 3, 5 => 4] as $customer => $drop) {
        $trace = $tracer->trace($customer);
        expect($trace->status)->toBe('complete')->and($trace->end)->toBe('d1.pon.3')
            ->and(array_map(fn (array $hop): array => [$hop['cable_id'], $hop['core']], $trace->hops))->toBe([[$drop, 1], [2, 1], [1, 5]])
            ->and(array_map(fn (array $hop): float => round($hop['length_metres']), $trace->hops))->toBe([$customer === 4 ? 111.0 : 222.0, 111.0, 121.0]);
    }
});
