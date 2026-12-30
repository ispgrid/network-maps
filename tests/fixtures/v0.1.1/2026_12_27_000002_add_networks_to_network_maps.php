<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Already there in a map that was kept, see the first migration.
        if (Schema::hasColumn('network_map_places', 'network_id')) {
            return;
        }

        Schema::create('network_map_networks', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamps();
        });

        $now = date('Y-m-d H:i:s');
        $main = DB::table('network_map_networks')->insertGetId(['name' => 'Main network', 'created_at' => $now, 'updated_at' => $now]);

        Schema::table('network_map_places', function (Blueprint $table): void {
            $table->foreignId('network_id')->nullable()->after('id')->constrained('network_map_networks')->restrictOnDelete();
        });
        DB::table('network_map_places')->update(['network_id' => $main]);
        Schema::table('network_map_places', function (Blueprint $table): void {
            $table->unsignedBigInteger('network_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('network_map_places', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('network_id');
        });
        Schema::dropIfExists('network_map_networks');
    }
};
