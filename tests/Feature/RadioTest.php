<?php

use Ispgrid\NetworkMaps\Topology\BreakFinder;
use Ispgrid\NetworkMaps\Topology\CutSimulationService;
use Ispgrid\NetworkMaps\Topology\DeviceService;
use Ispgrid\NetworkMaps\Topology\Graph;
use Ispgrid\NetworkMaps\Topology\JoinService;
use Ispgrid\NetworkMaps\Topology\LoadService;
use Ispgrid\NetworkMaps\Topology\PowerBudget;
use Ispgrid\NetworkMaps\Topology\Socket;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;

require_once __DIR__.'/../support.php';

/*
 * The radio part of tests/fixtures/joins.json: link 5 from POP 1 to tower 7, link 6 from there to tower 8, and line 7
 * from tower 7 to customer 9. Sectors 6 and 7 are on tower 7, sector 8 is on tower 8. Switch 3 is in the POP.
 */
beforeEach(function () {
    $this->database = mapDatabase();
    fillFromFixture($this->database);
    $connection = $this->database->getConnection();
    $this->database->table('accounts')->insert([['id' => 3, 'fullname' => 'Demo Ravi', 'username' => 'demo.ravi'], ['id' => 4, 'fullname' => 'Demo Sana', 'username' => 'demo.sana']]);
    $this->store = new TopologyStore($connection);
    $this->joins = new JoinService($connection);
    $this->devices = new DeviceService($connection);
    $this->trace = new TraceService($this->store);
    $this->revision = fn (int $place): int => (int) $connection->table('network_map_places')->where('id', $place)->value('revision');
    $this->join = fn (int $place, array ...$pairs) => $this->joins->join($place, $pairs, ($this->revision)($place));
    $this->apart = fn (int $place, array ...$pairs) => $this->joins->disconnect($place, $pairs, ($this->revision)($place));
    $this->customer = fn (int $account): int => (int) $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'x', 'latitude' => 21.19, 'longitude' => 79.081, 'account_id' => $account])['id'];
    $this->line = fn (int $from, int $to, array $more = []): array => $this->store->saveCable($more + ['kind' => 'radio', 'from_place_id' => $from, 'to_place_id' => $to, 'cores' => 1]);
    $this->at = fn (int $place): array => array_map(fn (array $joint): string => "{$joint['a']} {$joint['b']}", array_values(array_filter(
        Socket::joints($this->store->snapshot()['connections'], $this->store->snapshot()['core_ends']), fn (array $joint): bool => $joint['place'] === $place)));
});

it('lets one radio link feed two sectors', function () {
    ($this->join)(7, ['c5.1', 'd6.in.1'], ['d7.in.1', 'c5.1']);
    expect(($this->at)(7))->toBe(['c5.1 d6.in.1', 'c5.1 d7.in.1'])
        ->and(fn () => ($this->join)(7, ['c6.1', 'd6.in.1']))->toThrow(InvalidArgumentException::class, 'That port or core is already connected.');

    ($this->apart)(7, ['d6.in.1', 'c5.1']);
    expect(($this->at)(7))->toBe(['c5.1 d7.in.1']);
    ($this->apart)(7, ['c5.1', 'd7.in.1']);
    expect(($this->at)(7))->toBe([]);
});

it('lets a link that passes a tower also feed its sectors, whichever was joined first', function () {
    ($this->join)(7, ['c6.1', 'c5.1']);
    ($this->join)(7, ['c5.1', 'd6.in.1'], ['c5.1', 'd7.in.1']);
    expect(($this->at)(7))->toEqualCanonicalizing(['c5.1 c6.1', 'c5.1 d6.in.1', 'c5.1 d7.in.1'])
        ->and(fn () => ($this->join)(7, ['c6.1', 'd6.in.1']))->toThrow(InvalidArgumentException::class);
});

it('keeps the other joints of a link when one that it feeds is deleted', function () {
    ($this->join)(7, ['c5.1', 'd6.in.1'], ['c5.1', 'c6.1']);
    $this->store->deleteCable(6, 1);
    expect(($this->at)(7))->toBe(['c5.1 d6.in.1']);
    $this->store->deleteCable(5, 1);
    expect(($this->at)(7))->toBe([])->and($this->database->table('network_map_connections')->where('place_id', 7)->count())->toBe(0);
});

it('joins two sites, never a site to itself, a closure or a building', function () {
    $sites = 'A radio link joins two POPs or towers.';
    $building = (int) $this->store->savePlace(['network_id' => 1, 'kind' => 'building', 'name' => 'B', 'latitude' => 21, 'longitude' => 79, 'floors' => 1, 'flats' => 1])['id'];
    expect(($this->line)(1, 8)['kind'])->toBe('radio')
        ->and(fn () => ($this->line)(7, 7))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ($this->line)(7, 2))->toThrow(InvalidArgumentException::class, $sites)
        ->and(fn () => ($this->line)(7, $building))->toThrow(InvalidArgumentException::class, $sites)
        ->and(fn () => $this->store->saveCableWithPoleEnds(['kind' => 'radio', 'from_place_id' => 7, 'to_place_id' => $building, 'cores' => 1]))->toThrow(InvalidArgumentException::class, $sites)
        ->and($this->database->table('network_map_places')->where('kind', 'end')->count())->toBe(0)
        ->and(fn () => ($this->line)(1, 8, ['cores' => 2]))->toThrow(InvalidArgumentException::class, 'A radio link has no cores and no route.')
        ->and(fn () => ($this->line)(1, 8, ['waypoints' => [['latitude' => 21, 'longitude' => 79]]]))->toThrow(InvalidArgumentException::class, 'A radio link has no cores and no route.');
});

it('refuses a radio line to a customer who has a cable, and a cable to one on radio', function () {
    $new = ($this->customer)(3);
    expect(fn () => ($this->line)(7, 4))->toThrow(InvalidArgumentException::class, 'This customer already has a cable or radio line.')
        ->and(fn () => ($this->line)(8, 9))->toThrow(InvalidArgumentException::class, 'This customer already has a cable or radio line.')
        ->and(fn () => $this->store->saveCable(['kind' => 'drop', 'from_place_id' => 3, 'to_place_id' => 9, 'cores' => 1]))->toThrow(InvalidArgumentException::class, 'This customer is on radio. Remove the radio line first.')
        ->and(fn () => ($this->line)(1, $new))->toThrow(InvalidArgumentException::class, 'Draw the radio line from a tower.')
        ->and(fn () => $this->store->saveCable(['kind' => 'drop', 'from_place_id' => 7, 'to_place_id' => 9, 'cores' => 1], 7, 1))->toThrow(InvalidArgumentException::class, 'A radio line cannot become a cable, or the other way round.');
    $line = ($this->line)(8, $new, ['join' => 'd8.air']);
    expect(($this->at)(8))->toBe(["c{$line['id']}.1 d8.air"])
        ->and($this->store->saveCable(['name' => 'Renamed', 'kind' => 'radio', 'from_place_id' => 8, 'to_place_id' => $new, 'cores' => 1], (int) $line['id'], 1)['name'])->toBe('Renamed');
});

it('refuses fibre to a tower', function () {
    expect(fn () => $this->store->saveCable(['kind' => 'feeder', 'from_place_id' => 1, 'to_place_id' => 7, 'cores' => 12]))
        ->toThrow(InvalidArgumentException::class, 'Fibre to a tower is not supported yet.');
});

it('traces a radio customer to a switch port in the POP', function () {
    ($this->join)(7, ['c7.1', 'd6.air'], ['c5.1', 'd6.in.1'], ['c5.1', 'd7.in.1']);
    ($this->join)(1, ['c5.1', 'd3.port.4']);
    $trace = $this->trace->trace(9);

    expect([$trace->status, $trace->end, array_column($trace->hops, 'cable_id'), array_column($trace->hops, 'via')])->toBe(['complete', 'd3.port.4', [7, 5], [['d6.air'], ['d3.port.4']]]);
    expect((new PowerBudget)->estimate($trace))->toBeNull();
    $counts = (new LoadService($this->trace))->counts(Graph::from($this->store->snapshot()));
    expect([$counts['d6.air'], $counts['d6.in.1'], $counts['c5.1'], $counts['k5'], $counts['d3.port.4'], $counts['d7.in.1'] ?? 0])->toBe([1, 1, 1, 1, 1, 0]);
});

it('traces over two towers', function (array $order) {
    $new = ($this->customer)(3);
    $line = (int) ($this->line)(8, $new, ['join' => 'd8.air'])['id'];
    ($this->join)(8, ['c6.1', 'd8.in.1']);
    ($this->join)(7, ...$order);
    ($this->join)(1, ['c5.1', 'd3.port.4']);
    $trace = $this->trace->trace($new);

    expect([$trace->status, $trace->reason, array_column($trace->hops, 'cable_id'), $trace->end])->toBe(['complete', null, [$line, 6, 5], 'd3.port.4']);
})->with([
    'the link from the POP feeds all' => [[['c5.1', 'd6.in.1'], ['c5.1', 'c6.1']]],
    'the next link was joined first, and feeds a sector too' => [[['c6.1', 'd7.in.1'], ['c6.1', 'c5.1']]],
]);

it('says when a customer is on no sector and when a sector has no link', function () {
    $why = fn (): array => [$this->trace->trace(9)->status, $this->trace->trace(9)->lastPlaceId, $this->trace->trace(9)->reason];
    expect($why())->toBe(['incomplete', 7, 'The radio line reaches Tower Hill, but it is not on a sector.']);
    ($this->join)(7, ['c7.1', 'd6.air']);
    expect($why())->toBe(['incomplete', 7, 'Sector East is not joined to a radio link.']);
    ($this->join)(7, ['c5.1', 'd6.in.1']);
    expect($why())->toBe(['incomplete', 1, 'The radio link is not joined to anything at Demo POP.']);
    ($this->apart)(7, ['c5.1', 'd6.in.1']);
    ($this->join)(7, ['c6.1', 'd6.in.1']);
    ($this->join)(8, ['c6.1', 'd8.in.1']);
    expect($why())->toBe(['incomplete', 8, 'At Tower Lake this radio link only feeds sectors, so it does not lead to a POP.']);
});

it('stops when radio links go round in a circle', function () {
    $third = (int) $this->store->savePlace(['network_id' => 1, 'kind' => 'tower', 'name' => 'Third', 'latitude' => 21.18, 'longitude' => 79.09])['id'];
    $on = (int) ($this->line)(8, $third)['id'];
    $back = (int) ($this->line)($third, 7)['id'];
    ($this->join)(7, ['c7.1', 'd6.air'], ['c6.1', 'd6.in.1'], ['c6.1', "c$back.1"]);
    ($this->join)(8, ['c6.1', "c$on.1"]);
    ($this->join)($third, ["c$on.1", "c$back.1"]);

    expect([$this->trace->trace(9)->status, $this->trace->trace(9)->reason])->toBe(['incomplete', 'The record goes round in a loop.']);
});

it('finds who loses service without a radio link', function () {
    ($this->join)(7, ['c7.1', 'd6.air'], ['c5.1', 'd6.in.1']);
    ($this->join)(1, ['c5.1', 'd3.port.4']);
    $cuts = new CutSimulationService($this->trace, $this->store);

    expect($cuts->simulate([5])->affected)->toBe([9])->and($cuts->simulate([6])->affected)->toBe([]);
});

it('keeps sectors on towers and other equipment in POPs', function () {
    $sector = ['kind' => 'sector', 'name' => 'Sector North', 'direction' => 350, 'width' => 90, 'band' => '5'];
    $save = fn (int $place, array $change = [], ?int $id = null): array => $this->devices->save($place, $change + $sector, $id, ($this->revision)($place));
    $saved = $save(7);
    expect([$saved['kind'], (int) $saved['ports'], (int) $saved['inputs'], json_decode($saved['settings'], true)])->toBe(['sector', 0, 1, ['direction' => 350, 'width' => 90, 'band' => '5']])
        ->and(json_decode($save(7, ['width' => 360, 'band' => '2.4'], (int) $saved['id'])['settings'], true))->toBe(['direction' => 350, 'width' => 360, 'band' => '2.4'])
        ->and(fn () => $save(1))->toThrow(InvalidArgumentException::class, 'Sectors belong on a tower.')
        ->and(fn () => $this->devices->save(7, ['kind' => 'switch', 'name' => 'S', 'ports' => 8], null, ($this->revision)(7)))->toThrow(InvalidArgumentException::class, 'Equipment belongs in a POP.');
    foreach ([['direction' => 360], ['direction' => -1], ['direction' => 'x'], ['width' => 45], ['band' => '7']] as $wrong) {
        expect(fn () => $save(7, $wrong))->toThrow(InvalidArgumentException::class, 'Choose a direction, a width and a band.');
    }
    ($this->join)(7, ['c7.1', 'd6.air']);
    expect(fn () => $this->devices->remove(7, 6, ($this->revision)(7)))->toThrow(InvalidArgumentException::class, 'Take its joints off first.');
});

it('fits any number of customers on a sector', function () {
    ($this->join)(7, ['c7.1', 'd6.air']);
    foreach ([3, 4] as $account) {
        ($this->line)(7, ($this->customer)($account), ['join' => 'd6.air']);
    }
    expect(($this->at)(7))->toHaveCount(3)
        ->and(fn () => ($this->join)(7, ['c7.1', 'd7.air']))->toThrow(InvalidArgumentException::class, 'That port or core is already connected.');
});

it('does not look for a fibre break on radio', function () {
    expect(fn () => (new BreakFinder)->find(Graph::from($this->store->snapshot()), 1, 5, 1, 100.0))->toThrow(InvalidArgumentException::class, 'An OTDR only measures fibre. This is a radio link.');
});

it('moves a customer to another sector in one step, or not at all', function () {
    ($this->join)(7, ['c7.1', 'd6.air'], ['c5.1', 'd6.in.1']);
    $revision = ($this->revision)(7);
    $this->joins->moveToSector(7, 'c7.1', 'd7.air', $revision);
    expect(($this->at)(7))->toEqualCanonicalizing(['c5.1 d6.in.1', 'c7.1 d7.air'])->and(($this->revision)(7))->toBe($revision + 1);

    $before = ($this->at)(7);
    foreach ([['c7.1', 'd8.air'], ['c7.1', 'd6.in.1'], ['c5.1', 'd7.air'], ['c6.1', 'd7.air']] as [$line, $to]) {
        expect(fn () => $this->joins->moveToSector(7, $line, $to, $revision + 1))->toThrow(InvalidArgumentException::class);
    }
    expect(($this->at)(7))->toBe($before)->and(($this->revision)(7))->toBe($revision + 1);
});
