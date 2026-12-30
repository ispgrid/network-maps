<?php

namespace Ispgrid\NetworkMaps\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Ispgrid\NetworkMaps\Topology\PhotoStore;

#[Signature('network-maps:clean-photos {--force : Do not ask first}')]
#[Description('Delete photo files that no longer belong to anything on the network map')]
class CleanPhotosCommand extends Command
{
    public function handle(PhotoStore $photos): int
    {
        $files = $photos->leftovers();
        if ($files === []) {
            $this->info(__('Every photo file belongs to something on the map.'));

            return self::SUCCESS;
        }
        $this->warn(__('Photo files that belong to nothing on the map: :count', ['count' => count($files)]));
        if (! $this->option('force') && ! $this->confirm(__('Delete them?'))) {
            $this->info(__('Nothing was deleted.'));

            return self::FAILURE;
        }
        $photos->removeLeftovers($files);
        $this->info(__('Deleted.'));

        return self::SUCCESS;
    }
}
