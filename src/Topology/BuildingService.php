<?php

namespace Ispgrid\NetworkMaps\Topology;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/** Apartment buildings: how big they are, and customers in their flats. */
final class BuildingService
{
    public const MOST_FLOORS = 60;

    public const MOST_FLATS = 20;

    /** A drop inside a building, in metres: what it needs on one floor, and for each floor up or down. */
    private const DROP = 6;

    private const EACH_FLOOR = 4;

    public function __construct(private readonly ConnectionInterface $database) {}

    /** @return array{floors: int, flats: int} */
    public static function size(mixed $floors, mixed $flats): array
    {
        $floors = filter_var($floors, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MOST_FLOORS]]);
        $flats = filter_var($flats, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MOST_FLATS]]);
        if ($floors === false || $flats === false) {
            throw new InvalidArgumentException('A building has 1 to 60 floors and 1 to 20 flats on each.');
        }

        return ['floors' => $floors, 'flats' => $flats];
    }

    /** @return array{floors: int, flats: int} */
    public static function sizeOf(object $building): array
    {
        return json_decode((string) $building->attributes, true);
    }

    /** Flat 203 is the third on floor 2. */
    public static function hasFlat(object $building, int $floor, string $flat): bool
    {
        ['floors' => $floors, 'flats' => $flats] = self::sizeOf($building);

        return $floor >= 1 && $floor <= $floors && in_array($flat, array_map(fn (int $number): string => sprintf('%d%02d', $floor, $number), range(1, $flats)), true);
    }

    public function resize(int $buildingId, int $floors, int $flats, int $revision): void
    {
        $size = self::size($floors, $flats);
        $this->database->transaction(function () use ($buildingId, $size, $revision): void {
            $building = $this->lockBuilding($buildingId, $revision);
            $building->attributes = json_encode($size);
            foreach ($this->database->table('network_map_places')->where('mounted_on_id', $buildingId)->orderBy('id')->get() as $inside) {
                if ($inside->flat !== null && ! self::hasFlat($building, (int) $inside->floor, $inside->flat)) {
                    throw new InvalidArgumentException("Flat {$inside->flat} is in use. Keep it in the building.");
                }
                if ((int) $inside->floor > $size['floors']) {
                    throw new InvalidArgumentException("{$inside->name} is on floor {$inside->floor}. Keep that floor.");
                }
            }
            $this->database->table('network_map_places')->where('id', $buildingId)->update([
                'attributes' => $building->attributes, 'revision' => $revision + 1, 'updated_at' => date('Y-m-d H:i:s'),
            ]);
        });
    }

    /**
     * Puts a customer in a flat, with a drop on the first free port in the building. All of it is saved, or nothing.
     *
     * @return array{place: int, cable: int, socket: string}
     */
    public function addCustomer(int $buildingId, int $floor, string $flat, int $accountId, int $revision): array
    {
        return $this->database->transaction(function () use ($buildingId, $floor, $flat, $accountId, $revision): array {
            $store = new TopologyStore($this->database);
            $building = $this->lockBuilding($buildingId, $revision);
            $account = $this->database->table('accounts')->where('id', $accountId)->whereNull('deleted_at')->first(['fullname', 'username']);
            if (! $account) {
                throw new InvalidArgumentException('Choose an existing customer.');
            }
            $before = $this->database->table('network_map_places')->where('account_id', $accountId)->lockForUpdate()->first();
            if ($before && $this->database->table('network_map_cables')->where('from_place_id', $before->id)->orWhere('to_place_id', $before->id)->exists()) {
                throw new InvalidArgumentException('This customer already has a cable.');
            }
            $place = $store->savePlace([
                'kind' => 'customer', 'name' => mb_substr($account->fullname ?: $account->username, 0, 120), 'account_id' => $accountId,
                'latitude' => $building->latitude, 'longitude' => $building->longitude, 'mounted_on_id' => $buildingId, 'floor' => $floor, 'flat' => $flat,
            ], $before ? (int) $before->id : null, $before ? (int) $before->revision : null);
            [$box, $socket] = $this->freePort($buildingId);
            $cable = $store->saveCable([
                'kind' => 'drop', 'from_place_id' => (int) $box->id, 'to_place_id' => (int) $place['id'], 'cores' => 1, 'customer_core' => 1,
                'slack_metres' => self::DROP + self::EACH_FLOOR * abs($floor - (int) $box->floor), 'join' => $socket,
            ]);

            return ['place' => (int) $place['id'], 'cable' => (int) $cable['id'], 'socket' => $socket];
        });
    }

    /** @return array{0: object, 1: string} the splitter box and the port */
    private function freePort(int $buildingId): array
    {
        $boxes = $this->database->table('network_map_places')->where('mounted_on_id', $buildingId)->where('kind', 'splitter')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $splitters = $this->database->table('network_map_connections')->whereIn('place_id', $boxes->keys())->where('kind', 'splitter')->orderBy('id')->get()
            ->sortBy(fn (object $splitter): array => [(int) $splitter->place_id, (int) $splitter->id]);
        $used = $this->database->table('network_map_core_ends')->whereIn('connection_id', $splitters->pluck('id'))->where('role', 'output')->get()
            ->mapWithKeys(fn (object $end): array => ["{$end->connection_id}.{$end->port_number}" => true]);
        foreach ($splitters as $splitter) {
            for ($port = 1; $port <= (int) $splitter->ratio; $port++) {
                if (! $used->has("{$splitter->id}.$port")) {
                    return [$boxes->get($splitter->place_id), "s{$splitter->id}.$port"];
                }
            }
        }
        throw new InvalidArgumentException('No port is free in this building. Add a splitter first.');
    }

    private function lockBuilding(int $id, int $revision): object
    {
        $building = $this->database->table('network_map_places')->where('id', $id)->lockForUpdate()->first();
        if ($building?->kind !== 'building') {
            throw new InvalidArgumentException('Choose a building.');
        }
        if ((int) $building->revision !== $revision) {
            throw new StaleTopology;
        }

        return $building;
    }
}
