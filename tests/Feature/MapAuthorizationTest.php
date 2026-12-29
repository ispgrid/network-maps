<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Ispgrid\NetworkMaps\Livewire\CustomerMap;
use Ispgrid\NetworkMaps\Livewire\MapPage;

it('checks map access on initial load and every later request', function () {
    $app = new Application(dirname(__DIR__, 2));
    $gate = new class
    {
        public bool $allow = false;

        public function authorize(string $ability, mixed $arguments = []): Response
        {
            if (! $this->allow || $ability !== 'view-network-maps') {
                throw new AuthorizationException;
            }

            return Response::allow();
        }
    };
    $app->instance(Gate::class, $gate);
    Application::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $component = new MapPage;

    try {
        $component->mount();
        throw new RuntimeException('Expected authorization to fail.');
    } catch (Throwable $exception) {
        if (! $exception instanceof AuthorizationException) {
            throw $exception;
        }
        expect($exception)->toBeInstanceOf(AuthorizationException::class);
    }
    $gate->allow = true;
    $component->mount();
    $gate->allow = false;
    expect(fn () => $component->hydrateAuthorizesEveryRequest())->toThrow(AuthorizationException::class);
});

it('checks edit permission before accepting map changes', function () {
    $app = new Application(dirname(__DIR__, 2));
    $app->instance(Gate::class, new class
    {
        public function authorize(string $ability, mixed $arguments = []): Response
        {
            if ($ability === 'edit-network-maps') {
                throw new AuthorizationException;
            }

            return Response::allow();
        }
    });
    Application::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $component = new MapPage;

    expect(fn () => $component->savePlace(['kind' => 'pole']))->toThrow(AuthorizationException::class);
    expect(fn () => $component->saveCable(['kind' => 'feeder']))->toThrow(AuthorizationException::class);
    expect(fn () => $component->saveCableWithPoleEnds(['kind' => 'feeder']))->toThrow(AuthorizationException::class);
    expect(fn () => $component->deletePlace(1, 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->deleteCable(1, 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->matchCores(1, 2, 3, 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->connect(1, [['c1.1', 'c2.1']], 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->addSplitter(1, 8, 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->disconnect(1, [['c1.1', 'c2.1']], 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->removeSplitter(1, 1, 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->cutIn(1, 2, 'A', 'B', 1, 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->swapPorts(1, 's1.1', 's1.2', 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->saveDevice(1, ['kind' => 'liu'], null, 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->removeDevice(1, 1, 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->saveVlans(1, 1, 1, '100', 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->createNetwork('North'))->toThrow(AuthorizationException::class);
    expect(fn () => $component->renameNetwork(1, 'North', 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->deleteNetwork(1, 1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->movePlace(1, 2, 1))->toThrow(AuthorizationException::class);
});

it('requires both customer and map access for the customer map tab', function () {
    $app = new Application(dirname(__DIR__, 2));
    $app->instance(Gate::class, new class
    {
        public function authorize(string $ability, mixed $arguments = []): Response
        {
            if ($ability === 'view-customers') {
                throw new AuthorizationException;
            }

            return Response::allow();
        }
    });
    Application::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $component = new CustomerMap;

    expect(fn () => $component->mount(1))->toThrow(AuthorizationException::class);
});

it('does not reveal trace or simulation results without customer permission', function () {
    $app = new Application(dirname(__DIR__, 2));
    $app->instance(Gate::class, new class
    {
        public function authorize(string $ability, mixed $arguments = []): Response
        {
            if ($ability === 'view-customers') {
                throw new AuthorizationException;
            }

            return Response::allow();
        }
    });
    Application::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $component = new MapPage;

    expect(fn () => $component->traceCustomer(1))->toThrow(AuthorizationException::class);
    expect(fn () => $component->simulateCuts([1]))->toThrow(AuthorizationException::class);
    expect(fn () => $component->findCustomers('demo'))->toThrow(AuthorizationException::class);
});

it('puts every map script into the page in order', function () {
    $folder = dirname(__DIR__, 2).'/resources/js/';
    $script = MapPage::script();
    $last = -1;
    foreach (MapPage::SCRIPTS as $file) {
        $source = trim((string) file_get_contents($folder.$file));
        expect($source)->not->toBeEmpty()->and(substr_count($script, $source))->toBe(1);
        expect(strpos($script, $source))->toBeGreaterThan($last);
        $last = strpos($script, $source);
    }
    $found = array_map(fn (string $path): string => str_replace([$folder, '\\'], ['', '/'], $path), [...glob($folder.'*.js'), ...glob($folder.'map/*.js')]);

    expect(MapPage::SCRIPTS)->toEqualCanonicalizing($found)
        ->and(stripos($script, '</script'))->toBeFalse();
});

it('gives no action a name that the browser keeps for lists', function () {
    // While a page has no public properties, the browser sees an empty list, and "$wire.join" would be the list's own join.
    $taken = ['at', 'concat', 'copyWithin', 'entries', 'every', 'fill', 'filter', 'find', 'findIndex', 'flat', 'flatMap', 'forEach', 'includes', 'indexOf',
        'join', 'keys', 'lastIndexOf', 'length', 'map', 'pop', 'push', 'reduce', 'reverse', 'shift', 'slice', 'some', 'sort', 'splice', 'unshift', 'values', 'with'];

    $own = array_filter((new ReflectionClass(MapPage::class))->getMethods(ReflectionMethod::IS_PUBLIC), fn (ReflectionMethod $method): bool => $method->class === MapPage::class);

    expect(array_values(array_intersect($taken, array_column($own, 'name'))))->toBe([]);
});
