<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;

require_once __DIR__.'/../support.php';

it('creates isolated topology tables with unique core endpoints', function () {
    $database = new Capsule;
    $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $database->setAsGlobal();
    $database->bootEloquent();
    $database->getContainer()->instance('db.schema', $database->schema());
    Facade::setFacadeApplication($database->getContainer());

    $database->schema()->create('accounts', function (Blueprint $table): void {
        $table->id();
    });

    $migration = require __DIR__.'/../../database/migrations/2026_12_27_000001_create_network_map_tables.php';
    $migration->up();

    foreach (['network_map_places', 'network_map_cables', 'network_map_waypoints', 'network_map_connections', 'network_map_core_ends'] as $table) {
        expect($database->schema()->hasTable($table))->toBeTrue();
    }

    $database->table('network_map_places')->insert(['id' => 1, 'kind' => 'closure', 'name' => 'JC-01', 'latitude' => 25, 'longitude' => 81]);
    $database->table('network_map_places')->insert(['id' => 2, 'kind' => 'pop', 'name' => 'POP-01', 'latitude' => 25, 'longitude' => 81]);
    $database->table('network_map_cables')->insert(['id' => 1, 'name' => 'Feeder', 'kind' => 'feeder', 'from_place_id' => 2, 'to_place_id' => 1, 'cores' => 12]);
    $database->table('network_map_connections')->insert(['id' => 1, 'place_id' => 1, 'kind' => 'splice']);
    $database->table('network_map_core_ends')->insert(['connection_id' => 1, 'place_id' => 1, 'cable_id' => 1, 'core_number' => 1]);

    expect(fn () => $database->table('network_map_core_ends')->insert(['connection_id' => 1, 'place_id' => 1, 'cable_id' => 1, 'core_number' => 1]))
        ->toThrow(QueryException::class);
});

/* What is left when ISPGrid no longer knows that the add-on ran: an older backup was restored, or "addon remove --delete-data". */
$installAgain = function (Capsule $database, string $photos = ''): void {
    $folder = $photos ?: sys_get_temp_dir().'/network-maps-none-'.bin2hex(random_bytes(6));
    $disk = (new FilesystemManager(new Application))->build(['driver' => 'local', 'root' => $folder]);
    $database->getContainer()->instance('filesystem', new class($disk)
    {
        public function __construct(private readonly object $disk) {}

        public function disk(string $name): object
        {
            return $name === 'addons' ? $this->disk : throw new RuntimeException("Wrong disk $name");
        }
    });
    foreach (mapMigrations() as $file) {
        (require $file)->up();
    }
};

it('keeps a map that is there when it is installed again', function () use ($installAgain) {
    $database = mapDatabase();
    fillFromFixture($database);
    $rows = fn (): array => collect(['networks', 'places', 'cables', 'waypoints', 'connections', 'core_ends', 'devices'])
        ->mapWithKeys(fn (string $table): array => [$table => $database->table("network_map_$table")->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])->all();
    $before = $rows();
    expect($before['places'])->not->toBe([])->and($before['cables'])->not->toBe([])->and($before['core_ends'])->not->toBe([]);

    $installAgain($database);

    expect($rows())->toBe($before);
});

it('keeps a map of any age and brings it up to date', function (int $steps) use ($installAgain) {
    $database = mapDatabase($steps);
    $database->table('accounts')->insert(['id' => 1]);
    $database->table('network_map_places')->insert(['id' => 7, 'kind' => 'customer', 'name' => 'Demo', 'latitude' => 25, 'longitude' => 81, 'account_id' => 1] + ($steps > 1 ? ['network_id' => 1] : []));

    $installAgain($database);

    $place = $database->table('network_map_places')->sole();
    expect([(int) $place->id, (int) $place->account_id, (int) $place->network_id, $place->flat])->toBe([7, 1, 1, null])
        ->and($database->table('network_map_networks')->pluck('name')->all())->toBe(['Main network'])
        ->and($database->schema()->hasColumns('network_map_cables', ['notes', 'underground']))->toBeTrue()
        ->and($database->schema()->hasColumn('network_map_cables', 'pon_cores'))->toBeFalse()
        ->and($database->schema()->hasTable('network_map_photos'))->toBeTrue();
})->with([1, 2, 3, 4, 5]);

it('keeps the names of networks without anything in them', function () use ($installAgain) {
    $database = mapDatabase();
    $database->table('network_map_networks')->where('id', 1)->update(['name' => 'North']);

    $installAgain($database);

    expect($database->table('network_map_networks')->pluck('name')->all())->toBe(['North']);
});

it('starts fresh over empty tables, also when some are missing', function () use ($installAgain) {
    $database = mapDatabase();
    $database->schema()->drop('network_map_core_ends');

    $installAgain($database);

    expect($database->table('network_map_networks')->pluck('name')->all())->toBe(['Main network'])
        ->and($database->schema()->hasColumn('network_map_core_ends', 'splitter_id'))->toBeTrue();
});

it('lets go of customers and staff that the restored backup does not have', function () use ($installAgain) {
    // Their numbers are given out again, and the map must not show a new customer in the place of an old one.
    $database = mapDatabase();
    $database->table('accounts')->insert([['id' => 1], ['id' => 2]]);
    $database->table('users')->insert([['id' => 1], ['id' => 2]]);
    mkdir(($folder = sys_get_temp_dir().'/network-maps-test-'.bin2hex(random_bytes(6))).'/network-maps/photos', recursive: true);
    foreach ([1, 2] as $id) {
        $database->table('network_map_places')->insert(['id' => $id, 'network_id' => 1, 'kind' => 'customer', 'name' => "Demo $id", 'latitude' => 25, 'longitude' => 81, 'account_id' => $id]);
        $database->table('network_map_photos')->insert(['id' => $id, 'place_id' => $id, 'path' => "network-maps/photos/$id.jpg", 'added_by' => $id]);
    }
    $database->schema()->withoutForeignKeyConstraints(function () use ($database): void {
        $database->table('accounts')->where('id', 2)->delete();
        $database->table('users')->where('id', 2)->delete();
        // Without the rules of the database, as a restored backup leaves it.
        $database->table('network_map_places')->where('id', 2)->update(['account_id' => 2]);
        $database->table('network_map_photos')->where('id', 2)->update(['added_by' => 2]);
    });

    $installAgain($database, $folder);
    (new Filesystem)->deleteDirectory($folder);

    expect($database->table('network_map_places')->orderBy('id')->pluck('account_id')->all())->toBe([1, null])
        ->and($database->table('network_map_photos')->orderBy('id')->pluck('added_by')->all())->toBe([1, null]);
});

it('forgets the photos when ISPGrid deleted their files', function () use ($installAgain) {
    $database = mapDatabase();
    fillFromFixture($database);
    $database->table('network_map_photos')->insert(['place_id' => 1, 'path' => 'network-maps/photos/gone.jpg']);

    $installAgain($database);

    expect($database->table('network_map_photos')->count())->toBe(0)->and($database->table('network_map_places')->count())->toBeGreaterThan(0);
});
