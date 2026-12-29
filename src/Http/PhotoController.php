<?php

namespace Ispgrid\NetworkMaps\Http;

use App\Support\Addons\PrivateFile;
use Illuminate\Contracts\Auth\Access\Gate;
use Ispgrid\NetworkMaps\Abilities;
use Symfony\Component\HttpFoundation\Response;

final class PhotoController
{
    public function __invoke(int $photo): Response
    {
        $path = $this->path($photo);

        return PrivateFile::response($path, "photo-$photo.".pathinfo($path, PATHINFO_EXTENSION), true);
    }

    /** The file of a photo, once this person may see it. A photo of a customer or their drop needs customer permission too. */
    public function path(int $id): string
    {
        $gate = app(Gate::class);
        $gate->authorize(Abilities::VIEW);
        $photo = app('db')->table('network_map_photos')->where('id', $id)->first();
        abort_if($photo === null, 404);
        $cable = $photo->cable_id ? app('db')->table('network_map_cables')->where('id', $photo->cable_id)->first() : null;
        $places = $cable ? [$cable->from_place_id, $cable->to_place_id] : [$photo->place_id];
        if (app('db')->table('network_map_places')->whereIn('id', $places)->where('kind', 'customer')->exists()) {
            $gate->authorize('view-customers');
        }

        return $photo->path;
    }
}
