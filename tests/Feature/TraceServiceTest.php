<?php

use Ispgrid\NetworkMaps\Topology\CutSimulationService;
use Ispgrid\NetworkMaps\Topology\PowerBudget;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;

require_once __DIR__.'/../support.php';

beforeEach(function () {
    $this->database = mapDatabase();
    foreach ([[1, 'pop'], [2, 'closure'], [3, 'splitter'], [4, 'customer']] as [$id, $kind]) {
        $this->database->table('network_map_places')->insert(['id' => $id, 'network_id' => 1, 'kind' => $kind, 'name' => "P{$id}", 'latitude' => 25 + $id / 10000, 'longitude' => 81]);
    }
    foreach ([[1, 'feeder', 1, 2], [2, 'distribution', 2, 3], [3, 'drop', 3, 4]] as [$id, $kind, $from, $to]) {
        $this->database->table('network_map_cables')->insert(['id' => $id, 'kind' => $kind, 'name' => "C{$id}", 'from_place_id' => $from, 'to_place_id' => $to, 'cores' => 12]);
    }
    $this->database->table('network_map_connections')->insert(['id' => 1, 'kind' => 'splice', 'place_id' => 2]);
    $this->database->table('network_map_connections')->insert(['id' => 2, 'kind' => 'splitter', 'place_id' => 3, 'ratio' => 8]);
    foreach ([[1, 2, 1, null, null], [1, 2, 2, null, null], [2, 3, 2, 'input', null], [2, 3, 3, 'output', 1]] as [$connection, $place, $cable, $role, $port]) {
        $this->database->table('network_map_core_ends')->insert(['connection_id' => $connection, 'place_id' => $place, 'cable_id' => $cable, 'core_number' => 1, 'role' => $role, 'port_number' => $port]);
    }
    $this->database->table('network_map_devices')->insert(['id' => 1, 'place_id' => 1, 'kind' => 'olt', 'name' => 'OLT 1', 'ports' => 8, 'inputs' => 4]);
    $this->database->table('network_map_connections')->insert(['id' => 3, 'kind' => 'patch', 'place_id' => 1]);
    $this->database->table('network_map_core_ends')->insert(['connection_id' => 3, 'place_id' => 1, 'cable_id' => 1, 'core_number' => 1]);
    $this->database->table('network_map_core_ends')->insert(['connection_id' => 3, 'place_id' => 1, 'device_id' => 1, 'socket' => 'pon', 'socket_number' => 1]);
    $this->store = new TopologyStore($this->database->getConnection());
    $this->trace = new TraceService($this->store);
});

it('follows recorded cores and estimates power only for a complete path', function () {
    $trace = $this->trace->trace(4);
    expect($trace->status)->toBe('complete')->and($trace->end)->toBe('d1.pon.1')
        ->and(array_column($trace->hops, 'cable_id'))->toBe([3, 2, 1]);
    expect((new PowerBudget)->estimate($trace))->not->toBeNull();

    $this->database->table('network_map_connections')->where('id', 1)->delete();
    $incomplete = $this->trace->trace(4);
    expect($incomplete->status)->toBe('incomplete')->and($incomplete->lastPlaceId)->toBe(2)
        ->and((new PowerBudget)->estimate($incomplete))->toBeNull();
});

it('separates confirmed cut impacts from incomplete records without writes', function () {
    $simulation = new CutSimulationService($this->trace, $this->store);
    $before = $this->store->snapshot();
    $result = $simulation->simulate([2]);
    expect($result->affected)->toBe([4])->and($result->unknown)->toBe([])
        ->and($this->store->snapshot())->toBe($before);

    $this->database->table('network_map_connections')->where('id', 1)->delete();
    $result = $simulation->simulate([2]);
    expect($result->affected)->toBe([])->and($result->unknown)->toBe([4]);
});

it('uses the customer core recorded on the drop cable', function () {
    $this->database->table('network_map_cables')->where('id', 3)->update(['customer_core' => 2]);
    $this->database->table('network_map_core_ends')->where('connection_id', 2)->where('role', 'output')->update(['core_number' => 2]);

    $trace = $this->trace->trace(4);
    expect($trace->status)->toBe('complete')->and($trace->hops[0]['core'])->toBe(2);
});

it('withholds a power estimate when a route point has no coordinates', function () {
    $this->database->table('network_map_waypoints')->insert(['cable_id' => 2, 'position' => 0]);

    $trace = $this->trace->trace(4);
    expect($trace->status)->toBe('incomplete')->and((new PowerBudget)->estimate($trace))->toBeNull();
});

it('rejects a splitter output outside the recorded ratio', function () {
    $this->database->table('network_map_core_ends')->where('connection_id', 2)->where('role', 'output')->update(['port_number' => 9]);
    $result = $this->trace->trace(4);
    expect($result->status)->toBe('incomplete')->and((new PowerBudget)->estimate($result))->toBeNull();
});

it('traces through two splitter levels', function () {
    $this->database->table('network_map_connections')->where('id', 1)->update(['kind' => 'splitter', 'ratio' => 4]);
    $this->database->table('network_map_core_ends')->where('connection_id', 1)->where('cable_id', 1)->update(['role' => 'input']);
    $this->database->table('network_map_core_ends')->where('connection_id', 1)->where('cable_id', 2)->update(['role' => 'output', 'port_number' => 2]);
    $result = $this->trace->trace(4);
    expect($result->status)->toBe('complete')->and($result->splitterRatios)->toBe([8, 4])
        ->and((new PowerBudget)->estimate($result))->not->toBeNull();
});

it('traces and cuts the same way across networks', function () {
    $this->database->table('network_map_networks')->insert(['id' => 2, 'name' => 'South']);
    $this->database->table('network_map_places')->whereIn('id', [3, 4])->update(['network_id' => 2]);

    $trace = $this->trace->trace(4);
    expect($trace->status)->toBe('complete')->and(array_column($trace->hops, 'cable_id'))->toBe([3, 2, 1]);
    $result = (new CutSimulationService($this->trace, $this->store))->simulate([1]);
    expect($result->affected)->toBe([4])->and($result->unknown)->toBe([]);
});
