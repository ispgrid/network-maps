<?php

namespace Ispgrid\NetworkMaps\Topology;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final class SplitterService
{
    public function __construct(private readonly ConnectionInterface $database) {}

    public function create(int $placeId, int $ratio, int $revision): int
    {
        return $this->database->transaction(function () use ($placeId, $ratio, $revision): int {
            $place = $this->lockPlace($placeId, $revision);
            if (! in_array($ratio, [2, 4, 8, 16, 32, 64], true)) {
                throw new InvalidArgumentException('Choose a supported splitter ratio.');
            }
            if ($place->kind === 'splitter' && $this->database->table('network_map_connections')->where('place_id', $placeId)->where('kind', 'splitter')->exists()) {
                throw new InvalidArgumentException('This splitter box already has a splitter.');
            }
            $id = (int) $this->database->table('network_map_connections')->insertGetId(['place_id' => $placeId, 'kind' => 'splitter', 'ratio' => $ratio]);
            $this->advance($placeId);

            return $id;
        });
    }

    public function assign(int $placeId, int $splitterId, string $role, ?int $port, int $cableId, int $core, int $revision): void
    {
        $this->database->transaction(function () use ($placeId, $splitterId, $role, $port, $cableId, $core, $revision): void {
            $place = $this->lockPlace($placeId, $revision);
            $splitter = $this->database->table('network_map_connections')->where('id', $splitterId)->where('place_id', $placeId)->where('kind', 'splitter')->lockForUpdate()->first();
            $cable = $this->database->table('network_map_cables')->where('id', $cableId)->lockForUpdate()->first();
            if (! $splitter || ! $cable || ! in_array($placeId, [(int) $cable->from_place_id, (int) $cable->to_place_id], true) || $core < 1 || $core > (int) $cable->cores) {
                throw new InvalidArgumentException('Choose a valid fibre and core at this location.');
            }
            if (($role !== 'input' && $role !== 'output') || ($role === 'input' && $port !== null) || ($role === 'output' && ($port === null || $port < 1 || $port > (int) $splitter->ratio))) {
                throw new InvalidArgumentException('Choose a valid splitter input or output port.');
            }
            $slot = $this->database->table('network_map_core_ends')->where('connection_id', $splitterId)->where('role', $role);
            if ($role === 'output') {
                $slot->where('port_number', $port);
            }
            if ($slot->exists() || $this->database->table('network_map_core_ends')->where('place_id', $placeId)->where('cable_id', $cableId)->where('core_number', $core)->exists()) {
                throw new InvalidArgumentException('That port or core is already connected.');
            }
            if ($place->kind === 'splitter' && $role === 'output') {
                if ($cable->kind !== 'drop' || ($cable->port !== null && (int) $cable->port !== $port)) {
                    throw new InvalidArgumentException('Choose a customer drop available for this port.');
                }
                $occupied = $this->database->table('network_map_cables')->where('id', '!=', $cableId)->where('port', $port)
                    ->where(fn ($query) => $query->where('from_place_id', $placeId)->orWhere('to_place_id', $placeId))->exists();
                if ($occupied) {
                    throw new InvalidArgumentException('That splitter port is already assigned.');
                }
                $this->database->table('network_map_cables')->where('id', $cableId)->update([
                    'port' => $port, 'customer_core' => $core, 'revision' => (int) $cable->revision + 1,
                ]);
            }
            $this->database->table('network_map_core_ends')->insert([
                'connection_id' => $splitterId, 'place_id' => $placeId, 'cable_id' => $cableId,
                'core_number' => $core, 'role' => $role, 'port_number' => $port,
            ]);
            $this->advance($placeId);
        });
    }

    public function removeAssignment(int $placeId, int $splitterId, int $endId, int $revision): void
    {
        $this->database->transaction(function () use ($placeId, $splitterId, $endId, $revision): void {
            $place = $this->lockPlace($placeId, $revision);
            $splitter = $this->database->table('network_map_connections')->where('id', $splitterId)
                ->where('place_id', $placeId)->where('kind', 'splitter')->lockForUpdate()->first();
            $end = $this->database->table('network_map_core_ends')->where('id', $endId)
                ->where('connection_id', $splitterId)->where('place_id', $placeId)->lockForUpdate()->first();
            if (! $splitter || ! $end) {
                throw new InvalidArgumentException('This splitter connection no longer exists.');
            }
            if ($place->kind === 'splitter' && $end->role === 'output') {
                $cable = $this->database->table('network_map_cables')->where('id', $end->cable_id)->lockForUpdate()->first();
                if ($cable && (int) $cable->port === (int) $end->port_number) {
                    $this->database->table('network_map_cables')->where('id', $end->cable_id)->update([
                        'port' => null, 'revision' => (int) $cable->revision + 1,
                    ]);
                }
            }
            $this->database->table('network_map_core_ends')->where('id', $endId)->delete();
            $this->advance($placeId);
        });
    }

    public function swapPorts(int $placeId, int $splitterId, int $firstCableId, int $secondCableId, int $revision): void
    {
        $this->database->transaction(function () use ($placeId, $splitterId, $firstCableId, $secondCableId, $revision): void {
            $place = $this->lockPlace($placeId, $revision);
            if ($place->kind !== 'splitter' || $firstCableId === $secondCableId) {
                throw new InvalidArgumentException('Choose two customer drops at the same splitter box.');
            }
            $splitter = $this->database->table('network_map_connections')->where('id', $splitterId)->where('place_id', $placeId)->where('kind', 'splitter')->lockForUpdate()->first();
            $cables = $this->database->table('network_map_cables')->whereIn('id', [$firstCableId, $secondCableId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $first = $cables->get($firstCableId);
            $second = $cables->get($secondCableId);
            $ends = $this->database->table('network_map_core_ends')->where('connection_id', $splitterId)->where('place_id', $placeId)
                ->where('role', 'output')->whereIn('cable_id', [$firstCableId, $secondCableId])->lockForUpdate()->get()->keyBy('cable_id');
            $firstEnd = $ends->get($firstCableId);
            $secondEnd = $ends->get($secondCableId);
            if (! $splitter || ! $first || ! $second || ! $firstEnd || ! $secondEnd || $first->kind !== 'drop' || $second->kind !== 'drop'
                || ! $firstEnd->port_number || ! $secondEnd->port_number || (int) $first->port !== (int) $firstEnd->port_number || (int) $second->port !== (int) $secondEnd->port_number) {
                throw new InvalidArgumentException('Both customer drops need valid assigned ports on this splitter.');
            }
            $this->database->table('network_map_core_ends')->whereIn('id', [$firstEnd->id, $secondEnd->id])->update(['port_number' => null]);
            $this->database->table('network_map_core_ends')->where('id', $firstEnd->id)->update(['port_number' => $secondEnd->port_number]);
            $this->database->table('network_map_core_ends')->where('id', $secondEnd->id)->update(['port_number' => $firstEnd->port_number]);
            $this->database->table('network_map_cables')->where('id', $firstCableId)->update(['port' => $secondEnd->port_number, 'revision' => (int) $first->revision + 1]);
            $this->database->table('network_map_cables')->where('id', $secondCableId)->update(['port' => $firstEnd->port_number, 'revision' => (int) $second->revision + 1]);
            $this->advance($placeId);
        });
    }

    private function lockPlace(int $id, int $revision): object
    {
        $place = $this->database->table('network_map_places')->where('id', $id)->lockForUpdate()->first();
        if (! $place || ! in_array($place->kind, ['closure', 'splitter'], true)) {
            throw new InvalidArgumentException('Choose a closure or splitter box.');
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
}
