<?php

namespace Ispgrid\NetworkMaps\Topology;

use InvalidArgumentException;

/**
 * Turns an OTDR reading into a place. It walks along one core, away from the place of measuring, through every joint
 * that is recorded, until the metres are used up.
 *
 * What it walks is a list of points, each with "at": the metres of fibre up to there. Coiled cable gives two points
 * in one place, with different metres.
 */
final class BreakFinder
{
    /** Readings are 3 to 8 percent off, because fibre is longer than its cable and settings differ. */
    private const NEAR = 0.03;

    private const WIDE = 0.08;

    /** A reading that goes past the end by less than this is at the end. Positions are rounded when they are saved. */
    private const CLOSE = 0.5;

    private const MOST_METRES = 200000;

    private const MOST_CABLES = 200;

    public function find(Graph $graph, int $placeId, int $cableId, int $core, float $metres): BreakResult
    {
        if (! is_finite($metres) || $metres <= 0 || $metres > self::MOST_METRES) {
            throw new InvalidArgumentException('Enter the distance in metres.');
        }
        $cable = $graph->cable($cableId);
        if (! $cable || ! in_array($placeId, [(int) $cable['from_place_id'], (int) $cable['to_place_id']], true) || $core < 1 || $core > (int) $cable['cores']) {
            throw new InvalidArgumentException('Choose a core that ends here.');
        }
        if ($cable['kind'] === 'radio') {
            throw new InvalidArgumentException('An OTDR only measures fibre. This is a radio link.');
        }
        $near = max(5, (int) round($metres * self::NEAR));
        $wide = max(10, (int) round($metres * self::WIDE));

        $walk = $this->walk($graph, $placeId, Socket::core($cableId, $core), $metres, $wide);
        if ($walk['spot']) {
            return new BreakResult([$walk['spot']], $metres, 0.0, null, null, $near, $wide);
        }
        if ($walk['splitter'] === null) {
            return new BreakResult([], $walk['end'], $metres - $walk['end'], $walk['place'], null, $near, $wide, $walk['hidden']);
        }
        $spots = [];
        $hidden = false;
        $total = $this->branches($graph, $walk, $metres, $wide, $spots, $hidden);

        return new BreakResult($spots, $spots ? $metres : $total, $spots ? 0.0 : $metres - $total, $walk['place'], $walk['splitter'], $near, $wide, $hidden);
    }

    /**
     * Goes on behind every port of a splitter, and behind splitters after it.
     *
     * @param  array<string, mixed>  $walk
     * @param  list<array<string, mixed>>  $spots
     * @param  bool  $hidden  becomes true when a port holds a drop that this person may not see
     * @return float how far the longest of them goes
     */
    private function branches(Graph $graph, array $walk, float $metres, int $wide, array &$spots, bool &$hidden): float
    {
        $longest = $walk['end'];
        if (isset($walk['seen']["s{$walk['splitter']}"])) {
            return $longest;
        }
        $walk['seen']["s{$walk['splitter']}"] = true;
        for ($port = 1; $port <= (int) $graph->splitter($walk['splitter'])['ratio']; $port++) {
            $name = "s{$walk['splitter']}.$port";
            $others = $graph->joined($walk['place'], $name);
            $hidden = $hidden || $graph->isBusy($walk['place'], $name);
            if (count($others) !== 1) {
                continue;
            }
            $to = Socket::parse($others[0]);
            if ($to->type === Socket::CORE) {
                $branch = $this->walk($graph, $walk['place'], $to, $metres, $wide, $walk, $name);
            } elseif ($to->type === Socket::SPLITTER && $to->number === null) {
                $branch = ['splitter' => $to->id, 'spot' => null, 'hidden' => false] + $walk;
            } else {
                continue;
            }
            if ($branch['spot']) {
                $spots[] = $branch['spot'];
            }
            $hidden = $hidden || $branch['hidden'];
            $longest = max($longest, $branch['spot'] || $branch['splitter'] === null ? $branch['end'] : $this->branches($graph, $branch, $metres, $wide, $spots, $hidden));
        }

        return $longest;
    }

    /**
     * Follows one core until the reading and the stretch after it are used up, a splitter opens, or the record ends.
     *
     * @param  array<string, mixed>|null  $before  the way up to here
     * @return array{points: list<array<string, mixed>>, end: float, place: int, splitter: ?int, seen: array<string, true>, cables: int, spot: ?array<string, mixed>, hidden: bool}
     */
    private function walk(Graph $graph, int $placeId, Socket $core, float $metres, int $wide, ?array $before = null, ?string $port = null): array
    {
        $walk = ['splitter' => null, 'spot' => null, 'hidden' => false] + ($before ?? ['points' => [], 'end' => 0.0, 'seen' => [], 'cables' => 0]);
        $walk['place'] = $placeId;
        $spot = null;
        while ($core) {
            $cable = $graph->cable($core->id);
            $from = $walk['place'];
            $points = $cable && $core->number <= (int) $cable['cores'] ? $this->measured($graph, $core->id, $from, $walk['end']) : [];
            if (! $points || isset($walk['seen']["$core@$from"]) || $walk['cables'] >= self::MOST_CABLES) {
                break;
            }
            $walk['seen']["$core@$from"] = true;
            $walk['cables']++;
            $start = $walk['end'];
            $walk['end'] = end($points)['at'];
            $walk['points'] = [...$walk['points'], ...$points];
            $walk['place'] = $from === (int) $cable['from_place_id'] ? (int) $cable['to_place_id'] : (int) $cable['from_place_id'];
            if (! $spot && $metres <= $walk['end'] + self::CLOSE) {
                $spot = ['cable_id' => $core->id, 'core' => $core->number, 'from_place_id' => $from, 'into_metres' => $metres - $start]
                    + $this->at($points, $metres) + $this->nearest($points, $metres)
                    + ['port' => $port, 'customer_place_id' => $this->customer($graph, $cable), 'coils' => $this->coils($walk['points'], $metres)];
            }
            if ($walk['end'] >= $metres + $wide) {
                break;
            }
            [$core, $walk['splitter'], $busy] = $this->through($graph, $walk['place'], $core);
            $walk['hidden'] = $busy && ! $spot;
        }
        if ($spot) {
            $walk['spot'] = $spot + ['line' => $this->slice($walk['points'], 0, $metres), 'stretch' => $this->slice($walk['points'], $metres - $wide, $metres + $wide)];
        }

        return $walk;
    }

    /**
     * What a core goes on in, through the joints of a place: another core, or the splitter that it feeds. Or whether it
     * goes on in something that this person may not see.
     *
     * @return array{0: ?Socket, 1: ?int, 2: bool}
     */
    private function through(Graph $graph, int $placeId, Socket $here): array
    {
        $before = null;
        for ($i = 0; $i < 20; $i++) {
            $others = array_values(array_filter($graph->joined($placeId, (string) $here), fn (string $other): bool => $other !== $before));
            if (count($others) !== 1) {
                return [null, null, $graph->isBusy($placeId, (string) $here)];
            }
            $to = Socket::parse($others[0]);
            if ($to->type === Socket::CORE) {
                return [$to, null, false];
            }
            if ($to->type === Socket::SPLITTER && $to->number === null) {
                return [null, $to->id, false];
            }
            // Out of a splitter towards the POP, or through an LIU port.
            $before = $to->type === Socket::SPLITTER ? null : (string) $here;
            $here = $to->type === Socket::SPLITTER ? new Socket(Socket::SPLITTER, $to->id, 'in', null) : $to;
        }

        return [null, null, false];
    }

    /**
     * The points of a cable with the metres of fibre up to each. Spare length without a place is spread along the route.
     *
     * @return list<array{latitude: float, longitude: float, place_id: ?int, at: float}>
     */
    private function measured(Graph $graph, int $cableId, int $fromPlaceId, float $at): array
    {
        $route = $graph->route($cableId, $fromPlaceId);
        $legs = 0.0;
        foreach (array_slice($route, 1) as $i => $point) {
            $legs += Graph::between($route[$i], $point);
        }
        $spare = (float) $graph->cable($cableId)['slack_metres'];
        $points = [];
        foreach ($route as $i => $point) {
            $loop = $point['loop_metres'];
            unset($point['loop_metres']);
            // Without any distance to spread it over, the spare length hangs at the first point.
            $at += $i ? ($legs > 0 ? Graph::between($route[$i - 1], $point) * (1 + $spare / $legs) : 0) : 0;
            $points[] = ['at' => $at] + $point;
            $loop += $i === 0 && $legs <= 0 ? $spare : 0;
            if ($loop > 0) {
                $points[] = ['at' => $at += $loop] + $point;
            }
        }

        return $points;
    }

    /**
     * @param  list<array<string, mixed>>  $points
     * @return array{latitude: float, longitude: float}
     */
    private function at(array $points, float $metres): array
    {
        foreach ($points as $i => $point) {
            if ($metres <= $point['at']) {
                $before = $points[max(0, $i - 1)];
                $part = $point['at'] > $before['at'] ? ($metres - $before['at']) / ($point['at'] - $before['at']) : 1;

                return ['latitude' => $before['latitude'] + ($point['latitude'] - $before['latitude']) * $part, 'longitude' => $before['longitude'] + ($point['longitude'] - $before['longitude']) * $part];
            }
        }

        return array_intersect_key(end($points), ['latitude' => 0, 'longitude' => 0]);
    }

    /**
     * The closest place along the cable, and whether the spot is in cable that is coiled there.
     *
     * @param  list<array<string, mixed>>  $points
     * @return array{near_place_id: ?int, near_metres: ?float, coil: bool}
     */
    private function nearest(array $points, float $metres): array
    {
        $near = ['near_place_id' => null, 'near_metres' => null, 'coil' => false];
        foreach ($points as $i => $point) {
            $before = $points[$i - 1] ?? null;
            if ($before && $point['at'] > $before['at'] && $metres > $before['at'] && $metres <= $point['at']
                && $point['latitude'] === $before['latitude'] && $point['longitude'] === $before['longitude']) {
                return ['near_place_id' => $point['place_id'], 'near_metres' => 0.0, 'coil' => true];
            }
            $away = abs($metres - $point['at']);
            if ($point['place_id'] !== null && ($near['near_metres'] === null || $away < $near['near_metres'])) {
                $near = ['near_place_id' => $point['place_id'], 'near_metres' => $away, 'coil' => false];
            }
        }

        return $near;
    }

    /**
     * The coiled cable that lies wholly before the reading, together for each place.
     *
     * @param  list<array<string, mixed>>  $points
     * @return list<array{place_id: int, metres: float}>
     */
    private function coils(array $points, float $metres): array
    {
        $coils = [];
        foreach ($points as $i => $point) {
            $before = $points[$i - 1] ?? null;
            // The metres start again at the same number where the next cable begins, so a joint is no coil.
            if ($before && $point['place_id'] !== null && $point['place_id'] === $before['place_id'] && $point['at'] > $before['at'] && $point['at'] < $metres) {
                $coils[$point['place_id']] = ($coils[$point['place_id']] ?? 0.0) + $point['at'] - $before['at'];
            }
        }

        return array_map(fn (int $placeId): array => ['place_id' => $placeId, 'metres' => round($coils[$placeId], 1)], array_keys($coils));
    }

    /** @param array<string, mixed> $cable */
    private function customer(Graph $graph, array $cable): ?int
    {
        foreach (['to_place_id', 'from_place_id'] as $end) {
            if (($graph->place((int) $cable[$end])['kind'] ?? null) === 'customer') {
                return (int) $cable[$end];
            }
        }

        return null;
    }

    /**
     * The line on the map between two distances, as far as the record goes.
     *
     * @param  list<array<string, mixed>>  $points
     * @return list<array{latitude: float, longitude: float}>
     */
    private function slice(array $points, float $from, float $to): array
    {
        $line = [$this->at($points, max(0, $from))];
        foreach ($points as $point) {
            if ($point['at'] > $from && $point['at'] < $to) {
                $line[] = ['latitude' => $point['latitude'], 'longitude' => $point['longitude']];
            }
        }
        $line[] = $this->at($points, $to);

        return array_values(array_filter($line, fn (array $point, int $i): bool => $i === 0 || $point !== $line[$i - 1], ARRAY_FILTER_USE_BOTH));
    }
}
