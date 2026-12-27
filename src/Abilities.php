<?php

namespace Ispgrid\NetworkMaps;

use App\Support\Permissions;

final class Abilities
{
    public const VIEW = 'view-network-maps';

    public const EDIT = 'edit-network-maps';

    public static function register(Permissions $permissions): void
    {
        $area = fn (): string => __('Network Maps');

        $permissions->register(self::VIEW, fn (): string => __('View network maps'), $area);
        $permissions->register(self::EDIT, fn (): string => __('Edit network maps'), $area, self::VIEW);
    }
}
