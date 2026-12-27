<?php

use App\Support\Permissions;
use Ispgrid\NetworkMaps\Abilities;

it('registers separate view and edit abilities with edit implying view', function () {
    $permissions = new Permissions;

    Abilities::register($permissions);

    expect($permissions->names())->toContain('view-network-maps', 'edit-network-maps')
        ->and($permissions->withImplied(['edit-network-maps']))
        ->toContain('edit-network-maps', 'view-network-maps');
});
