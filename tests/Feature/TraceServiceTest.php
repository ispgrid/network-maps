<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Ispgrid\NetworkMaps\Topology\CutSimulationService;
use Ispgrid\NetworkMaps\Topology\PowerBudget;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;

beforeEach(function () {
    $this->database = new Capsule;
    $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
    $this->database->setAsGlobal();
    $this->database->bootEloquent();
    $this->database->getContainer()->instance('db.schema', $this->database->schema());
    $this->database->getContainer()->instance('db', $this->database->getDatabaseManager());
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($this->database->getContainer());
    $this->database->schema()->create('accounts', fn (Blueprint $table) => $table->id());
    (require __DIR__.'/../../database/migrations/2026_12_27_000001_create_network_map_tables.php')->up();
    (require __DIR__.'/../../database/migrations/2026_12_27_000002_add_networks_to_network_maps.php')->up();
    foreach ([[1, 'pop'], [2, 'closure'], [3, 'splitter'], [4, 'customer']] as [$id, $kind]) {
        $this->database->table('network_map_places')->insert(['id' => $id, 'network_id' => 1, 'kind' => $kind, 'name' => "P{$id}", 'latitude' => 25 + $id / 10000, 'longitude' => 81]);
    }
    foreach ([[1, 'feeder', 1, 2], [2, 'distribution', 2, 3], [3, 'drop', 3, 4]] as [$id, $kind, $from, $to]) {
        $this->database->table('network_map_cables')->insert(['id' => $id, 'kind' => $kind, 'name' => "C{$id}", 'from_place_id' => $from, 'to_place_id' => $to, 'cores' => 12, 'pon_cores' => $id === 1 ? '{"1":1}' : null, 'port' => $id === 3 ? 1 : null]);
    }
    $this->database->table('network_map_connections')->insert(['id' => 1, 'kind' => 'splice', 'place_id' => 2]);
    $this->database->table('network_map_connections')->insert(['id' => 2, 'kind' => 'splitter', 'place_id' => 3, 'ratio' => 8]);
    foreach ([[1, 2, 1, null, null], [1, 2, 2, null, null], [2, 3, 2, 'input', null], [2, 3, 3, 'output', 1]] as [$connection, $place, $cable, $role, $port]) {
        $this->database->table('network_map_core_ends')->insert(['connection_id' => $connection, 'place_id' => $place, 'cable_id' => $cable, 'core_number' => 1, 'role' => $role, 'port_number' => $port]);
    }
    $this->store = new TopologyStore($this->database->getConnection());
    $this->trace = new TraceService($this->store);
});

it('follows recorded cores and estimates power only for a complete path', function () {
    $trace = $this->trace->trace(4);
    expect($trace->status)->toBe('complete')->and($trace->pon)->toBe('1')
        ->and(array_column($trace->hops, 'cable_id'))->toBe([3, 2, 1]);
    expect((new PowerBudget)->estimate($trace))->not->toBeNull();

    $this->database->table('network_map_connections')->where('id', 1)->delete();
    $incomplete = $this->trace->trace(4);
    expect($incomplete->status)->toBe('incomplete')->and($incomplete->lastPlaceId)->toBe(2)
        ->and((new PowerBudget)->estimate($incomplete))->toBeNull();
})->todo();

it('separates confirmed cut impacts from incomplete records without writes', function () {
    $simulation = new CutSimulationService($this->trace, $this->store);
    $before = $this->store->snapshot();
    $result = $simulation->simulate([2]);
    expect($result->affected)->toBe([4])->and($result->unknown)->toBe([])
        ->and($this->store->snapshot())->toBe($before);

    $this->database->table('network_map_connections')->where('id', 1)->delete();
    $result = $simulation->simulate([2]);
    expect($result->affected)->toBe([])->and($result->unknown)->toBe([4]);
})->todo();

it('uses the customer core recorded on the drop cable', function () {
    $this->database->table('network_map_cables')->where('id', 3)->update(['customer_core' => 2]);
    $this->database->table('network_map_core_ends')->where('connection_id', 2)->where('role', 'output')->update(['core_number' => 2]);

    $trace = $this->trace->trace(4);
    expect($trace->status)->toBe('complete')->and($trace->hops[0]['core'])->toBe(2);
})->todo();

it('withholds a power estimate when a route point has no coordinates', function () {
    $this->database->table('network_map_waypoints')->insert(['cable_id' => 2, 'position' => 0]);

    $trace = $this->trace->trace(4);
    expect($trace->status)->toBe('incomplete')->and((new PowerBudget)->estimate($trace))->toBeNull();
})->todo();

it('rejects a splitter output outside the recorded ratio', function () {
    $this->database->table('network_map_cables')->where('id', 3)->update(['port' => 9]);
    $this->database->table('network_map_core_ends')->where('connection_id', 2)->where('role', 'output')->update(['port_number' => 9]);
    $result = $this->trace->trace(4);
    expect($result->status)->toBe('incomplete')->and((new PowerBudget)->estimate($result))->toBeNull();
})->todo();

it('traces through two splitter levels', function () {
    $this->database->table('network_map_connections')->where('id', 1)->update(['kind' => 'splitter', 'ratio' => 4]);
    $this->database->table('network_map_core_ends')->where('connection_id', 1)->where('cable_id', 1)->update(['role' => 'input']);
    $this->database->table('network_map_core_ends')->where('connection_id', 1)->where('cable_id', 2)->update(['role' => 'output', 'port_number' => 2]);
    $result = $this->trace->trace(4);
    expect($result->status)->toBe('complete')->and($result->splitterRatios)->toBe([8, 4])
        ->and((new PowerBudget)->estimate($result))->not->toBeNull();
})->todo();

it('treats conflicting PON assignments as an incomplete path', function () {
    $this->database->table('network_map_cables')->where('id', 1)->update(['pon_cores' => '{"1":1,"2":1}']);
    $result = $this->trace->trace(4);
    expect($result->status)->toBe('incomplete')->and((new PowerBudget)->estimate($result))->toBeNull();
})->todo();

it('rejects a PON port duplicated on another fibre at the same POP', function () {
    $this->database->table('network_map_cables')->insert(['id' => 4, 'kind' => 'feeder', 'name' => 'Other', 'from_place_id' => 1, 'to_place_id' => 2, 'cores' => 12, 'pon_cores' => '{"1":2}']);
    $result = $this->trace->trace(4);
    expect($result->status)->toBe('incomplete')->and((new PowerBudget)->estimate($result))->toBeNull();
})->todo();

it('traces and cuts the same way across networks', function () {
    $this->database->table('network_map_networks')->insert(['id' => 2, 'name' => 'South']);
    $this->database->table('network_map_places')->whereIn('id', [3, 4])->update(['network_id' => 2]);

    $trace = $this->trace->trace(4);
    expect($trace->status)->toBe('complete')->and(array_column($trace->hops, 'cable_id'))->toBe([3, 2, 1]);
    $result = (new CutSimulationService($this->trace, $this->store))->simulate([1]);
    expect($result->affected)->toBe([4])->and($result->unknown)->toBe([]);
})->todo();
