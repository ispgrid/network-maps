<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Ispgrid\NetworkMaps\Livewire\MapPage;
use Ispgrid\NetworkMaps\Topology\BuildingService;
use Ispgrid\NetworkMaps\Topology\MapQuery;
use Ispgrid\NetworkMaps\Topology\SplitterService;
use Ispgrid\NetworkMaps\Topology\StaleTopology;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;

require_once __DIR__.'/../support.php';

/* A building of 4 floors with 4 flats each. Box A on the ground has a 1:2 splitter. Accounts 1 to 6 are customers. */
beforeEach(function () {
    $this->database = mapDatabase();
    $connection = $this->database->getConnection();
    $this->store = new TopologyStore($connection);
    $this->service = new BuildingService($connection);
    $this->splitters = new SplitterService($connection);
    foreach (range(1, 6) as $id) {
        $this->database->table('accounts')->insert(['id' => $id, 'fullname' => "Demo $id", 'username' => "demo.$id"]);
    }
    $this->place = fn (string $kind, string $name, array $more = []): int => (int) $this->store->savePlace($more + ['network_id' => 1, 'kind' => $kind, 'name' => $name, 'latitude' => 25, 'longitude' => 81])['id'];
    $this->row = fn (int $id, string $table = 'places'): object => $connection->table("network_map_$table")->where('id', $id)->first();
    $this->revision = fn (int $id): int => (int) ($this->row)($id)->revision;
    $this->building = ($this->place)('building', 'Green Heights', ['floors' => 4, 'flats' => 4]);
    $this->box = ($this->place)('splitter', 'Box A', ['mounted_on_id' => $this->building]);
    $this->splitter = $this->splitters->create($this->box, 2, 1);
    $this->add = fn (int $floor, string $flat, int $account): array => $this->service->addCustomer($this->building, $floor, $flat, $account, ($this->revision)($this->building));
    $this->counts = fn (): array => array_map(fn (string $table): int => $connection->table("network_map_$table")->count(), ['places', 'cables', 'connections', 'core_ends']);
});

it('adds a customer to a flat with a drop on the first free port', function () {
    $added = ($this->add)(2, '203', 1);

    $place = ($this->row)($added['place']);
    $drop = ($this->row)($added['cable'], 'cables');
    expect([$place->kind, (int) $place->account_id, (int) $place->mounted_on_id, (int) $place->floor, $place->flat, (int) $place->network_id])->toBe(['customer', 1, $this->building, 2, '203', 1])
        ->and([$drop->kind, (int) $drop->from_place_id, (int) $drop->to_place_id, (int) $drop->cores, (float) $drop->slack_metres])->toBe(['drop', $this->box, $added['place'], 1, 14.0])
        ->and($added['socket'])->toBe("s{$this->splitter}.1")
        ->and(mapJoints($this->database))->toBe(["c{$drop->id}.1 s{$this->splitter}.1"]);
});

it('counts the floors between the box and the flat', function () {
    $this->store->savePlace(['kind' => 'splitter', 'name' => 'Box A', 'latitude' => 25, 'longitude' => 81, 'mounted_on_id' => $this->building, 'floor' => 3], $this->box, ($this->revision)($this->box));

    expect((float) ($this->row)(($this->add)(1, '101', 1)['cable'], 'cables')->slack_metres)->toBe(14.0)
        ->and((float) ($this->row)(($this->add)(3, '301', 2)['cable'], 'cables')->slack_metres)->toBe(6.0);
});

it('uses the next box when the first is full and says so when all are', function () {
    $second = ($this->place)('splitter', 'Box B', ['mounted_on_id' => $this->building]);
    $more = $this->splitters->create($second, 2, 1);
    ($this->add)(1, '101', 1);
    ($this->add)(1, '102', 2);
    expect(($this->add)(1, '103', 3)['socket'])->toBe("s$more.1");
    ($this->add)(1, '104', 4);

    expect(fn () => ($this->add)(2, '201', 5))->toThrow(InvalidArgumentException::class, 'No port is free in this building. Add a splitter first.');
});

it('saves nothing when one part fails', function () {
    $before = ($this->counts)();
    $full = fn () => $this->service->addCustomer($this->building, 1, '101', 99, 1);
    expect($full)->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->service->addCustomer($this->building, 1, '101', 1, 7))->toThrow(StaleTopology::class)
        ->and(($this->counts)())->toBe($before);

    $this->database->table('network_map_connections')->delete();
    $without = ($this->counts)();
    expect(fn () => ($this->add)(1, '101', 1))->toThrow(InvalidArgumentException::class, 'No port is free in this building. Add a splitter first.')
        ->and(($this->counts)())->toBe($without)
        ->and(fn () => $this->service->addCustomer($this->box, 1, '101', 1, 2))->toThrow(InvalidArgumentException::class, 'Choose a building.');
});

it('allows one customer in a flat, and only flats that exist', function () {
    ($this->add)(1, '101', 1);
    expect(fn () => ($this->add)(1, '101', 2))->toThrow(InvalidArgumentException::class, 'Flat 101 is taken.');
    foreach ([[1, '105'], [5, '501'], [0, '001'], [1, '201'], [1, 'x'], [1, '1'], [1, '100']] as [$floor, $flat]) {
        expect(fn () => ($this->add)($floor, $flat, 2))->toThrow(InvalidArgumentException::class, 'Choose a flat of this building.');
    }
});

it('takes a customer who is already placed but has no cable', function () {
    $home = ($this->place)('customer', 'Demo 1', ['account_id' => 1, 'latitude' => 25.5]);
    $this->store->saveNote('place', $home, 'Dog', 1);
    expect(($this->add)(1, '101', 1)['place'])->toBe($home)
        ->and((float) ($this->row)($home)->latitude)->toBe(25.0)
        ->and(($this->row)($home)->notes)->toBe('Dog');

    expect(fn () => ($this->add)(1, '102', 1))->toThrow(InvalidArgumentException::class, 'This customer already has a cable.');
});

it('keeps the flat when the customer is edited and forgets it when they are taken out', function () {
    $home = ($this->add)(1, '101', 1)['place'];
    $save = fn (?int $mounted): array => $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'Demo 1', 'latitude' => 25.1, 'longitude' => 81, 'account_id' => 1, 'mounted_on_id' => $mounted], $home, ($this->revision)($home));

    expect($save($this->building)['flat'])->toBe('101');
    $out = $save(null);
    expect([$out['flat'], $out['floor'], (float) $out['latitude']])->toBe([null, null, 25.1])
        ->and(fn () => $save($this->building))->toThrow(InvalidArgumentException::class, 'Choose a flat of this building.');
});

it('refuses a size below a flat in use, 0 and 61 floors, 21 flats', function () {
    ($this->add)(3, '302', 1);
    $size = fn (int $floors, int $flats) => $this->service->resize($this->building, $floors, $flats, ($this->revision)($this->building));
    foreach ([[2, 4], [4, 1]] as [$floors, $flats]) {
        expect(fn () => $size($floors, $flats))->toThrow(InvalidArgumentException::class, 'Flat 302 is in use. Keep it in the building.');
    }
    foreach ([[0, 4], [61, 4], [4, 0], [4, 21]] as [$floors, $flats]) {
        expect(fn () => $size($floors, $flats))->toThrow(InvalidArgumentException::class, 'A building has 1 to 60 floors and 1 to 20 flats on each.');
    }
    $size(60, 20);
    expect(json_decode(($this->row)($this->building)->attributes, true))->toBe(['floors' => 60, 'flats' => 20])
        ->and(($this->add)(60, '6020', 2)['socket'])->toBe("s{$this->splitter}.2")
        ->and(fn () => ($this->place)('building', 'Bad', ['floors' => 61, 'flats' => 1]))->toThrow(InvalidArgumentException::class);
});

it('keeps the size when a building is renamed', function () {
    $this->store->savePlace(['kind' => 'building', 'name' => 'New name', 'latitude' => 25, 'longitude' => 81], $this->building, 1);

    expect(json_decode(($this->row)($this->building)->attributes, true))->toBe(['floors' => 4, 'flats' => 4]);
});

it('moves boxes and customers with the building, also to another network', function () {
    $home = ($this->add)(1, '101', 1)['place'];
    $this->store->savePlace(['kind' => 'building', 'name' => 'Green Heights', 'latitude' => 26, 'longitude' => 82], $this->building, ($this->revision)($this->building));
    $other = (int) $this->database->table('network_map_networks')->insertGetId(['name' => 'Second']);
    $this->store->movePlace($this->building, $other, ($this->revision)($this->building));

    foreach ([$this->box, $home] as $id) {
        expect([(float) ($this->row)($id)->latitude, (float) ($this->row)($id)->longitude, (int) ($this->row)($id)->network_id])->toBe([26.0, 82.0, $other]);
    }
});

it('keeps a building with anything inside from being deleted', function () {
    expect(fn () => $this->store->deletePlace($this->building, 1))->toThrow(InvalidArgumentException::class, 'Take everything out of this building first.');
    $this->store->deletePlace($this->box, 2);
    $this->store->deletePlace($this->building, 1);
    expect(($this->counts)())->toBe([0, 0, 0, 0]);
});

it('ends a cable that is drawn to an empty building with a loose end', function () {
    $empty = ($this->place)('building', 'Empty', ['floors' => 1, 'flats' => 1]);
    $pop = ($this->place)('pop', 'POP', ['latitude' => 25.2]);
    $cable = $this->store->saveCableWithPoleEnds(['kind' => 'feeder', 'from_place_id' => $pop, 'to_place_id' => $empty, 'cores' => 12]);
    expect(($this->row)((int) $cable['to_place_id'])->name)->toBe('Loose end in Empty')
        ->and(fn () => $this->store->saveCable(['kind' => 'feeder', 'from_place_id' => $pop, 'to_place_id' => $this->box, 'cores' => 1, 'waypoints' => [['pole_id' => $empty]]]))->toThrow(InvalidArgumentException::class);

    $box = ($this->place)('splitter', 'Box', ['mounted_on_id' => $empty]);
    expect((int) ($this->row)((int) $cable['id'], 'cables')->to_place_id)->toBe($box);
});

it('needs customer permission to add, and hides names without it', function () {
    ($this->add)(2, '203', 1);
    $app = new Application(dirname(__DIR__, 2));
    $app->instance('db', $this->database->getDatabaseManager());
    $app->instance('translator', new Translator(new ArrayLoader, 'en'));
    $app->instance(Gate::class, new class
    {
        public function authorize(string $ability, mixed $arguments = []): Response
        {
            return $ability === 'view-customers' ? throw new AuthorizationException : Response::allow();
        }
    });
    Application::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $page = new MapPage;
    $revision = ($this->revision)($this->building);
    expect(fn () => $page->addCustomer($this->building, 1, '101', 2, $revision))->toThrow(AuthorizationException::class)
        ->and(fn () => $page->movePlace($this->building, 1, $revision))->toThrow(AuthorizationException::class)
        ->and(fn () => $page->resizeBuilding($this->building, 9, 4, $revision))->toThrow(AuthorizationException::class)
        ->and(fn () => $page->savePlace(['kind' => 'building', 'name' => 'x', 'latitude' => 1, 'longitude' => 1], $this->building, $revision))->toThrow(AuthorizationException::class);

    $app->instance(BuildingService::class, $this->service);
    expect($page->resizeBuilding(($this->place)('building', 'Empty House', ['floors' => 2, 'flats' => 2]), 3, 2, 1)['error'])->toBeNull();

    $query = new MapQuery($this->store, $this->database->getConnection(), new TraceService($this->store));
    $hidden = $query->snapshot(false);
    expect($hidden['taken_flats'])->toBe(["{$this->building}.203"])
        ->and(array_column($hidden['places'], 'kind'))->not->toContain('customer')
        ->and($query->snapshot(true)['taken_flats'])->toBe([]);
});
