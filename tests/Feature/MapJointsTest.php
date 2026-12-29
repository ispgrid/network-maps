<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Application;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Ispgrid\NetworkMaps\Livewire\MapPage;
use Ispgrid\NetworkMaps\Topology\DeviceService;
use Ispgrid\NetworkMaps\Topology\JoinService;
use Ispgrid\NetworkMaps\Topology\MapQuery;
use Ispgrid\NetworkMaps\Topology\SplitterService;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;

require_once __DIR__.'/../support.php';

beforeEach(function () {
    $this->database = mapDatabase();
    fillFromFixture($this->database);
    $connection = $this->database->getConnection();
    $joins = new JoinService($connection);
    $joins->join(3, [['c4.1', 's3.1'], ['c3.1', 's3.in']], 1);
    $joins->join(2, [['c3.1', 'c1.1']], 1);
    $this->store = new TopologyStore($connection);
    $this->query = new MapQuery($this->store, $connection, new TraceService($this->store));

    $this->gate = new class
    {
        /** @var list<string> */
        public array $denied = [];

        public function authorize(string $ability, mixed $arguments = []): Response
        {
            return in_array($ability, $this->denied, true) ? throw new AuthorizationException : Response::allow();
        }
    };
    $app = new Application(dirname(__DIR__, 2));
    $app->instance('db', $this->database->getDatabaseManager());
    $app->instance('translator', new Translator(new ArrayLoader, 'en'));
    foreach ([JoinService::class => $joins, DeviceService::class => new DeviceService($connection), SplitterService::class => new SplitterService($connection), Gate::class => $this->gate] as $name => $instance) {
        $app->instance($name, $instance);
    }
    Application::setInstance($app);
    $this->page = new MapPage;
});

it('joins and takes apart from the page, and returns the reason when a joint is refused', function () {
    expect($this->page->connect(2, [['c1.2', 'c3.2']], 2))->toBe(['result' => null, 'error' => null, 'stale' => false])
        ->and($this->page->connect(2, [['c1.2', 'c3.4']], 3)['error'])->toBe('That port or core is already connected.')
        ->and($this->page->connect(2, [['c1.5', 'c3.5']], 2))->toBe(['result' => null, 'error' => 'Someone else changed this. Look again and repeat.', 'stale' => true])
        ->and($this->page->connect(2, [['nonsense', 7]], 3)['error'])->toBe('Choose something to join.')
        ->and($this->page->connect(2, ['c1.5'], 3)['error'])->toBe('Choose something to join.')
        ->and($this->page->disconnect(2, [['c3.2', 'c1.2']], 3)['error'])->toBeNull()
        ->and($this->page->matchCores(2, 1, 3, 4)['result']['added'])->toBe(5)
        ->and($this->page->swapPorts(3, 's3.1', 's3.4', 2)['error'])->toBeNull();
    expect(mapJoints($this->database))->toContain('c4.1 s3.4');
});

it('changes equipment from the page', function () {
    $saved = $this->page->saveDevice(1, ['kind' => 'liu', 'name' => 'LIU 3', 'ports' => 24], null, 1);
    expect($saved['result']['name'])->toBe('LIU 3')
        ->and($this->page->saveVlans(1, 2, 2, '300', 2)['error'])->toBeNull()
        ->and($this->page->removeDevice(1, (int) $saved['result']['id'], 3)['error'])->toBeNull()
        ->and($this->page->removeDevice(1, 1, 4)['error'])->toBe('Take its joints off first.');
    $splitter = $this->page->addSplitter(3, 4, 2)['result'];
    expect($this->page->removeSplitter(3, $splitter, 3)['error'])->toBeNull();
});

it('needs customer permission to touch a socket that holds a customer drop', function () {
    $this->gate->denied = ['view-customers'];
    $before = mapJoints($this->database);

    expect(fn () => $this->page->disconnect(3, [['c4.1', 's3.1']], 2))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->page->disconnect(3, [['s3.1', 's3.1']], 2))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->page->swapPorts(3, 's3.1', 's3.2', 2))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->page->connect(3, [['c4.1', 'c3.2']], 2))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->page->matchCores(3, 3, 4, 2))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->page->moveToSector(7, 'c7.1', 'd7.air', 1))->toThrow(AuthorizationException::class);
    expect(mapJoints($this->database))->toBe($before)
        ->and($this->page->connect(3, [['c3.2', 's3.2']], 2)['error'])->toBeNull();
});

it('marks a hidden customer\'s port as busy without naming anyone', function () {
    $seen = $this->query->snapshot(false);

    expect($seen['busy'])->toBe(['s3.1'])->and($seen['customers_on'])->toBeNull()
        ->and($seen['devices'])->toHaveCount(8)
        ->and(json_encode($seen))->not->toContain('Asha')->not->toContain('Qasim')->not->toContain('"cable_id":7')->not->toContain('"account_id":1')->not->toContain('"cable_id":4');
});

it('says at which end a core is busy', function () {
    $this->page->disconnect(3, [['c4.1', 's3.1']], 2);
    $this->page->connect(3, [['c4.1', 'c3.2']], 3);

    expect($this->query->snapshot(false)['busy'])->toBe(['c3.2@3']);
});

it('says where the record of a customer stops', function () {
    // The radio customer of the sample map is on no sector.
    $radio = [9 => ['at' => 7, 'reason' => 'The radio line reaches Tower Hill, but it is not on a sector.']];
    expect($this->query->snapshot(true)['stops'])->toBe($radio);
    $this->page->disconnect(2, [['c1.1', 'c3.1']], 2);

    expect($this->query->snapshot(true)['stops'])->toBe([4 => ['at' => 2, 'reason' => 'Core 1 of Dist A is not joined to anything here.']] + $radio)
        ->and($this->query->snapshot(false)['stops'])->toBeNull();
});

it('gives counts only to staff who may see customers', function () {
    $seen = $this->query->snapshot(true);

    expect($seen['busy'])->toBe([])
        ->and($seen['customers_on'])->toMatchArray(['c1.1' => 1, 's3.1' => 1, 's3.in' => 1, 'd1.port.1' => 1, 'd2.pon.1' => 1, 'd2.in.1' => 1, 'd3.port.1' => 1, 'k1' => 1]);
});

it('does not tell how many hidden customers a sector has', function () {
    $this->database->table('accounts')->insert(['id' => 21, 'fullname' => 'Demo Tara', 'username' => 'demo.tara']);
    $home = (int) $this->store->savePlace(['network_id' => 1, 'kind' => 'customer', 'name' => 'Demo Tara', 'latitude' => 0.01, 'longitude' => 0.01, 'account_id' => 21])['id'];
    $line = (int) $this->store->saveCable(['name' => '', 'kind' => 'radio', 'from_place_id' => 7, 'to_place_id' => $home, 'cores' => 1])['id'];
    $revision = (int) $this->database->table('network_map_places')->where('id', 7)->value('revision');
    expect($this->page->connect(7, [['c7.1', 'd6.air'], ["c{$line}.1", 'd6.air']], $revision)['error'])->toBeNull();

    $seen = $this->query->snapshot(false);
    expect(array_keys($seen['busy'], 'd6.air', true))->toHaveCount(1)->and(array_filter($seen['core_ends'], fn (array $end): bool => $end['socket'] === 'air'))->toBe([])
        ->and(array_filter($seen['connections'], fn (array $connection): bool => (int) $connection['place_id'] === 7))->toBe([]);
});
