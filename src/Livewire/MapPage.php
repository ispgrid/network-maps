<?php

namespace Ispgrid\NetworkMaps\Livewire;

use App\Livewire\Concerns\AuthorizesEveryRequest;
use App\Models\Account;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Ispgrid\NetworkMaps\Abilities;
use Ispgrid\NetworkMaps\Http\LibraryController;
use Ispgrid\NetworkMaps\MapDatabase;
use Ispgrid\NetworkMaps\Topology\BreakFinder;
use Ispgrid\NetworkMaps\Topology\BuildingService;
use Ispgrid\NetworkMaps\Topology\CableCutInService;
use Ispgrid\NetworkMaps\Topology\CutSimulationService;
use Ispgrid\NetworkMaps\Topology\DeviceService;
use Ispgrid\NetworkMaps\Topology\Graph;
use Ispgrid\NetworkMaps\Topology\JoinService;
use Ispgrid\NetworkMaps\Topology\MapQuery;
use Ispgrid\NetworkMaps\Topology\NetworkStore;
use Ispgrid\NetworkMaps\Topology\PhotoStore;
use Ispgrid\NetworkMaps\Topology\PowerBudget;
use Ispgrid\NetworkMaps\Topology\SplitterService;
use Ispgrid\NetworkMaps\Topology\StaleTopology;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Title('Network Maps')]
#[Layout('layouts::app')]
final class MapPage extends Component
{
    use AuthorizesEveryRequest;
    use WithFileUploads;

    /** The photo that the browser has just sent, until addPhoto() keeps it. */
    public ?UploadedFile $photo = null;

    /** The scripts of the page, in the order they are put into it. The first two are plain rules that are tested on their own. */
    public const SCRIPTS = [
        'networks.js', 'sockets.js', 'map/state.js', 'map/draw.js', 'map/picker.js', 'map/card.js', 'map/trace.js',
        'map/add.js', 'map/dialogs.js', 'map/notes.js', 'map/breaks.js', 'map/building.js', 'map/tower.js', 'map/page.js', 'map/start.js',
    ];

    /** What saveOnce() may run: every action that changes the map. */
    public const CHANGES = [
        'savePlace', 'movePlace', 'deletePlace', 'resizeBuilding', 'addCustomer', 'createNetwork', 'renameNetwork', 'deleteNetwork',
        'saveCable', 'saveCableWithPoleEnds', 'saveSpare', 'deleteCable', 'saveNote', 'addPhoto', 'removePhoto', 'connect', 'disconnect',
        'moveToSector', 'swapPorts', 'matchCores', 'addSplitter', 'removeSplitter', 'saveDevice', 'removeDevice', 'saveVlans', 'cutIn',
    ];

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

    /**
     * Makes a change under a token of the browser. When the signal goes before the answer arrives, the page asks
     * wasSaved() with the same token, so nothing is saved twice.
     *
     * @param  array<mixed>  $values
     * @return array{result: mixed, error: ?string, stale: bool}
     */
    public function saveOnce(string $token, string $method, array $values): array
    {
        $this->authorizeAccess();
        if (! in_array($method, self::CHANGES, true)) {
            throw new InvalidArgumentException('This is not a change to the map.');
        }
        $key = $this->tokenKey($token);
        if (! app('cache')->add($key, 'busy', 120)) {
            return ['result' => null, 'error' => __('This change was already sent.'), 'stale' => false];
        }
        $saved = false;
        try {
            $answer = $this->{$method}(...array_values($values));
            $saved = $answer['error'] === null;
        } finally {
            $saved ? app('cache')->put($key, 'saved', 3600) : app('cache')->forget($key);
        }

        return $answer;
    }

    /** "saved", "busy" or "no". After "no" the token is used up, so a change that still arrives late is refused. */
    public function wasSaved(string $token): string
    {
        $this->authorize(Abilities::EDIT);
        $key = $this->tokenKey($token);
        if (app('cache')->add($key, 'no', 3600)) {
            return 'no';
        }

        return app('cache')->get($key, 'no');
    }

    private function tokenKey(string $token): string
    {
        if (preg_match('/^[A-Za-z0-9-]{8,64}$/D', $token) !== 1) {
            throw new InvalidArgumentException('This change has no proper token.');
        }

        return 'network-maps:change:'.auth()->id().':'.$token;
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function savePlace(array $input, ?int $id = null, ?int $revision = null): array
    {
        $this->authorize(Abilities::EDIT);
        if (($input['kind'] ?? null) === 'customer') {
            $this->authorize('view-customers');
        }
        if ($id !== null) {
            $this->authorizeResidents($id);
        }
        if ($id === null && ! empty($input['mounted_on_id']) && in_array($input['kind'] ?? null, ['closure', 'splitter'], true)) {
            $ends = MapDatabase::connection()->table('network_map_places')->where('mounted_on_id', (int) $input['mounted_on_id'])->where('kind', 'end')->pluck('id')->all();
            $cables = MapDatabase::connection()->table('network_map_cables')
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
        if (MapDatabase::connection()->table('network_map_places')->where('id', $id)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }
        $this->authorizeResidents($id);

        return $this->attempt(fn () => app(TopologyStore::class)->movePlace($id, $networkId, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function resizeBuilding(int $id, int $floors, int $flats, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeResidents($id);

        return $this->attempt(fn () => app(BuildingService::class)->resize($id, $floors, $flats, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function addCustomer(int $buildingId, int $floor, string $flat, int $accountId, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorize('view-customers');

        return $this->attempt(fn () => app(BuildingService::class)->addCustomer($buildingId, $floor, $flat, $accountId, $revision));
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
            $current = MapDatabase::connection()->table('network_map_cables')->where('id', $id)->first(['from_place_id', 'to_place_id']);
            if ($current) {
                array_push($placeIds, (int) $current->from_place_id, (int) $current->to_place_id);
            }
        }
        if (MapDatabase::connection()->table('network_map_places')->whereIn('id', $placeIds)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }

        return $this->attempt(fn () => app(TopologyStore::class)->saveCable($input, $id, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function deletePlace(int $id, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        if (MapDatabase::connection()->table('network_map_places')->where('id', $id)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }
        $cables = MapDatabase::connection()->table('network_map_cables')
            ->where(fn ($query) => $query->where('from_place_id', $id)->orWhere('to_place_id', $id))
            ->pluck('id')->map(fn ($cableId): int => (int) $cableId)->all();
        $this->authorizeCustomerCables($cables);

        return $this->attempt(fn () => app(PhotoStore::class)->deleting('place', $id, fn () => app(TopologyStore::class)->deletePlace($id, $revision)));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function saveCableWithPoleEnds(array $input): array
    {
        $this->authorize(Abilities::EDIT);
        $placeIds = [(int) ($input['from_place_id'] ?? 0), (int) ($input['to_place_id'] ?? 0)];
        if (MapDatabase::connection()->table('network_map_places')->whereIn('id', $placeIds)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }

        return $this->attempt(fn () => app(TopologyStore::class)->saveCableWithPoleEnds($input));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function saveSpare(int $cableId, int $placeId, float $metres, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeCustomerCables([$cableId]);

        return $this->attempt(fn () => app(TopologyStore::class)->saveSpare($cableId, $placeId, $metres, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function deleteCable(int $id, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeCustomerCables([$id]);

        return $this->attempt(fn () => app(PhotoStore::class)->deleting('cable', $id, fn () => app(TopologyStore::class)->deleteCable($id, $revision)));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function saveNote(string $type, int $id, string $note, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeItem($type, $id);

        return $this->attempt(fn () => app(TopologyStore::class)->saveNote($type, $id, $note, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function addPhoto(string $type, int $id): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeItem($type, $id);
        $file = $this->photo;
        $this->photo = null;

        return $this->attempt(fn () => $file ? app(PhotoStore::class)->add($type, $id, $file, (int) auth()->id())
            : throw new InvalidArgumentException('Choose a photo first.'));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function removePhoto(int $id): array
    {
        $this->authorize(Abilities::EDIT);
        $photo = MapDatabase::connection()->table('network_map_photos')->where('id', $id)->first();
        if ($photo) {
            $this->authorizeItem($photo->place_id ? 'place' : 'cable', (int) ($photo->place_id ?? $photo->cable_id));
        }

        return $this->attempt(fn () => app(PhotoStore::class)->remove($id));
    }

    /**
     * @param  list<array{0: string, 1: string}>  $pairs
     * @return array{result: mixed, error: ?string, stale: bool}
     */
    public function connect(int $placeId, array $pairs, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(function () use ($placeId, $pairs, $revision): void {
            $this->authorizeSockets($placeId, $pairs);
            app(JoinService::class)->join($placeId, $pairs, $revision);
        });
    }

    /**
     * @param  list<array{0: string, 1: string}>  $pairs
     * @return array{result: mixed, error: ?string, stale: bool}
     */
    public function disconnect(int $placeId, array $pairs, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(function () use ($placeId, $pairs, $revision): void {
            $this->authorizeSockets($placeId, $pairs);
            app(JoinService::class)->disconnect($placeId, $pairs, $revision);
        });
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function moveToSector(int $placeId, string $line, string $sector, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(function () use ($placeId, $line, $sector, $revision): void {
            $this->authorizeSockets($placeId, [[$line, $sector]]);
            app(JoinService::class)->moveToSector($placeId, $line, $sector, $revision);
        });
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function swapPorts(int $placeId, string $a, string $b, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(function () use ($placeId, $a, $b, $revision): void {
            $this->authorizeSockets($placeId, [[$a, $b]]);
            app(JoinService::class)->swap($placeId, $a, $b, $revision);
        });
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function matchCores(int $placeId, int $cableA, int $cableB, int $revision): array
    {
        $this->authorize(Abilities::EDIT);
        $this->authorizeCustomerCables([$cableA, $cableB]);

        return $this->attempt(fn () => app(JoinService::class)->matching($placeId, $cableA, $cableB, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function addSplitter(int $placeId, int $ratio, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(fn () => app(SplitterService::class)->create($placeId, $ratio, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function removeSplitter(int $placeId, int $splitterId, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(fn () => app(SplitterService::class)->remove($placeId, $splitterId, $revision));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{result: mixed, error: ?string, stale: bool}
     */
    public function saveDevice(int $placeId, array $input, ?int $id, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(fn () => app(DeviceService::class)->save($placeId, $input, $id, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function removeDevice(int $placeId, int $id, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(fn () => app(DeviceService::class)->remove($placeId, $id, $revision));
    }

    /** @return array{result: mixed, error: ?string, stale: bool} */
    public function saveVlans(int $placeId, int $id, int $input, string $vlans, int $revision): array
    {
        $this->authorize(Abilities::EDIT);

        return $this->attempt(fn () => app(DeviceService::class)->saveVlans($placeId, $id, $input, $vlans, $revision));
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

    /**
     * Where a reading of an OTDR ends up. It follows only what this person may see.
     *
     * @return array{result: mixed, error: ?string, stale: bool}
     */
    public function findBreak(int $placeId, int $cableId, int $core, float $metres): array
    {
        $graph = Graph::from($this->snapshot());

        return $this->attempt(fn (): array => get_object_vars(app(BreakFinder::class)->find($graph, $placeId, $cableId, $core, $metres)));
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
        $place = MapDatabase::connection()->table('network_map_places')->where('account_id', $accountId)->first(['id', 'revision', 'latitude', 'longitude']);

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
        } catch (UniqueConstraintViolationException) {
            // Someone else took the same port, flat or customer in the same moment.
            return ['result' => null, 'error' => __((new StaleTopology)->getMessage()), 'stale' => true];
        }
    }

    /**
     * Customer permission is needed for a port that holds a customer's drop, also when the page did not show whose.
     *
     * @param  array<mixed>  $pairs
     */
    private function authorizeSockets(int $placeId, array $pairs): void
    {
        $sockets = array_merge(...array_map(fn (mixed $pair): array => array_values((array) $pair), array_values($pairs)));
        $this->authorizeCustomerCables(app(JoinService::class)->cablesTouching($placeId, $sockets));
    }

    /** Customer permission is needed for anything on a customer or their drop. */
    private function authorizeItem(string $type, int $id): void
    {
        if ($type === 'cable') {
            $this->authorizeCustomerCables([$id]);
        } elseif (MapDatabase::connection()->table('network_map_places')->where('id', $id)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }
    }

    /** Customers in a building belong to it, so changing it needs customer permission. */
    private function authorizeResidents(int $placeId): void
    {
        if (MapDatabase::connection()->table('network_map_places')->where('mounted_on_id', $placeId)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }
    }

    /** @param list<int> $cableIds */
    private function authorizeCustomerCables(array $cableIds): void
    {
        $places = [];
        foreach (MapDatabase::connection()->table('network_map_cables')->whereIn('id', $cableIds)->get(['from_place_id', 'to_place_id']) as $cable) {
            $places[] = (int) $cable->from_place_id;
            $places[] = (int) $cable->to_place_id;
        }
        if (MapDatabase::connection()->table('network_map_places')->whereIn('id', $places)->where('kind', 'customer')->exists()) {
            $this->authorize('view-customers');
        }
    }

    /** The files are joined on the server, so the add-on needs no build step. */
    public static function script(): string
    {
        return implode("\n", array_map(fn (string $file): string => trim((string) file_get_contents(__DIR__.'/../../resources/js/'.$file)), self::SCRIPTS));
    }

    public function render(): View
    {
        $user = auth()->user();

        return view('network-maps::map', ['script' => self::script(), 'libraries' => LibraryController::FILES, 'canSeeCustomers' => $user->can('view-customers'), 'settings' => [
            'canEdit' => $user->can(Abilities::EDIT),
            'canSeeCustomers' => $user->can('view-customers'),
            'photos' => url('network-maps/photos'),
            'basemap' => ['light' => config('network-maps.basemap_style'), 'dark' => config('network-maps.basemap_style_dark'), 'attribution' => config('network-maps.basemap_attribution')],
        ]]);
    }
}
