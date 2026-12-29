<?php

namespace Ispgrid\NetworkMaps\Topology;

/** Follows a customer's core from the drop to the PON, through every joint that is recorded. Radio ends at a switch. */
final class TraceService
{
    private const MOST_HOPS = 200;

    public function __construct(private readonly TopologyStore $store) {}

    /** @param list<int> $cutCableIds */
    public function trace(int $customerPlaceId, array $cutCableIds = [], ?Graph $graph = null): TraceResult
    {
        $graph ??= Graph::from($this->store->snapshot());
        if (($graph->place($customerPlaceId)['kind'] ?? null) !== 'customer') {
            return new TraceResult('incomplete', $customerPlaceId, reason: __('This customer is not on the map.'));
        }
        $drops = array_values(array_filter($graph->cablesAt($customerPlaceId), fn (int $id): bool => in_array($graph->cable($id)['kind'], ['drop', 'radio'], true)));
        if (count($drops) !== 1) {
            return new TraceResult('incomplete', $customerPlaceId, reason: $drops ? __('More than one drop ends at this customer.') : __('No fibre is drawn to this customer.'));
        }

        $core = Socket::core($drops[0], (int) $graph->cable($drops[0])['customer_core']);
        $at = $customerPlaceId;
        $hops = [];
        $ratios = [];
        $splices = 0;
        $visited = [];
        $result = function (string $status, ?string $reason = null, ?string $end = null) use (&$at, &$hops, &$ratios, &$splices): TraceResult {
            return new TraceResult($status, $at, $hops, $end, $ratios, $splices, $reason);
        };
        while (true) {
            $cable = $graph->cable($core->id);
            if (! $cable || $core->number > (int) $cable['cores']) {
                return $result('incomplete', __('The record names a core that does not exist.'));
            }
            if (isset($visited["$core@$at"]) || count($hops) >= self::MOST_HOPS) {
                return $result('incomplete', __('The record goes round in a loop.'));
            }
            $visited["$core@$at"] = true;
            if (in_array($core->id, $cutCableIds, true)) {
                return $result('cut', __('This fibre is cut in the simulation.'));
            }
            $next = $at === (int) $cable['from_place_id'] ? (int) $cable['to_place_id'] : (int) $cable['from_place_id'];
            $length = $graph->length($core->id);
            if ($length === null) {
                return $result('incomplete', __('A point on the route of :cable has no location.', ['cable' => $graph->cableName($core->id)]));
            }
            $hops[] = ['cable_id' => $core->id, 'core' => $core->number, 'from_place_id' => $at, 'to_place_id' => $next, 'length_metres' => $length, 'via' => []];
            $at = $next;

            // Through the joints of this place, until another cable leaves it or the path ends here.
            $here = $core;
            $before = null;
            do {
                $others = array_values(array_filter($graph->joined($at, (string) $here), fn (string $other): bool => $other !== $before));
                $radio = $here->type === Socket::CORE && $graph->cable($here->id)['kind'] === 'radio';
                if ($radio && $others) {
                    // A link can feed sectors here too. The way on is the other link.
                    $links = array_values(array_filter($others, fn (string $other): bool => $other[0] === Socket::CORE));
                    if (! $links && Socket::parse($others[0])->name === 'in') {
                        return $result('incomplete', __('At :name this radio link only feeds sectors, so it does not lead to a POP.', ['name' => $graph->place($at)['name']]));
                    }
                    $others = $links ?: $others;
                }
                if (count($others) !== 1) {
                    return $result('incomplete', $others ? __('The record of this place has two joints on one port.') : $this->missing($graph, $here, $graph->place($at)));
                }
                $to = Socket::parse($others[0]);
                if ($graph->place($at)['kind'] === 'closure' || ($here->type === Socket::CORE && $to->type === Socket::CORE)) {
                    $splices++;
                }
                $before = (string) $here;
                $here = $to;
                if ($to->name === 'air') {
                    $hops[count($hops) - 1]['via'][] = (string) $to;
                    $here = new Socket(Socket::DEVICE, $to->id, 'in', 1);
                    $before = null;
                } elseif ($to->type === Socket::SPLITTER) {
                    $ratio = (int) ($graph->splitter($to->id)['ratio'] ?? 0);
                    if ($to->number === null) {
                        return $result('incomplete', __('This core feeds a splitter, so it does not lead to a PON.'));
                    }
                    if ($to->number > $ratio || isset($visited["s{$to->id}"])) {
                        return $result('incomplete', isset($visited["s{$to->id}"]) ? __('The record goes round in a loop.') : __('The record names a splitter port that does not exist.'));
                    }
                    $visited["s{$to->id}"] = true;
                    $ratios[] = $ratio;
                    $hops[count($hops) - 1]['via'][] = (string) $to;
                    $here = new Socket(Socket::SPLITTER, $to->id, 'in', null);
                    $before = null;
                } elseif ($to->type === Socket::DEVICE) {
                    $device = $graph->device($to->id);
                    if (($device['kind'] ?? null) === 'switch' && ! $radio) {
                        return $result('incomplete', __('This core goes to :name, not to a PON.', ['name' => $device['name']]));
                    }
                    $hops[count($hops) - 1]['via'][] = (string) $to;
                    if ($to->name === 'pon' || $radio) {
                        return $result('complete', end: (string) $to);
                    }
                }
            } while ($here->type !== Socket::CORE);
            $core = $here;
        }
    }

    /** @param array<string, mixed> $place */
    private function missing(Graph $graph, Socket $socket, array $place): string
    {
        if ($socket->type === Socket::CORE && $graph->cable($socket->id)['kind'] === 'radio') {
            $ends = array_map(fn (string $end): string => $graph->place((int) $graph->cable($socket->id)[$end])['kind'], ['from_place_id', 'to_place_id']);

            return in_array('customer', $ends, true) ? __('The radio line reaches :name, but it is not on a sector.', ['name' => $place['name']])
                : __('The radio link is not joined to anything at :name.', ['name' => $place['name']]);
        }
        if ($socket->type === Socket::DEVICE && $socket->name === 'in') {
            return __(':name is not joined to a radio link.', ['name' => $graph->device($socket->id)['name']]);
        }
        if ($socket->type === Socket::CORE && $graph->cable($socket->id)['kind'] === 'drop') {
            return $place['kind'] === 'splitter' ? __('The fibre reaches :name, but it is not on a port.', ['name' => $place['name']])
                : __('The fibre reaches :name, but it is not joined to anything there.', ['name' => $place['name']]);
        }

        return match ($socket->type) {
            Socket::CORE => __('Core :core of :cable is not joined to anything here.', ['core' => $socket->number, 'cable' => $graph->cableName($socket->id)]),
            Socket::SPLITTER => __('Nothing is joined to the input of the 1::ratio splitter.', ['ratio' => $graph->splitter($socket->id)['ratio'] ?? '?']),
            default => __(':name port :port is not joined to a PON.', ['name' => $graph->device($socket->id)['name'] ?? '?', 'port' => $socket->number]),
        };
    }
}
