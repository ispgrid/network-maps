<?php

namespace Ispgrid\NetworkMaps\Topology;

use InvalidArgumentException;

/** What every change inside a place has in common: the place is locked, must be as the person saw it, and moves on by one. */
trait ChangesPlaces
{
    private function lockPlace(int $id, int $revision): object
    {
        $place = $this->database->table('network_map_places')->where('id', $id)->lockForUpdate()->first();
        if (! $place) {
            throw new InvalidArgumentException('This map item no longer exists.');
        }
        if ((int) $place->revision !== $revision) {
            throw new StaleTopology;
        }

        return $place;
    }

    private function advance(int $placeId): void
    {
        $this->database->table('network_map_places')->where('id', $placeId)->increment('revision');
    }

    /** @return list<array{a: Socket, b: Socket, connection: int, end: ?int, place: int}> */
    private function jointsAt(int $placeId): array
    {
        $rows = fn (string $table): array => $this->database->table($table)->where('place_id', $placeId)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();

        return Socket::joints($rows('network_map_connections'), $rows('network_map_core_ends'));
    }
}
