<?php

use App\Models\Account;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Ispgrid\NetworkMaps\MapDatabase;
use Ispgrid\NetworkMaps\Topology\OldMap;

/**
 * The database of the map and its tables, made only when they are missing. A map of v0.1.1 or older, which was in
 * ISPGrid's own database, is copied into it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->createDatabase();
        $this->createTables();
        $map = MapDatabase::connection();
        // With v0.1.1, "addon remove --delete-data" deleted the files of the photos and left their records.
        (new OldMap(DB::connection(), $map))->move(hasFiles: fn (): bool => Storage::disk('addons')->directoryExists('network-maps/photos'));

        if ($map->table('network_map_networks')->doesntExist()) {
            $now = date('Y-m-d H:i:s');
            $map->table('network_map_networks')->insert(['name' => 'Main network', 'created_at' => $now, 'updated_at' => $now]);
        }

        // This runs again after a restore of an older backup of ISPGrid, which can be without newer customers and staff.
        // Their numbers are given out again, so the map must not hold on to them.
        $this->letGo($map, 'network_map_places', 'account_id', Account::query()->withTrashed());
        $this->letGo($map, 'network_map_photos', 'added_by', User::query()->withTrashed());
    }

    public function down(): void
    {
        // Nothing: a map is only deleted with "network-maps:erase", or with the add-on by "addon remove --delete-data".
    }

    private function createDatabase(): void
    {
        $map = MapDatabase::connection();
        if (! in_array($map->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $name = $map->getDatabaseName();
        if ($name === DB::connection()->getDatabaseName()) {
            throw new RuntimeException('Network Maps needs a database of its own. Check NETWORK_MAPS_DATABASE and DB_URL.');
        }
        DB::statement('CREATE DATABASE IF NOT EXISTS `'.str_replace('`', '``', $name).'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        DB::purge(MapDatabase::CONNECTION);
    }

    private function createTables(): void
    {
        $this->createMissing('networks', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamps();
        });

        // "account_id" is a customer in ISPGrid's database.
        $this->createMissing('places', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('network_id')->constrained('network_map_networks')->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('name', 120);
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->unsignedBigInteger('account_id')->nullable()->unique();
            $table->foreignId('mounted_on_id')->nullable()->constrained('network_map_places')->nullOnDelete();
            $table->smallInteger('floor')->nullable();
            $table->string('flat', 20)->nullable();
            $table->text('notes')->nullable();
            $table->json('attributes')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamps();
            $table->index(['kind', 'name']);
            $table->unique(['mounted_on_id', 'flat']);
        });

        $this->createMissing('cables', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->default('');
            $table->string('kind', 20);
            $table->foreignId('from_place_id')->constrained('network_map_places')->restrictOnDelete();
            $table->foreignId('to_place_id')->constrained('network_map_places')->restrictOnDelete();
            $table->unsignedSmallInteger('cores');
            $table->unsignedSmallInteger('customer_core')->default(1);
            $table->boolean('underground')->default(false);
            $table->decimal('slack_metres', 10, 2)->default(0);
            $table->decimal('loop_from_metres', 10, 2)->default(0);
            $table->decimal('loop_to_metres', 10, 2)->default(0);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamps();
        });

        $this->createMissing('waypoints', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cable_id')->constrained('network_map_cables')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->foreignId('pole_id')->nullable()->constrained('network_map_places')->restrictOnDelete();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('loop_metres', 10, 2)->default(0);
            $table->unique(['cable_id', 'position']);
            $table->unique(['cable_id', 'pole_id']);
        });

        $this->createMissing('connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('place_id')->constrained('network_map_places')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->unsignedSmallInteger('ratio')->nullable();
            $table->unsignedSmallInteger('port_number')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamps();
        });

        $this->createMissing('devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('place_id')->constrained('network_map_places')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('name', 120);
            $table->string('rack', 60)->nullable();
            $table->unsignedSmallInteger('ports');
            $table->unsignedSmallInteger('inputs')->default(0);
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->unique(['place_id', 'name']);
        });

        // A joint ends at a core, at a port of an LIU, OLT or switch, or at the input of a splitter in the same place.
        $this->createMissing('core_ends', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('connection_id')->constrained('network_map_connections')->cascadeOnDelete();
            $table->foreignId('place_id')->constrained('network_map_places')->cascadeOnDelete();
            $table->foreignId('cable_id')->nullable()->constrained('network_map_cables')->cascadeOnDelete();
            $table->unsignedSmallInteger('core_number')->nullable();
            $table->string('role', 12)->nullable();
            $table->unsignedSmallInteger('port_number')->nullable();
            $table->foreignId('device_id')->nullable()->constrained('network_map_devices')->cascadeOnDelete();
            $table->string('socket', 8)->nullable();
            $table->unsignedSmallInteger('socket_number')->nullable();
            $table->foreignId('splitter_id')->nullable()->constrained('network_map_connections')->cascadeOnDelete();
            $table->unique(['place_id', 'cable_id', 'core_number']);
            $table->unique(['connection_id', 'port_number']);
            $table->unique(['device_id', 'socket', 'socket_number']);
            $table->unique('splitter_id');
        });

        // "added_by" is a staff member in ISPGrid's database.
        $this->createMissing('photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('place_id')->nullable()->constrained('network_map_places')->cascadeOnDelete();
            $table->foreignId('cable_id')->nullable()->constrained('network_map_cables')->cascadeOnDelete();
            $table->string('path');
            $table->unsignedBigInteger('added_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    /** @param  Closure(Blueprint): void  $columns */
    private function createMissing(string $table, Closure $columns): void
    {
        $schema = MapDatabase::connection()->getSchemaBuilder();
        if (! $schema->hasTable("network_map_$table")) {
            $schema->create("network_map_$table", $columns);
        }
    }

    private function letGo(Connection $map, string $table, string $column, Builder $known): void
    {
        $map->table($table)->whereNotNull($column)->distinct()->pluck($column)->chunk(500)->each(function ($ids) use ($map, $table, $column, $known): void {
            $gone = $ids->diff((clone $known)->whereKey($ids->all())->toBase()->pluck('id'));
            if ($gone->isNotEmpty()) {
                $map->table($table)->whereIn($column, $gone->all())->update([$column => null]);
            }
        });
    }
};
