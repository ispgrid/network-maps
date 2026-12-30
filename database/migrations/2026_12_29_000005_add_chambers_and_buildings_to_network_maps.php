<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Already there in a map that was kept, see the first migration.
        if (Schema::hasColumn('network_map_places', 'flat')) {
            return;
        }

        Schema::table('network_map_cables', function (Blueprint $table): void {
            $table->boolean('underground')->default(false);
        });
        Schema::table('network_map_places', function (Blueprint $table): void {
            $table->smallInteger('floor')->nullable();
            $table->string('flat', 20)->nullable();
            $table->unique(['mounted_on_id', 'flat']);
        });
    }

    public function down(): void
    {
        // MySQL may have dropped the index of the foreign key, because the one below serves it too. Then it needs one again first.
        $own = 'network_map_places_mounted_on_id_foreign';
        if (! Schema::hasIndex('network_map_places', $own)) {
            Schema::table('network_map_places', fn (Blueprint $table) => $table->index('mounted_on_id', $own));
        }
        Schema::table('network_map_places', function (Blueprint $table): void {
            $table->dropUnique(['mounted_on_id', 'flat']);
        });
        Schema::table('network_map_places', function (Blueprint $table): void {
            $table->dropColumn(['floor', 'flat']);
        });
        Schema::table('network_map_cables', function (Blueprint $table): void {
            $table->dropColumn('underground');
        });
    }
};
