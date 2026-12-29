<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Ispgrid\NetworkMaps\Topology\DeviceService;
use Ispgrid\NetworkMaps\Topology\JoinService;
use Ispgrid\NetworkMaps\Topology\NetworkStore;
use Ispgrid\NetworkMaps\Topology\StaleTopology;
use Ispgrid\NetworkMaps\Topology\TopologyStore;

require_once __DIR__.'/../support.php';

beforeEach(function () {
    $this->database = new Capsule;
    $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
    $this->database->setAsGlobal();
    $this->database->bootEloquent();
    $this->database->getContainer()->instance('db.schema', $this->database->schema());
    $this->database->getContainer()->instance('db', $this->database->getDatabaseManager());
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($this->database->getContainer());
    $this->database->schema()->create('users', fn (Blueprint $table) => $table->id());
    $this->database->schema()->create('accounts', function (Blueprint $table): void {
        $table->id();
        $table->softDeletes();
    });
    (require __DIR__.'/../../database/migrations/2026_12_27_000001_create_network_map_tables.php')->up();
    $this->networks = fn () => (require __DIR__.'/../../database/migrations/2026_12_27_000002_add_networks_to_network_maps.php');
    $this->start = function (): void {
        ($this->networks)()->up();
        foreach (array_slice(mapMigrations(), 2) as $file) {
            (require $file)->up();
        }
        $this->store = new NetworkStore($this->database->getConnection());
        $this->map = new TopologyStore($this->database->getConnection());
        $this->north = (int) $this->store->rename(1, 'North', 1)['id'];
        $this->south = (int) $this->store->create('South')['id'];
    };
    $this->place = fn (string $kind, int $network, array $more = []): array => $this->map->savePlace(
        ['kind' => $kind, 'name' => $kind, 'latitude' => 25, 'longitude' => 81, 'network_id' => $network, ...$more]);
    $this->networkOf = fn (int $placeId): int => (int) $this->database->table('network_map_places')->where('id', $placeId)->value('network_id');
});

it('puts existing equipment in one ready network', function () {
    $this->database->table('network_map_places')->insert(['id' => 7, 'kind' => 'pop', 'name' => 'POP', 'latitude' => 25, 'longitude' => 81]);
    ($this->networks)()->up();

    expect($this->database->table('network_map_networks')->pluck('name')->all())->toBe(['Main network'])
        ->and((int) $this->database->table('network_map_places')->where('id', 7)->value('network_id'))->toBe(1);
    expect(fn () => $this->database->table('network_map_places')->insert(['kind' => 'pole', 'name' => 'P', 'latitude' => 25, 'longitude' => 81]))
        ->toThrow(QueryException::class);
    expect(fn () => $this->database->table('network_map_networks')->delete())->toThrow(QueryException::class);
});

it('gives a new install one ready network and can be rolled back', function () {
    ($this->networks)()->up();
    expect($this->database->table('network_map_networks')->count())->toBe(1);

    ($this->networks)()->down();
    expect($this->database->schema()->hasTable('network_map_networks'))->toBeFalse()
        ->and($this->database->schema()->hasColumn('network_map_places', 'network_id'))->toBeFalse();
});

it('creates and renames a network, refusing an older revision', function () {
    ($this->start)();
    $east = $this->store->create(' East ');
    expect($east['name'])->toBe('East')->and((int) $east['revision'])->toBe(1);

    $renamed = $this->store->rename($east['id'], 'East side', 1);
    expect($renamed['name'])->toBe('East side')->and((int) $renamed['revision'])->toBe(2);
    expect(fn () => $this->store->rename($east['id'], 'Too late', 1))->toThrow(StaleTopology::class);
    expect($this->store->rename($east['id'], 'EAST SIDE', 2)['name'])->toBe('EAST SIDE');
});

it('refuses an empty, long or repeated name', function (string $name, string $reason) {
    ($this->start)();
    expect(fn () => $this->store->create($name))->toThrow(InvalidArgumentException::class, $reason);
    expect(fn () => $this->store->rename($this->south, $name, 1))->toThrow(InvalidArgumentException::class, $reason);
    expect($this->database->table('network_map_networks')->orderBy('id')->pluck('name')->all())->toBe(['North', 'South']);
})->with([
    'empty' => ['  ', 'Enter a network name of up to 120 characters.'],
    'long' => [str_repeat('n', 121), 'Enter a network name of up to 120 characters.'],
    'repeated' => ['north', 'There is already a network with this name.'],
]);

it('reports a clash that only the database sees', function () {
    ($this->start)();
    foreach (['INSERT', 'UPDATE'] as $change) {
        $this->database->getConnection()->statement("CREATE TRIGGER clash_{$change} BEFORE {$change} ON network_map_networks BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: network_map_networks.name'); END");
    }

    expect(fn () => $this->store->create('José'))->toThrow(InvalidArgumentException::class, 'There is already a network with this name.');
    expect(fn () => $this->store->rename($this->south, 'José', 1))->toThrow(InvalidArgumentException::class, 'There is already a network with this name.');
});

it('deletes only an empty network that is not the last', function () {
    ($this->start)();
    $pole = ($this->place)('pole', $this->south);
    expect(fn () => $this->store->delete($this->south, 1))->toThrow(InvalidArgumentException::class, 'Move or delete everything in this network first.');
    $this->map->deletePlace($pole['id'], 1);
    expect(fn () => $this->store->delete($this->south, 9))->toThrow(StaleTopology::class);
    $this->store->delete($this->south, 1);

    expect(fn () => $this->store->delete($this->north, 2))->toThrow(InvalidArgumentException::class, 'Keep at least one network.');
    expect(fn () => $this->store->delete($this->south, 1))->toThrow(InvalidArgumentException::class, 'This network no longer exists. Choose another.');
    expect(fn () => $this->store->rename($this->south, 'Back', 1))->toThrow(InvalidArgumentException::class, 'This network no longer exists. Choose another.');
    expect($this->database->table('network_map_networks')->count())->toBe(1);
});

it('needs an existing network for new equipment', function () {
    ($this->start)();
    $input = ['kind' => 'pole', 'name' => 'P', 'latitude' => 25, 'longitude' => 81];
    expect(fn () => $this->map->savePlace($input))->toThrow(InvalidArgumentException::class, 'Choose a network.');
    expect(fn () => $this->map->savePlace([...$input, 'network_id' => 99]))->toThrow(InvalidArgumentException::class, 'This network no longer exists. Choose another.');
    expect($this->database->table('network_map_places')->count())->toBe(0);
});

it('keeps the network when details are edited', function () {
    ($this->start)();
    $pole = ($this->place)('pole', $this->south);
    $this->map->savePlace(['kind' => 'pole', 'name' => 'New name', 'latitude' => 26, 'longitude' => 81, 'network_id' => $this->north], $pole['id'], 1);
    expect(($this->networkOf)($pole['id']))->toBe($this->south);
});

it('makes mounted equipment and loose ends follow the pole', function () {
    ($this->start)();
    $pop = ($this->place)('pop', $this->north);
    $pole = ($this->place)('pole', $this->south);
    $other = ($this->place)('pole', $this->south);
    $closure = ($this->place)('closure', $this->north, ['mounted_on_id' => $pole['id']]);
    expect(($this->networkOf)($closure['id']))->toBe($this->south);

    $cable = $this->map->saveCableWithPoleEnds(['kind' => 'feeder', 'name' => 'A', 'from_place_id' => $pop['id'], 'to_place_id' => $other['id'], 'cores' => 12]);
    expect(($this->networkOf)((int) $cable['to_place_id']))->toBe($this->south);

    $second = $this->map->saveCable(['kind' => 'feeder', 'name' => 'B', 'from_place_id' => $pop['id'], 'to_place_id' => $closure['id'], 'cores' => 12]);
    $this->map->deletePlace($closure['id'], 1);
    $end = (int) $this->database->table('network_map_cables')->where('id', $second['id'])->value('to_place_id');
    expect($end)->not->toBe($closure['id'])->and(($this->networkOf)($end))->toBe($this->south);
});

it('takes the network of a new pole when equipment is mounted on it later', function () {
    ($this->start)();
    $pole = ($this->place)('pole', $this->south);
    $closure = ($this->place)('closure', $this->north);
    $this->map->savePlace(['kind' => 'closure', 'name' => 'JC', 'latitude' => 25, 'longitude' => 81, 'mounted_on_id' => $pole['id']], $closure['id'], 1);
    expect(($this->networkOf)($closure['id']))->toBe($this->south);
});

it('moves a pole with what is mounted on it', function () {
    ($this->start)();
    $pole = ($this->place)('pole', $this->north);
    $closure = ($this->place)('closure', $this->north, ['mounted_on_id' => $pole['id']]);
    $moved = $this->map->movePlace($pole['id'], $this->south, 1);

    expect((int) $moved['network_id'])->toBe($this->south)->and((int) $moved['revision'])->toBe(2)
        ->and(($this->networkOf)($closure['id']))->toBe($this->south)
        ->and((int) $this->database->table('network_map_places')->where('id', $closure['id'])->value('revision'))->toBe(2);
    expect(fn () => $this->map->movePlace($closure['id'], $this->north, 2))->toThrow(InvalidArgumentException::class, 'This equipment follows what it is mounted on. Move that instead.');
    expect(fn () => $this->map->movePlace($pole['id'], $this->north, 1))->toThrow(StaleTopology::class);
    expect(fn () => $this->map->movePlace($pole['id'], 99, 2))->toThrow(InvalidArgumentException::class, 'This network no longer exists. Choose another.');
});

it('keeps every connection when equipment moves', function () {
    ($this->start)();
    $pop = ($this->place)('pop', $this->north);
    $box = ($this->place)('closure', $this->north);
    $fdb = ($this->place)('splitter', $this->north);
    $a = $this->map->saveCable(['kind' => 'feeder', 'name' => 'A', 'from_place_id' => $pop['id'], 'to_place_id' => $box['id'], 'cores' => 4, 'waypoints' => [['latitude' => 25.1, 'longitude' => 81]]]);
    $b = $this->map->saveCable(['kind' => 'distribution', 'name' => 'B', 'from_place_id' => $box['id'], 'to_place_id' => $fdb['id'], 'cores' => 4]);
    $olt = (new DeviceService($this->database->getConnection()))->save($pop['id'], ['kind' => 'olt', 'name' => 'OLT 1', 'ports' => 8, 'inputs' => 4], null, 1)['id'];
    $joins = new JoinService($this->database->getConnection());
    $joins->join($pop['id'], [["c{$a['id']}.1", "d{$olt}.pon.1"]], 2);
    $joins->matching($box['id'], $a['id'], $b['id'], 1);
    $before = $this->map->snapshot();
    $this->map->movePlace($box['id'], $this->south, 2);
    $after = $this->map->snapshot();

    foreach (['cables', 'waypoints', 'connections', 'core_ends', 'devices'] as $part) {
        expect($before[$part])->not->toBeEmpty()->and($after[$part])->toBe($before[$part]);
    }
});

it('lists networks in the snapshot', function () {
    ($this->start)();
    expect(array_column($this->map->snapshot()['networks'], 'name', 'id'))->toBe([$this->north => 'North', $this->south => 'South']);
});
