<?php

use Illuminate\Support\Facades\Route;
use Ispgrid\NetworkMaps\Livewire\MapPage;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('network-maps', MapPage::class)->name('network-maps.index');
});
