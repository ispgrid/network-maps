<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Already there in a map that was kept, see the first migration.
        if (Schema::hasTable('network_map_photos')) {
            return;
        }

        Schema::table('network_map_cables', function (Blueprint $table): void {
            $table->text('notes')->nullable();
        });
        Schema::create('network_map_photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('place_id')->nullable()->constrained('network_map_places')->cascadeOnDelete();
            $table->foreignId('cable_id')->nullable()->constrained('network_map_cables')->cascadeOnDelete();
            $table->string('path');
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('network_map_photos');
        Schema::table('network_map_cables', function (Blueprint $table): void {
            $table->dropColumn('notes');
        });
    }
};
