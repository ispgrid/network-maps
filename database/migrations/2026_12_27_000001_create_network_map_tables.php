<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        // ISPGrid can forget that this ran while the map is still there: after a restore of a backup from before the
        // add-on was installed, and after "addon remove --delete-data". A map with anything in it is always kept, and
        // the migrations after this one only add what it misses. "network-maps:erase" is the way to delete it.
        if ($this->holdsAMap()) {
            $this->letGoOfWhatIsMissing();

            return;
        }

        Schema::withoutForeignKeyConstraints(function (): void {
            foreach (['photos', 'core_ends', 'devices', 'connections', 'waypoints', 'cables', 'places', 'networks'] as $table) {
                Schema::dropIfExists("network_map_$table");
            }
        });

        Schema::create('network_map_places', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 20);
            $table->string('name', 120);
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->foreignId('account_id')->nullable()->unique()->constrained('accounts')->nullOnDelete();
            $table->foreignId('mounted_on_id')->nullable()->constrained('network_map_places')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->json('attributes')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamps();
            $table->index(['kind', 'name']);
        });

        Schema::create('network_map_cables', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->default('');
            $table->string('kind', 20);
            $table->foreignId('from_place_id')->constrained('network_map_places')->restrictOnDelete();
            $table->foreignId('to_place_id')->constrained('network_map_places')->restrictOnDelete();
            $table->unsignedSmallInteger('cores');
            $table->unsignedSmallInteger('customer_core')->default(1);
            $table->decimal('slack_metres', 10, 2)->default(0);
            $table->decimal('loop_from_metres', 10, 2)->default(0);
            $table->decimal('loop_to_metres', 10, 2)->default(0);
            $table->unsignedSmallInteger('port')->nullable();
            $table->json('pon_cores')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamps();
        });

        Schema::create('network_map_waypoints', function (Blueprint $table): void {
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

        Schema::create('network_map_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('place_id')->constrained('network_map_places')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->unsignedSmallInteger('ratio')->nullable();
            $table->unsignedSmallInteger('port_number')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamps();
        });

        Schema::create('network_map_core_ends', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('connection_id')->constrained('network_map_connections')->cascadeOnDelete();
            $table->foreignId('place_id')->constrained('network_map_places')->cascadeOnDelete();
            $table->foreignId('cable_id')->constrained('network_map_cables')->cascadeOnDelete();
            $table->unsignedSmallInteger('core_number');
            $table->string('role', 12)->nullable();
            $table->unsignedSmallInteger('port_number')->nullable();
            $table->unique(['place_id', 'cable_id', 'core_number']);
            $table->unique(['connection_id', 'port_number']);
        });
    }

    private function holdsAMap(): bool
    {
        foreach (['places', 'cables'] as $table) {
            if (Schema::hasTable("network_map_$table") && DB::table("network_map_$table")->exists()) {
                return true;
            }
        }

        return Schema::hasTable('network_map_networks') && DB::table('network_map_networks')->where('name', '!=', 'Main network')->exists();
    }

    /** A restored backup can be without newer customers and staff. Their numbers are used again, so the map must not hold on to them. */
    private function letGoOfWhatIsMissing(): void
    {
        DB::table('network_map_places')->whereNotNull('account_id')->whereNotIn('account_id', DB::table('accounts')->select('id'))->update(['account_id' => null]);
        if (! Schema::hasTable('network_map_photos')) {
            return;
        }
        DB::table('network_map_photos')->whereNotNull('added_by')->whereNotIn('added_by', DB::table('users')->select('id'))->update(['added_by' => null]);
        // "--delete-data" deletes the files.
        if (! Storage::disk('addons')->directoryExists('network-maps/photos')) {
            DB::table('network_map_photos')->delete();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('network_map_core_ends');
        Schema::dropIfExists('network_map_connections');
        Schema::dropIfExists('network_map_waypoints');
        Schema::dropIfExists('network_map_cables');
        Schema::dropIfExists('network_map_places');
    }
};
