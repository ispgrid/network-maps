<?php

return [
    'basemap_style' => env('NETWORK_MAPS_BASEMAP_STYLE', 'https://tiles.openfreemap.org/styles/positron'),
    'basemap_style_dark' => env('NETWORK_MAPS_BASEMAP_STYLE_DARK', 'https://tiles.openfreemap.org/styles/dark'),
    'basemap_attribution' => env('NETWORK_MAPS_BASEMAP_ATTRIBUTION', '<a href="https://openfreemap.org" target="_blank" rel="noopener">OpenFreeMap</a>'
        .' &copy;&nbsp;<a href="https://www.openmaptiles.org/" target="_blank" rel="noopener">OpenMapTiles</a>'
        .' &copy;&nbsp;<a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors'),
];
