<?php

use Illuminate\Support\Facades\Route;
use Ispgrid\NetworkMaps\Abilities;
use Ispgrid\NetworkMaps\Http\LibraryController;
use Ispgrid\NetworkMaps\Http\PhotoController;
use Ispgrid\NetworkMaps\Livewire\MapPage;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('network-maps', MapPage::class)->name('network-maps.index');
    Route::get('network-maps/lib/{file}', LibraryController::class)->whereIn('file', array_keys(LibraryController::FILES))->middleware('can:'.Abilities::VIEW)->name('network-maps.lib');
    Route::get('network-maps/photos/{photo}', PhotoController::class)->whereNumber('photo')->name('network-maps.photo');
});
