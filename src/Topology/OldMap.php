<?php

namespace Ispgrid\NetworkMaps\Topology;

use App\Models\AppSetting;
use Closure;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Up to v0.1.1 the map was in ISPGrid's own database. An update copies it to the database of the add-on once, and
 * leaves the old tables as a backup until "network-maps:delete-old-copy" or "network-maps:erase".
 */
final class OldMap
{
    /** What another table points at comes first. */
    private const TABLES = ['networks', 'places', 'cables', 'waypoints', 'connections', 'devices', 'core_ends', 'photos'];

    /** Outlives the add-on's database, so an old copy does not come back after "addon remove --delete-data". */
    private const MOVED = 'network-maps.moved';

    private const AT_ONCE = 500;

    public function __construct(private readonly Connection $core, private readonly Connection $map) {}

    public function exists(): bool
    {
        return $this->core->getSchemaBuilder()->hasTable('network_map_places');
    }

    public function moved(): bool
    {
        return AppSetting::valueOf(self::MOVED) !== null;
    }

    /**
     * Copies everything, or nothing. A map that is already in the new database is newer and stays.
     *
     * @param  Closure(): bool  $hasFiles  whether the files of the photos are still there
     */
    public function move(Closure $hasFiles): void
    {
        if (! $this->exists() || $this->moved()) {
            return;
        }
        if (self::hasAMap($this->core) && ! self::hasAMap($this->map)) {
            if (! $this->core->getSchemaBuilder()->hasTable('network_map_photos') || ! $this->core->getSchemaBuilder()->hasColumn('network_map_places', 'flat')) {
                throw new RuntimeException('This map is from before v0.1.0. Update Network Maps to v0.1.1 first.');
            }
            $tables = $hasFiles() ? self::TABLES : array_diff(self::TABLES, ['photos']);
            $this->map->transaction(function () use ($tables): void {
                $this->map->table('network_map_networks')->delete();
                foreach ($tables as $table) {
                    $this->copy("network_map_$table");
                }
                // A later table can change an earlier one only by mistake, so all are compared at the end.
                foreach ($tables as $table) {
                    if (! $this->same("network_map_$table")) {
                        throw new RuntimeException("The copy of the map is not the same as the old one ($table). Nothing was changed.");
                    }
                }
            });
        }
        AppSetting::put(self::MOVED, date('Y-m-d H:i:s'));
    }

    public function delete(): void
    {
        if (! $this->moved()) {
            throw new RuntimeException('The map has not moved to its own database yet.');
        }
        foreach (array_reverse(self::TABLES) as $table) {
            $this->core->getSchemaBuilder()->dropIfExists("network_map_$table");
        }
    }

    private static function hasAMap(Connection $database): bool
    {
        foreach (['places', 'cables'] as $table) {
            if ($database->getSchemaBuilder()->hasTable("network_map_$table") && $database->table("network_map_$table")->exists()) {
                return true;
            }
        }

        return $database->getSchemaBuilder()->hasTable('network_map_networks')
            && $database->table('network_map_networks')->where('name', '!=', 'Main network')->exists();
    }

    private function copy(string $table): void
    {
        $mounted = [];
        $this->core->table($table)->chunkById(self::AT_ONCE, function ($rows) use ($table, &$mounted): void {
            $this->map->table($table)->insert($rows->map(function (object $row) use (&$mounted): array {
                // What it is mounted on may come later.
                if (($row->mounted_on_id ?? null) !== null) {
                    $mounted[$row->mounted_on_id][] = $row->id;
                    $row->mounted_on_id = null;
                }

                return (array) $row;
            })->all());
        });
        foreach ($mounted as $on => $ids) {
            foreach (array_chunk($ids, self::AT_ONCE) as $some) {
                $this->map->table($table)->whereIn('id', $some)->update(['mounted_on_id' => $on]);
            }
        }
    }

    private function same(string $table): bool
    {
        if ($this->core->table($table)->count() !== $this->map->table($table)->count()) {
            return false;
        }

        return $this->core->table($table)->chunkById(self::AT_ONCE, function ($rows) use ($table): bool {
            $copies = $this->map->table($table)->whereIn('id', $rows->pluck('id')->all())->get()->keyBy('id');

            return $rows->every(function (object $row) use ($copies): bool {
                $old = (array) $row;
                $new = (array) $copies->get($row->id);
                ksort($old);
                ksort($new);

                return $old === $new;
            });
        });
    }
}
