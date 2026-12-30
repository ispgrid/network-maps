<?php

namespace Ispgrid\NetworkMaps\Livewire;

use App\Livewire\Concerns\AuthorizesEveryRequest;
use App\Models\Account;
use Illuminate\Contracts\View\View;
use Ispgrid\NetworkMaps\Abilities;
use Ispgrid\NetworkMaps\MapDatabase;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class CustomerMap extends Component
{
    use AuthorizesEveryRequest;

    #[Locked]
    public int $accountId;

    public function mount(int $accountId): void
    {
        $this->accountId = $accountId;
        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        $this->authorize('view-customers');
        $this->authorize(Abilities::VIEW);
    }

    public function render(): View
    {
        $account = Account::query()->findOrFail($this->accountId);
        $place = MapDatabase::connection()->table('network_map_places')->where('account_id', $account->id)->first(['latitude', 'longitude']);

        return view('network-maps::customer-map', ['place' => $place]);
    }
}
