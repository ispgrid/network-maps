<?php

namespace Ispgrid\NetworkMaps\Topology;

final class TraceService
{
    public function __construct(private readonly TopologyStore $store) {}

    /** @param list<int> $cutCableIds
     * @param  array<string, mixed>|null  $snapshot
     */
    public function trace(int $customerPlaceId, array $cutCableIds = [], ?array $snapshot = null): TraceResult
    {
        $graph = $snapshot ?? $this->store->snapshot();
        $places = [];
        foreach ($graph['places'] as $place) {
            $places[(int) $place['id']] = $place;
        }
        if (($places[$customerPlaceId]['kind'] ?? null) !== 'customer') {
            return new TraceResult('incomplete', $customerPlaceId, reason: 'Customer location is missing.');
        }
        $cables = [];
        $drops = [];
        foreach ($graph['cables'] as $cable) {
            $cables[(int) $cable['id']] = $cable;
            if ($cable['kind'] === 'drop' && in_array($customerPlaceId, [(int) $cable['from_place_id'], (int) $cable['to_place_id']], true)) {
                $drops[] = (int) $cable['id'];
            }
        }
        if (count($drops) !== 1) {
            return new TraceResult('incomplete', $customerPlaceId, reason: 'The customer needs exactly one recorded drop cable.');
        }
        $connections = [];
        foreach ($graph['connections'] as $connection) {
            $connections[(int) $connection['id']] = $connection;
        }
        $ends = $graph['core_ends'];
        $cableId = $drops[0];
        $core = (int) $cables[$cableId]['customer_core'];
        $at = $customerPlaceId;
        $hops = [];
        $ratios = [];
        $splices = 0;
        $visited = [];
        while (true) {
            $cable = $cables[$cableId] ?? null;
            $key = "$cableId:$core:$at";
            if (! $cable || isset($visited[$key]) || $core < 1 || $core > (int) $cable['cores']) {
                return new TraceResult('incomplete', $at, $hops, splitterRatios: $ratios, splices: $splices, reason: 'The recorded core path is invalid or loops.');
            }
            $visited[$key] = true;
            if (in_array($cableId, $cutCableIds, true)) {
                return new TraceResult('cut', $at, $hops, splitterRatios: $ratios, splices: $splices, reason: 'This fibre is cut in the simulation.');
            }
            $from = (int) $cable['from_place_id'];
            $to = (int) $cable['to_place_id'];
            if ($at !== $from && $at !== $to) {
                return new TraceResult('incomplete', $at, $hops, reason: 'The recorded cable endpoint does not match.');
            }
            $next = $at === $from ? $to : $from;
            if (! isset($places[$next])) {
                return new TraceResult('incomplete', $at, $hops, reason: 'The next map location is missing.');
            }
            $length = $this->length($cable, $graph['waypoints'], $places);
            if ($length === null) {
                return new TraceResult('incomplete', $at, $hops, splitterRatios: $ratios, splices: $splices, reason: 'A cable route point is missing its location.');
            }
            $hops[] = ['cable_id' => $cableId, 'core' => $core, 'from_place_id' => $at, 'to_place_id' => $next,
                'length_metres' => $length];
            $at = $next;
            if ($places[$at]['kind'] === 'pop') {
                $pons = json_decode($cable['pon_cores'] ?: '{}', true) ?: [];
                if (! is_array($pons)) {
                    return new TraceResult('incomplete', $at, $hops, splitterRatios: $ratios, splices: $splices, reason: 'PON assignments are invalid.');
                }
                $matches = array_keys(array_filter($pons, fn ($assignedCore): bool => (int) $assignedCore === $core));
                if (count($matches) === 1) {
                    foreach ($cables as $other) {
                        if ((int) $other['id'] === $cableId || ! in_array($at, [(int) $other['from_place_id'], (int) $other['to_place_id']], true)) {
                            continue;
                        }
                        $otherPons = json_decode($other['pon_cores'] ?: '{}', true) ?: [];
                        if (! is_array($otherPons)) {
                            return new TraceResult('incomplete', $at, $hops, splitterRatios: $ratios, splices: $splices, reason: 'Another fibre has invalid PON assignments.');
                        }
                        if (array_key_exists($matches[0], $otherPons)) {
                            return new TraceResult('incomplete', $at, $hops, splitterRatios: $ratios, splices: $splices, reason: 'This PON port is assigned on multiple fibres.');
                        }
                    }

                    return new TraceResult('complete', $at, $hops, (string) $matches[0], $ratios, $splices);
                }
                if (count($matches) > 1) {
                    return new TraceResult('incomplete', $at, $hops, splitterRatios: $ratios, splices: $splices, reason: 'Multiple PON ports are assigned to this core.');
                }

                return new TraceResult('incomplete', $at, $hops, splitterRatios: $ratios, splices: $splices, reason: 'No PON is assigned to this core.');
            }
            $matches = array_values(array_filter($ends, fn (array $end): bool => (int) $end['place_id'] === $at && (int) $end['cable_id'] === $cableId && (int) $end['core_number'] === $core));
            if (count($matches) !== 1) {
                return new TraceResult('incomplete', $at, $hops, splitterRatios: $ratios, splices: $splices, reason: 'A core connection is missing or conflicting.');
            }
            $current = $matches[0];
            $connection = $connections[(int) $current['connection_id']] ?? null;
            $peers = array_values(array_filter($ends, fn (array $end): bool => (int) $end['connection_id'] === (int) $current['connection_id'] && (int) $end['id'] !== (int) $current['id']));
            if (! $connection || (int) $connection['place_id'] !== $at) {
                return new TraceResult('incomplete', $at, $hops, reason: 'The connection belongs to another location.');
            }
            if ($connection['kind'] === 'splitter') {
                if ($current['role'] !== 'output' || ($places[$at]['kind'] === 'splitter' && ((int) $current['port_number'] < 1 || (int) $current['port_number'] !== (int) $cable['port']))) {
                    return new TraceResult('incomplete', $at, $hops, reason: 'The splitter output or port is not recorded.');
                }
                $peers = array_values(array_filter($peers, fn (array $end): bool => $end['role'] === 'input'));
                $ratio = (int) $connection['ratio'];
                if (! in_array($ratio, [2, 4, 8, 16, 32, 64], true) || (int) $current['port_number'] < 1 || (int) $current['port_number'] > $ratio) {
                    return new TraceResult('incomplete', $at, $hops, reason: 'The splitter ratio or output port is invalid.');
                }
                $ratios[] = $ratio;
                if ($places[$at]['kind'] === 'closure') {
                    $splices += 2;
                }
            } elseif ($connection['kind'] === 'splice') {
                $splices++;
            } else {
                return new TraceResult('incomplete', $at, $hops, reason: 'The connection type is not supported.');
            }
            if (count($peers) !== 1 || (int) $peers[0]['place_id'] !== $at) {
                return new TraceResult('incomplete', $at, $hops, splitterRatios: $ratios, splices: $splices, reason: 'The next core connection is missing or ambiguous.');
            }
            $cableId = (int) $peers[0]['cable_id'];
            $core = (int) $peers[0]['core_number'];
        }
    }

    /** @param array<string, mixed> $cable
     * @param  list<array<string, mixed>>  $waypoints
     * @param  array<int, array<string, mixed>>  $places
     */
    private function length(array $cable, array $waypoints, array $places): ?float
    {
        $points = [[$places[(int) $cable['from_place_id']]['latitude'], $places[(int) $cable['from_place_id']]['longitude']]];
        $route = array_values(array_filter($waypoints, fn (array $point): bool => (int) $point['cable_id'] === (int) $cable['id']));
        usort($route, fn (array $a, array $b): int => $a['position'] <=> $b['position']);
        $extra = (float) $cable['slack_metres'] + (float) $cable['loop_from_metres'] + (float) $cable['loop_to_metres'];
        foreach ($route as $point) {
            $position = $point['pole_id'] ? ($places[(int) $point['pole_id']] ?? null) : $point;
            if (! $position || $position['latitude'] === null || $position['longitude'] === null) {
                return null;
            }
            $points[] = [$position['latitude'], $position['longitude']];
            $extra += (float) $point['loop_metres'];
        }
        $points[] = [$places[(int) $cable['to_place_id']]['latitude'], $places[(int) $cable['to_place_id']]['longitude']];
        for ($i = 1; $i < count($points); $i++) {
            [$lat1, $lon1] = $points[$i - 1];
            [$lat2, $lon2] = $points[$i];
            $dLat = deg2rad((float) $lat2 - (float) $lat1);
            $dLon = deg2rad((float) $lon2 - (float) $lon1);
            $h = sin($dLat / 2) ** 2 + cos(deg2rad((float) $lat1)) * cos(deg2rad((float) $lat2)) * sin($dLon / 2) ** 2;
            $extra += 12742000 * asin(min(1, sqrt($h)));
        }

        return $extra;
    }
}
