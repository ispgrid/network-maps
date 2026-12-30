<?php

namespace Ispgrid\NetworkMaps;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** The add-on's own database. Customers and staff stay in ISPGrid's, and the map only keeps their numbers. */
final class MapDatabase
{
    public const CONNECTION = 'network_maps';

    public static function connection(): Connection
    {
        return DB::connection(self::CONNECTION);
    }
}
