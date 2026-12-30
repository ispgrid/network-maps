<?php

namespace Ispgrid\NetworkMaps\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Ispgrid\NetworkMaps\Topology\OldMap;

#[Signature('network-maps:delete-old-copy {--force : Do not ask first}')]
#[Description('Delete the copy of the network map that v0.1.1 left in the database of ISPGrid')]
class DeleteOldCopyCommand extends Command
{
    public function handle(OldMap $old): int
    {
        if (! $old->exists()) {
            $this->info(__('There is no old copy of the map.'));

            return self::SUCCESS;
        }
        if (! $old->moved()) {
            $this->error(__('The map has not moved to its own database yet, so this is not a copy. Nothing was deleted.'));

            return self::FAILURE;
        }
        $this->warn(__('This deletes the copy of the map from before v0.2.0. The map that you use now stays. Open it first and see that everything is there.'));
        if (! $this->option('force') && ! $this->confirm(__('Delete the old copy?'))) {
            $this->info(__('Nothing was deleted.'));

            return self::FAILURE;
        }
        $old->delete();
        $this->info(__('Deleted.'));

        return self::SUCCESS;
    }
}
