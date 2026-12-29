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
     * The map as this person may see it. "customers_on" says how many customers depend on each socket and cable, and is
     * null for staff who may not see customers. For them "busy" lists the sockets that a customer uses, without who.
     *
     * @return array<string, mixed>
     */
    public function snapshot(bool $canViewCustomers): array
    {
        $snapshot = $this->store->snapshot();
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

            return $snapshot + ['customers_on' => (new LoadService($this->trace))->counts(Graph::from($snapshot)), 'busy' => []];
        }

        $hidden = array_column(array_filter($snapshot['places'], fn (array $place): bool => $place['kind'] === 'customer'), 'id');
        $snapshot['places'] = array_values(array_filter($snapshot['places'], fn (array $place): bool => ! in_array($place['id'], $hidden, true)));
        $removedCables = array_column(array_filter($snapshot['cables'], fn (array $cable): bool => in_array($cable['from_place_id'], $hidden, true) || in_array($cable['to_place_id'], $hidden, true)), 'id');
        $snapshot['cables'] = array_values(array_filter($snapshot['cables'], fn (array $cable): bool => ! in_array($cable['id'], $removedCables, true)));
        $busy = [];
        foreach (Socket::joints($snapshot['connections'], $snapshot['core_ends']) as ['a' => $a, 'b' => $b]) {
            foreach ([[$a, $b], [$b, $a]] as [$one, $other]) {
                if ($one->type === Socket::CORE && in_array($one->id, $removedCables, true)) {
                    $busy[] = (string) $other;
                }
            }
        }
        foreach (['waypoints', 'core_ends'] as $key) {
            $snapshot[$key] = array_values(array_filter($snapshot[$key], fn (array $row): bool => ! in_array($row['cable_id'], $removedCables, true)));
        }

        return $snapshot + ['customers_on' => null, 'busy' => $busy];
    }
}
