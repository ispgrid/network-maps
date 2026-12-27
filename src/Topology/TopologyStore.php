<?php

namespace Ispgrid\NetworkMaps\Topology;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final class TopologyStore
{
    public function __construct(private readonly ConnectionInterface $database) {}

    /** @return array{networks: list<array<string, mixed>>, places: list<array<string, mixed>>, cables: list<array<string, mixed>>, waypoints: list<array<string, mixed>>, connections: list<array<string, mixed>>, core_ends: list<array<string, mixed>>} */
    public function snapshot(): array
    {
        $rows = fn (string $table): array => $this->database->table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();

        return [
            'networks' => $rows('network_map_networks'),
            'places' => $rows('network_map_places'),
            'cables' => $rows('network_map_cables'),
            'waypoints' => $rows('network_map_waypoints'),
            'connections' => $rows('network_map_connections'),
            'core_ends' => $rows('network_map_core_ends'),
        ];
    }

    /** @param array<int|string, int|string> $assignments
     * @return array<string, mixed>
     */
    public function savePons(int $cableId, array $assignments, int $revision): array
    {
        return $this->database->transaction(function () use ($cableId, $assignments, $revision): array {
            $candidate = $this->database->table('network_map_cables')->where('id', $cableId)->first();
            if (! $candidate) {
                throw new InvalidArgumentException('This fibre no longer exists.');
            }
            $pops = $this->database->table('network_map_places')->whereIn('id', [$candidate->from_place_id, $candidate->to_place_id])
                ->where('kind', 'pop')->lockForUpdate()->get();
            if ($pops->count() !== 1) {
                throw new InvalidArgumentException('PON assignments need one POP endpoint.');
            }
            $popId = (int) $pops->first()->id;
            $cable = $this->lockedRow('network_map_cables', $cableId, $revision);
            if (! in_array($popId, [(int) $cable->from_place_id, (int) $cable->to_place_id], true)) {
                throw new StaleTopology;
            }
            $values = [];
            foreach ($assignments as $port => $core) {
                $port = filter_var($port, FILTER_VALIDATE_INT);
                $core = filter_var($core, FILTER_VALIDATE_INT);
                if ($port === false || $port < 1 || $port > 256 || $core === false || $core < 1 || $core > (int) $cable->cores || in_array($core, $values, true)) {
                    throw new InvalidArgumentException('Choose unique valid PON ports and cores.');
                }
                $values[$port] = $core;
            }
            $other = $this->database->table('network_map_cables')->where('id', '!=', $cableId)
                ->where(fn ($query) => $query->where('from_place_id', $popId)->orWhere('to_place_id', $popId))->get(['pon_cores']);
            foreach ($other as $row) {
                foreach (array_keys(json_decode($row->pon_cores ?: '{}', true) ?: []) as $port) {
                    if (array_key_exists((int) $port, $values)) {
                        throw new InvalidArgumentException('A selected PON port is already assigned at this POP.');
                    }
                }
            }
            $this->database->table('network_map_cables')->where('id', $cableId)->update([
                'pon_cores' => json_encode((object) $values, JSON_THROW_ON_ERROR),
                'revision' => $revision + 1,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return (array) $this->database->table('network_map_cables')->where('id', $cableId)->first();
        });
    }

    /** @return array<string, mixed> */
    public function savePlace(array $input, ?int $id = null, ?int $revision = null): array
    {
        $kind = (string) ($input['kind'] ?? '');
        $name = trim((string) ($input['name'] ?? ''));
        if (! in_array($kind, ['pop', 'pole', 'closure', 'splitter', 'customer', 'end'], true) || $name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Choose a valid equipment type and name.');
        }

        $latitude = $this->coordinate($input['latitude'] ?? null, 90);
        $longitude = $this->coordinate($input['longitude'] ?? null, 180);
        $account = isset($input['account_id']) ? (int) $input['account_id'] : null;
        $mounted = isset($input['mounted_on_id']) ? (int) $input['mounted_on_id'] : null;

        return $this->database->transaction(function () use ($input, $id, $revision, $kind, $name, $latitude, $longitude, $account, $mounted): array {
            $current = $id === null ? null : $this->lockedRow('network_map_places', $id, $revision);
            if ($current && $current->kind !== $kind) {
                throw new InvalidArgumentException('Equipment type cannot be changed.');
            }
            if ($kind === 'customer') {
                if (! $account || ! $this->database->table('accounts')->where('id', $account)->whereNull('deleted_at')->exists()) {
                    throw new InvalidArgumentException('Choose an existing customer.');
                }
                $duplicate = $this->database->table('network_map_places')->where('account_id', $account);
                if ($id !== null) {
                    $duplicate->where('id', '!=', $id);
                }
                if ($duplicate->exists()) {
                    throw new InvalidArgumentException('This customer is already on the map.');
                }
            } elseif ($account !== null) {
                throw new InvalidArgumentException('Only customers can be linked to an account.');
            }
            $lat = $latitude;
            $lng = $longitude;
            $network = $current ? (int) $current->network_id : null;
            if ($mounted !== null) {
                $pole = $this->database->table('network_map_places')->where('id', $mounted)->lockForUpdate()->first();
                if (! $pole || $pole->kind !== 'pole' || ! in_array($kind, ['closure', 'splitter', 'end'], true)) {
                    throw new InvalidArgumentException('Choose a valid pole for this equipment.');
                }
                $lat = $pole->latitude;
                $lng = $pole->longitude;
                $network = (int) $pole->network_id;
            } elseif (! $current) {
                $network = $this->existingNetwork((int) ($input['network_id'] ?? 0));
            }
            $values = [
                'network_id' => $network, 'kind' => $kind, 'name' => $name, 'latitude' => $lat, 'longitude' => $lng,
                'account_id' => $account, 'mounted_on_id' => $mounted,
                'notes' => isset($input['notes']) ? mb_substr((string) $input['notes'], 0, 5000) : null,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($id === null) {
                $values['created_at'] = $values['updated_at'];
                $id = (int) $this->database->table('network_map_places')->insertGetId($values);
                if ($mounted !== null && in_array($kind, ['closure', 'splitter'], true)) {
                    $ends = $this->database->table('network_map_places')->where('mounted_on_id', $mounted)
                        ->where('kind', 'end')->lockForUpdate()->get();
                    if ($ends->count() > 1) {
                        throw new InvalidArgumentException('More than one loose end is on this pole. Resolve them before adding equipment.');
                    }
                    if ($ends->count() === 1) {
                        $endId = (int) $ends->first()->id;
                        foreach (['from_place_id', 'to_place_id'] as $column) {
                            $this->database->table('network_map_cables')->where($column, $endId)->update([
                                $column => $id, 'revision' => $this->database->raw('revision + 1'), 'updated_at' => $values['updated_at'],
                            ]);
                        }
                        $this->database->table('network_map_places')->where('id', $endId)->delete();
                    }
                }
            } else {
                $values['revision'] = (int) $current->revision + 1;
                $this->database->table('network_map_places')->where('id', $id)->update($values);
                if ($kind === 'pole') {
                    $this->database->table('network_map_places')->where('mounted_on_id', $id)->update([
                        'latitude' => $lat, 'longitude' => $lng, 'updated_at' => $values['updated_at'],
                        'revision' => $this->database->raw('revision + 1'),
                    ]);
                }
            }

            return (array) $this->database->table('network_map_places')->where('id', $id)->first();
        });
    }

    /** @return array<string, mixed> */
    public function movePlace(int $id, int $networkId, ?int $revision): array
    {
        return $this->database->transaction(function () use ($id, $networkId, $revision): array {
            $network = $this->existingNetwork($networkId);
            $place = $this->lockedRow('network_map_places', $id, $revision);
            if ($place->mounted_on_id !== null) {
                throw new InvalidArgumentException('This equipment follows its pole. Move the pole instead.');
            }
            $this->database->table('network_map_places')->where(fn ($query) => $query->where('id', $id)->orWhere('mounted_on_id', $id))->update([
                'network_id' => $network, 'revision' => $this->database->raw('revision + 1'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return (array) $this->database->table('network_map_places')->where('id', $id)->first();
        });
    }

    /** @return array<string, mixed> */
    public function saveCableWithPoleEnds(array $input): array
    {
        return $this->database->transaction(function () use ($input): array {
            $ids = [(int) ($input['from_place_id'] ?? 0), (int) ($input['to_place_id'] ?? 0)];
            $poles = $this->database->table('network_map_places')->whereIn('id', $ids)->where('kind', 'pole')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach (['from_place_id', 'to_place_id'] as $column) {
                $pole = $poles->get((int) ($input[$column] ?? 0));
                if (! $pole) {
                    continue;
                }
                $ends = $this->database->table('network_map_places')->where('kind', 'end')->where('mounted_on_id', $pole->id)->lockForUpdate()->get();
                if ($ends->count() > 1) {
                    throw new InvalidArgumentException('More than one loose end is on this pole. Select the correct end.');
                }
                $end = $ends->first();
                if (! $end) {
                    $created = $this->savePlace(['kind' => 'end', 'name' => 'Loose end on '.$pole->name, 'latitude' => $pole->latitude,
                        'longitude' => $pole->longitude, 'mounted_on_id' => $pole->id]);
                    $input[$column] = $created['id'];
                } else {
                    $input[$column] = (int) $end->id;
                }
            }

            return $this->saveCable($input);
        });
    }

    /** @return array<string, mixed> */
    public function saveCable(array $input, ?int $id = null, ?int $revision = null): array
    {
        $kind = (string) ($input['kind'] ?? '');
        $from = (int) ($input['from_place_id'] ?? 0);
        $to = (int) ($input['to_place_id'] ?? 0);
        $cores = filter_var($input['cores'] ?? null, FILTER_VALIDATE_INT);
        $customerCore = array_key_exists('customer_core', $input) ? filter_var($input['customer_core'], FILTER_VALIDATE_INT) : null;
        $name = trim((string) ($input['name'] ?? ''));
        if (! in_array($kind, ['feeder', 'distribution', 'drop'], true) || ! $from || ! $to || $from === $to || $cores === false || $cores < 1 || $cores > 288 || $customerCore === false || ($customerCore !== null && ($customerCore < 1 || $customerCore > $cores)) || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Choose valid cable endpoints, type and core count.');
        }
        $route = $input['waypoints'] ?? null;
        if ($route !== null && (! is_array($route) || count($route) > 1000)) {
            throw new InvalidArgumentException('The cable route is invalid.');
        }

        return $this->database->transaction(function () use ($input, $id, $revision, $kind, $from, $to, $cores, $customerCore, $name, $route): array {
            $current = $id === null ? null : $this->lockedRow('network_map_cables', $id, $revision);
            $customerCore ??= $current ? (int) $current->customer_core : 1;
            if ($customerCore > $cores) {
                throw new InvalidArgumentException('The customer core must exist on the fibre.');
            }
            $endpoints = $this->database->table('network_map_places')->whereIn('id', [$from, $to])->orderBy('id')->lockForUpdate()->get();
            if ($endpoints->count() !== 2) {
                throw new InvalidArgumentException('Both cable endpoints must exist.');
            }
            $port = array_key_exists('port', $input) ? $input['port'] : ($current->port ?? null);
            if ($port !== null && $port !== '') {
                $port = filter_var($port, FILTER_VALIDATE_INT);
                $splitters = $endpoints->where('kind', 'splitter');
                if ($port === false || $port < 1 || $port > 64 || $kind !== 'drop' || $splitters->count() !== 1) {
                    throw new InvalidArgumentException('Choose a valid splitter port for this drop.');
                }
                $splitterId = (int) $splitters->first()->id;
                $occupied = $this->database->table('network_map_cables')->where('port', $port)
                    ->where(fn ($query) => $query->where('from_place_id', $splitterId)->orWhere('to_place_id', $splitterId));
                if ($id !== null) {
                    $occupied->where('id', '!=', $id);
                }
                if ($occupied->exists()) {
                    throw new InvalidArgumentException('This splitter port is already assigned.');
                }
            } else {
                $port = null;
            }
            if ($id !== null) {
                $ends = $this->database->table('network_map_core_ends')->where('cable_id', $id);
                if ((clone $ends)->where('core_number', '>', $cores)->exists()) {
                    throw new InvalidArgumentException('Remove connections on the extra cores first.');
                }
                if ((clone $ends)->whereNotIn('place_id', [$from, $to])->exists()) {
                    throw new InvalidArgumentException('Remove connections at the old endpoint first.');
                }
            }
            $points = [];
            $seen = [];
            foreach ($route ?? [] as $position => $point) {
                if (! is_array($point)) {
                    throw new InvalidArgumentException('The cable route is invalid.');
                }
                $pole = isset($point['pole_id']) ? (int) $point['pole_id'] : null;
                if ($pole !== null) {
                    if (isset($seen[$pole]) || ! $this->database->table('network_map_places')->where('id', $pole)->where('kind', 'pole')->exists()) {
                        throw new InvalidArgumentException('Each route pole must exist and appear once.');
                    }
                    $seen[$pole] = true;
                }
                $loop = $this->distance($point['loop_metres'] ?? 0);
                $points[] = [
                    'position' => $position, 'pole_id' => $pole, 'loop_metres' => $loop,
                    'latitude' => $pole ? null : $this->coordinate($point['latitude'] ?? null, 90),
                    'longitude' => $pole ? null : $this->coordinate($point['longitude'] ?? null, 180),
                ];
            }
            $values = [
                'name' => $name, 'kind' => $kind, 'from_place_id' => $from, 'to_place_id' => $to,
                'cores' => $cores, 'customer_core' => $customerCore, 'port' => $port, 'slack_metres' => $this->distance($input['slack_metres'] ?? ($current->slack_metres ?? 0)),
                'loop_from_metres' => $this->distance($input['loop_from_metres'] ?? ($current->loop_from_metres ?? 0)),
                'loop_to_metres' => $this->distance($input['loop_to_metres'] ?? ($current->loop_to_metres ?? 0)),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($id === null) {
                $values['created_at'] = $values['updated_at'];
                $id = (int) $this->database->table('network_map_cables')->insertGetId($values);
            } else {
                $values['revision'] = (int) $current->revision + 1;
                $this->database->table('network_map_cables')->where('id', $id)->update($values);
                if ($route !== null) {
                    $this->database->table('network_map_waypoints')->where('cable_id', $id)->delete();
                }
            }
            foreach ($points as $point) {
                $this->database->table('network_map_waypoints')->insert(['cable_id' => $id] + $point);
            }

            return (array) $this->database->table('network_map_cables')->where('id', $id)->first();
        });
    }

    public function deletePlace(int $id, int $revision): void
    {
        $this->database->transaction(function () use ($id, $revision): void {
            $place = $this->lockedRow('network_map_places', $id, $revision);
            if ($this->database->table('network_map_places')->where('mounted_on_id', $id)->exists()
                || $this->database->table('network_map_waypoints')->where('pole_id', $id)->exists()) {
                throw new InvalidArgumentException('Move equipment and cable routes off this pole first.');
            }
            $cables = $this->database->table('network_map_cables')
                ->where(fn ($query) => $query->where('from_place_id', $id)->orWhere('to_place_id', $id))->lockForUpdate()->get();
            if ($cables->isNotEmpty()) {
                if (! in_array($place->kind, ['closure', 'splitter'], true)) {
                    throw new InvalidArgumentException('Remove or move connected fibres first.');
                }
                $now = date('Y-m-d H:i:s');
                $endId = (int) $this->database->table('network_map_places')->insertGetId([
                    'kind' => 'end', 'name' => 'Loose end', 'latitude' => $place->latitude, 'longitude' => $place->longitude,
                    'network_id' => $place->network_id, 'mounted_on_id' => $place->mounted_on_id, 'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($cables as $cable) {
                    $column = (int) $cable->from_place_id === $id ? 'from_place_id' : 'to_place_id';
                    $changes = [$column => $endId, 'revision' => (int) $cable->revision + 1, 'updated_at' => $now];
                    if ($place->kind === 'splitter') {
                        $changes['port'] = null;
                    }
                    $this->database->table('network_map_cables')->where('id', $cable->id)->update($changes);
                }
            }
            $this->database->table('network_map_places')->where('id', $id)->delete();
        });
    }

    public function deleteCable(int $id, int $revision): void
    {
        $this->database->transaction(function () use ($id, $revision): void {
            $this->lockedRow('network_map_cables', $id, $revision);
            $ends = $this->database->table('network_map_core_ends')->where('cable_id', $id)->get();
            $connectionIds = $ends->pluck('connection_id')->unique()->all();
            $this->database->table('network_map_connections')->whereIn('id', $connectionIds)->where('kind', 'splice')->delete();
            $this->database->table('network_map_core_ends')->where('cable_id', $id)->delete();
            $this->database->table('network_map_places')->whereIn('id', $ends->pluck('place_id')->unique()->all())->update([
                'revision' => $this->database->raw('revision + 1'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $this->database->table('network_map_cables')->where('id', $id)->delete();
        });
    }

    /** Locks the network, so it cannot be deleted while something is being put into it. */
    private function existingNetwork(int $id): int
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Choose a network.');
        }
        if (! $this->database->table('network_map_networks')->where('id', $id)->lockForUpdate()->exists()) {
            throw new InvalidArgumentException(NetworkStore::MISSING);
        }

        return $id;
    }

    private function lockedRow(string $table, int $id, ?int $revision): object
    {
        $row = $this->database->table($table)->where('id', $id)->lockForUpdate()->first();
        if (! $row) {
            throw new InvalidArgumentException('This map item no longer exists.');
        }
        if ($revision === null || (int) $row->revision !== $revision) {
            throw new StaleTopology;
        }

        return $row;
    }

    private function coordinate(mixed $value, int $limit): float
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || abs((float) $value) > $limit) {
            throw new InvalidArgumentException('Choose a valid map location.');
        }

        return round((float) $value, 7);
    }

    private function distance(mixed $value): float
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0 || (float) $value > 10000000) {
            throw new InvalidArgumentException('Enter a valid non-negative length.');
        }

        return round((float) $value, 2);
    }
}
