<?php

namespace Ispgrid\NetworkMaps\Topology;

final class CutSimulationService
{
    public function __construct(private readonly TraceService $trace, private readonly TopologyStore $store) {}

    /** @param list<int> $cutCableIds */
    public function simulate(array $cutCableIds): CutResult
    {
        $graph = Graph::from($this->store->snapshot());
        $cuts = array_map('intval', array_values(array_unique($cutCableIds)));
        $affected = [];
        $unknown = [];
        foreach ($graph->places() as $id => $place) {
            if ($place['kind'] !== 'customer') {
                continue;
            }
            $trace = $this->trace->trace($id, [], $graph);
            if ($trace->status !== 'complete') {
                $unknown[] = $id;
            } elseif (array_intersect(array_column($trace->hops, 'cable_id'), $cuts)) {
                $affected[] = $id;
            }
        }

        return new CutResult($affected, $unknown);
    }
}
