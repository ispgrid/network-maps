<?php

namespace Ispgrid\NetworkMaps\Topology;

use RuntimeException;

final class StaleTopology extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Someone else changed this. Look again and repeat.');
    }
}
