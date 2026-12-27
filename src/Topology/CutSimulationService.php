<?php

namespace Ispgrid\NetworkMaps\Topology;

final class CutSimulationService
{
    public function __construct(private readonly TraceService $trace, private readonly TopologyStore $store) {}

    /** @param list<int> $cutCableIds */
    public function simulate(array $cutCableIds): CutResult
    {
        $graph = $this->store->snapshot();
        $cuts = array_map('intval', array_values(array_unique($cutCableIds)));
        $affected = [];
        $unknown = [];
        foreach ($graph['places'] as $place) {
            if ($place['kind'] !== 'customer') {
                continue;
            }
            $id = (int) $place['id'];
            $before = $this->trace->trace($id, [], $graph);
            if ($before->status !== 'complete') {
                $unknown[] = $id;

                continue;
            }
            if ($this->trace->trace($id, $cuts, $graph)->status === 'cut') {
                $affected[] = $id;
            }
        }

        return new CutResult($affected, $unknown);
    }
}
