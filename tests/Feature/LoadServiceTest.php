<?php

use Ispgrid\NetworkMaps\Topology\Graph;
use Ispgrid\NetworkMaps\Topology\LoadService;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;

require_once __DIR__.'/../support.php';

/** A POP with an LIU and an OLT, and boxes of eight customers behind closures, as rows of the snapshot. */
function bigNetwork(int $boxes): array
{
    $graph = array_fill_keys(['networks', 'places', 'cables', 'waypoints', 'connections', 'core_ends', 'devices'], []);
    $place = function (int $id, string $kind) use (&$graph): void {
        $graph['places'][] = ['id' => $id, 'network_id' => 1, 'kind' => $kind, 'name' => "P{$id}", 'latitude' => 21 + $id / 100000, 'longitude' => 79];
    };
    $cable = function (int $id, string $kind, int $from, int $to, int $cores) use (&$graph): void {
        $graph['cables'][] = ['id' => $id, 'kind' => $kind, 'name' => "C{$id}", 'from_place_id' => $from, 'to_place_id' => $to, 'cores' => $cores, 'customer_core' => 1, 'slack_metres' => 0, 'loop_from_metres' => 0, 'loop_to_metres' => 0];
        foreach ([1, 2, 3] as $position) {
            $graph['waypoints'][] = ['cable_id' => $id, 'position' => $position, 'pole_id' => null, 'latitude' => 21, 'longitude' => 79, 'loop_metres' => 0];
        }
    };
    $connection = function (int $place, string $kind, ?int $ratio, array ...$ends) use (&$graph): void {
        $id = count($graph['connections']) + 1;
        $graph['connections'][] = ['id' => $id, 'place_id' => $place, 'kind' => $kind, 'ratio' => $ratio];
        foreach ($ends as $end) {
            $graph['core_ends'][] = $end + ['id' => count($graph['core_ends']) + 1, 'connection_id' => $id, 'place_id' => $place, 'cable_id' => null, 'core_number' => null,
                'role' => null, 'port_number' => null, 'device_id' => null, 'socket' => null, 'socket_number' => null, 'splitter_id' => null];
        }
    };
    $core = fn (int $cable, int $number): array => ['cable_id' => $cable, 'core_number' => $number];
    $port = fn (int $device, string $socket, int $number): array => ['device_id' => $device, 'socket' => $socket, 'socket_number' => $number];
    $place(1, 'pop');
    $graph['devices'] = [['id' => 1, 'place_id' => 1, 'kind' => 'liu', 'name' => 'LIU 1', 'ports' => 288, 'inputs' => 0], ['id' => 2, 'place_id' => 1, 'kind' => 'olt', 'name' => 'OLT 1', 'ports' => 288, 'inputs' => 4], ['id' => 3, 'place_id' => 1, 'kind' => 'switch', 'name' => 'Switch 1', 'ports' => 8, 'inputs' => 0]];
    $place(2, 'closure');
    $cable(1, 'feeder', 1, 2, 288);
    $connection(1, 'patch', null, $port(3, 'port', 1), $port(2, 'in', 1));
    for ($box = 1; $box <= $boxes; $box++) {
        $connection(1, 'patch', null, $core(1, $box), $port(1, 'back', $box));
        $connection(1, 'patch', null, $port(1, 'front', $box), $port(2, 'pon', $box));
        $place(100 + $box, 'splitter');
        $cable(100 + $box, 'distribution', 2, 100 + $box, 12);
        $connection(2, 'splice', null, $core(1, $box), $core(100 + $box, 1));
        $drops = [];
        for ($i = 1; $i <= 8; $i++) {
            $id = 1000 + $box * 10 + $i;
            $place($id, 'customer');
            $cable($id, 'drop', 100 + $box, $id, 1);
            $drops[] = ['role' => 'output', 'port_number' => $i] + $core($id, 1);
        }
        $connection(100 + $box, 'splitter', 8, ['role' => 'input'] + $core(100 + $box, 1), ...$drops);
    }

    return $graph;
}

beforeEach(function () {
    $this->database = mapDatabase();
    $this->loads = new LoadService(new TraceService(new TopologyStore($this->database->getConnection())));
});

it('counts customers on cores, ports, PONs, inputs and cables', function () {
    $counts = $this->loads->counts(Graph::from(bigNetwork(2)));

    expect(array_intersect_key($counts, array_flip(['c1.1', 'c1.2', 'k1', 'k101', 'c101.1', 'd1.port.1', 'd2.pon.2', 'd2.in.1', 'd3.port.1', 'k1011', 'c1.3'])))
        ->toEqual(['c1.1' => 8, 'c1.2' => 8, 'k1' => 16, 'k101' => 8, 'c101.1' => 8, 'd1.port.1' => 8, 'd2.pon.2' => 8, 'd2.in.1' => 16, 'd3.port.1' => 16, 'k1011' => 1]);
});

it('counts a customer as far as the record goes', function () {
    $graph = bigNetwork(1);
    $graph['connections'] = array_filter($graph['connections'], fn (array $connection): bool => $connection['place_id'] !== 2);

    $counts = $this->loads->counts(Graph::from($graph));

    expect($counts['k101'])->toBe(8)->and($counts)->not->toHaveKeys(['k1', 'd2.pon.1', 'd2.in.1']);
});

it('counts 2,000 customers in under two seconds', function () {
    $graph = bigNetwork(250);
    $started = microtime(true);
    $counts = $this->loads->counts(Graph::from($graph));

    expect(microtime(true) - $started)->toBeLessThan(2.0)->and($counts['k1'])->toBe(2000);
});
