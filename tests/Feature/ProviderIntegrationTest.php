<?php

use App\Support\Addons\CustomerTabs;
use App\Support\Heroicons;
use App\Support\Navigation\Navigation;
use App\Support\Permissions;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Ispgrid\NetworkMaps\NetworkMapsServiceProvider;
use Livewire\LivewireManager;

it('registers the authenticated map route and host permission boxes', function () {
    $app = new Application(dirname(__DIR__, 2));
    $events = new Dispatcher($app);
    $router = new Router($events, $app);
    Router::macro('livewire', function (string $uri, string $component) {
        return $this->get($uri, fn () => $component);
    });
    $app->instance('router', $router);
    $app->instance('files', new Filesystem);
    $app->instance(Permissions::class, new Permissions);
    $app->instance(Navigation::class, new Navigation);
    $app->instance(CustomerTabs::class, new CustomerTabs);
    $app->instance(LivewireManager::class, new class
    {
        public function addNamespace(string $namespace, string $viewPath): void {}

        public function component(string $name, string $class): void {}
    });
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);

    (new NetworkMapsServiceProvider($app))->boot();

    // Core draws the menu on every page, and an icon it does not have breaks all of them.
    $items = (new ReflectionProperty(Navigation::class, 'items'))->getValue($app->make(Navigation::class));
    expect(Heroicons::has(collect($items)->flatten()->firstWhere('route', 'network-maps.index')->icon))->toBeTrue();

    $router->getRoutes()->refreshNameLookups();
    $route = $router->getRoutes()->getByName('network-maps.index');
    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain('web', 'auth')
        ->and($app->make(Permissions::class)->names())->toContain('view-network-maps', 'edit-network-maps');

    // The map code holds nothing private, but every address of an add-on asks for a login and a permission.
    foreach ($router->getRoutes() as $route) {
        expect($route->gatherMiddleware())->toContain('web', 'auth');
    }
    expect($router->getRoutes()->getByName('network-maps.lib')->gatherMiddleware())->toContain('can:view-network-maps');
});
