<?php

namespace Ispgrid\NetworkMaps\Topology;

final readonly class CutResult
{
    /** @param list<int> $affected
     * @param  list<int>  $unknown
     */
    public function __construct(public array $affected, public array $unknown) {}
}
