<?php

namespace Ispgrid\NetworkMaps\Topology;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/** Splitters in a closure or splitter box. What is joined to them is JoinService's work. */
final class SplitterService
{
    use ChangesPlaces;

    public function __construct(private readonly ConnectionInterface $database) {}

    public function create(int $placeId, int $ratio, int $revision): int
    {
        return $this->database->transaction(function () use ($placeId, $ratio, $revision): int {
            if (! in_array($this->lockPlace($placeId, $revision)->kind, ['closure', 'splitter'], true)) {
                throw new InvalidArgumentException('Choose a closure or splitter box.');
            }
            if (! in_array($ratio, [2, 4, 8, 16, 32, 64], true)) {
                throw new InvalidArgumentException('Choose a supported splitter ratio.');
            }
            $now = date('Y-m-d H:i:s');
            $id = (int) $this->database->table('network_map_connections')->insertGetId(['place_id' => $placeId, 'kind' => 'splitter', 'ratio' => $ratio, 'created_at' => $now, 'updated_at' => $now]);
            $this->advance($placeId);

            return $id;
        });
    }

    public function remove(int $placeId, int $splitterId, int $revision): void
    {
        $this->database->transaction(function () use ($placeId, $splitterId, $revision): void {
            $this->lockPlace($placeId, $revision);
            $splitter = $this->database->table('network_map_connections')->where('id', $splitterId)->where('place_id', $placeId)->where('kind', 'splitter')->lockForUpdate();
            if (! $splitter->exists()) {
                throw new InvalidArgumentException('This splitter no longer exists.');
            }
            if ($this->database->table('network_map_core_ends')->where('connection_id', $splitterId)->orWhere('splitter_id', $splitterId)->exists()) {
                throw new InvalidArgumentException('Take its joints off first.');
            }
            $splitter->delete();
            $this->advance($placeId);
        });
    }
}
