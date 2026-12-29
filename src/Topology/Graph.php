<?php

namespace Ispgrid\NetworkMaps\Topology;

/** One reading of the map, indexed once, for everything that follows cores through it. */
final class Graph
{
    /** @var array<int, array<string, mixed>> */
    private array $places = [];

    /** @var array<int, array<string, mixed>> */
    private array $cables = [];

    /** @var array<int, array<string, mixed>> */
    private array $devices = [];

    /** @var array<int, array<string, mixed>> */
    private array $splitters = [];

    /** @var array<int, list<int>> */
    private array $cablesAt = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $routes = [];

    /** @var array<int, array<string, list<string>>> */
    private array $joined = [];

    /** @var array<int, ?float> */
    private array $lengths = [];

    /** @var array<string, true> */
    private array $busy = [];

    /** @param array<string, list<array<string, mixed>>> $snapshot */
    public static function from(array $snapshot): self
    {
        $graph = new self;
        foreach (['places', 'cables', 'devices'] as $part) {
            foreach ($snapshot[$part] as $row) {
                $graph->{$part}[(int) $row['id']] = $row;
            }
        }
        foreach ($graph->cables as $id => $cable) {
            $graph->cablesAt[(int) $cable['from_place_id']][] = $id;
            $graph->cablesAt[(int) $cable['to_place_id']][] = $id;
        }
        foreach ($snapshot['waypoints'] as $point) {
            $graph->routes[(int) $point['cable_id']][] = $point;
        }
        foreach ($graph->routes as &$route) {
            usort($route, fn (array $a, array $b): int => $a['position'] <=> $b['position']);
        }
        unset($route);
        foreach ($snapshot['connections'] as $connection) {
            if ($connection['kind'] === 'splitter') {
                $graph->splitters[(int) $connection['id']] = $connection;
            }
        }
        foreach (Socket::joints($snapshot['connections'], $snapshot['core_ends']) as ['a' => $a, 'b' => $b, 'place' => $place]) {
            $graph->joined[$place][(string) $a][] = (string) $b;
            $graph->joined[$place][(string) $b][] = (string) $a;
        }
        $graph->busy = array_fill_keys($snapshot['busy'] ?? [], true);

        return $graph;
    }

    /** @return array<int, array<string, mixed>> */
    public function places(): array
    {
        return $this->places;
    }

    /** @return array<string, mixed>|null */
    public function place(int $id): ?array
    {
        return $this->places[$id] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function cable(int $id): ?array
    {
        return $this->cables[$id] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function device(int $id): ?array
    {
        return $this->devices[$id] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function splitter(int $id): ?array
    {
        return $this->splitters[$id] ?? null;
    }

    /** @return list<int> */
    public function cablesAt(int $placeId): array
    {
        return $this->cablesAt[$placeId] ?? [];
    }

    /** Whether something is joined here that this person may not see. */
    public function isBusy(int $placeId, string $socket): bool
    {
        return isset($this->busy[$socket[0] === Socket::CORE ? "$socket@$placeId" : $socket]);
    }

    /** @return list<string> what a socket is joined to in this place */
    public function joined(int $placeId, string $socket): array
    {
        return $this->joined[$placeId][$socket] ?? [];
    }

    /** What staff would call the cable: its name, or where it runs. */
    public function cableName(int $id): string
    {
        $cable = $this->cables[$id];

        return $cable['name'] !== '' ? $cable['name'] : __(':from to :to', [
            'from' => $this->places[(int) $cable['from_place_id']]['name'] ?? '?',
            'to' => $this->places[(int) $cable['to_place_id']]['name'] ?? '?',
        ]);
    }

    /** The recorded length with loops and spare cable, or null when a point of the route has no location. */
    public function length(int $cableId): ?float
    {
        return array_key_exists($cableId, $this->lengths) ? $this->lengths[$cableId] : $this->lengths[$cableId] = $this->measure($this->cables[$cableId]);
    }

    /**
     * The points of a cable in walking order, with the cable that is coiled at each. Empty when one of them has no location.
     *
     * @return list<array{latitude: float, longitude: float, place_id: ?int, loop_metres: float}>
     */
    public function route(int $cableId, int $fromPlaceId): array
    {
        $cable = $this->cables[$cableId];
        $stops = [[$this->places[(int) $cable['from_place_id']] ?? null, (int) $cable['from_place_id'], (float) $cable['loop_from_metres']]];
        foreach ($this->routes[$cableId] ?? [] as $point) {
            $stops[] = [$point['pole_id'] ? ($this->places[(int) $point['pole_id']] ?? null) : $point, $point['pole_id'] ? (int) $point['pole_id'] : null, (float) $point['loop_metres']];
        }
        $stops[] = [$this->places[(int) $cable['to_place_id']] ?? null, (int) $cable['to_place_id'], (float) $cable['loop_to_metres']];
        $points = [];
        foreach ($stops as [$at, $placeId, $loop]) {
            if (! $at || $at['latitude'] === null || $at['longitude'] === null) {
                return [];
            }
            $points[] = ['latitude' => (float) $at['latitude'], 'longitude' => (float) $at['longitude'], 'place_id' => $placeId, 'loop_metres' => $loop];
        }

        return $fromPlaceId === (int) $cable['from_place_id'] ? $points : array_reverse($points);
    }

    /** @param array<string, mixed> $cable */
    private function measure(array $cable): ?float
    {
        $points = $this->route((int) $cable['id'], (int) $cable['from_place_id']);
        if (! $points) {
            return null;
        }
        $total = (float) $cable['slack_metres'];
        foreach ($points as $i => $point) {
            $total += $point['loop_metres'] + ($i ? self::between($points[$i - 1], $point) : 0);
        }

        return $total;
    }

    /**
     * @param  array{latitude: float, longitude: float, ...}  $a
     * @param  array{latitude: float, longitude: float, ...}  $b
     */
    public static function between(array $a, array $b): float
    {
        return self::metres($a['latitude'], $a['longitude'], $b['latitude'], $b['longitude']);
    }

    public static function metres(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $h = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;

        return 12742000 * asin(min(1, sqrt($h)));
    }
}
