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
