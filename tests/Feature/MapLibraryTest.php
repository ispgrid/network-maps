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
            ->and($response->headers->get('Cache-Control'))->toContain('max-age=31536000')->toContain('immutable')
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
