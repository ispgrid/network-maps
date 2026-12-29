<?php

namespace Ispgrid\NetworkMaps\Topology;

use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/** Photos of places and cables. The files are private: staff get them through PhotoController. */
final class PhotoStore
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const MOST = 10;

    private const MOST_BYTES = 5 * 1024 * 1024;

    public function __construct(private readonly ConnectionInterface $database, private readonly Filesystem $files) {}

    /** @return array{id: int, place_id: ?int, cable_id: ?int} */
    public function add(string $type, int $id, UploadedFile $file, ?int $userId): array
    {
        if ($file->getSize() > self::MOST_BYTES) {
            throw new InvalidArgumentException('A photo can be up to 5 MB.');
        }
        $content = (string) $file->get();
        // The content decides. A file name can say anything.
        $extension = self::TYPES[(@getimagesizefromstring($content) ?: [])['mime'] ?? ''] ?? null;
        if ($extension === null) {
            throw new InvalidArgumentException('Only JPEG, PNG and WebP photos can be added.');
        }
        $path = 'network-maps/photos/'.Str::random(40).'.'.$extension;

        return $this->database->transaction(function () use ($type, $id, $content, $path, $userId): array {
            if (! $this->database->table(TopologyStore::tableOf($type))->where('id', $id)->lockForUpdate()->exists()) {
                throw new InvalidArgumentException('This map item no longer exists.');
            }
            if ($this->database->table('network_map_photos')->where("{$type}_id", $id)->count() >= self::MOST) {
                throw new InvalidArgumentException('There are 10 photos already. Remove one first.');
            }
            $this->files->put($path, $content);
            try {
                $photo = $this->database->table('network_map_photos')->insertGetId(["{$type}_id" => $id, 'path' => $path, 'added_by' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
            } catch (Throwable $failed) {
                $this->files->delete($path);
                throw $failed;
            }

            return ['id' => (int) $photo, 'place_id' => $type === 'place' ? $id : null, 'cable_id' => $type === 'cable' ? $id : null];
        });
    }

    public function remove(int $photoId): void
    {
        $path = $this->database->table('network_map_photos')->where('id', $photoId)->value('path');
        if ($path === null) {
            throw new InvalidArgumentException('This photo was already removed.');
        }
        $this->database->table('network_map_photos')->where('id', $photoId)->delete();
        $this->forget([$path]);
    }

    /** Deletes a place or cable, and then the files of the photos that went with it. A refused delete keeps them. */
    public function deleting(string $type, int $id, Closure $delete): mixed
    {
        $paths = $this->database->table('network_map_photos')->where("{$type}_id", $id)->pluck('path')->all();
        $result = $delete();
        $this->forget($paths);

        return $result;
    }

    /**
     * The record is gone by now, so a file that cannot be deleted must not look like a failed change.
     *
     * @param  list<string>  $paths
     */
    private function forget(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                $this->files->delete($path);
            } catch (Throwable $failed) {
                report($failed);
            }
        }
    }
}
