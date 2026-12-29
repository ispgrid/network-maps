<?php

use Illuminate\Support\Facades\Route;
use Ispgrid\NetworkMaps\Http\PhotoController;
use Ispgrid\NetworkMaps\Livewire\MapPage;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('network-maps', MapPage::class)->name('network-maps.index');
    Route::get('network-maps/photos/{photo}', PhotoController::class)->whereNumber('photo')->name('network-maps.photo');
});
