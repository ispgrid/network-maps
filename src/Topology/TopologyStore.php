<?php

namespace Ispgrid\NetworkMaps\Topology;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final class TopologyStore
{
    /** What a cable can pass. */
    private const HOLDERS = ['pole', 'chamber'];

    /** What can be mounted on a pole or in a chamber. A building holds these and customers. */
    private const MOUNTED = ['closure', 'splitter', 'end'];

    public function __construct(private readonly ConnectionInterface $database) {}

    /** @return array{networks: list<array<string, mixed>>, places: list<array<string, mixed>>, cables: list<array<string, mixed>>, waypoints: list<array<string, mixed>>, connections: list<array<string, mixed>>, core_ends: list<array<string, mixed>>, devices: list<array<string, mixed>>} */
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
            'devices' => $rows('network_map_devices'),
        ];
    }

    /** @return array<string, mixed> */
    public function savePlace(array $input, ?int $id = null, ?int $revision = null): array
    {
        $kind = (string) ($input['kind'] ?? '');
        $name = trim((string) ($input['name'] ?? ''));
        if (! in_array($kind, ['pop', 'pole', 'chamber', 'building', 'tower', 'closure', 'splitter', 'customer', 'end'], true) || $name === '' || mb_strlen($name) > 120) {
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
                $allowed = match (true) {
                    in_array($pole?->kind, self::HOLDERS, true) => self::MOUNTED,
                    $pole?->kind === 'building' => [...self::MOUNTED, 'customer'],
                    default => [],
                };
                if (! in_array($kind, $allowed, true)) {
                    throw new InvalidArgumentException('Choose a pole, chamber or building for this equipment.');
                }
                $lat = $pole->latitude;
                $lng = $pole->longitude;
                $network = (int) $pole->network_id;
            } elseif (! $current) {
                $network = $this->existingNetwork((int) ($input['network_id'] ?? 0));
            }
            $values = [
                'network_id' => $network, 'kind' => $kind, 'name' => $name, 'latitude' => $lat, 'longitude' => $lng,
                'account_id' => $account, 'mounted_on_id' => $mounted, ...$this->floorAndFlat($pole ?? null, $kind, $input, $current),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($id === null) {
                $values['created_at'] = $values['updated_at'];
                if ($kind === 'building') {
                    $values['attributes'] = json_encode(BuildingService::size($input['floors'] ?? null, $input['flats'] ?? null));
                }
                $id = (int) $this->database->table('network_map_places')->insertGetId($values);
                if ($mounted !== null && in_array($kind, ['closure', 'splitter'], true)) {
                    $ends = $this->database->table('network_map_places')->where('mounted_on_id', $mounted)
                        ->where('kind', 'end')->lockForUpdate()->get();
                    if ($ends->count() > 1) {
                        throw new InvalidArgumentException('More than one loose end is here. Resolve them before adding equipment.');
                    }
                    if ($ends->count() === 1) {
                        $endId = (int) $ends->first()->id;
                        foreach (['from_place_id', 'to_place_id'] as $column) {
                            $this->database->table('network_map_cables')->where($column, $endId)->update([
                                $column => $id, 'revision' => $this->database->raw('revision + 1'), 'updated_at' => $values['updated_at'],
                            ]);
                        }
                        $this->database->table('network_map_places')->where('id', $id)->update(['notes' => $ends->first()->notes]);
                        $this->database->table('network_map_photos')->where('place_id', $endId)->update(['place_id' => $id]);
                        $this->database->table('network_map_places')->where('id', $endId)->delete();
                    }
                }
            } else {
                $values['revision'] = (int) $current->revision + 1;
                $this->database->table('network_map_places')->where('id', $id)->update($values);
                if (in_array($kind, [...self::HOLDERS, 'building'], true)) {
                    $this->database->table('network_map_places')->where('mounted_on_id', $id)->update([
                        'latitude' => $lat, 'longitude' => $lng, 'updated_at' => $values['updated_at'],
                        'revision' => $this->database->raw('revision + 1'),
                    ]);
                }
            }

            return (array) $this->database->table('network_map_places')->where('id', $id)->first();
        });
    }

    /**
     * Where in a building something is. What is not said stays as it was.
     *
     * @return array{floor: ?int, flat: ?string}
     */
    private function floorAndFlat(?object $building, string $kind, array $input, ?object $current): array
    {
        if ($building?->kind !== 'building') {
            return ['floor' => null, 'flat' => null];
        }
        $before = $current && (int) $current->mounted_on_id === (int) $building->id ? $current : null;
        $floor = (int) ($input['floor'] ?? $before?->floor ?? 0);
        if ($kind !== 'customer') {
            if ($floor < 0 || $floor > BuildingService::sizeOf($building)['floors']) {
                throw new InvalidArgumentException('Choose a floor of this building.');
            }

            return ['floor' => $floor, 'flat' => null];
        }
        $flat = (string) ($input['flat'] ?? $before?->flat);
        if (! BuildingService::hasFlat($building, $floor, $flat)) {
            throw new InvalidArgumentException('Choose a flat of this building.');
        }
        if ($this->database->table('network_map_places')->where('mounted_on_id', $building->id)->where('flat', $flat)->where('id', '!=', $current->id ?? 0)->exists()) {
            throw new InvalidArgumentException("Flat $flat is taken.");
        }

        return ['floor' => $floor, 'flat' => $flat];
    }

    public static function tableOf(string $type): string
    {
        return match ($type) {
            'place' => 'network_map_places',
            'cable' => 'network_map_cables',
            default => throw new InvalidArgumentException('Choose a place or a cable.'),
        };
    }

    /**
     * What the next technician should know. An empty note is forgotten.
     *
     * @return array<string, mixed>
     */
    public function saveNote(string $type, int $id, string $note, ?int $revision): array
    {
        $table = self::tableOf($type);
        $note = trim($note);
        if (mb_strlen($note) > 5000) {
            throw new InvalidArgumentException('A note can have up to 5,000 characters.');
        }

        return $this->database->transaction(function () use ($table, $id, $note, $revision): array {
            $this->lockedRow($table, $id, $revision);
            $this->database->table($table)->where('id', $id)->update([
                'notes' => $note === '' ? null : $note, 'revision' => $this->database->raw('revision + 1'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return (array) $this->database->table($table)->where('id', $id)->first();
        });
    }

    /** @return array<string, mixed> */
    public function movePlace(int $id, int $networkId, ?int $revision): array
    {
        return $this->database->transaction(function () use ($id, $networkId, $revision): array {
            $network = $this->existingNetwork($networkId);
            $place = $this->lockedRow('network_map_places', $id, $revision);
            if ($place->mounted_on_id !== null) {
                throw new InvalidArgumentException('This equipment follows what it is mounted on. Move that instead.');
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
            // Radio does not end at a pole, so it gets no loose end there.
            $poles = $this->database->table('network_map_places')->whereIn('id', ($input['kind'] ?? '') === 'radio' ? [] : $ids)->whereIn('kind', [...self::HOLDERS, 'building'])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach (['from_place_id', 'to_place_id'] as $column) {
                $pole = $poles->get((int) ($input[$column] ?? 0));
                if (! $pole) {
                    continue;
                }
                $ends = $this->database->table('network_map_places')->where('kind', 'end')->where('mounted_on_id', $pole->id)->lockForUpdate()->get();
                if ($ends->count() > 1) {
                    throw new InvalidArgumentException('More than one loose end is here. Select the correct end.');
                }
                $end = $ends->first();
                if (! $end) {
                    $created = $this->savePlace(['kind' => 'end', 'name' => mb_substr('Loose end '.($pole->kind === 'pole' ? 'on ' : 'in ').$pole->name, 0, 120), 'latitude' => $pole->latitude,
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
        if (! in_array($kind, ['feeder', 'distribution', 'drop', 'radio'], true) || ! $from || ! $to || $from === $to || $cores === false || $cores < 1 || $cores > 288 || $customerCore === false || ($customerCore !== null && ($customerCore < 1 || $customerCore > $cores)) || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Choose valid cable endpoints, type and core count.');
        }
        $route = $input['waypoints'] ?? null;
        if ($route !== null && (! is_array($route) || count($route) > 1000)) {
            throw new InvalidArgumentException('The cable route is invalid.');
        }
        if ($kind === 'radio' && ($cores !== 1 || $route)) {
            throw new InvalidArgumentException('A radio link has no cores and no route.');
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
            if ($current && ($current->kind === 'radio') !== ($kind === 'radio')) {
                throw new InvalidArgumentException('A radio line cannot become a cable, or the other way round.');
            }
            $this->checkRadio($kind, $endpoints->pluck('kind', 'id')->all(), $id);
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
                    if (isset($seen[$pole]) || ! $this->database->table('network_map_places')->where('id', $pole)->whereIn('kind', self::HOLDERS)->exists()) {
                        throw new InvalidArgumentException('Each pole or chamber on the route must exist and appear once.');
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
                'cores' => $cores, 'customer_core' => $customerCore, 'slack_metres' => $this->distance($input['slack_metres'] ?? ($current->slack_metres ?? 0)),
                'underground' => (bool) ($input['underground'] ?? $current->underground ?? false),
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
            if (isset($input['join'])) {
                $this->joinNewEnd($id, $customerCore, $input['join'], [$from, $to]);
            }

            return (array) $this->database->table('network_map_cables')->where('id', $id)->first();
        });
    }

    /**
     * Radio joins two sites, or a tower and a customer. A customer has cables or one radio line, not both.
     *
     * @param  array<int, string>  $ends  what is at both ends, by place
     */
    private function checkRadio(string $kind, array $ends, ?int $cableId): void
    {
        $customer = array_search('customer', $ends, true);
        $others = $customer === false ? collect() : $this->database->table('network_map_cables')->where('id', '!=', $cableId ?? 0)
            ->where(fn ($query) => $query->where('from_place_id', $customer)->orWhere('to_place_id', $customer))->pluck('kind');
        if ($kind !== 'radio') {
            if (in_array('tower', $ends, true)) {
                throw new InvalidArgumentException('Fibre to a tower is not supported yet.');
            }
            if ($others->contains('radio')) {
                throw new InvalidArgumentException('This customer is on radio. Remove the radio line first.');
            }

            return;
        }
        if ($customer !== false) {
            if (! in_array('tower', $ends, true)) {
                throw new InvalidArgumentException('Draw the radio line from a tower.');
            }
            if ($others->isNotEmpty()) {
                throw new InvalidArgumentException('This customer already has a cable or radio line.');
            }
        } elseif (array_diff($ends, ['pop', 'tower'])) {
            throw new InvalidArgumentException('A radio link joins two POPs or towers.');
        }
    }

    public function deletePlace(int $id, int $revision): void
    {
        $this->database->transaction(function () use ($id, $revision): void {
            $place = $this->lockedRow('network_map_places', $id, $revision);
            if ($this->database->table('network_map_places')->where('mounted_on_id', $id)->exists()
                || $this->database->table('network_map_waypoints')->where('pole_id', $id)->exists()) {
                throw new InvalidArgumentException($place->kind === 'building' ? 'Take everything out of this building first.' : 'Move equipment and cable routes away from here first.');
            }
            $cables = $this->database->table('network_map_cables')
                ->where(fn ($query) => $query->where('from_place_id', $id)->orWhere('to_place_id', $id))->lockForUpdate()->get();
            if ($cables->isNotEmpty()) {
                if (! in_array($place->kind, ['closure', 'splitter'], true)) {
                    throw new InvalidArgumentException('Remove its cables and radio links first.');
                }
                $now = date('Y-m-d H:i:s');
                $endId = (int) $this->database->table('network_map_places')->insertGetId([
                    'kind' => 'end', 'name' => 'Loose end', 'latitude' => $place->latitude, 'longitude' => $place->longitude,
                    'network_id' => $place->network_id, 'mounted_on_id' => $place->mounted_on_id, 'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($cables as $cable) {
                    $column = (int) $cable->from_place_id === $id ? 'from_place_id' : 'to_place_id';
                    $changes = [$column => $endId, 'revision' => (int) $cable->revision + 1, 'updated_at' => $now];
                    $this->database->table('network_map_cables')->where('id', $cable->id)->update($changes);
                }
            }
            $this->database->table('network_map_places')->where('id', $id)->delete();
        });
    }

    /** Writes down how much spare cable is coiled at a pole or chamber that the cable passes. */
    public function saveSpare(int $cableId, int $placeId, float $metres, int $revision): void
    {
        $metres = $this->distance($metres);
        $this->database->transaction(function () use ($cableId, $placeId, $metres, $revision): void {
            $this->lockedRow('network_map_cables', $cableId, $revision);
            $here = $this->database->table('network_map_waypoints')->where('cable_id', $cableId)->where('pole_id', $placeId);
            if (! (clone $here)->exists()) {
                throw new InvalidArgumentException('This cable does not pass here.');
            }
            $here->update(['loop_metres' => $metres]);
            $this->database->table('network_map_cables')->where('id', $cableId)->update([
                'revision' => $this->database->raw('revision + 1'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);
        });
    }

    public function deleteCable(int $id, int $revision): void
    {
        $this->database->transaction(function () use ($id, $revision): void {
            $this->lockedRow('network_map_cables', $id, $revision);
            $ends = $this->database->table('network_map_core_ends')->where('cable_id', $id)->get();
            // A radio link that another link feeds only gives up its own end. The rest of that connection stays.
            $feeds = $this->database->table('network_map_core_ends')->whereIn('connection_id', $ends->pluck('connection_id'))->orderBy('id')->get()->groupBy('connection_id')
                ->filter(fn ($rows): bool => $rows->count() > 2 && (int) $rows[0]->cable_id !== $id)->keys()->all();
            $connectionIds = $ends->pluck('connection_id')->unique()->diff($feeds)->all();
            $this->database->table('network_map_connections')->whereIn('id', $connectionIds)->where('kind', '!=', 'splitter')->delete();
            $this->database->table('network_map_core_ends')->where('cable_id', $id)->delete();
            $this->database->table('network_map_places')->whereIn('id', $ends->pluck('place_id')->unique()->all())->update([
                'revision' => $this->database->raw('revision + 1'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $this->database->table('network_map_cables')->where('id', $id)->delete();
        });
    }

    /**
     * Joins a fibre that was just drawn to the port it was drawn from.
     *
     * @param  list<int>  $ends
     */
    private function joinNewEnd(int $cableId, int $core, mixed $port, array $ends): void
    {
        $socket = Socket::parse(is_string($port) ? $port : '');
        $table = $socket->type === Socket::DEVICE ? 'network_map_devices' : 'network_map_connections';
        $place = $this->database->table('network_map_places')->whereIn('id', $ends)
            ->where('id', $this->database->table($table)->where('id', $socket->id)->value('place_id'))->first();
        if (! $place || $socket->type === Socket::CORE) {
            throw new InvalidArgumentException('Choose a port that exists here.');
        }
        (new JoinService($this->database))->join((int) $place->id, [[(string) Socket::core($cableId, $core), (string) $socket]], (int) $place->revision);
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
