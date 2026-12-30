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

    /** The page sends 1600 by 1600 at most. A small file can hold a picture that fills the memory. */
    private const MOST_PIXELS = 12_000_000;

    private const FOLDER = 'network-maps/photos';

    public function __construct(private readonly ConnectionInterface $database, private readonly Filesystem $files) {}

    /** @return array{id: int, place_id: ?int, cable_id: ?int} */
    public function add(string $type, int $id, UploadedFile $file, ?int $userId): array
    {
        if ($file->getSize() > self::MOST_BYTES) {
            throw new InvalidArgumentException('A photo can be up to 5 MB.');
        }
        $content = (string) $file->get();
        // The content decides. A file name can say anything.
        $size = @getimagesizefromstring($content) ?: [0, 0, 'mime' => ''];
        $extension = self::TYPES[$size['mime']] ?? null;
        if ($extension === null) {
            throw new InvalidArgumentException('Only JPEG, PNG and WebP photos can be added.');
        }
        if ($size[0] * $size[1] > self::MOST_PIXELS) {
            throw new InvalidArgumentException('This photo is too large. Make it smaller first.');
        }
        $content = $this->onlyThePicture($content, $extension);
        $path = self::FOLDER.'/'.Str::random(40).'.'.$extension;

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

    /**
     * Deletes a place or cable, and then the files of the photos that went with it. A refused delete keeps them.
     * The item is held from the start, so a photo that is added at the same time waits, and is then refused.
     */
    public function deleting(string $type, int $id, Closure $delete): mixed
    {
        [$result, $paths] = $this->database->transaction(function () use ($type, $id, $delete): array {
            $this->database->table(TopologyStore::tableOf($type))->where('id', $id)->lockForUpdate()->first(['id']);
            $paths = $this->database->table('network_map_photos')->where("{$type}_id", $id)->lockForUpdate()->pluck('path')->all();

            return [$delete(), $paths];
        });
        $this->forget($paths);

        return $result;
    }

    /**
     * Files that no photo uses, for example after a server stopped halfway. One of the last hour may still be on its way in.
     *
     * @return list<string>
     */
    public function leftovers(): array
    {
        $files = array_filter($this->files->files(self::FOLDER), fn (string $path): bool => $this->files->lastModified($path) < time() - 3600);

        return array_values(array_diff($files, $this->database->table('network_map_photos')->pluck('path')->all()));
    }

    /** @param  list<string>  $paths  from leftovers() */
    public function removeLeftovers(array $paths): void
    {
        $this->forget($paths);
    }

    /** Drawn again, the picture comes without what a phone hides in the file, such as where it was taken. The page turned it upright. */
    private function onlyThePicture(string $content, string $extension): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new InvalidArgumentException('This server cannot read photos yet. It needs the GD extension of PHP.');
        }
        $picture = @imagecreatefromstring($content);
        if ($picture === false) {
            throw new InvalidArgumentException('This photo cannot be read. Try another one.');
        }
        imagepalettetotruecolor($picture);
        imagealphablending($picture, false);
        imagesavealpha($picture, true);
        ob_start();
        match ($extension) {
            'jpg' => imagejpeg($picture, null, 90),
            'png' => imagepng($picture),
            'webp' => imagewebp($picture, null, 90),
        };

        return (string) ob_get_clean();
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
