<?php

namespace Ispgrid\NetworkMaps\Http;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The map libraries, sent by ISPGrid itself, so the map does not depend on another site. */
final class LibraryController
{
    /** In the order the page loads them. The version is in the name, so a browser can keep a file for good. */
    public const FILES = [
        'leaflet-1.9.4.css' => 'text/css',
        'maplibre-gl-5.24.2.css' => 'text/css',
        'leaflet-1.9.4.js' => 'text/javascript',
        'maplibre-gl-5.24.2.js' => 'text/javascript',
        'maplibre-gl-leaflet-0.1.4.js' => 'text/javascript',
    ];

    public function __invoke(Request $request, string $file): Response
    {
        $type = self::FILES[$file] ?? throw new NotFoundHttpException;
        $content = (string) file_get_contents(__DIR__.'/../../resources/lib/'.$file);
        $headers = [
            'Content-Type' => $type.'; charset=utf-8',
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'Vary' => 'Accept-Encoding',
            'X-Content-Type-Options' => 'nosniff',
        ];
        // Packed it is a quarter of the size, which counts on a phone in the field.
        if (in_array('gzip', $request->getEncodings(), true)) {
            $content = (string) gzencode($content, 6);
            $headers['Content-Encoding'] = 'gzip';
        }

        return new Response($content, 200, $headers);
    }
}
