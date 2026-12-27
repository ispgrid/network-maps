<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Ispgrid\NetworkMaps\Livewire\MapPage;
use Ispgrid\NetworkMaps\Topology\CableCutInService;
use Ispgrid\NetworkMaps\Topology\MapQuery;
use Ispgrid\NetworkMaps\Topology\NetworkStore;
use Ispgrid\NetworkMaps\Topology\SpliceService;
use Ispgrid\NetworkMaps\Topology\SplitterService;
use Ispgrid\NetworkMaps\Topology\StaleTopology;
use Ispgrid\NetworkMaps\Topology\TopologyStore;

beforeEach(function () {
    $this->database = new Capsule;
    $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
    $this->database->setAsGlobal();
    $this->database->bootEloquent();
    $this->database->getContainer()->instance('db.schema', $this->database->schema());
    $this->database->getContainer()->instance('db', $this->database->getDatabaseManager());
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($this->database->getContainer());
    $this->database->schema()->create('accounts', function (Blueprint $table): void {
        $table->id();
        $table->string('fullname')->nullable();
        $table->string('username')->nullable();
        $table->unsignedInteger('status_id')->default(1);
        $table->dateTime('expiry')->nullable();
        $table->string('password')->nullable();
        $table->softDeletes();
    });
    (require __DIR__.'/../../database/migrations/2026_12_27_000001_create_network_map_tables.php')->up();
    (require __DIR__.'/../../database/migrations/2026_12_27_000002_add_networks_to_network_maps.php')->up();
    $this->store = new TopologyStore($this->database->getConnection());
});

it('saves a place and refuses to replace a newer revision', function () {
    $place = $this->store->savePlace(['network_id' => 1, 'kind' => 'pole', 'name' => 'P-01', 'latitude' => 25.1234567, 'longitude' => 81.1234567]);
    $updated = $this->store->savePlace(['network_id' => 1, 'kind' => 'pole', 'name' => 'P-02', 'latitude' => 25.1234567, 'longitude' => 81.1234567], $place['id'], 1);

    expect($updated['revision'])->toBe(2);
    expect(fn () => $this->store->savePlace(['network_id' => 1, 'kind' => 'pole', 'name' => 'Stale', 'latitude' => 25, 'longitude' => 81], $place['id'], 1))
        ->toThrow(StaleTopology::class);
    expect($this->database->table('network_map_places')->where('id', $place['id'])->value('name'))->toBe('P-02');
});

it('rejects invalid coordinates and missing customers without writing', function () {
    expect(fn () => $this->store->savePlace(['network_id' => 1, 'kind' => 'pole', 'name' => 'P-01', 'latitude' => 91, 'longitude' => 81]))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'Customer', 'latitude' => 25, 'longitude' => 81, 'account_id' => 123]))
        ->toThrow(InvalidArgumentException::class);
    expect($this->database->table('network_map_places')->count())->toBe(0);
});

it('saves ordered routes and rejects a duplicate pole without altering the cable', function () {
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25, 'longitude' => 81]);
    $pole = $this->store->savePlace(['network_id' => 1, 'kind' => 'pole', 'name' => 'P-01', 'latitude' => 25.1, 'longitude' => 81.1]);
    $box = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC-01', 'latitude' => 25.2, 'longitude' => 81.2]);
    $input = ['kind' => 'feeder', 'name' => 'Feeder A', 'from_place_id' => $pop['id'], 'to_place_id' => $box['id'], 'cores' => 12,
        'waypoints' => [['pole_id' => $pole['id'], 'loop_metres' => 20]]];
    $cable = $this->store->saveCable($input);
    $input['waypoints'][] = ['pole_id' => $pole['id'], 'loop_metres' => 0];

    expect(fn () => $this->store->saveCable($input, $cable['id'], 1))->toThrow(InvalidArgumentException::class);
    expect($this->database->table('network_map_waypoints')->where('cable_id', $cable['id'])->count())->toBe(1)
        ->and($this->database->table('network_map_cables')->where('id', $cable['id'])->value('revision'))->toBe(1);
});

it('does not remove a core count or endpoint that still has a recorded connection', function () {
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25, 'longitude' => 81]);
    $box = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC-01', 'latitude' => 25.2, 'longitude' => 81.2]);
    $other = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC-02', 'latitude' => 25.3, 'longitude' => 81.3]);
    $input = ['kind' => 'feeder', 'name' => 'Feeder A', 'from_place_id' => $pop['id'], 'to_place_id' => $box['id'], 'cores' => 12];
    $cable = $this->store->saveCable($input);
    $connection = $this->database->table('network_map_connections')->insertGetId(['place_id' => $box['id'], 'kind' => 'splice']);
    $this->database->table('network_map_core_ends')->insert(['connection_id' => $connection, 'place_id' => $box['id'], 'cable_id' => $cable['id'], 'core_number' => 12]);

    expect(fn () => $this->store->saveCable([...$input, 'cores' => 6], $cable['id'], 1))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->store->saveCable([...$input, 'to_place_id' => $other['id']], $cable['id'], 1))->toThrow(InvalidArgumentException::class);
    expect($this->database->table('network_map_cables')->where('id', $cable['id'])->value('cores'))->toBe(12);
});

it('preserves route and optical settings when editing a cable name', function () {
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25, 'longitude' => 81]);
    $box = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC', 'latitude' => 25.2, 'longitude' => 81.2]);
    $input = ['kind' => 'feeder', 'name' => 'A', 'from_place_id' => $pop['id'], 'to_place_id' => $box['id'], 'cores' => 12,
        'customer_core' => 2, 'slack_metres' => 30, 'waypoints' => [['latitude' => 25.1, 'longitude' => 81.1]]];
    $cable = $this->store->saveCable($input);
    unset($input['customer_core'], $input['slack_metres'], $input['waypoints']);
    $input['name'] = 'B';
    $updated = $this->store->saveCable($input, $cable['id'], 1);

    expect((int) $updated['customer_core'])->toBe(2)
        ->and((float) $updated['slack_metres'])->toBe(30.0)
        ->and($this->database->table('network_map_waypoints')->where('cable_id', $cable['id'])->count())->toBe(1);
});

it('assigns PONs to unique cores without reusing a POP port', function () {
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25, 'longitude' => 81]);
    $a = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC-A', 'latitude' => 25.1, 'longitude' => 81.1]);
    $b = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC-B', 'latitude' => 25.2, 'longitude' => 81.2]);
    $first = $this->store->saveCable(['kind' => 'feeder', 'name' => 'A', 'from_place_id' => $pop['id'], 'to_place_id' => $a['id'], 'cores' => 12]);
    $second = $this->store->saveCable(['kind' => 'feeder', 'name' => 'B', 'from_place_id' => $pop['id'], 'to_place_id' => $b['id'], 'cores' => 12]);

    $updated = $this->store->savePons($first['id'], ['1' => 3], 1);
    expect(json_decode($updated['pon_cores'], true))->toBe([1 => 3]);
    expect(fn () => $this->store->savePons($second['id'], ['1' => 4], 1))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->store->savePons($first['id'], ['1' => 3, '2' => 3], 2))->toThrow(InvalidArgumentException::class);
    expect($this->database->table('network_map_cables')->where('id', $second['id'])->value('pon_cores'))->toBeNull();
});

it('does not assign the same splitter port to two drop cables', function () {
    $this->database->table('accounts')->insert([['id' => 1], ['id' => 2]]);
    $fdb = $this->store->savePlace(['network_id' => 1, 'kind' => 'splitter', 'name' => 'FDB', 'latitude' => 25, 'longitude' => 81]);
    $a = $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'A', 'latitude' => 25.1, 'longitude' => 81.1, 'account_id' => 1]);
    $b = $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'B', 'latitude' => 25.2, 'longitude' => 81.2, 'account_id' => 2]);
    $first = ['kind' => 'drop', 'name' => '', 'from_place_id' => $fdb['id'], 'to_place_id' => $a['id'], 'cores' => 2, 'port' => 1];
    $this->store->saveCable($first);

    expect(fn () => $this->store->saveCable([...$first, 'to_place_id' => $b['id']]))->toThrow(InvalidArgumentException::class)
        ->and($this->database->table('network_map_cables')->count())->toBe(1);
});

it('returns a map snapshot without private account details', function () {
    $this->database->table('accounts')->insert(['id' => 1]);
    $customer = $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'Customer', 'latitude' => 25, 'longitude' => 81, 'account_id' => 1]);
    $snapshot = $this->store->snapshot();

    expect($snapshot['places'])->toHaveCount(1)
        ->and($snapshot['places'][0]['id'])->toBe($customer['id'])
        ->and($snapshot['places'][0])->not->toHaveKeys(['password', 'email', 'mobile']);
});

it('hides customers without customer permission and projects only safe fields when allowed', function () {
    $this->database->table('accounts')->insert(['id' => 1, 'fullname' => 'Demo Customer', 'username' => 'demo', 'password' => 'secret']);
    $customer = $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'Old name', 'latitude' => 25, 'longitude' => 81, 'account_id' => 1]);
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25.1, 'longitude' => 81.1]);
    $this->store->saveCable(['kind' => 'drop', 'name' => 'Drop', 'from_place_id' => $pop['id'], 'to_place_id' => $customer['id'], 'cores' => 2]);
    $query = new MapQuery($this->store, $this->database->getConnection());

    expect($query->snapshot(false)['places'])->toHaveCount(1)
        ->and($query->snapshot(false)['cables'])->toBe([]);
    $place = $query->snapshot(true)['places'][0];
    expect($place['name'])->toBe('Demo Customer')
        ->and($place['account']['username'])->toBe('demo')
        ->and($place['account'])->not->toHaveKey('password');
});

it('splices matching cores without replacing existing connections', function () {
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25, 'longitude' => 81]);
    $box = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC-01', 'latitude' => 25.1, 'longitude' => 81.1]);
    $fdb = $this->store->savePlace(['network_id' => 1, 'kind' => 'splitter', 'name' => 'FDB', 'latitude' => 25.2, 'longitude' => 81.2]);
    $a = $this->store->saveCable(['kind' => 'feeder', 'name' => 'A', 'from_place_id' => $pop['id'], 'to_place_id' => $box['id'], 'cores' => 4]);
    $b = $this->store->saveCable(['kind' => 'distribution', 'name' => 'B', 'from_place_id' => $box['id'], 'to_place_id' => $fdb['id'], 'cores' => 3]);
    $service = new SpliceService($this->database->getConnection());
    $service->splice($box['id'], $a['id'], 1, $b['id'], 2, 1);

    $result = $service->matching($box['id'], $a['id'], $b['id'], 2);

    expect($result)->toBe(['added' => 1, 'skipped' => 2])
        ->and($this->database->table('network_map_connections')->count())->toBe(2)
        ->and($this->database->table('network_map_core_ends')->count())->toBe(4);
    expect(fn () => $service->splice($box['id'], $a['id'], 1, $b['id'], 1, 3))->toThrow(InvalidArgumentException::class);
    expect($this->database->table('network_map_connections')->count())->toBe(2);
    $connection = $this->database->table('network_map_connections')->orderBy('id')->value('id');
    expect(fn () => $service->remove($box['id'], $connection, 2))->toThrow(StaleTopology::class);
    $service->remove($box['id'], $connection, 3);
    expect($this->database->table('network_map_connections')->count())->toBe(1)
        ->and($this->database->table('network_map_core_ends')->count())->toBe(2);
});

it('does not let an editor manipulate a customer fibre without customer access', function () {
    $this->database->table('accounts')->insert(['id' => 1]);
    $box = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC', 'latitude' => 25, 'longitude' => 81]);
    $customer = $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'Customer', 'latitude' => 25.1, 'longitude' => 81.1, 'account_id' => 1]);
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25.2, 'longitude' => 81.2]);
    $a = $this->store->saveCable(['kind' => 'drop', 'name' => '', 'from_place_id' => $box['id'], 'to_place_id' => $customer['id'], 'cores' => 2]);
    $b = $this->store->saveCable(['kind' => 'feeder', 'name' => '', 'from_place_id' => $box['id'], 'to_place_id' => $pop['id'], 'cores' => 2]);
    $app = new Application(dirname(__DIR__, 2));
    $app->instance('db', $this->database->getDatabaseManager());
    $app->instance(SpliceService::class, new SpliceService($this->database->getConnection()));
    $app->instance(Gate::class, new class
    {
        public function authorize(string $ability, mixed $arguments = []): Response
        {
            if ($ability === 'view-customers') {
                throw new AuthorizationException;
            }

            return Response::allow();
        }
    });
    Application::setInstance($app);
    $component = new MapPage;

    expect(fn () => $component->spliceMatching($box['id'], $a['id'], $b['id'], 1))->toThrow(AuthorizationException::class)
        ->and($this->database->table('network_map_connections')->count())->toBe(0);
});

it('connects a splitter input and customer output without reusing cores', function () {
    $this->database->table('accounts')->insert(['id' => 1]);
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25, 'longitude' => 81]);
    $fdb = $this->store->savePlace(['network_id' => 1, 'kind' => 'splitter', 'name' => 'FDB', 'latitude' => 25.1, 'longitude' => 81.1]);
    $customer = $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'Customer', 'latitude' => 25.2, 'longitude' => 81.2, 'account_id' => 1]);
    $feeder = $this->store->saveCable(['kind' => 'distribution', 'name' => 'Feed', 'from_place_id' => $pop['id'], 'to_place_id' => $fdb['id'], 'cores' => 12]);
    $drop = $this->store->saveCable(['kind' => 'drop', 'name' => '', 'from_place_id' => $fdb['id'], 'to_place_id' => $customer['id'], 'cores' => 2]);
    $service = new SplitterService($this->database->getConnection());
    $splitter = $service->create($fdb['id'], 8, 1);
    $service->assign($fdb['id'], $splitter, 'input', null, $feeder['id'], 2, 2);
    $service->assign($fdb['id'], $splitter, 'output', 3, $drop['id'], 2, 3);

    $cable = $this->database->table('network_map_cables')->where('id', $drop['id'])->first();
    expect((int) $cable->port)->toBe(3)->and((int) $cable->customer_core)->toBe(2)
        ->and($this->database->table('network_map_core_ends')->count())->toBe(2);
    expect(fn () => $service->assign($fdb['id'], $splitter, 'output', 4, $drop['id'], 2, 4))->toThrow(InvalidArgumentException::class);
    expect($this->database->table('network_map_core_ends')->count())->toBe(2);
    $output = $this->database->table('network_map_core_ends')->where('connection_id', $splitter)->where('role', 'output')->value('id');
    $service->removeAssignment($fdb['id'], $splitter, $output, 4);
    expect($this->database->table('network_map_cables')->where('id', $drop['id'])->value('port'))->toBeNull()
        ->and($this->database->table('network_map_core_ends')->count())->toBe(1);
});

it('splits a passing fibre at a closure while preserving names, loops and used cores', function () {
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25, 'longitude' => 81]);
    $pole = $this->store->savePlace(['network_id' => 1, 'kind' => 'pole', 'name' => 'P-01', 'latitude' => 25.1, 'longitude' => 81.1]);
    $closure = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC-01', 'latitude' => 25.1, 'longitude' => 81.1, 'mounted_on_id' => $pole['id']]);
    $fdb = $this->store->savePlace(['network_id' => 1, 'kind' => 'splitter', 'name' => 'FDB', 'latitude' => 25.2, 'longitude' => 81.2]);
    $cable = $this->store->saveCable(['kind' => 'distribution', 'name' => 'East', 'from_place_id' => $pop['id'], 'to_place_id' => $fdb['id'], 'cores' => 12, 'slack_metres' => 20, 'waypoints' => [['pole_id' => $pole['id'], 'loop_metres' => 40]]]);
    $cable = $this->store->savePons($cable['id'], [1 => 1], 1);
    $splitter = $this->database->table('network_map_connections')->insertGetId(['place_id' => $fdb['id'], 'kind' => 'splitter', 'ratio' => 8]);
    $this->database->table('network_map_core_ends')->insert(['connection_id' => $splitter, 'place_id' => $fdb['id'], 'cable_id' => $cable['id'], 'core_number' => 1, 'role' => 'input']);

    $service = new CableCutInService($this->database->getConnection());
    $result = $service->cutIn($cable['id'], $closure['id'], 'East (1)', 'East branch', 2, 1);
    $first = $this->database->table('network_map_cables')->where('id', $result['first'])->first();
    $second = $this->database->table('network_map_cables')->where('id', $result['second'])->first();
    expect($first->name)->toBe('East (1)')->and($second->name)->toBe('East branch')
        ->and((float) $first->loop_to_metres)->toBe(40.0)
        ->and((float) $first->slack_metres + (float) $second->slack_metres)->toBe(20.0)
        ->and($this->database->table('network_map_cables')->where('id', $cable['id'])->exists())->toBeFalse()
        ->and($this->database->table('network_map_core_ends')->where('connection_id', $splitter)->value('cable_id'))->toBe($result['second'])
        ->and($this->database->table('network_map_connections')->where('place_id', $closure['id'])->where('kind', 'splice')->count())->toBe(1);
});

it('swaps two customer ports atomically without losing their core assignments', function () {
    $this->database->table('accounts')->insert([['id' => 1], ['id' => 2]]);
    $fdb = $this->store->savePlace(['network_id' => 1, 'kind' => 'splitter', 'name' => 'FDB', 'latitude' => 25, 'longitude' => 81]);
    $a = $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'A', 'latitude' => 25.1, 'longitude' => 81.1, 'account_id' => 1]);
    $b = $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'B', 'latitude' => 25.2, 'longitude' => 81.2, 'account_id' => 2]);
    $first = $this->store->saveCable(['kind' => 'drop', 'name' => 'A', 'from_place_id' => $fdb['id'], 'to_place_id' => $a['id'], 'cores' => 2]);
    $second = $this->store->saveCable(['kind' => 'drop', 'name' => 'B', 'from_place_id' => $fdb['id'], 'to_place_id' => $b['id'], 'cores' => 2]);
    $service = new SplitterService($this->database->getConnection());
    $splitter = $service->create($fdb['id'], 8, 1);
    $service->assign($fdb['id'], $splitter, 'output', 1, $first['id'], 1, 2);
    $service->assign($fdb['id'], $splitter, 'output', 2, $second['id'], 2, 3);

    $service->swapPorts($fdb['id'], $splitter, $first['id'], $second['id'], 4);

    expect((int) $this->database->table('network_map_cables')->where('id', $first['id'])->value('port'))->toBe(2)
        ->and((int) $this->database->table('network_map_cables')->where('id', $second['id'])->value('port'))->toBe(1)
        ->and((int) $this->database->table('network_map_core_ends')->where('cable_id', $second['id'])->value('core_number'))->toBe(2);
    expect(fn () => $service->swapPorts($fdb['id'], $splitter, $first['id'], $second['id'], 4))->toThrow(StaleTopology::class);
});

it('keeps cable ends when removing a closure and reconnects them to a replacement', function () {
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25, 'longitude' => 81]);
    $pole = $this->store->savePlace(['network_id' => 1, 'kind' => 'pole', 'name' => 'P-01', 'latitude' => 25.1, 'longitude' => 81.1]);
    $closure = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC', 'latitude' => 25.1, 'longitude' => 81.1, 'mounted_on_id' => $pole['id']]);
    $cable = $this->store->saveCable(['kind' => 'feeder', 'name' => 'A', 'from_place_id' => $pop['id'], 'to_place_id' => $closure['id'], 'cores' => 12]);

    $this->store->deletePlace($closure['id'], 1);
    $looseId = $this->database->table('network_map_cables')->where('id', $cable['id'])->value('to_place_id');
    expect($this->database->table('network_map_places')->where('id', $looseId)->value('kind'))->toBe('end');
    $replacement = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC-new', 'latitude' => 25.1, 'longitude' => 81.1, 'mounted_on_id' => $pole['id']]);
    expect($this->database->table('network_map_cables')->where('id', $cable['id'])->value('to_place_id'))->toBe($replacement['id'])
        ->and($this->database->table('network_map_places')->where('id', $looseId)->exists())->toBeFalse();
});

it('removes only the affected splice when deleting a cable', function () {
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25, 'longitude' => 81]);
    $closure = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC', 'latitude' => 25.1, 'longitude' => 81.1]);
    $fdb = $this->store->savePlace(['network_id' => 1, 'kind' => 'splitter', 'name' => 'FDB', 'latitude' => 25.2, 'longitude' => 81.2]);
    $first = $this->store->saveCable(['kind' => 'feeder', 'name' => 'A', 'from_place_id' => $pop['id'], 'to_place_id' => $closure['id'], 'cores' => 12]);
    $second = $this->store->saveCable(['kind' => 'distribution', 'name' => 'B', 'from_place_id' => $closure['id'], 'to_place_id' => $fdb['id'], 'cores' => 12]);
    (new SpliceService($this->database->getConnection()))->splice($closure['id'], $first['id'], 1, $second['id'], 1, 1);

    $this->store->deleteCable($first['id'], 1);
    expect($this->database->table('network_map_cables')->where('id', $second['id'])->exists())->toBeTrue()
        ->and($this->database->table('network_map_connections')->count())->toBe(0)
        ->and($this->database->table('network_map_core_ends')->count())->toBe(0);
});

it('prevents deleting a pole with mounted equipment and rejects stale deletions', function () {
    $pole = $this->store->savePlace(['network_id' => 1, 'kind' => 'pole', 'name' => 'P', 'latitude' => 25, 'longitude' => 81]);
    $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'JC', 'latitude' => 25, 'longitude' => 81, 'mounted_on_id' => $pole['id']]);
    expect(fn () => $this->store->deletePlace($pole['id'], 0))->toThrow(StaleTopology::class);
    expect(fn () => $this->store->deletePlace($pole['id'], 1))->toThrow(InvalidArgumentException::class);
    expect($this->database->table('network_map_places')->count())->toBe(2);
});

it('finishes a fibre at a bare pole without leaving partial equipment on failure', function () {
    $pop = $this->store->savePlace(['network_id' => 1, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25, 'longitude' => 81]);
    $pole = $this->store->savePlace(['network_id' => 1, 'kind' => 'pole', 'name' => 'P', 'latitude' => 25.1, 'longitude' => 81.1]);
    $input = ['kind' => 'feeder', 'name' => 'A', 'from_place_id' => $pop['id'], 'to_place_id' => $pole['id'], 'cores' => 12];
    expect(fn () => $this->store->saveCableWithPoleEnds($input + ['waypoints' => [['pole_id' => 999]]]))->toThrow(InvalidArgumentException::class);
    expect($this->database->table('network_map_places')->where('kind', 'end')->count())->toBe(0);
    $cable = $this->store->saveCableWithPoleEnds($input);
    expect($this->database->table('network_map_places')->where('id', $cable['to_place_id'])->value('kind'))->toBe('end');
    expect($this->database->table('network_map_places')->where('id', $cable['to_place_id'])->value('mounted_on_id'))->toBe($pole['id']);
});

it('tells staff why a change was refused instead of failing the request', function () {
    $app = new Application(dirname(__DIR__, 2));
    $app->instance('db', $this->database->getDatabaseManager());
    $app->instance('translator', new Translator(new ArrayLoader, 'en'));
    $app->instance(TopologyStore::class, $this->store);
    $app->instance(Gate::class, new class
    {
        public function authorize(string $ability, mixed $arguments = []): Response
        {
            return Response::allow();
        }
    });
    Application::setInstance($app);
    $component = new MapPage;
    $input = ['network_id' => 1, 'kind' => 'pole', 'name' => 'Pole', 'latitude' => 25, 'longitude' => 81];

    $saved = $component->savePlace($input);
    expect($saved['error'])->toBeNull()->and($saved['result']['name'])->toBe('Pole');

    $refused = $component->savePlace(['latitude' => 100] + $input);
    expect($refused)->toBe(['result' => null, 'error' => 'Choose a valid map location.', 'stale' => false]);

    $id = (int) $saved['result']['id'];
    $component->savePlace(['name' => 'First edit'] + $input, $id, 1);
    $conflict = $component->savePlace(['name' => 'Second edit'] + $input, $id, 1);
    expect($conflict['stale'])->toBeTrue()
        ->and($conflict['error'])->toContain('changed since you opened it')
        ->and($this->database->table('network_map_places')->value('name'))->toBe('First edit');
});

it('protects customers the editor may not see when networks change', function () {
    $this->database->table('accounts')->insert(['id' => 1]);
    $networks = new NetworkStore($this->database->getConnection());
    $south = (int) $networks->create('South')['id'];
    $customer = $this->store->savePlace(['network_id' => $south, 'kind' => 'customer', 'name' => 'Customer', 'latitude' => 25, 'longitude' => 81, 'account_id' => 1]);
    $app = new Application(dirname(__DIR__, 2));
    $app->instance('db', $this->database->getDatabaseManager());
    $app->instance('translator', new Translator(new ArrayLoader, 'en'));
    $app->instance(TopologyStore::class, $this->store);
    $app->instance(NetworkStore::class, $networks);
    $app->instance(Gate::class, new class
    {
        public function authorize(string $ability, mixed $arguments = []): Response
        {
            if ($ability === 'view-customers') {
                throw new AuthorizationException;
            }

            return Response::allow();
        }
    });
    Application::setInstance($app);
    $component = new MapPage;

    expect(fn () => $component->movePlace($customer['id'], 1, 1))->toThrow(AuthorizationException::class);
    expect((int) $this->database->table('network_map_places')->where('id', $customer['id'])->value('network_id'))->toBe($south);

    expect($component->deleteNetwork($south, 1)['error'])->toBe('Move or delete everything in this network first.');
    $seen = (new MapQuery($this->store, $this->database->getConnection()))->snapshot(false);
    expect(array_column($seen['networks'], 'name'))->toBe(['Main network', 'South'])->and($seen['places'])->toBe([]);

    expect($component->createNetwork('East')['result']['name'])->toBe('East')
        ->and($component->renameNetwork($south, 'South side', 1)['result']['name'])->toBe('South side')
        ->and($component->renameNetwork($south, 'Again', 1)['stale'])->toBeTrue();
    $pole = $this->store->savePlace(['network_id' => 1, 'kind' => 'pole', 'name' => 'P', 'latitude' => 25, 'longitude' => 81]);
    expect((int) $component->movePlace($pole['id'], $south, 1)['result']['network_id'])->toBe($south);
});
