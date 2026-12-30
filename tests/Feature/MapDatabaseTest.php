<?php

use App\Models\AppSetting;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Ispgrid\NetworkMaps\Topology\OldMap;

require_once __DIR__.'/../support.php';

const TABLES = ['networks', 'places', 'cables', 'waypoints', 'connections', 'devices', 'core_ends', 'photos'];

beforeEach(function () {
    $this->database = mapDatabase(installed: false);
    $this->folder = sys_get_temp_dir().'/network-maps-test-'.bin2hex(random_bytes(6));
    mkdir($this->folder.'/network-maps/photos', recursive: true);
    $disk = (new FilesystemManager(new Application))->build(['driver' => 'local', 'root' => $this->folder]);
    $this->database->getContainer()->instance('filesystem', new class($disk)
    {
        public function __construct(private readonly object $disk) {}

        public function disk(string $name): object
        {
            return $name === 'addons' ? $this->disk : throw new RuntimeException("Wrong disk $name");
        }
    });
    $this->rows = fn (string $connection): array => array_combine(TABLES, array_map(function (string $table) use ($connection): array {
        $rows = $this->database->getConnection($connection)->table("network_map_$table")->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        array_walk($rows, fn (array &$row) => ksort($row));

        return $rows;
    }, TABLES));
    $this->old = fn (string $table) => $this->database->getConnection('default')->table("network_map_$table");
    // A map of v0.1.1 with something in every table: places in places, a route, a note, a photo and a second network.
    $this->fillOld = function (): void {
        installOldMap();
        $fixture = json_decode(file_get_contents(__DIR__.'/../fixtures/joins.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->database->table('accounts')->insert([['id' => 1], ['id' => 2]]);
        $this->database->table('users')->insert(['id' => 5]);
        ($this->old)('networks')->insert(['id' => 4, 'name' => 'South', 'revision' => 3]);
        foreach (['places', 'cables', 'devices', 'connections', 'core_ends'] as $table) {
            foreach ($fixture['graph'][$table] as $row) {
                ($this->old)($table)->insert($row);
            }
        }
        // The pole has a higher number than what is mounted on it.
        ($this->old)('places')->insert(['id' => 90, 'network_id' => 4, 'kind' => 'pole', 'name' => 'P-90', 'latitude' => 21.1234567, 'longitude' => 79.7654321, 'attributes' => '{"height":9}', 'created_at' => '2026-12-01 10:00:00']);
        ($this->old)('places')->where('id', 2)->update(['mounted_on_id' => 90, 'notes' => "Key at the shop.\nCall first.", 'revision' => 7]);
        ($this->old)('waypoints')->insert(['cable_id' => 1, 'position' => 1, 'pole_id' => 90, 'loop_metres' => 12.5]);
        ($this->old)('photos')->insert(['id' => 3, 'place_id' => 2, 'path' => 'network-maps/photos/a.jpg', 'added_by' => 5, 'created_at' => '2026-12-02 10:00:00']);
    };
    $this->addCustomer = fn (string $connection, int $id, int $account) => $this->database->getConnection($connection)->table('network_map_places')
        ->insert(['id' => $id, 'network_id' => 1, 'kind' => 'customer', 'name' => "Demo $id", 'latitude' => 25, 'longitude' => 81, 'account_id' => $account]);
});

afterEach(fn () => (new Filesystem)->deleteDirectory($this->folder));

it('keeps the map in its own database and one ready network in it', function () {
    installMap();

    foreach (TABLES as $table) {
        expect($this->database->schema()->hasTable("network_map_$table"))->toBeTrue()
            ->and($this->database->schema('default')->hasTable("network_map_$table"))->toBeFalse();
    }
    expect($this->database->table('network_map_networks')->pluck('name')->all())->toBe(['Main network'])
        ->and(AppSetting::query()->count())->toBe(0);
});

it('has the same columns and rules as the tables of v0.1.1', function () {
    installMap();
    installOldMap();

    foreach (TABLES as $table) {
        $of = function (string $connection) use ($table): array {
            $schema = $this->database->schema($connection);
            $columns = collect($schema->getColumns("network_map_$table"))->sortBy('name')->map(fn (array $column): array => [$column['name'], $column['type'], $column['nullable'], $column['default']])->values()->all();
            $unique = collect($schema->getIndexes("network_map_$table"))->where('unique', true)->map(fn (array $index): string => implode(',', $index['columns']))->sort()->values()->all();
            $foreign = collect($schema->getForeignKeys("network_map_$table"))->reject(fn (array $key): bool => in_array($key['foreign_table'], ['accounts', 'users'], true))
                ->map(fn (array $key): array => [$key['columns'], $key['foreign_table'], $key['on_delete']])->sort()->values()->all();

            return [$columns, $unique, $foreign];
        };
        expect($of('network_maps'))->toBe($of('default'));
    }
});

it('refuses a core that is joined twice', function () {
    installMap();
    fillFromFixture($this->database);
    $end = (array) $this->database->table('network_map_core_ends')->whereNotNull('cable_id')->first();

    expect(fn () => $this->database->table('network_map_core_ends')->insert(['id' => 999] + $end))->toThrow(QueryException::class);
});

it('moves a map of v0.1.1 as it is and leaves the old tables alone', function () {
    ($this->fillOld)();
    $before = ($this->rows)('default');
    foreach (TABLES as $table) {
        expect($before[$table])->not->toBe([]);
    }

    installMap();

    expect(($this->rows)('network_maps'))->toBe($before)->and(($this->rows)('default'))->toBe($before);
});

it('does not bring the old map back after the new one was deleted', function () {
    ($this->fillOld)();
    installMap();
    // What "addon remove --delete-data" leaves: no database of the add-on, and ISPGrid does not know that the update ran.
    $this->database->schema()->withoutForeignKeyConstraints(fn () => array_map(fn (string $table) => $this->database->schema()->drop("network_map_$table"), TABLES));

    installMap();

    expect($this->database->table('network_map_places')->count())->toBe(0)
        ->and($this->database->table('network_map_networks')->pluck('name')->all())->toBe(['Main network']);
});

it('keeps the map that is there when it is installed again, also next to an older one', function () {
    ($this->fillOld)();
    installMap();
    $this->database->table('network_map_places')->where('id', 2)->update(['name' => 'Newer name']);
    $before = ($this->rows)('network_maps');
    installMap();
    expect(($this->rows)('network_maps'))->toBe($before);

    // A backup of ISPGrid from before the move.
    AppSetting::query()->delete();
    installMap();
    expect(($this->rows)('network_maps'))->toBe($before);
});

it('keeps the names of networks without anything in them', function () {
    installMap();
    $this->database->table('network_map_networks')->where('id', 1)->update(['name' => 'North']);

    installMap();

    expect($this->database->table('network_map_networks')->pluck('name')->all())->toBe(['North']);
});

it('adds a table that is missing', function () {
    installMap();
    $this->database->schema()->drop('network_map_core_ends');

    installMap();

    expect($this->database->schema()->hasColumn('network_map_core_ends', 'splitter_id'))->toBeTrue();
});

it('moves all or nothing, and can be tried again', function (string $trigger, string $reason) {
    installMap();
    ($this->fillOld)();
    $before = ($this->rows)('default');
    $map = $this->database->getConnection();
    $map->statement($trigger);

    expect(fn () => installMap())->toThrow(Exception::class, $reason);
    expect($this->database->table('network_map_places')->count())->toBe(0)
        ->and($this->database->table('network_map_networks')->pluck('name')->all())->toBe(['Main network'])
        ->and(($this->rows)('default'))->toBe($before);

    $map->statement('DROP TRIGGER fault');
    installMap();
    expect(($this->rows)('network_maps'))->toBe($before);
})->with([
    'stops halfway' => ["CREATE TRIGGER fault BEFORE INSERT ON network_map_photos BEGIN SELECT RAISE(ABORT, 'disk full'); END", 'disk full'],
    'a value changed on the way' => ["CREATE TRIGGER fault AFTER INSERT ON network_map_devices BEGIN UPDATE network_map_cables SET name = 'x' WHERE id = 1; END", 'The copy of the map is not the same as the old one (cables). Nothing was changed.'],
]);

it('says what to do with a map from before v0.1.0', function () {
    ($this->fillOld)();
    $this->database->schema('default')->drop('network_map_photos');

    expect(fn () => installMap())->toThrow(RuntimeException::class, 'Update Network Maps to v0.1.1 first.');
});

it('lets go of customers and staff that ISPGrid does not have', function (bool $old) {
    // Their numbers are given out again, and the map must not show a new customer in the place of an old one.
    $old ? installOldMap() : installMap();
    $this->database->table('accounts')->insert([['id' => 1, 'deleted_at' => null], ['id' => 3, 'deleted_at' => '2026-12-01 10:00:00']]);
    $this->database->table('users')->insert([['id' => 1, 'deleted_at' => null], ['id' => 3, 'deleted_at' => '2026-12-01 10:00:00']]);
    $connection = $old ? 'default' : 'network_maps';
    $this->database->schema($connection)->withoutForeignKeyConstraints(function () use ($connection): void {
        foreach ([1, 2, 3] as $id) {
            ($this->addCustomer)($connection, $id, $id);
            $this->database->getConnection($connection)->table('network_map_photos')->insert(['id' => $id, 'place_id' => $id, 'path' => "network-maps/photos/$id.jpg", 'added_by' => $id]);
        }
    });

    installMap();

    // Number 3 is only hidden in ISPGrid, and can come back.
    expect($this->database->table('network_map_places')->orderBy('id')->pluck('account_id')->all())->toBe([1, null, 3])
        ->and($this->database->table('network_map_photos')->orderBy('id')->pluck('added_by')->all())->toBe([1, null, 3]);
})->with(['a map that moves' => true, 'a map that is there' => false]);

it('leaves out the photos of an old map when their files were deleted with v0.1.1', function () {
    ($this->fillOld)();
    (new Filesystem)->deleteDirectory($this->folder.'/network-maps');

    installMap();
    expect($this->database->table('network_map_photos')->count())->toBe(0)->and($this->database->table('network_map_places')->count())->toBeGreaterThan(0);

    // Later the files can only be missing because a backup is still being put back.
    $this->database->table('network_map_photos')->insert(['place_id' => 1, 'path' => 'network-maps/photos/later.jpg']);
    installMap();
    expect($this->database->table('network_map_photos')->count())->toBe(1);
});

it('deletes nothing when an update is undone', function () {
    ($this->fillOld)();
    installMap();
    $before = ($this->rows)('network_maps');

    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        (require $file)->down();
    }

    expect(($this->rows)('network_maps'))->toBe($before)->and(($this->rows)('default'))->toBe($before);
});

it('deletes the old copy only once the map has moved', function () {
    ($this->fillOld)();
    $old = new OldMap($this->database->getConnection('default'), $this->database->getConnection());
    expect($old->exists())->toBeTrue()->and($old->moved())->toBeFalse()
        ->and(fn () => $old->delete())->toThrow(RuntimeException::class);
    installMap();
    $map = ($this->rows)('network_maps');

    $old->delete();

    expect($old->exists())->toBeFalse()->and(($this->rows)('network_maps'))->toBe($map)
        ->and($this->database->schema('default')->hasTable('accounts'))->toBeTrue();
    foreach (TABLES as $table) {
        expect($this->database->schema('default')->hasTable("network_map_$table"))->toBeFalse();
    }
});

it('names its database and folder for the installer', function () {
    $extra = json_decode(file_get_contents(dirname(__DIR__, 2).'/composer.json'), true)['extra']['ispgrid'];

    expect($extra['databases'])->toBe(['ispgrid_network_maps'])->and($extra['paths'])->toBe(['network-maps']);
});
