<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Ispgrid\NetworkMaps\Livewire\MapPage;
use Ispgrid\NetworkMaps\Topology\NetworkStore;
use Ispgrid\NetworkMaps\Topology\TopologyStore;

require_once __DIR__.'/../support.php';

beforeEach(function () {
    $this->database = mapDatabase();
    $this->gate = new class
    {
        public bool $edit = true;

        public function authorize(string $ability, mixed $arguments = []): Response
        {
            return $ability === 'edit-network-maps' && ! $this->edit ? throw new AuthorizationException : Response::allow();
        }
    };
    $this->user = new class implements Factory
    {
        public int $id = 7;

        public function guard($name = null)
        {
            return $this;
        }

        public function shouldUse($name): void {}

        public function id(): int
        {
            return $this->id;
        }
    };
    $app = new Application(dirname(__DIR__, 2));
    $app->instance('db', $this->database->getDatabaseManager());
    $app->instance('translator', new Translator(new ArrayLoader, 'en'));
    $app->instance('cache', new Repository(new ArrayStore));
    $app->instance('auth', $this->user);
    $app->instance(Gate::class, $this->gate);
    $connection = $this->database->getConnection();
    $app->instance(NetworkStore::class, new NetworkStore($connection));
    $app->instance(TopologyStore::class, new TopologyStore($connection));
    Application::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $this->page = new MapPage;
    $this->networks = fn (): int => $this->database->table('network_map_networks')->where('name', 'like', 'Weak%')->count();
});

it('makes a change and knows afterwards that it was saved', function () {
    $answer = $this->page->saveOnce('token-0001', 'createNetwork', ['Weak signal']);

    expect($answer['result']['name'])->toBe('Weak signal')->and($answer['error'])->toBeNull()
        ->and($this->page->wasSaved('token-0001'))->toBe('saved')
        ->and($this->page->wasSaved('token-0001'))->toBe('saved')
        ->and(($this->networks)())->toBe(1);
});

it('does not make one change twice', function () {
    $this->page->saveOnce('token-0001', 'createNetwork', ['Weak signal']);
    $again = $this->page->saveOnce('token-0001', 'createNetwork', ['Weak signal 2']);

    expect($again['result'])->toBeNull()->and($again['error'])->not->toBeNull()->and(($this->networks)())->toBe(1);
});

it('refuses a change that arrives after the page gave it up', function () {
    expect($this->page->wasSaved('token-0001'))->toBe('no')
        ->and($this->page->saveOnce('token-0001', 'createNetwork', ['Weak signal'])['error'])->not->toBeNull()
        ->and(($this->networks)())->toBe(0)
        ->and($this->page->wasSaved('token-0001'))->toBe('no');
});

it('says a refused or a broken change was not saved', function () {
    expect($this->page->saveOnce('token-0001', 'createNetwork', [''])['error'])->toBe('Enter a network name of up to 120 characters.')
        ->and($this->page->wasSaved('token-0001'))->toBe('no');
    $this->gate->edit = false;
    expect(fn () => $this->page->saveOnce('token-0002', 'createNetwork', ['Weak signal']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->page->wasSaved('token-0002'))->toThrow(AuthorizationException::class);
    $this->gate->edit = true;
    expect($this->page->wasSaved('token-0002'))->toBe('no');
});

it('says a change is still being saved', function () {
    $inside = null;
    $this->database->getConnection()->setEventDispatcher(new Dispatcher);
    $this->database->getConnection()->listen(function ($query) use (&$inside): void {
        $inside ??= str_starts_with($query->sql, 'insert') ? $this->page->wasSaved('token-0001') : null;
    });
    $this->page->saveOnce('token-0001', 'createNetwork', ['Weak signal']);

    expect($inside)->toBe('busy')->and($this->page->wasSaved('token-0001'))->toBe('saved');
});

it('keeps the changes of two people apart', function () {
    $this->page->saveOnce('token-0001', 'createNetwork', ['Weak signal']);
    $this->user->id = 8;

    expect($this->page->wasSaved('token-0001'))->toBe('no');
});

it('runs only changes to the map, and only with a proper token', function (string $token, string $method) {
    expect(fn () => $this->page->saveOnce($token, $method, []))->toThrow(InvalidArgumentException::class);
})->with([
    ['token-0001', 'snapshot'], ['token-0001', 'mount'], ['token-0001', 'saveOnce'], ['token-0001', 'skipRender'], ['token-0001', 'nothing'],
    ['', 'createNetwork'], ['../../x', 'createNetwork'], [str_repeat('a', 65), 'createNetwork'],
]);

it('lists every change that the browser sends', function () {
    $sent = [];
    foreach (MapPage::SCRIPTS as $file) {
        preg_match_all("/\bsend\('([a-zA-Z]+)'/", (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/'.$file), $found);
        $sent = [...$sent, ...$found[1]];
    }

    expect(array_values(array_unique($sent)))->each->toBeIn(MapPage::CHANGES)
        ->and(MapPage::CHANGES)->each->toBeIn(get_class_methods(MapPage::class));
});

it('asks to look again when two people save the same thing at once', function () {
    $connection = $this->database->getConnection();
    $connection->statement('create unique index one_pole on network_map_places (kind)');
    $pole = ['kind' => 'pole', 'name' => 'Pole', 'latitude' => 21.1, 'longitude' => 79.1, 'network_id' => (int) $connection->table('network_map_networks')->value('id')];
    $this->page->savePlace($pole);

    expect($this->page->savePlace(['name' => 'Pole 2'] + $pole))->toBe(['result' => null, 'error' => 'Someone else changed this. Look again and repeat.', 'stale' => true]);
});
