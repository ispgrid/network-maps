<?php

namespace Ispgrid\NetworkMaps\Topology;

final class PowerBudget
{
    public function estimate(TraceResult $trace): ?PowerEstimate
    {
        // A path that does not end at a PON is a radio path, for which this sum says nothing.
        if ($trace->status !== 'complete' || Socket::parse((string) $trace->end)->name !== 'pon') {
            return null;
        }
        $losses = [2 => 3.7, 4 => 7.3, 8 => 10.5, 16 => 13.7, 32 => 17.1, 64 => 20.5];
        $length = array_sum(array_column($trace->hops, 'length_metres'));
        $fibre = $length / 1000 * 0.35;
        $splitter = 0.0;
        foreach ($trace->splitterRatios as $ratio) {
            if (! isset($losses[$ratio])) {
                return null;
            }
            $splitter += $losses[$ratio];
        }
        $splice = $trace->splices * 0.1;
        $connectors = 1.0;
        $transmit = 4.0;

        return new PowerEstimate($length, $fibre, $splitter, $splice, $connectors, $transmit, $transmit - $fibre - $splitter - $splice - $connectors);
    }
}
