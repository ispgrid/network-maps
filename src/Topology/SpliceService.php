<?php

namespace Ispgrid\NetworkMaps\Topology;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final class SpliceService
{
    public function __construct(private readonly ConnectionInterface $database) {}

    public function splice(int $placeId, int $cableA, int $coreA, int $cableB, int $coreB, int $revision): void
    {
        $this->database->transaction(function () use ($placeId, $cableA, $coreA, $cableB, $coreB, $revision): void {
            [$a, $b] = $this->lockInputs($placeId, $cableA, $cableB, $revision);
            if ($coreA < 1 || $coreA > $a->cores || $coreB < 1 || $coreB > $b->cores) {
                throw new InvalidArgumentException('Choose a valid core on each fibre.');
            }
            if ($this->occupied($placeId, $cableA, $coreA) || $this->occupied($placeId, $cableB, $coreB)) {
                throw new InvalidArgumentException('A selected core is already connected here.');
            }
            $this->insertSplice($placeId, $cableA, $coreA, $cableB, $coreB);
            $this->advanceRevision($placeId);
        });
    }

    /** @return array{added: int, skipped: int} */
    public function matching(int $placeId, int $cableA, int $cableB, int $revision): array
    {
        return $this->database->transaction(function () use ($placeId, $cableA, $cableB, $revision): array {
            [$a, $b] = $this->lockInputs($placeId, $cableA, $cableB, $revision);
            $added = 0;
            $skipped = 0;
            for ($core = 1; $core <= min($a->cores, $b->cores); $core++) {
                if ($this->occupied($placeId, $cableA, $core) || $this->occupied($placeId, $cableB, $core)) {
                    $skipped++;

                    continue;
                }
                $this->insertSplice($placeId, $cableA, $core, $cableB, $core);
                $added++;
            }
            if ($added > 0) {
                $this->advanceRevision($placeId);
            }

            return ['added' => $added, 'skipped' => $skipped];
        });
    }

    public function remove(int $placeId, int $connectionId, int $revision): void
    {
        $this->database->transaction(function () use ($placeId, $connectionId, $revision): void {
            $place = $this->database->table('network_map_places')->where('id', $placeId)->lockForUpdate()->first();
            if (! $place || $place->kind !== 'closure') {
                throw new InvalidArgumentException('Choose a valid closure.');
            }
            if ((int) $place->revision !== $revision) {
                throw new StaleTopology;
            }
            $connection = $this->database->table('network_map_connections')->where('id', $connectionId)
                ->where('place_id', $placeId)->where('kind', 'splice')->lockForUpdate()->first();
            if (! $connection) {
                throw new InvalidArgumentException('This splice no longer exists.');
            }
            $this->database->table('network_map_connections')->where('id', $connectionId)->delete();
            $this->advanceRevision($placeId);
        });
    }

    /** @return array{object, object} */
    private function lockInputs(int $placeId, int $cableA, int $cableB, int $revision): array
    {
        $place = $this->database->table('network_map_places')->where('id', $placeId)->lockForUpdate()->first();
        if (! $place || $place->kind !== 'closure' || $cableA === $cableB) {
            throw new InvalidArgumentException('Choose two different fibres at a closure.');
        }
        if ((int) $place->revision !== $revision) {
            throw new StaleTopology;
        }
        $cables = $this->database->table('network_map_cables')->whereIn('id', [$cableA, $cableB])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $a = $cables->get($cableA);
        $b = $cables->get($cableB);
        if (! $a || ! $b || ! in_array($placeId, [(int) $a->from_place_id, (int) $a->to_place_id], true) || ! in_array($placeId, [(int) $b->from_place_id, (int) $b->to_place_id], true)) {
            throw new InvalidArgumentException('Both fibres must end at this closure.');
        }

        return [$a, $b];
    }

    private function occupied(int $placeId, int $cableId, int $core): bool
    {
        return $this->database->table('network_map_core_ends')->where('place_id', $placeId)
            ->where('cable_id', $cableId)->where('core_number', $core)->exists();
    }

    private function insertSplice(int $placeId, int $cableA, int $coreA, int $cableB, int $coreB): void
    {
        $connectionId = $this->database->table('network_map_connections')->insertGetId(['place_id' => $placeId, 'kind' => 'splice']);
        foreach ([[$cableA, $coreA], [$cableB, $coreB]] as [$cable, $core]) {
            $this->database->table('network_map_core_ends')->insert([
                'connection_id' => $connectionId, 'place_id' => $placeId, 'cable_id' => $cable, 'core_number' => $core,
            ]);
        }
    }

    private function advanceRevision(int $placeId): void
    {
        $this->database->table('network_map_places')->where('id', $placeId)->increment('revision');
    }
}
