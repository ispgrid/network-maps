<?php

namespace Ispgrid\NetworkMaps;

use App\Models\Account;
use App\Models\User;
use App\Support\ActivityFormatter;
use App\Support\Addons\CustomerTabs;
use App\Support\Navigation\Navigation;
use App\Support\Navigation\NavItem;
use App\Support\Permissions;
use Illuminate\Support\ServiceProvider;
use Ispgrid\NetworkMaps\Console\CleanPhotosCommand;
use Ispgrid\NetworkMaps\Console\DeleteOldCopyCommand;
use Ispgrid\NetworkMaps\Console\EraseCommand;
use Ispgrid\NetworkMaps\Http\PhotoController;
use Ispgrid\NetworkMaps\Livewire\CustomerMap;
use Ispgrid\NetworkMaps\Livewire\MapPage;
use Ispgrid\NetworkMaps\Topology\BuildingService;
use Ispgrid\NetworkMaps\Topology\CableCutInService;
use Ispgrid\NetworkMaps\Topology\DeviceService;
use Ispgrid\NetworkMaps\Topology\JoinService;
use Ispgrid\NetworkMaps\Topology\MapEraser;
use Ispgrid\NetworkMaps\Topology\MapQuery;
use Ispgrid\NetworkMaps\Topology\NetworkStore;
use Ispgrid\NetworkMaps\Topology\OldMap;
use Ispgrid\NetworkMaps\Topology\PhotoStore;
use Ispgrid\NetworkMaps\Topology\SplitterService;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;
use Livewire\Livewire;

class NetworkMapsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/network-maps.php', 'network-maps');
        $this->connectDatabase();
        $this->app->bind(TopologyStore::class, fn ($app): TopologyStore => new TopologyStore(MapDatabase::connection()));
        $this->app->bind(NetworkStore::class, fn ($app): NetworkStore => new NetworkStore(MapDatabase::connection()));
        $this->app->bind(MapQuery::class, fn ($app): MapQuery => new MapQuery($app->make(TopologyStore::class), MapDatabase::connection(), $app->make(TraceService::class)));
        $this->app->bind(JoinService::class, fn ($app): JoinService => new JoinService(MapDatabase::connection()));
        $this->app->bind(DeviceService::class, fn ($app): DeviceService => new DeviceService(MapDatabase::connection()));
        $this->app->bind(SplitterService::class, fn ($app): SplitterService => new SplitterService(MapDatabase::connection()));
        $this->app->bind(BuildingService::class, fn ($app): BuildingService => new BuildingService(MapDatabase::connection()));
        $this->app->bind(PhotoStore::class, fn ($app): PhotoStore => new PhotoStore(MapDatabase::connection(), $app['filesystem']->disk('addons')));
        $this->app->bind(MapEraser::class, fn ($app): MapEraser => new MapEraser(MapDatabase::connection(), $app['filesystem']->disk('addons'), $app->make(OldMap::class)));
        $this->app->bind(OldMap::class, fn ($app): OldMap => new OldMap($app['db']->connection(), MapDatabase::connection()));
        $this->app->bind(CableCutInService::class, fn ($app): CableCutInService => new CableCutInService(MapDatabase::connection()));
    }

    /** The add-on's own database, with everything else as ISPGrid's. Tests get another one, so they never touch a map. */
    private function connectDatabase(): void
    {
        $config = $this->app['config'];
        $testing = $this->app->bound('env') && $this->app->environment('testing');
        $name = $config->get('network-maps.database') ?: 'ispgrid_network_maps'.($testing ? '_test' : '');
        $core = (array) $config->get('database.connections.'.$config->get('database.default'));
        $config->set('database.connections.'.MapDatabase::CONNECTION, ['database' => $name] + $core);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([EraseCommand::class, CleanPhotosCommand::class, DeleteOldCopyCommand::class]);
        }
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'network-maps');
        Livewire::addNamespace('network-maps', viewPath: __DIR__.'/../resources/views/livewire');
        Livewire::component('network-maps-map', MapPage::class);
        Livewire::component('network-maps-customer', CustomerMap::class);

        Abilities::register($this->app->make(Permissions::class));
        ActivityFormatter::addEventLabel(PhotoController::OPENED, fn (): string => __('Network map photo opened'));
        $this->app->make(Navigation::class)->add(new NavItem(
            group: 'addons',
            label: fn (): string => __('Network Maps'),
            route: 'network-maps.index',
            icon: 'globe-alt',
            active: ['network-maps.*'],
            visible: fn (User $user): bool => $user->can(Abilities::VIEW),
            order: 50,
        ));

        $this->app->make(CustomerTabs::class)->register(
            'network-map',
            fn (): string => __('Network map'),
            'network-maps-customer',
            fn (User $user, Account $account): bool => $user->can('view-customers') && $user->can(Abilities::VIEW),
            50,
        );
    }
}
