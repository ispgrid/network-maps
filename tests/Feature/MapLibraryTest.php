<?php

use Illuminate\Http\Request;
use Ispgrid\NetworkMaps\Http\LibraryController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$folder = dirname(__DIR__, 2).'/resources/';

it('loads no script or style from another site', function () use ($folder) {
    foreach ([...glob($folder.'views/*.blade.php'), ...glob($folder.'views/*/*.blade.php')] as $view) {
        expect((string) file_get_contents($view))->not->toMatch('/(src|href)="(https?:)?\/\//');
    }
});

it('sends every library the page asks for, with its licence beside it', function () use ($folder) {
    foreach (LibraryController::FILES as $file => $type) {
        $response = (new LibraryController)(Request::create('/'), $file);

        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toBe(file_get_contents($folder.'lib/'.$file))
            ->and($response->headers->get('Content-Type'))->toBe($type.'; charset=utf-8')
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=31536000')->toContain('immutable')
            ->and($file)->toMatch('/-\d+\.\d+\.\d+\.(js|css)$/');
    }
    foreach (['leaflet', 'maplibre-gl', 'maplibre-gl-leaflet'] as $name) {
        expect(is_file($folder."lib/$name.LICENSE.txt"))->toBeTrue();
    }
});

it('sends a library packed when the browser can unpack it', function () use ($folder) {
    $file = array_key_first(LibraryController::FILES);
    $response = (new LibraryController)(Request::create('/', server: ['HTTP_ACCEPT_ENCODING' => 'gzip, br']), $file);

    expect($response->headers->get('Content-Encoding'))->toBe('gzip')
        ->and($response->headers->get('Vary'))->toBe('Accept-Encoding')
        ->and(gzdecode($response->getContent()))->toBe(file_get_contents($folder.'lib/'.$file));
});

it('sends nothing else', function () {
    foreach (['../../composer.json', 'leaflet.LICENSE.txt', 'leaflet.js', ''] as $file) {
        expect(fn () => (new LibraryController)(Request::create('/'), $file))->toThrow(NotFoundHttpException::class);
    }
});

it('credits the makers of the background map with links, as their licences ask', function () {
    $credit = (require dirname(__DIR__, 2).'/config/network-maps.php')['basemap_attribution'];

    foreach (['OpenFreeMap' => 'https://openfreemap.org', 'OpenMapTiles' => 'https://www.openmaptiles.org/', 'OpenStreetMap' => 'https://www.openstreetmap.org/copyright'] as $name => $url) {
        expect($credit)->toContain('<a href="'.$url.'" target="_blank" rel="noopener">'.$name.'</a>');
    }
});

it('carries the licence of the icons it uses', function (string $file, string $owner) use ($folder) {
    expect((string) @file_get_contents($folder.'lib/'.$file))->toContain($owner)->toContain('Permission is hereby granted, free of charge');
})->with([['heroicons.LICENSE.txt', 'Tailwind Labs, Inc.'], ['feather.LICENSE.txt', 'Cole Bemis']]);

it('uses a MapLibre without the hole in how it shows the credit of a map (GHSA-jrc7-96c5-q579)', function () use ($folder) {
    $script = array_values(preg_grep('/^maplibre-gl-\d.*\.js$/', array_keys(LibraryController::FILES)))[0];
    preg_match('/(\d+\.\d+\.\d+)\.js$/', $script, $version);

    expect(version_compare($version[1], '5.24.1', '>='))->toBeTrue()
        ->and((string) file_get_contents($folder.'lib/'.$script, length: 300))->toContain("maplibre-gl-js/blob/v{$version[1]}/");
    // The credit is the one from the settings. Without this, the page would show what the provider of the map sends.
    expect((string) file_get_contents($folder.'js/map/draw.js'))->toContain('attributionControl: {customAttribution: basemap.attribution}');
});
