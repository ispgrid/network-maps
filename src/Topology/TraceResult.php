<?php

namespace Ispgrid\NetworkMaps\Topology;

final readonly class TraceResult
{
    /** @param list<array<string, mixed>> $hops
     * @param  list<int>  $splitterRatios
     */
    public function __construct(
        public string $status,
        public int $lastPlaceId,
        public array $hops = [],
        public ?string $pon = null,
        public array $splitterRatios = [],
        public int $splices = 0,
        public ?string $reason = null,
    ) {}
}
