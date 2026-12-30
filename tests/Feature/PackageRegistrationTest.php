<?php

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Ispgrid\NetworkMaps\NetworkMapsServiceProvider;

it('loads the provider declared in the ISPGrid package manifest', function () {
    $manifest = json_decode(
        file_get_contents(__DIR__.'/../../composer.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    $application = new Application;
    $application->instance('config', new Repository);
    $providers = $manifest['extra']['ispgrid']['providers'];

    expect($providers)->toBe([NetworkMapsServiceProvider::class]);
    expect($application->register($providers[0]))->toBeInstanceOf(NetworkMapsServiceProvider::class);
    expect($application->make('config')->get('network-maps'))->toHaveKeys(['basemap_style', 'basemap_attribution']);
});

it('connects to its own database with the login of ISPGrid', function (string $env, ?string $chosen, string $expected) {
    $core = ['driver' => 'mariadb', 'host' => '10.0.0.5', 'username' => 'panel', 'password' => 'x', 'database' => 'radius'];
    $app = new Application;
    $app->instance('env', $env);
    $app->instance('config', new Repository(['database' => ['default' => 'mariadb', 'connections' => ['mariadb' => $core]], 'network-maps' => ['database' => $chosen]]));

    $app->register(NetworkMapsServiceProvider::class);

    expect($app->make('config')->get('database.connections.network_maps'))->toBe(['database' => $expected] + $core)
        ->and($app->make('config')->get('database.connections.mariadb'))->toBe($core)
        ->and($app->make('config')->get('database.default'))->toBe('mariadb');
})->with([
    'on a server' => ['production', null, 'ispgrid_network_maps'],
    'in tests, so they never touch a map' => ['testing', null, 'ispgrid_network_maps_test'],
    'another name' => ['production', 'ispgrid_other_map', 'ispgrid_other_map'],
]);
