<?php

namespace Ispgrid\NetworkMaps\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Ispgrid\NetworkMaps\Topology\MapEraser;

#[Signature('network-maps:erase {--force : Do not ask first}')]
#[Description('Delete the whole network map with its notes and photos')]
class EraseCommand extends Command
{
    public function handle(MapEraser $eraser): int
    {
        ['places' => $places, 'cables' => $cables, 'photos' => $photos] = $eraser->counts();
        $this->warn(__('This deletes the whole map: :places places, :cables cables and :photos photos, with their notes. It cannot be undone.', compact('places', 'cables', 'photos')));
        if (! $this->option('force') && ! $this->confirm(__('Delete the map?'))) {
            $this->info(__('Nothing was deleted.'));

            return self::FAILURE;
        }
        $eraser->erase();
        $this->info(__('The map is deleted. Backups that were made before still hold it until they are deleted too.'));

        return self::SUCCESS;
    }
}
