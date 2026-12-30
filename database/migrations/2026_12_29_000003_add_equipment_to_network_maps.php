<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * POP equipment. A joint can now end at a core, at a port of an LIU, OLT or switch, or at the input of a splitter in
 * the same place. PON numbers and drop ports become joints, so nothing is recorded twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Already there in a map that was kept, see the first migration.
        if (! Schema::hasColumn('network_map_cables', 'pon_cores')) {
            return;
        }

        Schema::create('network_map_devices', function (Blueprint $table): void {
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

        Schema::table('network_map_core_ends', function (Blueprint $table): void {
            $table->unsignedBigInteger('cable_id')->nullable()->change();
            $table->unsignedSmallInteger('core_number')->nullable()->change();
        });
        Schema::table('network_map_core_ends', function (Blueprint $table): void {
            $table->foreignId('device_id')->nullable()->constrained('network_map_devices')->cascadeOnDelete();
            $table->string('socket', 8)->nullable();
            $table->unsignedSmallInteger('socket_number')->nullable();
            $table->foreignId('splitter_id')->nullable()->constrained('network_map_connections')->cascadeOnDelete();
            $table->unique(['device_id', 'socket', 'socket_number']);
            $table->unique('splitter_id');
        });

        $this->ponsToOlts();
        $this->portsToSplitters();

        Schema::table('network_map_cables', function (Blueprint $table): void {
            $table->dropColumn(['pon_cores', 'port']);
        });
    }

    public function down(): void
    {
        Schema::table('network_map_cables', function (Blueprint $table): void {
            $table->unsignedSmallInteger('port')->nullable();
            $table->json('pon_cores')->nullable();
        });

        $this->oltsToPons();
        $this->splittersToPorts();

        DB::table('network_map_connections')->where('kind', 'patch')->delete();
        DB::table('network_map_core_ends')->whereNull('cable_id')->delete();
        Schema::table('network_map_core_ends', function (Blueprint $table): void {
            $table->dropForeign(['device_id']);
            $table->dropForeign(['splitter_id']);
        });
        Schema::table('network_map_core_ends', function (Blueprint $table): void {
            $table->dropUnique(['device_id', 'socket', 'socket_number']);
            $table->dropUnique(['splitter_id']);
        });
        Schema::table('network_map_core_ends', function (Blueprint $table): void {
            $table->dropColumn(['device_id', 'socket', 'socket_number', 'splitter_id']);
        });
        Schema::table('network_map_core_ends', function (Blueprint $table): void {
            $table->unsignedBigInteger('cable_id')->nullable(false)->change();
            $table->unsignedSmallInteger('core_number')->nullable(false)->change();
        });
        Schema::dropIfExists('network_map_devices');
    }

    /** Each POP that has PON numbers gets one OLT, and each numbered core is joined to its PON. */
    private function ponsToOlts(): void
    {
        $kinds = DB::table('network_map_places')->pluck('kind', 'id');
        $byPop = [];
        foreach (DB::table('network_map_cables')->whereNotNull('pon_cores')->orderBy('id')->get() as $cable) {
            $pops = array_values(array_filter([$cable->from_place_id, $cable->to_place_id], fn ($id): bool => $kinds[$id] === 'pop'));
            if (count($pops) !== 1) {
                continue;
            }
            foreach (json_decode($cable->pon_cores, true) ?: [] as $pon => $core) {
                $byPop[$pops[0]][(int) $pon] ??= [(int) $cable->id, (int) $core];
            }
        }
        foreach ($byPop as $popId => $pons) {
            $highest = max(array_keys($pons));
            $olt = DB::table('network_map_devices')->insertGetId(['place_id' => $popId, 'kind' => 'olt', 'name' => 'OLT 1',
                'ports' => $highest <= 8 ? 8 : max(16, $highest), 'inputs' => 4] + $this->now());
            ksort($pons);
            $used = [];
            foreach ($pons as $pon => [$cable, $core]) {
                if (isset($used["$cable.$core"])) {
                    continue;
                }
                $used["$cable.$core"] = true;
                $joint = DB::table('network_map_connections')->insertGetId(['place_id' => $popId, 'kind' => 'patch'] + $this->now());
                DB::table('network_map_core_ends')->insert(['connection_id' => $joint, 'place_id' => $popId, 'cable_id' => $cable, 'core_number' => $core]);
                DB::table('network_map_core_ends')->insert(['connection_id' => $joint, 'place_id' => $popId, 'device_id' => $olt, 'socket' => 'pon', 'socket_number' => $pon]);
            }
        }
    }

    /** A drop that only had a port number written on it is joined to that port, when its box has one. */
    private function portsToSplitters(): void
    {
        foreach (DB::table('network_map_cables')->whereNotNull('port')->orderBy('id')->get() as $drop) {
            $box = DB::table('network_map_places')->whereIn('id', [$drop->from_place_id, $drop->to_place_id])->where('kind', 'splitter')->first();
            $splitter = $box ? DB::table('network_map_connections')->where('place_id', $box->id)->where('kind', 'splitter')->orderBy('id')->first() : null;
            if (! $splitter || $drop->port < 1 || $drop->port > $splitter->ratio) {
                continue;
            }
            $ends = DB::table('network_map_core_ends');
            if ((clone $ends)->where('connection_id', $splitter->id)->where('port_number', $drop->port)->exists()
                || (clone $ends)->where('place_id', $box->id)->where('cable_id', $drop->id)->exists()) {
                continue;
            }
            $ends->insert(['connection_id' => $splitter->id, 'place_id' => $box->id, 'cable_id' => $drop->id,
                'core_number' => $drop->customer_core, 'role' => 'output', 'port_number' => $drop->port]);
        }
    }

    /** PONs are numbered through all OLTs of a POP, because the old record had one row of PONs for each POP. */
    private function oltsToPons(): void
    {
        $ends = DB::table('network_map_core_ends')->orderBy('id')->get();
        $joints = $ends->groupBy('connection_id');
        $pons = [];
        foreach (DB::table('network_map_devices')->where('kind', 'olt')->orderBy('id')->get()->groupBy('place_id') as $olts) {
            $before = 0;
            foreach ($olts as $olt) {
                foreach ($ends->where('device_id', $olt->id)->where('socket', 'pon') as $pon) {
                    $other = $joints[$pon->connection_id]->firstWhere('id', '!=', $pon->id);
                    if ($other?->socket === 'front') {
                        $back = $ends->first(fn (object $end): bool => $end->device_id === $other->device_id && $end->socket === 'back' && $end->socket_number === $other->socket_number);
                        $other = $back ? $joints[$back->connection_id]->firstWhere('id', '!=', $back->id) : null;
                    }
                    if ($other?->cable_id) {
                        $pons[$other->cable_id][$before + $pon->socket_number] = (int) $other->core_number;
                    }
                }
                $before += $olt->ports;
            }
        }
        foreach ($pons as $cable => $cores) {
            DB::table('network_map_cables')->where('id', $cable)->update(['pon_cores' => json_encode((object) $cores)]);
        }
    }

    private function splittersToPorts(): void
    {
        $boxes = DB::table('network_map_places')->where('kind', 'splitter')->pluck('id');
        $drops = DB::table('network_map_cables')->where('kind', 'drop')->pluck('id');
        foreach (DB::table('network_map_core_ends')->where('role', 'output')->whereIn('place_id', $boxes)->whereIn('cable_id', $drops)->get() as $end) {
            DB::table('network_map_cables')->where('id', $end->cable_id)->update(['port' => $end->port_number]);
        }
    }

    /** @return array<string, string> */
    private function now(): array
    {
        return ['created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')];
    }
};
