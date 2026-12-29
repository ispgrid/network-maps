<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;

/** An empty map in memory, with the first $steps migrations that create tables applied. */
function mapDatabase(int $steps = PHP_INT_MAX): Capsule
{
    $database = new Capsule;
    $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
    $database->setAsGlobal();
    $database->bootEloquent();
    $database->getContainer()->instance('db.schema', $database->schema());
    $database->getContainer()->instance('db', $database->getDatabaseManager());
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($database->getContainer());
    $database->schema()->create('accounts', function (Blueprint $table): void {
        $table->id();
        $table->string('fullname')->nullable();
        $table->string('username')->nullable();
        $table->unsignedInteger('status_id')->default(1);
        $table->dateTime('expiry')->nullable();
        $table->string('password')->nullable();
        $table->softDeletes();
    });
    foreach (array_slice(mapMigrations(), 0, $steps) as $file) {
        (require $file)->up();
    }

    return $database;
}

/** @return list<string> the migrations that create or change map tables, in order */
function mapMigrations(): array
{
    $files = glob(__DIR__.'/../database/migrations/*.php');
    sort($files);

    return array_values(array_filter($files, fn (string $file): bool => ! str_contains($file, 'add_network_map_permissions')));
}

/**
 * Every joint on the map in the short form the page uses, such as "c1.3 d1.pon.12".
 *
 * @return list<string>
 */
function mapJoints(Capsule $database): array
{
    $joints = [];
    foreach ($database->table('network_map_connections')->orderBy('id')->get() as $connection) {
        $ends = $database->table('network_map_core_ends')->where('connection_id', $connection->id)->orderBy('id')->get()
            ->map(fn (object $end): string => match (true) {
                $end->cable_id !== null => "c{$end->cable_id}.{$end->core_number}",
                $end->device_id !== null => "d{$end->device_id}.{$end->socket}".($end->socket_number ? ".{$end->socket_number}" : ''),
                default => "s{$end->splitter_id}.in",
            });
        if ($connection->kind !== 'splitter') {
            $joints[] = $ends->sort()->implode(' ');

            continue;
        }
        foreach ($database->table('network_map_core_ends')->where('connection_id', $connection->id)->orderBy('id')->get() as $i => $end) {
            $joints[] = "{$ends[$i]} s{$connection->id}.".($end->role === 'input' ? 'in' : $end->port_number);
        }
    }
    sort($joints);

    return $joints;
}
