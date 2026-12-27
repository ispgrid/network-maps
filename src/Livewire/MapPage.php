<?php

namespace Ispgrid\NetworkMaps\Livewire;

use App\Livewire\Concerns\AuthorizesEveryRequest;
use App\Models\Account;
use Closure;
use Illuminate\Contracts\View\View;
use InvalidArgumentException;
use Ispgrid\NetworkMaps\Abilities;
use Ispgrid\NetworkMaps\Topology\CableCutInService;
use Ispgrid\NetworkMaps\Topology\CutSimulationService;
use Ispgrid\NetworkMaps\Topology\MapQuery;
use Ispgrid\NetworkMaps\Topology\NetworkStore;
use Ispgrid\NetworkMaps\Topology\PowerBudget;
use Ispgrid\NetworkMaps\Topology\SpliceService;
use Ispgrid\NetworkMaps\Topology\SplitterService;
use Ispgrid\NetworkMaps\Topology\StaleTopology;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('Network Maps')]
#[Layout('layouts::app')]
final class MapPage extends Component
{
    use AuthorizesEveryRequest;

    public function mount(): void
    {
        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        $this->authorize(Abilities::VIEW);
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        $this->authorizeAccess();

        return app(MapQuery::class)->snapshot(auth()->user()->can('view-customers'));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function savePlace(array $input, ?int $id = null, ?int $revision = null): array
    {
        $this->authorize(Abilities::EDIT);
        if (($input['kind'] ?? null) === 'customer') {
            $this->authorize('view-customers');
        }
        if ($id === null && ! empty($input['mounted_on_id']) && in_array($input['kind'] ?? null, ['closure', 'splitter'], true)) {
            $ends = app('db')->table('network_map_places')->where('mounted_on_id', (int) $input['mounted_on_id'])->where('kind', 'end')->pluck('id')->all();
            $cables = app('db')->table('network_map_cables')
                ->where(fn ($query) => $query->whereIn('from_place_id', $ends)->orWhereIn('to_place_id', $ends))
                ->pluck('id')->map(fn ($cableId): int => (int) $cableId)->all();
            $this->authorizeCustomerCables($cables);
        }

        return $this->attempt(fn () => app(TopologyStore::class)->savePlace($input, $id, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function movePlace(int $id, int $networkId, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        if (app('db')->table('network_map_places')->where('id', $id)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }

        return $this->attempt(fn () => app(TopologyStore::class)->movePlace($id, $networkId, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function createNetwork(string $name): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(fn () => app(NetworkStore::class)->create($name));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function renameNetwork(int $id, string $name, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(fn () => app(NetworkStore::class)->rename($id, $name, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function deleteNetwork(int $id, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(fn () => app(NetworkStore::class)->delete($id, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function saveCable(array $input, ?int $id = null, ?int $revision = null): array
    {
        $this->authorize(Abilities::EDIT);
        $placeIds = [(int) ($input['from_place_id'] ?? 0), (int) ($input['to_place_id'] ?? 0)];
        if ($id !== null) {
            $current = app('db')->table('network_map_cables')->where('id', $id)->first(['from_place_id', 'to_place_id']);
            if ($current) {
                array_push($placeIds, (int) $current->from_place_id, (int) $current->to_place_id);
            }
        }
        if (app('db')->table('network_map_places')->whereIn('id', $placeIds)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }

        return $this->attempt(fn () => app(TopologyStore::class)->saveCable($input, $id, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function deletePlace(int $id, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        if (app('db')->table('network_map_places')->where('id', $id)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }
        $cables = app('db')->table('network_map_cables')
            ->where(fn ($query) => $query->where('from_place_id', $id)->orWhere('to_place_id', $id))
            ->pluck('id')->map(fn ($cableId): int => (int) $cableId)->all();
        $this->authorizeCustomerCables($cables);

        return $this->attempt(fn () => app(TopologyStore::class)->deletePlace($id, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function saveCableWithPoleEnds(array $input): array
    {
        $this->authorize(Abilities::EDIT);
        $placeIds = [(int) ($input['from_place_id'] ?? 0), (int) ($input['to_place_id'] ?? 0)];
        if (app('db')->table('network_map_places')->whereIn('id', $placeIds)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }

        return $this->attempt(fn () => app(TopologyStore::class)->saveCableWithPoleEnds($input));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function deleteCable(int $id, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeCustomerCables([$id]);

        return $this->attempt(fn () => app(TopologyStore::class)->deleteCable($id, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function spliceMatching(int $placeId, int $cableA, int $cableB, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeCustomerCables([$cableA, $cableB]);

        return $this->attempt(fn () => app(SpliceService::class)->matching($placeId, $cableA, $cableB, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function splice(int $placeId, int $cableA, int $coreA, int $cableB, int $coreB, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeCustomerCables([$cableA, $cableB]);

        return $this->attempt(fn () => app(SpliceService::class)->splice($placeId, $cableA, $coreA, $cableB, $coreB, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function removeSplice(int $placeId, int $connectionId, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $cableIds = app('db')->table('network_map_core_ends')->where('connection_id', $connectionId)->pluck('cable_id')->map(fn ($id): int => (int) $id)->all();
        $this->authorizeCustomerCables($cableIds);

        return $this->attempt(fn () => app(SpliceService::class)->remove($placeId, $connectionId, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function savePons(int $cableId, array $assignments, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeCustomerCables([$cableId]);

        return $this->attempt(fn () => app(TopologyStore::class)->savePons($cableId, $assignments, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function createSplitter(int $placeId, int $ratio, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(fn () => app(SplitterService::class)->create($placeId, $ratio, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function assignSplitter(int $placeId, int $splitterId, string $role, ?int $port, int $cableId, int $core, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeCustomerCables([$cableId]);

        return $this->attempt(fn () => app(SplitterService::class)->assign($placeId, $splitterId, $role, $port, $cableId, $core, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function removeSplitterAssignment(int $placeId, int $splitterId, int $endId, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $cableId = app('db')->table('network_map_core_ends')->where('id', $endId)->value('cable_id');
        $this->authorizeCustomerCables($cableId === null ? [] : [(int) $cableId]);

        return $this->attempt(fn () => app(SplitterService::class)->removeAssignment($placeId, $splitterId, $endId, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function swapSplitterPorts(int $placeId, int $splitterId, int $firstCableId, int $secondCableId, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeCustomerCables([$firstCableId, $secondCableId]);

        return $this->attempt(fn () => app(SplitterService::class)->swapPorts($placeId, $splitterId, $firstCableId, $secondCableId, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function cutIn(int $cableId, int $closureId, string $firstName, string $secondName, int $cableRevision, int $closureRevision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeCustomerCables([$cableId]);

        return $this->attempt(fn () => app(CableCutInService::class)->cutIn($cableId, $closureId, $firstName, $secondName, $cableRevision, $closureRevision));
    }

    /** @return array<string, mixed> */
    public function traceCustomer(int $placeId): array
    {
        $this->authorize(Abilities::VIEW);
        $this->authorize('view-customers');
        $trace = app(TraceService::class)->trace($placeId);
        $power = app(PowerBudget::class)->estimate($trace);

        return ['trace' => get_object_vars($trace), 'power' => $power ? get_object_vars($power) : null];
    }

    /** @param list<int> $cableIds
     * @return array<string, mixed>
     */
    public function simulateCuts(array $cableIds): array
    {
        $this->authorize(Abilities::VIEW);
        $this->authorize('view-customers');
        if (count($cableIds) > 1000 || array_filter($cableIds, fn ($id): bool => ! is_int($id) || $id < 1)) {
            throw new InvalidArgumentException('Choose valid cables for the simulation.');
        }

        return get_object_vars(app(CutSimulationService::class)->simulate($cableIds));
    }

    /** @return list<array<string, mixed>> */
    public function findCustomers(string $query): array
    {
        $this->authorize(Abilities::VIEW);
        $this->authorize('view-customers');
        $query = trim($query);
        if (mb_strlen($query) < 2 || mb_strlen($query) > 100 || preg_match('/[%_\\\\]/', $query)) {
            return [];
        }

        return Account::query()->where(function ($builder) use ($query): void {
            $builder->where('username', 'like', "%{$query}%")->orWhere('fullname', 'like', "%{$query}%");
        })->limit(10)->get(['id', 'username', 'fullname', 'status_id', 'expiry'])->map(fn (Account $account): array => [
            'id' => $account->id, 'username' => $account->username, 'name' => $account->fullname ?: $account->username,
        ])->all();
    }

    /** @return array<string, mixed> */
    public function customer(int $accountId): array
    {
        $this->authorize(Abilities::VIEW);
        $this->authorize('view-customers');
        $account = Account::query()->findOrFail($accountId, ['id', 'username', 'fullname']);
        $place = app('db')->table('network_map_places')->where('account_id', $accountId)->first(['id', 'revision', 'latitude', 'longitude']);

        return ['id' => $account->id, 'username' => $account->username, 'name' => $account->fullname ?: $account->username, 'place' => $place ? (array) $place : null,
            'return_url' => route('customers.show', ['account' => $account->id, 'tab' => 'network-map'])];
    }

    /**
     * Runs a change to the map. One that is refused comes back with its reason, so the page can show it and keep what
     * was typed; nothing was saved then.
     *
     * @return array{result: mixed, error: ?string, stale: bool}
     */
    private function attempt(Closure $change): array
    {
        try {
            return ['result' => $change(), 'error' => null, 'stale' => false];
        } catch (StaleTopology|InvalidArgumentException $refused) {
            return ['result' => null, 'error' => __($refused->getMessage()), 'stale' => $refused instanceof StaleTopology];
        }
    }

    /** @param list<int> $cableIds */
    private function authorizeCustomerCables(array $cableIds): void
    {
        $places = [];
        foreach (app('db')->table('network_map_cables')->whereIn('id', $cableIds)->get(['from_place_id', 'to_place_id']) as $cable) {
            $places[] = (int) $cable->from_place_id;
            $places[] = (int) $cable->to_place_id;
        }
        if (app('db')->table('network_map_places')->whereIn('id', $places)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }
    }

    public function render(): View
    {
        return view('network-maps::map', ['networkRules' => file_get_contents(__DIR__.'/../../resources/js/networks.js')]);
    }
}
