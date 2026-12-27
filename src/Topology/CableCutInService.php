<?php

namespace Ispgrid\NetworkMaps\Topology;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final class CableCutInService
{
    public function __construct(private readonly ConnectionInterface $database) {}

    /** @return array{first: int, second: int, spliced: int} */
    public function cutIn(int $cableId, int $closureId, string $firstName, string $secondName, int $cableRevision, int $closureRevision): array
    {
        if (mb_strlen($firstName) > 120 || mb_strlen($secondName) > 120) {
            throw new InvalidArgumentException('Fibre names must be at most 120 characters.');
        }

        return $this->database->transaction(function () use ($cableId, $closureId, $firstName, $secondName, $cableRevision, $closureRevision): array {
            $closure = $this->database->table('network_map_places')->where('id', $closureId)->lockForUpdate()->first();
            $cable = $this->database->table('network_map_cables')->where('id', $cableId)->lockForUpdate()->first();
            if (! $closure || $closure->kind !== 'closure' || ! $cable || $cable->kind === 'drop') {
                throw new InvalidArgumentException('Choose a passing feeder or distribution fibre and a closure.');
            }
            if ((int) $closure->revision !== $closureRevision || (int) $cable->revision !== $cableRevision) {
                throw new StaleTopology;
            }
            if (in_array($closureId, [(int) $cable->from_place_id, (int) $cable->to_place_id], true)) {
                throw new InvalidArgumentException('The fibre already ends at this closure.');
            }
            $places = $this->database->table('network_map_places')->whereIn('id', [$cable->from_place_id, $cable->to_place_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $places->get($cable->from_place_id);
            $to = $places->get($cable->to_place_id);
            if (! $from || ! $to) {
                throw new InvalidArgumentException('The fibre endpoints are missing.');
            }
            $route = $this->database->table('network_map_waypoints')->where('cable_id', $cableId)->orderBy('position')->get()->all();
            [$before, $after, $loop, $firstLength, $secondLength] = $this->splitRoute($route, $from, $to, $closure);
            $ends = $this->database->table('network_map_core_ends')->where('cable_id', $cableId)->lockForUpdate()->get();
            $used = [];
            foreach ($ends as $end) {
                if (! in_array((int) $end->place_id, [(int) $from->id, (int) $to->id], true) || (int) $end->core_number < 1 || (int) $end->core_number > (int) $cable->cores) {
                    throw new InvalidArgumentException('A fibre connection is invalid. Correct it before cutting in.');
                }
                $used[(int) $end->core_number] = true;
            }
            $pons = json_decode($cable->pon_cores ?: '{}', true, flags: JSON_THROW_ON_ERROR);
            foreach ($pons as $core) {
                if (! is_numeric($core) || (int) $core < 1 || (int) $core > (int) $cable->cores) {
                    throw new InvalidArgumentException('A PON assignment is invalid. Correct it before cutting in.');
                }
                $used[(int) $core] = true;
            }
            if ($pons && (($from->kind === 'pop') === ($to->kind === 'pop'))) {
                throw new InvalidArgumentException('A PON assignment requires exactly one POP endpoint.');
            }
            $total = $firstLength + $secondLength;
            if ($total <= 0) {
                throw new InvalidArgumentException('The fibre route has no length.');
            }
            $firstSlack = round((float) $cable->slack_metres * $firstLength / $total, 2);
            $base = [
                'kind' => $cable->kind, 'cores' => $cable->cores, 'customer_core' => $cable->customer_core,
                'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ];
            $first = (int) $this->database->table('network_map_cables')->insertGetId($base + [
                'name' => trim($firstName), 'from_place_id' => $from->id, 'to_place_id' => $closureId,
                'slack_metres' => $firstSlack, 'loop_from_metres' => $cable->loop_from_metres, 'loop_to_metres' => $loop,
                'pon_cores' => $from->kind === 'pop' ? $cable->pon_cores : null, 'port' => $from->kind === 'splitter' ? $cable->port : null,
            ]);
            $second = (int) $this->database->table('network_map_cables')->insertGetId($base + [
                'name' => trim($secondName), 'from_place_id' => $closureId, 'to_place_id' => $to->id,
                'slack_metres' => round((float) $cable->slack_metres - $firstSlack, 2), 'loop_from_metres' => 0, 'loop_to_metres' => $cable->loop_to_metres,
                'pon_cores' => $to->kind === 'pop' ? $cable->pon_cores : null, 'port' => $to->kind === 'splitter' ? $cable->port : null,
            ]);
            foreach ([[$before, $first], [$after, $second]] as [$points, $newId]) {
                foreach (array_values($points) as $position => $point) {
                    $this->database->table('network_map_waypoints')->insert([
                        'cable_id' => $newId, 'position' => $position, 'pole_id' => $point->pole_id,
                        'latitude' => $point->latitude, 'longitude' => $point->longitude, 'loop_metres' => $point->loop_metres,
                    ]);
                }
            }
            foreach ($ends as $end) {
                $this->database->table('network_map_core_ends')->where('id', $end->id)->update(['cable_id' => (int) $end->place_id === (int) $from->id ? $first : $second]);
            }
            $this->database->table('network_map_cables')->where('id', $cableId)->delete();
            foreach (array_keys($used) as $core) {
                $connection = $this->database->table('network_map_connections')->insertGetId(['place_id' => $closureId, 'kind' => 'splice']);
                foreach ([$first, $second] as $newId) {
                    $this->database->table('network_map_core_ends')->insert(['connection_id' => $connection, 'place_id' => $closureId, 'cable_id' => $newId, 'core_number' => $core]);
                }
            }
            $this->database->table('network_map_places')->whereIn('id', [$from->id, $to->id, $closureId])->increment('revision');

            return ['first' => $first, 'second' => $second, 'spliced' => count($used)];
        });
    }

    /** @param list<object> $route
     * @return array{list<object>, list<object>, float, float, float}
     */
    private function splitRoute(array $route, object $from, object $to, object $closure): array
    {
        $points = [[$from->latitude, $from->longitude]];
        foreach ($route as $waypoint) {
            $point = $waypoint->pole_id ? $this->database->table('network_map_places')->where('id', $waypoint->pole_id)->first() : $waypoint;
            if (! $point || $point->latitude === null || $point->longitude === null) {
                throw new InvalidArgumentException('The fibre route has a missing location.');
            }
            $points[] = [$point->latitude, $point->longitude];
        }
        $points[] = [$to->latitude, $to->longitude];
        $cut = [(float) $closure->latitude, (float) $closure->longitude];
        $index = null;
        $loop = 0.0;
        if ($closure->mounted_on_id) {
            foreach ($route as $i => $waypoint) {
                if ((int) $waypoint->pole_id === (int) $closure->mounted_on_id) {
                    $index = $i;
                    $loop = (float) $waypoint->loop_metres;
                    break;
                }
            }
            if ($index === null) {
                throw new InvalidArgumentException('The fibre does not pass this pole.');
            }
            $before = array_slice($route, 0, $index);
            $after = array_slice($route, $index + 1);
            $firstPoints = array_slice($points, 0, $index + 1);
            $secondPoints = array_slice($points, $index + 2);
        } else {
            $best = INF;
            foreach (range(0, count($points) - 2) as $i) {
                $distance = $this->segmentDistance($cut, $points[$i], $points[$i + 1]);
                if ($distance < $best) {
                    $best = $distance;
                    $index = $i;
                }
            }
            if ($best > 3 || $index === null) {
                throw new InvalidArgumentException('The closure must be on the fibre route.');
            }
            $before = array_slice($route, 0, $index);
            $after = array_slice($route, $index);
            $firstPoints = array_slice($points, 0, $index + 1);
            $secondPoints = array_slice($points, $index + 1);
        }
        $firstPoints[] = $cut;
        array_unshift($secondPoints, $cut);

        return [$before, $after, $loop, $this->routeLength($firstPoints), $this->routeLength($secondPoints)];
    }

    /** @param list<array{0: mixed, 1: mixed}> $points */
    private function routeLength(array $points): float
    {
        $total = 0.0;
        for ($i = 1; $i < count($points); $i++) {
            $lat = deg2rad(((float) $points[$i - 1][0] + (float) $points[$i][0]) / 2);
            $total += hypot(((float) $points[$i][0] - (float) $points[$i - 1][0]) * 111320, ((float) $points[$i][1] - (float) $points[$i - 1][1]) * 111320 * cos($lat));
        }

        return $total;
    }

    /** @param array{0: mixed, 1: mixed} $point
     * @param  array{0: mixed, 1: mixed}  $a
     * @param  array{0: mixed, 1: mixed}  $b
     */
    private function segmentDistance(array $point, array $a, array $b): float
    {
        $scale = cos(deg2rad((float) $point[0]));
        $dx = ((float) $b[1] - (float) $a[1]) * $scale;
        $dy = (float) $b[0] - (float) $a[0];
        $px = ((float) $point[1] - (float) $a[1]) * $scale;
        $py = (float) $point[0] - (float) $a[0];
        $lengthSquared = $dx * $dx + $dy * $dy;
        $fraction = $lengthSquared > 0 ? max(0, min(1, ($px * $dx + $py * $dy) / $lengthSquared)) : 0;

        return hypot($px - $fraction * $dx, $py - $fraction * $dy) * 111320;
    }
}
