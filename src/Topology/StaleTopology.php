<?php

namespace Ispgrid\NetworkMaps\Topology;

use RuntimeException;

final class StaleTopology extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This item changed since you opened it. Reload it and review your changes.');
    }
}
