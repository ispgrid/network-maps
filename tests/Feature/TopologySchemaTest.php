<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;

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

it('installs again after ISPGrid removed the add-on with its data', function () {
    // "ispgrid addon remove --delete-data" forgets the migrations and deletes the photos, but it cannot drop tables.
    $database = mapDatabase();
    fillFromFixture($database);
    $database->table('network_map_photos')->insert(['place_id' => 1, 'path' => 'network-maps/photos/gone.jpg', 'created_at' => '2026-12-29 10:00:00']);
    foreach (mapMigrations() as $file) {
        (require $file)->up();
    }

    expect($database->table('network_map_networks')->pluck('name')->all())->toBe(['Main network']);
    foreach (['places', 'cables', 'waypoints', 'connections', 'core_ends', 'devices', 'photos'] as $table) {
        expect($database->table("network_map_$table")->count())->toBe(0);
    }
});
