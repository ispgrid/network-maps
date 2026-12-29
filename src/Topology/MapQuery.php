<?php

namespace Ispgrid\NetworkMaps\Topology;

use Illuminate\Database\ConnectionInterface;

final class MapQuery
{
    public function __construct(
        private readonly TopologyStore $store,
        private readonly ConnectionInterface $database,
        private readonly TraceService $trace,
    ) {}

    /**
     * The map as this person may see it. "customers_on" says how many customers depend on each socket and cable, and
     * "stops" where the record of a customer without a complete path ends. Both are null for staff who may not see
     * customers. For them "busy" lists the sockets that a customer uses, without who;
     * a core has two ends, so its place is written with it, such as "c3.2@7". "taken_flats" does the same for flats, as
     * building and flat, such as "12.203".
     *
     * @return array<string, mixed>
     */
    public function snapshot(bool $canViewCustomers): array
    {
        $snapshot = $this->store->snapshot();
        $snapshot['photos'] = $this->database->table('network_map_photos')->orderBy('id')->get(['id', 'place_id', 'cable_id'])
            ->map(fn (object $row): array => (array) $row)->all();
        if ($canViewCustomers) {
            $ids = array_values(array_filter(array_column($snapshot['places'], 'account_id')));
            $accounts = $this->database->table('accounts')->whereIn('id', $ids)->whereNull('deleted_at')
                ->select(['id', 'fullname', 'username', 'status_id', 'expiry'])->get()->keyBy('id');
            foreach ($snapshot['places'] as &$place) {
                if ($place['kind'] !== 'customer') {
                    continue;
                }
                $account = $accounts->get($place['account_id']);
                $place['name'] = $account ? ($account->fullname ?: $account->username) : 'Customer unavailable';
                $place['account'] = $account ? (array) $account : null;
            }
            unset($place);

            ['counts' => $counts, 'stops' => $stops] = (new LoadService($this->trace))->read(Graph::from($snapshot));

            return $snapshot + ['customers_on' => $counts, 'stops' => $stops, 'busy' => [], 'taken_flats' => []];
        }

        $flats = array_map(fn (array $place): string => "{$place['mounted_on_id']}.{$place['flat']}", array_filter($snapshot['places'], fn (array $place): bool => $place['flat'] !== null));
        $hidden = array_column(array_filter($snapshot['places'], fn (array $place): bool => $place['kind'] === 'customer'), 'id');
        $snapshot['places'] = array_values(array_filter($snapshot['places'], fn (array $place): bool => ! in_array($place['id'], $hidden, true)));
        $removedCables = array_column(array_filter($snapshot['cables'], fn (array $cable): bool => in_array($cable['from_place_id'], $hidden, true) || in_array($cable['to_place_id'], $hidden, true)), 'id');
        $snapshot['cables'] = array_values(array_filter($snapshot['cables'], fn (array $cable): bool => ! in_array($cable['id'], $removedCables, true)));
        $busy = [];
        foreach (Socket::joints($snapshot['connections'], $snapshot['core_ends']) as ['a' => $a, 'b' => $b, 'place' => $place]) {
            foreach ([[$a, $b], [$b, $a]] as [$one, $other]) {
                if ($one->type === Socket::CORE && in_array($one->id, $removedCables, true)) {
                    $busy[] = $other->type === Socket::CORE ? "{$other}@{$place}" : (string) $other;
                }
            }
        }
        // How many customers are on a sector is not for this person either.
        $onAir = array_column(array_filter($snapshot['core_ends'], fn (array $end): bool => in_array($end['cable_id'], $removedCables, true)), 'connection_id');
        $onAir = array_column(array_filter($snapshot['core_ends'], fn (array $end): bool => $end['socket'] === 'air' && in_array($end['connection_id'], $onAir, true)), 'connection_id');
        $snapshot['connections'] = array_values(array_filter($snapshot['connections'], fn (array $row): bool => ! in_array($row['id'], $onAir, true)));
        $snapshot['core_ends'] = array_values(array_filter($snapshot['core_ends'], fn (array $row): bool => ! in_array($row['connection_id'], $onAir, true)));
        foreach (['waypoints', 'core_ends'] as $key) {
            $snapshot[$key] = array_values(array_filter($snapshot[$key], fn (array $row): bool => ! in_array($row['cable_id'], $removedCables, true)));
        }

        $snapshot['photos'] = array_values(array_filter($snapshot['photos'], fn (array $photo): bool => ! in_array($photo['place_id'], $hidden, true) && ! in_array($photo['cable_id'], $removedCables, true)));

        return $snapshot + ['customers_on' => null, 'stops' => null, 'busy' => array_values(array_unique($busy)), 'taken_flats' => array_values($flats)];
    }
}
