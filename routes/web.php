<?php

use Illuminate\Support\Facades\Route;
use Ispgrid\NetworkMaps\Http\LibraryController;
use Ispgrid\NetworkMaps\Http\PhotoController;
use Ispgrid\NetworkMaps\Livewire\MapPage;

// Public libraries without any data, so no session is needed and a browser may keep them.
Route::get('network-maps/lib/{file}', LibraryController::class)->whereIn('file', array_keys(LibraryController::FILES))->name('network-maps.lib');

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('network-maps', MapPage::class)->name('network-maps.index');
    Route::get('network-maps/photos/{photo}', PhotoController::class)->whereNumber('photo')->name('network-maps.photo');
});
