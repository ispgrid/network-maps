<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Ispgrid\NetworkMaps\Livewire\MapPage;
use Ispgrid\NetworkMaps\Topology\BreakFinder;
use Ispgrid\NetworkMaps\Topology\BreakResult;
use Ispgrid\NetworkMaps\Topology\Graph;
use Ispgrid\NetworkMaps\Topology\JoinService;
use Ispgrid\NetworkMaps\Topology\MapQuery;
use Ispgrid\NetworkMaps\Topology\SplitterService;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;

require_once __DIR__.'/../support.php';

const METRES_IN_A_DEGREE = 6371000 * M_PI / 180;

/*
 * A straight line. The numbers are metres from the POP:
 *   POP 0, Pole A 100 with 20 m coiled, Pole B 200, JC-1 300 with 10 m coiled, JC-2 600, Box 1000.
 * So the feeder is 330 m, the second cable 300 m, the third 400 m, and the box is 1,030 m of fibre away.
 * Drops: port 1 is 50 m, port 2 is 100 m, and port 3 feeds a second splitter with a drop of 200 m on its port 1.
 */
beforeEach(function () {
    $this->database = mapDatabase();
    $connection = $this->database->getConnection();
    $this->store = new TopologyStore($connection);
    $joins = new JoinService($connection);
    $revision = fn (int $id): int => (int) $connection->table('network_map_places')->where('id', $id)->value('revision');
    $this->place = fn (string $kind, string $name, float $metres, array $more = []): int => (int) $this->store->savePlace(['network_id' => 1, 'kind' => $kind, 'name' => $name, 'latitude' => 0, 'longitude' => $metres / METRES_IN_A_DEGREE] + $more)['id'];
    $this->cable = fn (int $from, int $to, array $more = []): int => (int) $this->store->saveCable($more + ['name' => '', 'kind' => 'distribution', 'from_place_id' => $from, 'to_place_id' => $to, 'cores' => 4, 'waypoints' => []])['id'];
    $this->join = fn (int $place, string $a, string $b) => $joins->join($place, [[$a, $b]], $revision($place));

    $this->pop = ($this->place)('pop', 'POP', 0);
    $this->poleA = ($this->place)('pole', 'Pole A', 100);
    $this->poleB = ($this->place)('pole', 'Pole B', 200);
    $this->first = ($this->place)('closure', 'JC-1', 300);
    $this->second = ($this->place)('closure', 'JC-2', 600);
    $this->box = ($this->place)('splitter', 'Box', 1000);
    $this->feeder = ($this->cable)($this->pop, $this->first, ['kind' => 'feeder', 'loop_to_metres' => 10, 'waypoints' => [['pole_id' => $this->poleA, 'loop_metres' => 20], ['pole_id' => $this->poleB, 'loop_metres' => 0]]]);
    $this->middle = ($this->cable)($this->first, $this->second);
    // Drawn the other way round, as happens in real records.
    $this->last = ($this->cable)($this->box, $this->second);
    ($this->join)($this->first, "c{$this->feeder}.1", "c{$this->middle}.3");
    ($this->join)($this->second, "c{$this->middle}.3", "c{$this->last}.2");

    $this->find = fn (float $metres, ?int $place = null, ?int $cable = null, int $core = 1): BreakResult => (new BreakFinder)->find(Graph::from($this->store->snapshot()), $place ?? $this->pop, $cable ?? $this->feeder, $core, $metres);
    $this->split = function () use ($connection, $revision): void {
        $splitters = new SplitterService($connection);
        $this->one = $splitters->create($this->box, 4, $revision($this->box));
        $this->two = $splitters->create($this->box, 4, $revision($this->box));
        ($this->join)($this->box, "c{$this->last}.2", "s{$this->one}.in");
        ($this->join)($this->box, "s{$this->one}.3", "s{$this->two}.in");
        $this->homes = $this->drops = [];
        foreach ([[1050, "s{$this->one}.1"], [1100, "s{$this->one}.2"], [1200, "s{$this->two}.1"]] as $i => [$metres, $port]) {
            $this->database->table('accounts')->insert(['id' => $i + 1, 'fullname' => "Demo $i", 'username' => "demo.$i"]);
            $this->homes[] = $home = ($this->place)('customer', "Demo $i", $metres, ['account_id' => $i + 1]);
            $this->drops[] = $drop = ($this->cable)($this->box, $home, ['kind' => 'drop', 'cores' => 1]);
            ($this->join)($this->box, "c$drop.1", $port);
        }
    };
});

/** Metres from the POP, as the crow flies. */
function along(array $point): float
{
    return round($point['longitude'] * METRES_IN_A_DEGREE, 1);
}

it('gives the points of a route from either end', function () {
    $graph = Graph::from($this->store->snapshot());
    $shape = fn (array $route): array => array_map(fn (array $point): array => [along($point), $point['place_id'], $point['loop_metres']], $route);

    $forward = [[0.0, $this->pop, 0.0], [100.0, $this->poleA, 20.0], [200.0, $this->poleB, 0.0], [300.0, $this->first, 10.0]];
    expect($shape($graph->route($this->feeder, $this->pop)))->toBe($forward)
        ->and($shape($graph->route($this->feeder, $this->first)))->toBe(array_reverse($forward))
        ->and($graph->length($this->feeder))->toEqualWithDelta(330, 0.01);
});

it('finds the spot on the first cable', function () {
    $found = ($this->find)(60);
    $spot = $found->spots[0];

    expect($found->spots)->toHaveCount(1)->and([$spot['cable_id'], $spot['core'], $spot['from_place_id']])->toBe([$this->feeder, 1, $this->pop])
        ->and($spot['into_metres'])->toEqualWithDelta(60, 0.01)->and(along($spot))->toBe(60.0)
        ->and($spot['near_place_id'])->toBe($this->poleA)->and($spot['near_metres'])->toEqualWithDelta(40, 0.01)
        ->and($spot['coil'])->toBeFalse()->and($spot['port'])->toBeNull()->and($found->over)->toBe(0.0)->and($found->splitterId)->toBeNull();
});

it('goes on through splices and names the cable it is in', function () {
    $spot = ($this->find)(850)->spots[0];

    // 850 less 330 and 300 leaves 220 m after the second closure.
    expect([$spot['cable_id'], $spot['core'], $spot['from_place_id']])->toBe([$this->last, 2, $this->second])
        ->and($spot['into_metres'])->toEqualWithDelta(220, 0.01)->and(along($spot))->toBe(820.0)
        ->and($spot['near_place_id'])->toBe($this->box)->and($spot['near_metres'])->toEqualWithDelta(180, 0.01);
});

it('goes the other way when measured from the other end', function () {
    $spot = ($this->find)(150, $this->second, $this->middle, 3)->spots[0];
    expect(along($spot))->toBe(450.0)->and($spot['from_place_id'])->toBe($this->second);

    // Through JC-1: 300 m of cable, then the 10 m coil, then 40 m towards the POP.
    $spot = ($this->find)(350, $this->second, $this->middle, 3)->spots[0];
    expect(along($spot))->toBe(260.0)->and([$spot['cable_id'], $spot['core']])->toBe([$this->feeder, 1]);
});

it('counts coiled cable where it hangs', function () {
    foreach ([[100.5, true, 100.0], [119.5, true, 100.0], [121, false, 101.0], [325, true, 300.0]] as [$metres, $coil, $at]) {
        $spot = ($this->find)($metres)->spots[0];
        expect([$spot['coil'], along($spot)])->toBe([$coil, $at]);
    }
    expect(($this->find)(110)->spots[0])->toMatchArray(['near_place_id' => $this->poleA, 'near_metres' => 0.0]);
});

it('names the coils that it counted on the way', function () {
    $coils = fn (float $metres): array => ($this->find)($metres)->spots[0]['coils'];

    expect($coils(90))->toBe([])
        ->and($coils(110))->toBe([])
        ->and($coils(400))->toBe([['place_id' => $this->poleA, 'metres' => 20.0], ['place_id' => $this->first, 'metres' => 10.0]]);
});

it('spreads spare length without a place along the cable', function () {
    $end = ($this->place)('end', 'End', 100, []);
    $cable = ($this->cable)($this->pop, $end, ['slack_metres' => 20]);

    expect(along(($this->find)(60, cable: $cable)->spots[0]))->toBe(50.0)->and(along(($this->find)(120, cable: $cable)->spots[0]))->toBe(100.0);
});

it('gives how far to look', function (float $metres, int $near, int $wide) {
    $found = ($this->find)($metres);

    expect([$found->near, $found->wide])->toBe([$near, $wide]);
})->with([[850, 26, 68], [100, 5, 10], [20, 5, 10]]);

it('marks the stretch across a joint and stops it at the ends', function () {
    // 640 m is 10 m into the third cable. 51 m each way reaches back over JC-2.
    $stretch = ($this->find)(640)->spots[0]['stretch'];
    expect(round(along($stretch[0])))->toBe(559.0)->and(round(along(end($stretch))))->toBe(661.0)
        ->and(array_map(along(...), $stretch))->toContain(600.0);

    $stretch = ($this->find)(5)->spots[0]['stretch'];
    expect(along($stretch[0]))->toBe(0.0)->and(along(end($stretch)))->toBe(15.0);
    $stretch = ($this->find)(1025)->spots[0]['stretch'];
    expect(along(end($stretch)))->toBe(1000.0);
});

it('draws the way from the place of measuring to the spot', function () {
    $line = array_map(along(...), ($this->find)(640)->spots[0]['line']);

    expect($line[0])->toBe(0.0)->and(end($line))->toBe(610.0)->and($line)->toBe(array_values(array_unique($line)))->toContain(100.0, 200.0, 300.0, 600.0);
});

it('lists every drop that is long enough after a splitter, also behind a second splitter', function () {
    ($this->split)();
    $list = fn (float $metres): array => array_map(fn (array $spot): array => [$spot['port'], $spot['customer_place_id'], along($spot)], ($this->find)($metres)->spots);

    expect($list(1070))->toBe([["s{$this->one}.1", $this->homes[0], 1040.0], ["s{$this->one}.2", $this->homes[1], 1040.0], ["s{$this->two}.1", $this->homes[2], 1040.0]])
        ->and($list(1110))->toBe([["s{$this->one}.2", $this->homes[1], 1080.0], ["s{$this->two}.1", $this->homes[2], 1080.0]])
        ->and($list(1200))->toBe([["s{$this->two}.1", $this->homes[2], 1170.0]]);
    $found = ($this->find)(1070);
    expect([$found->splitterId, $found->stoppedAtPlaceId])->toBe([$this->one, $this->box]);

    // Longer than every drop: how far the longest goes.
    $found = ($this->find)(1500);
    expect($found->spots)->toBe([])->and($found->total)->toEqualWithDelta(1230, 0.01)->and($found->over)->toEqualWithDelta(270, 0.01)
        ->and([$found->splitterId, $found->stoppedAtPlaceId])->toBe([$this->one, $this->box]);
});

it('goes from a customer towards the POP through one port', function () {
    ($this->split)();
    // 200 m of drop, both splitters, then 100 m of the third cable.
    $found = ($this->find)(300, $this->homes[2], $this->drops[2]);

    expect($found->spots)->toHaveCount(1)->and(along($found->spots[0]))->toBe(900.0)->and($found->spots[0]['cable_id'])->toBe($this->last)
        ->and($found->splitterId)->toBeNull();
});

it('says how far the recorded fibre goes when the reading is longer', function () {
    $found = ($this->find)(1100);

    expect($found->spots)->toBe([])->and($found->total)->toEqualWithDelta(1030, 0.01)->and($found->over)->toEqualWithDelta(70, 0.01)
        ->and($found->stoppedAtPlaceId)->toBe($this->box)->and($found->splitterId)->toBeNull();
});

it('stops in the POP, behind an LIU', function () {
    fillFromFixture($database = mapDatabase());
    $graph = Graph::from((new TopologyStore($database->getConnection()))->snapshot());
    $found = (new BreakFinder)->find($graph, 2, 1, 1, 100000);

    expect($found->spots)->toBe([])->and($found->stoppedAtPlaceId)->toBe(1);
});

it('puts a reading on a pole or on a cable without length in one place', function () {
    $spot = ($this->find)(220)->spots[0];
    expect(along($spot))->toBe(200.0)->and($spot['near_place_id'])->toBe($this->poleB)->and($spot['near_metres'])->toEqualWithDelta(0, 0.01);

    $here = ($this->place)('closure', 'JC-Here', 0);
    $cable = ($this->cable)($this->pop, $here, ['slack_metres' => 15]);
    expect(along(($this->find)(10, cable: $cable)->spots[0]))->toBe(0.0);
});

it('does not go round for ever in a record that loops', function () {
    $a = ($this->cable)($this->first, $this->second);
    $b = ($this->cable)($this->first, $this->second);
    ($this->join)($this->first, "c$a.1", "c$b.1");
    ($this->join)($this->second, "c$a.1", "c$b.1");

    $found = ($this->find)(150000, $this->first, $a);
    expect($found->spots)->toBe([])->and($found->total)->toBeLessThan(1000.0);
});

it('refuses a reading that cannot be', function (float $metres) {
    expect(fn () => ($this->find)($metres))->toThrow(InvalidArgumentException::class, 'Enter the distance in metres.');
})->with([0.0, -5.0, 200000.5, NAN, INF]);

it('refuses a core that does not end there', function (string $place, int $core) {
    expect(fn () => ($this->find)(50, $this->{$place}, core: $core))->toThrow(InvalidArgumentException::class, 'Choose a core that ends here.');
})->with([['poleA', 1], ['second', 1], ['pop', 5], ['pop', 0]]);

it('finds a break for view-only staff and names no hidden customer', function () {
    ($this->split)();
    $connection = $this->database->getConnection();
    $app = new Application(dirname(__DIR__, 2));
    $gate = new class
    {
        public bool $customers = false;

        public function authorize(string $ability, mixed $arguments = []): Response
        {
            return $ability === 'view-network-maps' ? Response::allow() : throw new AuthorizationException;
        }
    };
    $app->instance(Gate::class, $gate);
    $app->instance('translator', new Translator(new ArrayLoader, 'en'));
    $app->instance('auth', new class($gate) implements Factory
    {
        public function __construct(private object $gate) {}

        public function guard($name = null)
        {
            return $this;
        }

        public function shouldUse($name): void {}

        public function user(): object
        {
            return $this;
        }

        public function can(string $ability): bool
        {
            return $ability === 'view-customers' && $this->gate->customers;
        }
    });
    $app->instance(MapQuery::class, new MapQuery($this->store, $connection, new TraceService($this->store)));
    Application::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $page = new MapPage;

    $answer = $page->findBreak($this->pop, $this->feeder, 1, 400);
    expect($answer['error'])->toBeNull()
        ->and($answer['result']['spots'][0]['cable_id'])->toBe($this->middle);

    $behind = $page->findBreak($this->pop, $this->feeder, 1, 1060);
    expect($behind['result']['spots'])->toBe([])
        ->and($behind['result']['splitterId'])->toBe($this->one)
        ->and(json_encode($behind))->not->toContain('customer_place_id');

    $gate->customers = true;
    expect($page->findBreak($this->pop, $this->feeder, 1, 1060)['result']['spots'])->toHaveCount(3)
        ->and($page->findBreak($this->pop, $this->feeder, 1, 0)['error'])->toBe('Enter the distance in metres.');
});

it('says when the break can be in a drop that this person may not see', function () {
    ($this->split)();
    // A cable to another closure on the last port, which everyone may see.
    $far = ($this->place)('closure', 'JC-3', 1300);
    $open = ($this->cable)($this->box, $far);
    ($this->join)($this->box, "c$open.1", "s{$this->one}.4");
    $connection = $this->database->getConnection();
    $find = fn (bool $customers, float $metres): BreakResult => (new BreakFinder)->find(Graph::from((new MapQuery($this->store, $connection, new TraceService($this->store)))->snapshot($customers)), $this->pop, $this->feeder, 1, $metres);

    expect($find(true, 1080)->hidden)->toBeFalse()->and($find(true, 1080)->spots)->toHaveCount(4)
        ->and($find(false, 1080)->hidden)->toBeTrue()->and($find(false, 1080)->spots)->toHaveCount(1)
        // Before the splitter there is nothing to doubt.
        ->and($find(false, 700)->hidden)->toBeFalse()->and($find(false, 700)->spots)->toHaveCount(1);
});

it('says so too when a hidden drop is joined straight to the core', function () {
    $this->database->table('accounts')->insert(['id' => 9, 'fullname' => 'Demo 9', 'username' => 'demo.9']);
    $home = ($this->place)('customer', 'Demo 9', 1100, ['account_id' => 9]);
    $drop = ($this->cable)($this->box, $home, ['kind' => 'drop', 'cores' => 1]);
    ($this->join)($this->box, "c{$this->last}.2", "c$drop.1");
    $connection = $this->database->getConnection();
    $result = (new BreakFinder)->find(Graph::from((new MapQuery($this->store, $connection, new TraceService($this->store)))->snapshot(false)), $this->pop, $this->feeder, 1, 1080);

    expect($result->hidden)->toBeTrue()->and($result->spots)->toBe([])->and($result->stoppedAtPlaceId)->toBe($this->box);
});
