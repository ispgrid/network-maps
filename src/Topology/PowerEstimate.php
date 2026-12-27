<?php

namespace Ispgrid\NetworkMaps\Topology;

final readonly class PowerEstimate
{
    public function __construct(
        public float $lengthMetres,
        public float $fibreLossDb,
        public float $splitterLossDb,
        public float $spliceLossDb,
        public float $connectorLossDb,
        public float $oltTransmitDbm,
        public float $estimatedReceiveDbm,
    ) {}
}
