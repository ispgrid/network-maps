<?php

namespace Ispgrid\NetworkMaps\Http;

use App\Models\Account;
use App\Support\Addons\PrivateFile;
use Illuminate\Contracts\Auth\Access\Gate;
use Ispgrid\NetworkMaps\Abilities;
use Ispgrid\NetworkMaps\MapDatabase;
use Symfony\Component\HttpFoundation\Response;

final class PhotoController
{
    public const OPENED = 'network-map-photo-opened';

    /** Every photo that is sent goes to the Activity log: on the customer it belongs to, or with the place or cable. */
    public function __invoke(int $photo): Response
    {
        $path = $this->path($photo);
        $response = PrivateFile::response($path, "photo-$photo.".pathinfo($path, PATHINFO_EXTENSION), true);

        $row = MapDatabase::connection()->table('network_map_photos')->where('id', $photo)->first();
        [$about, $customer] = $this->about($row);
        $log = activity()->event(self::OPENED)->withChanges(['attributes' => $about + ['photo' => $photo]]);
        if ($customer !== null) {
            $log->performedOn($customer);
        }
        $log->log(self::OPENED);

        return $response;
    }

    /** The file of a photo, once this person may see it. A photo of a customer or their drop needs customer permission too. */
    public function path(int $id): string
    {
        $gate = app(Gate::class);
        $gate->authorize(Abilities::VIEW);
        $photo = MapDatabase::connection()->table('network_map_photos')->where('id', $id)->first();
        abort_if($photo === null, 404);
        $cable = $photo->cable_id ? MapDatabase::connection()->table('network_map_cables')->where('id', $photo->cable_id)->first() : null;
        $places = $cable ? [$cable->from_place_id, $cable->to_place_id] : [$photo->place_id];
        if (MapDatabase::connection()->table('network_map_places')->whereIn('id', $places)->where('kind', 'customer')->exists()) {
            $gate->authorize('view-customers');
        }

        return $photo->path;
    }

    /** @return array{0: array<string, string>, 1: ?Account} what the photo is of, without the name of a customer */
    private function about(object $photo): array
    {
        $map = MapDatabase::connection();
        $cable = $photo->cable_id ? $map->table('network_map_cables')->find($photo->cable_id) : null;
        $places = $map->table('network_map_places')->whereIn('id', $cable ? [$cable->from_place_id, $cable->to_place_id] : [$photo->place_id])->get();
        $home = $places->firstWhere('kind', 'customer');
        if ($home) {
            $customer = $home->account_id ? Account::query()->withTrashed()->find($home->account_id) : null;

            return [$customer ? [] : ['place' => "#{$home->id}"], $customer];
        }

        return [$cable ? ['cable' => $cable->name ?: "#{$cable->id}"] : ['place' => $places->first()->name], null];
    }
}
