<?php

use Ispgrid\NetworkMaps\Topology\CableCutInService;
use Ispgrid\NetworkMaps\Topology\JoinService;
use Ispgrid\NetworkMaps\Topology\Socket;
use Ispgrid\NetworkMaps\Topology\SplitterService;
use Ispgrid\NetworkMaps\Topology\StaleTopology;
use Ispgrid\NetworkMaps\Topology\TopologyStore;

require_once __DIR__.'/../support.php';

beforeEach(function () {
    $this->database = mapDatabase();
    $this->pairs = fillFromFixture($this->database)['pairs'];
    $connection = $this->database->getConnection();
    $this->joins = new JoinService($connection);
    $this->splitters = new SplitterService($connection);
    $this->store = new TopologyStore($connection);
    $this->revision = fn (int $place): int => (int) $this->database->table('network_map_places')->where('id', $place)->value('revision');
    $this->join = fn (int $place, string $a, string $b) => $this->joins->join($place, [[$a, $b]], ($this->revision)($place));
});

it('reads and writes the short names of sockets', function (string $text) {
    expect((string) Socket::parse($text))->toBe($text);
})->with(['c12.3', 's7.in', 's7.2', 'd4.port.5', 'd5.pon.1', 'd5.in.2', 'd9.air']);

it('refuses text that is not a socket', function (string $text) {
    expect(fn () => Socket::parse($text))->toThrow(InvalidArgumentException::class, 'Choose something to join.');
})->with(['', 'c12', 'c0.1', 'c1.0', 'x1.2', 's7.out', 'd5.pon', 'd5.back.1', 'c1.2 ', "c1.2\n", 'c99999999999999999999.1']);

it('joins what fits and refuses the rest, from either side', function () {
    foreach ($this->pairs as ['why' => $why, 'place' => $place, 'a' => $a, 'b' => $b, 'ok' => $ok]) {
        foreach ([[$a, $b], [$b, $a]] as [$first, $second]) {
            $before = mapJoints($this->database);
            $revision = ($this->revision)($place);
            try {
                $this->joins->join($place, [[$first, $second]], $revision);
                $joined = true;
            } catch (InvalidArgumentException) {
                $joined = false;
            }
            expect($joined)->toBe($ok, "$why: $first with $second");
            expect(($this->revision)($place))->toBe($ok ? $revision + 1 : $revision);
            if ($ok) {
                expect(mapJoints($this->database))->toHaveCount(count($before) + 1);
                $this->joins->disconnect($place, [[$second, $first]], $revision + 1);
            }
            expect(mapJoints($this->database))->toBe($before);
        }
    }
});

it('stores an LIU port with its fibre at the back and its patch cord at the front', function () {
    ($this->join)(1, 'c1.3', 'd1.port.3');
    ($this->join)(1, 'd2.pon.3', 'd1.port.3');

    expect(mapJoints($this->database))->toContain('c1.3 d1.back.3', 'd1.front.3 d2.pon.3');
    expect(fn () => ($this->join)(1, 'c2.3', 'd1.port.3'))->toThrow(InvalidArgumentException::class, 'That port or core is already connected.');

    // Taking the patch cord off leaves the fibre at the back.
    $this->joins->disconnect(1, [['d1.port.3', 'd2.pon.3']], ($this->revision)(1));
    expect(mapJoints($this->database))->toContain('c1.3 d1.back.3')->not->toContain('d1.front.3 d2.pon.3');
});

it('refuses splitters that feed each other in a circle', function () {
    $third = $this->splitters->create(2, 2, 1);
    ($this->join)(2, 's1.1', 's2.in');
    ($this->join)(2, 's2.8', "s{$third}.in");

    expect(fn () => ($this->join)(2, "s{$third}.1", 's1.in'))->toThrow(InvalidArgumentException::class, 'Splitters cannot feed each other in a circle.');
});

it('allows two splitters in one box, each with its own port 1', function () {
    $second = $this->splitters->create(3, 4, 1);
    ($this->join)(3, 'c4.1', 's3.1');
    ($this->join)(3, 'c3.4', "s{$second}.1");

    expect(mapJoints($this->database))->toContain('c4.1 s3.1', "c3.4 s{$second}.1");
});

it('records which core of a drop the customer uses', function () {
    $this->database->table('network_map_cables')->where('id', 4)->update(['cores' => 2]);
    ($this->join)(3, 'c4.2', 's3.1');

    expect((int) $this->database->table('network_map_cables')->where('id', 4)->value('customer_core'))->toBe(2);
});

it('moves a customer to a free port and swaps two used ones', function () {
    $second = $this->splitters->create(3, 4, 1);
    ($this->join)(3, 'c4.1', 's3.1');
    ($this->join)(3, 'c3.4', 's3.2');

    $this->joins->swap(3, 's3.1', 's3.2', ($this->revision)(3));
    expect(mapJoints($this->database))->toContain('c3.4 s3.1', 'c4.1 s3.2');

    $this->joins->swap(3, "s{$second}.3", 's3.2', ($this->revision)(3));
    expect(mapJoints($this->database))->toContain("c4.1 s{$second}.3", 'c3.4 s3.1')->not->toContain('c4.1 s3.2');

    expect(fn () => $this->joins->swap(3, 's3.5', 's3.6', ($this->revision)(3)))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->joins->swap(3, 's3.1', 's3.9', ($this->revision)(3)))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->joins->swap(3, 's3.1', 's3.in', ($this->revision)(3)))->toThrow(InvalidArgumentException::class);
});

it('does not let a swap put a splitter behind itself', function () {
    ($this->join)(2, 's1.1', 's2.in');

    expect(fn () => $this->joins->swap(2, 's1.1', 's2.3', ($this->revision)(2)))->toThrow(InvalidArgumentException::class, 'Splitters cannot feed each other in a circle.');
    expect(mapJoints($this->database))->toContain('s2.in s1.1');
});

it('matches free cores by number and says how many it skipped', function () {
    ($this->join)(2, 'c1.1', 'c3.2');

    $result = $this->joins->matching(2, 1, 3, 2);

    expect($result)->toBe(['added' => 4, 'skipped' => 2, 'pairs' => [['c1.3', 'c3.3'], ['c1.4', 'c3.4'], ['c1.5', 'c3.5'], ['c1.6', 'c3.6']]]);
    // Undo takes exactly those off again, in one step.
    $this->joins->disconnect(2, $result['pairs'], 3);
    expect(($this->revision)(2))->toBe(4)
        ->and(array_values(array_filter(mapJoints($this->database), fn (string $joint): bool => str_starts_with($joint, 'c') && str_contains($joint, ' c'))))->toBe(['c1.1 c3.2']);
});

it('saves none of several joints when one does not fit', function () {
    $before = mapJoints($this->database);
    expect(fn () => $this->joins->join(2, [['c1.2', 'c3.2'], ['c1.2', 'c3.3']], 1))->toThrow(InvalidArgumentException::class);
    expect(mapJoints($this->database))->toBe($before)->and(($this->revision)(2))->toBe(1);
    expect(fn () => $this->joins->join(2, [], 1))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->joins->join(2, [['c1.2']], 1))->toThrow(InvalidArgumentException::class);
});

it('refuses a joint when someone else changed the place', function () {
    ($this->join)(2, 'c1.2', 'c3.2');

    expect(fn () => $this->joins->join(2, [['c1.3', 'c3.3']], 1))->toThrow(StaleTopology::class)
        ->and(fn () => $this->joins->disconnect(2, [['c1.2', 'c3.2']], 1))->toThrow(StaleTopology::class)
        ->and(fn () => $this->joins->matching(2, 1, 3, 1))->toThrow(StaleTopology::class);
    expect(fn () => $this->joins->disconnect(2, [['c1.2', 'c3.4']], 2))->toThrow(InvalidArgumentException::class, 'This joint no longer exists.');
});

it('removes the joints of a deleted cable and nothing else', function () {
    ($this->join)(2, 'c1.1', 's1.in');
    ($this->join)(2, 'c3.2', 's1.2');
    ($this->join)(2, 'c1.5', 'c3.5');

    $this->store->deleteCable(1, 1);

    expect(mapJoints($this->database))->toBe(['c3.2 s1.2', 'd1.front.1 d2.pon.1', 'd2.in.1 d3.port.1'])
        ->and($this->database->table('network_map_connections')->where('kind', '!=', 'splitter')->count())->toBe(2);
});

it('keeps a fibre joined at the POP when it is cut in two', function () {
    $closure = $this->store->savePlace(['network_id' => 1, 'kind' => 'closure', 'name' => 'Middle', 'latitude' => 21.15, 'longitude' => 79.085]);

    $result = (new CableCutInService($this->database->getConnection()))->cutIn(1, $closure['id'], 'A (1)', 'A (2)', 1, 1);

    expect(mapJoints($this->database))->toContain("c{$result['first']}.1 d1.back.1", "c{$result['first']}.1 c{$result['second']}.1");
});

it('saves a drop with its port in one step, or not at all', function () {
    $this->database->table('accounts')->insert([['id' => 12], ['id' => 13]]);
    $homes = array_map(fn (int $account): int => (int) $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'C', 'latitude' => 21.15, 'longitude' => 79.1, 'account_id' => $account])['id'], [12, 13]);
    $drop = ['kind' => 'drop', 'from_place_id' => 3, 'cores' => 1, 'join' => 's3.4'];

    $cable = $this->store->saveCable(['to_place_id' => $homes[0]] + $drop);
    expect(mapJoints($this->database))->toContain("c{$cable['id']}.1 s3.4");

    expect(fn () => $this->store->saveCable(['to_place_id' => $homes[1]] + $drop))->toThrow(InvalidArgumentException::class, 'That port or core is already connected.');
    expect($this->database->table('network_map_cables')->where('to_place_id', $homes[1])->exists())->toBeFalse();
});

it('removes a splitter only when nothing is joined to it', function () {
    ($this->join)(2, 's1.1', 's2.in');
    expect(fn () => $this->splitters->remove(2, 1, 2))->toThrow(InvalidArgumentException::class, 'Take its joints off first.')
        ->and(fn () => $this->splitters->remove(2, 2, 2))->toThrow(InvalidArgumentException::class, 'Take its joints off first.');
    $this->joins->disconnect(2, [['s1.1', 's2.in']], 2);
    $this->splitters->remove(2, 2, 3);
    expect($this->database->table('network_map_connections')->where('id', 2)->exists())->toBeFalse();
});

it('leaves the customer on the core that is joined when a second core of the drop is joined', function () {
    $this->database->table('network_map_cables')->where('id', 4)->update(['cores' => 2]);
    ($this->join)(3, 'c4.1', 's3.1');
    ($this->join)(3, 'c4.2', 's3.2');

    expect((int) $this->database->table('network_map_cables')->where('id', 4)->value('customer_core'))->toBe(1);
});
