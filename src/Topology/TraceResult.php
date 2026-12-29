<?php

namespace Ispgrid\NetworkMaps\Topology;

final readonly class TraceResult
{
    /**
     * @param  list<array{cable_id: int, core: int, from_place_id: int, to_place_id: int, length_metres: float, via: list<string>}>  $hops
     * @param  ?string  $end  the PON the path ends at, such as "d5.pon.1", or the switch port of a radio path
     * @param  list<int>  $splitterRatios
     */
    public function __construct(
        public string $status,
        public int $lastPlaceId,
        public array $hops = [],
        public ?string $end = null,
        public array $splitterRatios = [],
        public int $splices = 0,
        public ?string $reason = null,
    ) {}
}
