<?php

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;

/**
 * The two databases of a server: the one of ISPGrid, with its customers, and the one of the map. Tables are looked up
 * where they belong, so a test says "accounts" or "network_map_places" and nothing more.
 */
final class MapDatabases extends Capsule
{
    public static function table($table, $as = null, $connection = null)
    {
        return self::$instance->getConnection($connection ?? (str_starts_with($table, 'network_map_') ? 'network_maps' : 'default'))->table($table, $as);
    }

    public static function schema($connection = null)
    {
        return self::$instance->getConnection($connection)->getSchemaBuilder();
    }

    /** The database of the map, unless another one is asked for. */
    public function getConnection($name = null)
    {
        return parent::getConnection($name ?? 'network_maps');
    }
}

/**
 * An empty map in memory, next to an ISPGrid without customers. They cannot see each other's tables, like on a server
 * where the map code reads customers in the wrong way.
 */
function mapDatabase(bool $installed = true): MapDatabases
{
    $database = new MapDatabases;
    foreach (['default', 'network_maps'] as $name) {
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true], $name);
    }
    $database->setAsGlobal();
    $database->bootEloquent();
    $database->getContainer()->instance('db.schema', $database->schema('default'));
    $database->getContainer()->instance('db', $database->getDatabaseManager());
    $database->getContainer()->instance('translator', new Translator(new ArrayLoader, 'en'));
    Container::setInstance($database->getContainer());
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($database->getContainer());
    $core = $database->schema('default');
    $core->create('accounts', function (Blueprint $table): void {
        $table->id();
        $table->string('fullname')->nullable();
        $table->string('username')->nullable();
        $table->unsignedInteger('status_id')->default(1);
        $table->dateTime('expiry')->nullable();
        $table->string('password')->nullable();
        $table->softDeletes();
    });
    $core->create('users', function (Blueprint $table): void {
        $table->id();
        $table->softDeletes();
    });
    $core->create('app_settings', function (Blueprint $table): void {
        $table->id();
        $table->string('key')->unique();
        $table->text('value')->nullable();
        $table->timestamps();
    });
    if ($installed) {
        installMap();
    }

    return $database;
}

/** What an install or an update of the add-on runs. The permissions have a test of their own. */
function installMap(): void
{
    (require __DIR__.'/../database/migrations/2026_12_30_000001_create_network_maps_database.php')->up();
}

/** The tables of v0.1.1, which were in ISPGrid's own database, made by the migrations of that version. */
function installOldMap(): void
{
    Facade::getFacadeApplication()->instance('db.schema', MapDatabases::schema('default'));
    foreach (glob(__DIR__.'/fixtures/v0.1.1/*.php') as $file) {
        (require $file)->up();
    }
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

/** The map of tests/fixtures/joins.json, which the browser rules are tested with too. */
function fillFromFixture(Capsule $database): array
{
    $fixture = json_decode(file_get_contents(__DIR__.'/fixtures/joins.json'), true, flags: JSON_THROW_ON_ERROR);
    $database->table('accounts')->insert(['id' => 1, 'fullname' => 'Demo Asha', 'username' => 'demo.asha']);
    $database->table('accounts')->insert(['id' => 2, 'fullname' => 'Demo Qasim', 'username' => 'demo.qasim']);
    foreach (['places', 'cables', 'devices', 'connections', 'core_ends'] as $table) {
        foreach ($fixture['graph'][$table] as $row) {
            $database->table("network_map_{$table}")->insert($row);
        }
    }

    return $fixture;
}
