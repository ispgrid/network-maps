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

    /** @param array<string, mixed> $cable */
    private function measure(array $cable): ?float
    {
        $total = (float) $cable['slack_metres'] + (float) $cable['loop_from_metres'] + (float) $cable['loop_to_metres'];
        $points = [$this->places[(int) $cable['from_place_id']] ?? null];
        foreach ($this->routes[(int) $cable['id']] ?? [] as $point) {
            $points[] = $point['pole_id'] ? ($this->places[(int) $point['pole_id']] ?? null) : $point;
            $total += (float) $point['loop_metres'];
        }
        $points[] = $this->places[(int) $cable['to_place_id']] ?? null;
        foreach ($points as $i => $point) {
            if (! $point || $point['latitude'] === null || $point['longitude'] === null) {
                return null;
            }
            if ($i > 0) {
                $total += self::metres((float) $points[$i - 1]['latitude'], (float) $points[$i - 1]['longitude'], (float) $point['latitude'], (float) $point['longitude']);
            }
        }

        return $total;
    }

    public static function metres(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $h = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;

        return 12742000 * asin(min(1, sqrt($h)));
    }
}
