<?php

use Illuminate\Database\QueryException;
use Ispgrid\NetworkMaps\Topology\BreakFinder;
use Ispgrid\NetworkMaps\Topology\CableCutInService;
use Ispgrid\NetworkMaps\Topology\Graph;
use Ispgrid\NetworkMaps\Topology\StaleTopology;
use Ispgrid\NetworkMaps\Topology\TopologyStore;

require_once __DIR__.'/../support.php';

/* POP, chamber and box stand in a line, about 111 m apart. */
beforeEach(function () {
    $this->database = mapDatabase();
    $this->store = new TopologyStore($this->database->getConnection());
    $this->place = fn (string $kind, string $name, float $latitude, array $more = []): array => $this->store->savePlace(['network_id' => 1, 'kind' => $kind, 'name' => $name, 'latitude' => $latitude, 'longitude' => 81] + $more);
    $this->pop = ($this->place)('pop', 'POP', 25)['id'];
    $this->chamber = ($this->place)('chamber', 'Chamber 1', 25.001)['id'];
    $this->box = ($this->place)('splitter', 'Box', 25.002)['id'];
    $this->cable = fn (array $more = []): array => $this->store->saveCable($more + ['kind' => 'feeder', 'name' => 'Feeder', 'from_place_id' => $this->pop, 'to_place_id' => $this->box, 'cores' => 12, 'waypoints' => [['pole_id' => $this->chamber, 'loop_metres' => 20]]]);
    $this->row = fn (string $table, int $id): object => $this->database->table("network_map_$table")->where('id', $id)->first();
});

it('passes a cable through a chamber like a pole', function () {
    $cable = ($this->cable)();

    expect($this->database->table('network_map_waypoints')->where('cable_id', $cable['id'])->value('pole_id'))->toBe($this->chamber)
        ->and(fn () => ($this->cable)(['waypoints' => [['pole_id' => $this->box]]]))->toThrow(InvalidArgumentException::class);
});

it('puts a closure and a splitter box in a chamber and moves them with it', function () {
    $closure = ($this->place)('closure', 'JC', 25, ['mounted_on_id' => $this->chamber]);
    $box = ($this->place)('splitter', 'FDB', 25, ['mounted_on_id' => $this->chamber]);
    expect((float) $closure['latitude'])->toBe(25.001)
        ->and(fn () => ($this->place)('pole', 'P', 25, ['mounted_on_id' => $this->chamber]))->toThrow(InvalidArgumentException::class);

    $this->store->savePlace(['kind' => 'chamber', 'name' => 'Chamber 1', 'latitude' => 25.3, 'longitude' => 81], $this->chamber, 1);
    $other = $this->database->table('network_map_networks')->insertGetId(['name' => 'Second']);
    $this->store->movePlace($this->chamber, $other, 2);

    foreach ([$closure['id'], $box['id']] as $id) {
        expect((float) ($this->row)('places', $id)->latitude)->toBe(25.3)->and(($this->row)('places', $id)->network_id)->toBe($other);
    }
});

it('keeps a chamber that a cable passes from being deleted', function () {
    ($this->cable)();

    expect(fn () => $this->store->deletePlace($this->chamber, 1))->toThrow(InvalidArgumentException::class, 'Move equipment and cable routes away from here first.');
});

it('finishes a cable in a bare chamber with a loose end', function () {
    $cable = $this->store->saveCableWithPoleEnds(['kind' => 'feeder', 'from_place_id' => $this->pop, 'to_place_id' => $this->chamber, 'cores' => 12]);

    $end = ($this->row)('places', $cable['to_place_id']);
    expect([$end->kind, $end->name, $end->mounted_on_id])->toBe(['end', 'Loose end in Chamber 1', $this->chamber]);
});

it('cuts a passing cable at a closure in a chamber, and keeps the spare cable and that it is underground', function () {
    $cable = ($this->cable)(['underground' => true]);
    $closure = ($this->place)('closure', 'JC', 25, ['mounted_on_id' => $this->chamber]);

    $result = (new CableCutInService($this->database->getConnection()))->cutIn($cable['id'], $closure['id'], 'A', 'B', 1, 1);

    expect((float) ($this->row)('cables', $result['first'])->loop_to_metres)->toBe(20.0)
        ->and((bool) ($this->row)('cables', $result['first'])->underground)->toBeTrue()
        ->and((bool) ($this->row)('cables', $result['second'])->underground)->toBeTrue();
});

it('keeps underground when a cable is edited without it', function () {
    $cable = ($this->cable)(['underground' => true]);
    expect((bool) ($this->cable)()['underground'])->toBeFalse()
        ->and((bool) $cable['underground'])->toBeTrue();

    $edit = fn (array $more, int $revision): array => $this->store->saveCable($more + ['kind' => 'feeder', 'name' => 'New', 'from_place_id' => $this->pop, 'to_place_id' => $this->box, 'cores' => 12], $cable['id'], $revision);
    expect((bool) $edit([], 1)['underground'])->toBeTrue()
        ->and((bool) $edit(['underground' => false], 2)['underground'])->toBeFalse();
});

it('saves the spare cable at a place on the way and counts it when finding a break', function () {
    $cable = ($this->cable)();
    $find = fn (): array => (new BreakFinder)->find(Graph::from($this->store->snapshot()), $this->pop, $cable['id'], 1, 150)->spots[0];
    expect($find()['near_metres'])->toEqualWithDelta(18.8, 0.2);

    $this->store->saveSpare($cable['id'], $this->chamber, 60, 1);
    expect($find()['coil'])->toBeTrue()
        ->and($find()['near_place_id'])->toBe($this->chamber)
        ->and(($this->row)('cables', $cable['id'])->revision)->toBe(2);

    expect(fn () => $this->store->saveSpare($cable['id'], $this->chamber, 5, 1))->toThrow(StaleTopology::class)
        ->and(fn () => $this->store->saveSpare($cable['id'], $this->chamber, -5, 2))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->store->saveSpare($cable['id'], $this->box, 5, 2))->toThrow(InvalidArgumentException::class, 'This cable does not pass here.');
});

it('allows one flat number in a building, and any number of places without a flat', function () {
    $table = $this->database->table('network_map_places');
    $row = fn (?string $flat): array => ['network_id' => 1, 'kind' => 'end', 'name' => 'x', 'latitude' => 25, 'longitude' => 81, 'mounted_on_id' => $this->chamber, 'flat' => $flat, 'floor' => 2];
    $table->insert([$row(null), $row(null), $row('201')]);

    expect(fn () => $table->insert($row('201')))->toThrow(QueryException::class);
});

it('can take the new columns off and put them back', function () {
    ($this->cable)(['underground' => true]);
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_29_000005_add_chambers_and_buildings_to_network_maps.php';

    $migration->down();
    expect($this->database->schema()->hasColumn('network_map_places', 'flat'))->toBeFalse()
        ->and($this->database->table('network_map_places')->count())->toBe(3);
    $migration->up();
    expect((bool) ($this->row)('cables', 1)->underground)->toBeFalse();
});
