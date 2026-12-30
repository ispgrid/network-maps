<?php

namespace Ispgrid\NetworkMaps\Topology;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\ConnectionInterface;

/** Deletes the whole map with its notes and photos. Customers themselves stay as they are. */
final class MapEraser
{
    /** What holds on to another table comes first. */
    private const TABLES = ['photos', 'core_ends', 'devices', 'connections', 'waypoints', 'cables', 'places', 'networks'];

    public function __construct(private readonly ConnectionInterface $database, private readonly Filesystem $files, private readonly OldMap $old) {}

    /** @return array{places: int, cables: int, photos: int} */
    public function counts(): array
    {
        $count = fn (string $table): int => $this->database->table("network_map_$table")->count();

        return ['places' => $count('places'), 'cables' => $count('cables'), 'photos' => $count('photos')];
    }

    public function erase(): void
    {
        $this->database->transaction(function (): void {
            $this->database->table('network_map_places')->update(['mounted_on_id' => null]);
            foreach (self::TABLES as $table) {
                $this->database->table("network_map_$table")->delete();
            }
            $now = date('Y-m-d H:i:s');
            $this->database->table('network_map_networks')->insert(['name' => 'Main network', 'created_at' => $now, 'updated_at' => $now]);
        });
        $this->files->deleteDirectory('network-maps');
        if ($this->old->exists()) {
            $this->old->delete();
        }
    }
}
