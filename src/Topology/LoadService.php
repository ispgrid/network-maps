<?php

namespace Ispgrid\NetworkMaps\Topology;

/** How many customers depend on each core, port, PON, OLT input and cable. */
final class LoadService
{
    public function __construct(private readonly TraceService $trace) {}

    /** @return array<string, int> such as ['c12.3' => 4, 'd5.pon.1' => 4, 'k12' => 6], where k12 is the whole cable */
    public function counts(Graph $graph): array
    {
        return $this->read($graph)['counts'];
    }

    /** @return array{counts: array<string, int>, stops: array<int, array{at: int, reason: ?string}>} the counts, and where the record of each customer without a complete path stops */
    public function read(Graph $graph): array
    {
        $counts = [];
        $stops = [];
        $olts = [];
        foreach ($graph->places() as $id => $place) {
            if ($place['kind'] !== 'customer') {
                continue;
            }
            $trace = $this->trace->trace($id, [], $graph);
            if ($trace->status !== 'complete') {
                $stops[$id] = ['at' => $trace->lastPlaceId, 'reason' => $trace->reason];
            }
            $passed = [];
            foreach ($trace->hops as $hop) {
                $passed["c{$hop['cable_id']}.{$hop['core']}"] = true;
                $passed["k{$hop['cable_id']}"] = true;
                foreach ($hop['via'] as $socket) {
                    $passed[$socket] = true;
                    if ($socket[0] === Socket::SPLITTER) {
                        $passed[strstr($socket, '.', true).'.in'] = true;
                    } elseif (str_ends_with($socket, '.air')) {
                        $passed[strstr($socket, '.', true).'.in.1'] = true;
                    }
                }
            }
            foreach (array_keys($passed) as $socket) {
                $counts[$socket] = ($counts[$socket] ?? 0) + 1;
            }
            $end = $trace->end === null ? null : Socket::parse($trace->end);
            if ($end?->name === 'pon') {
                $olt = $end->id;
                $olts[$olt] = ($olts[$olt] ?? 0) + 1;
            }
        }
        // Any input can carry any customer of the OLT, so each input that is in use counts them all.
        foreach ($olts as $id => $customers) {
            $olt = $graph->device($id);
            for ($input = 1; $input <= (int) $olt['inputs']; $input++) {
                foreach ($graph->joined((int) $olt['place_id'], "d{$id}.in.{$input}") as $switchPort) {
                    $counts["d{$id}.in.{$input}"] = $customers;
                    $counts[$switchPort] = ($counts[$switchPort] ?? 0) + $customers;
                }
            }
        }

        return ['counts' => $counts, 'stops' => $stops];
    }
}
