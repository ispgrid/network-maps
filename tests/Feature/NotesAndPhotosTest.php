<?php

use App\Models\Account;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Config\Repository;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository as ConfigContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Ispgrid\NetworkMaps\Console\CleanPhotosCommand;
use Ispgrid\NetworkMaps\Console\DeleteOldCopyCommand;
use Ispgrid\NetworkMaps\Console\EraseCommand;
use Ispgrid\NetworkMaps\Http\PhotoController;
use Ispgrid\NetworkMaps\Livewire\MapPage;
use Ispgrid\NetworkMaps\Topology\CableCutInService;
use Ispgrid\NetworkMaps\Topology\MapEraser;
use Ispgrid\NetworkMaps\Topology\MapQuery;
use Ispgrid\NetworkMaps\Topology\OldMap;
use Ispgrid\NetworkMaps\Topology\PhotoStore;
use Ispgrid\NetworkMaps\Topology\StaleTopology;
use Ispgrid\NetworkMaps\Topology\TopologyStore;
use Ispgrid\NetworkMaps\Topology\TraceService;
use Spatie\Activitylog\Actions\LogActivityAction;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Support\CauserResolver;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

require_once __DIR__.'/../support.php';

const PICTURES = [
    'jpg' => '/9j/4AAQSkZJRgABAQEAYABgAAD//gA+Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBkZWZhdWx0IHF1YWxpdHkK/9sAQwAIBgYHBgUIBwcHCQkICgwUDQwLCwwZEhMPFB0aHx4dGhwcICQuJyAiLCMcHCg3KSwwMTQ0NB8nOT04MjwuMzQy/9sAQwEJCQkMCwwYDQ0YMiEcITIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIy/8AAEQgAAgACAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A+f6KKKAP/9k=',
    'png' => 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=',
    'webp' => 'UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoCAAIAAUAmJaQAA3AA/v02aAA=',
];

/*
 * The map of tests/fixtures/joins.json: POP 1, closure 2, box 3, customer 4. Cable 4 is the customer's drop.
 */
beforeEach(function () {
    $this->database = mapDatabase();
    fillFromFixture($this->database);
    $connection = $this->database->getConnection();
    $this->database->table('users')->insert(['id' => 1]);
    $this->folder = sys_get_temp_dir().'/network-maps-test-'.bin2hex(random_bytes(6));
    $app = new Application(dirname(__DIR__, 2));
    $this->disk = (new FilesystemManager($app))->build(['driver' => 'local', 'root' => $this->folder, 'throw' => true]);
    $this->store = new TopologyStore($connection);
    $this->photos = new PhotoStore($connection, $this->disk);
    $this->table = fn (string $name) => $connection->table("network_map_{$name}");
    $this->picture = function (string $type = 'jpg', ?string $name = null, string $more = ''): UploadedFile {
        file_put_contents($path = tempnam(sys_get_temp_dir(), 'nm'), (isset(PICTURES[$type]) ? base64_decode(PICTURES[$type]) : $type).$more);

        return new UploadedFile($path, $name ?? "photo.$type", null, null, true);
    };

    $this->gate = new class
    {
        /** @var list<string> */
        public array $denied = [];

        public function authorize(string $ability, mixed $arguments = []): Response
        {
            return in_array($ability, $this->denied, true) ? throw new AuthorizationException : Response::allow();
        }
    };
    $app->instance('db', $this->database->getDatabaseManager());
    $app->instance('translator', new Translator(new ArrayLoader, 'en'));
    $app->instance('auth', new class implements Factory
    {
        public function guard($name = null)
        {
            return $this;
        }

        public function shouldUse($name): void {}

        public function id(): int
        {
            return 1;
        }
    });
    foreach ([TopologyStore::class => $this->store, PhotoStore::class => $this->photos, Gate::class => $this->gate] as $name => $instance) {
        $app->instance($name, $instance);
    }
    Application::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $this->page = new MapPage;
});

afterEach(fn () => (new Filesystem)->deleteDirectory($this->folder));

it('keeps the note when a place or cable is edited without one', function () {
    $this->store->saveNote('place', 2, "Key at the shop.\nCall first.", 1);
    $this->store->saveNote('cable', 3, 'Runs under the bridge', 1);
    $place = (array) ($this->table)('places')->find(2);
    $cable = (array) ($this->table)('cables')->find(3);
    expect([$place['revision'], $cable['revision']])->toBe([2, 2]);

    $this->store->savePlace(['name' => 'JC-New'] + array_diff_key($place, ['notes' => 0]), 2, 2);
    $this->store->saveCable(['name' => 'New name'] + array_diff_key($cable, ['notes' => 0]), 3, 2);

    expect(($this->table)('places')->find(2)->notes)->toBe("Key at the shop.\nCall first.")
        ->and(($this->table)('cables')->find(3)->notes)->toBe('Runs under the bridge');
});

it('saves a note of 5,000 characters and refuses more', function () {
    $long = str_repeat("\u{0905}", 5000);
    expect($this->store->saveNote('place', 2, $long, 1)['notes'])->toBe($long);

    expect(fn () => $this->store->saveNote('place', 2, $long.'x', 2))->toThrow(InvalidArgumentException::class, 'A note can have up to 5,000 characters.')
        ->and(fn () => $this->store->saveNote('place', 2, 'late', 1))->toThrow(StaleTopology::class)
        ->and(fn () => $this->store->saveNote('road', 2, 'x', 1))->toThrow(InvalidArgumentException::class)
        ->and($this->store->saveNote('place', 2, "  \n ", 2)['notes'])->toBeNull();
});

it('accepts JPEG, PNG and WebP by content', function (string $type) {
    $photo = $this->photos->add('place', 2, ($this->picture)($type, 'anything.svg'), 1);
    $row = ($this->table)('photos')->find($photo['id']);

    expect($photo)->toBe(['id' => (int) $row->id, 'place_id' => 2, 'cable_id' => null])
        ->and($row->path)->toMatch("#^network-maps/photos/[A-Za-z0-9]{40}\\.$type$#")
        ->and(array_slice(getimagesizefromstring($this->disk->get($row->path)), 0, 3))->toBe(array_slice(getimagesizefromstring(base64_decode(PICTURES[$type])), 0, 3))
        ->and((int) $row->added_by)->toBe(1)->and($row->created_at)->not->toBeNull();
})->with(['jpg', 'png', 'webp']);

it('refuses an SVG or a page that is named .jpg', function (string $content) {
    expect(fn () => $this->photos->add('place', 2, ($this->picture)($content, 'photo.jpg'), 1))
        ->toThrow(InvalidArgumentException::class, 'Only JPEG, PNG and WebP photos can be added.');
    expect($this->disk->allFiles())->toBe([])->and(($this->table)('photos')->count())->toBe(0);
})->with(['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', '<html><script>alert(1)</script></html>', '', 'GIF89a']);

it('refuses the eleventh photo and one over 5 MB', function () {
    foreach (range(1, 10) as $i) {
        $this->photos->add('cable', 1, ($this->picture)(), 1);
    }
    expect(fn () => $this->photos->add('cable', 1, ($this->picture)(), 1))->toThrow(InvalidArgumentException::class, 'There are 10 photos already. Remove one first.')
        ->and($this->disk->allFiles())->toHaveCount(10);

    expect(fn () => $this->photos->add('place', 1, ($this->picture)(more: str_repeat('x', 5 * 1024 * 1024)), 1))
        ->toThrow(InvalidArgumentException::class, 'A photo can be up to 5 MB.');
    expect(fn () => $this->photos->add('place', 999, ($this->picture)(), 1))->toThrow(InvalidArgumentException::class, 'This map item no longer exists.');
    expect($this->disk->allFiles())->toHaveCount(10);
});

it('needs edit permission to add and remove, and customer permission for a customer', function () {
    $this->page->photo = ($this->picture)();
    $id = $this->page->addPhoto('place', 4)['result']['id'];
    expect($this->page->photo)->toBeNull();

    $this->gate->denied = ['edit-network-maps'];
    expect(fn () => $this->page->addPhoto('place', 2))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->page->removePhoto($id))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->page->saveNote('place', 2, 'x', 1))->toThrow(AuthorizationException::class);

    $this->gate->denied = ['view-customers'];
    foreach ([['place', 4], ['cable', 4]] as [$type, $item]) {
        expect(fn () => $this->page->addPhoto($type, $item))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->page->saveNote($type, $item, 'x', 1))->toThrow(AuthorizationException::class);
    }
    expect(fn () => $this->page->removePhoto($id))->toThrow(AuthorizationException::class)
        ->and($this->page->saveNote('place', 2, 'fine', 1)['error'])->toBeNull();

    $this->gate->denied = [];
    expect($this->page->removePhoto($id)['error'])->toBeNull()->and($this->disk->allFiles())->toBe([])
        ->and($this->page->addPhoto('place', 2)['error'])->toBe('Choose a photo first.');
});

it('shows a photo of a customer only with customer permission', function () {
    $open = $this->photos->add('place', 2, ($this->picture)(), 1)['id'];
    $home = $this->photos->add('place', 4, ($this->picture)(), 1)['id'];
    $drop = $this->photos->add('cable', 4, ($this->picture)(), 1)['id'];
    $query = new MapQuery($this->store, $this->database->getConnection(), new TraceService($this->store));

    expect($query->snapshot(true)['photos'])->toBe([['id' => $open, 'place_id' => 2, 'cable_id' => null], ['id' => $home, 'place_id' => 4, 'cable_id' => null], ['id' => $drop, 'place_id' => null, 'cable_id' => 4]])
        ->and($query->snapshot(false)['photos'])->toBe([['id' => $open, 'place_id' => 2, 'cable_id' => null]]);

    $allows = function (int $id): bool {
        try {
            return (new PhotoController)->path($id) !== '';
        } catch (AuthorizationException) {
            return false;
        }
    };
    expect(array_map($allows, [$open, $home, $drop]))->toBe([true, true, true]);
    $this->gate->denied = ['view-customers'];
    expect(array_map($allows, [$open, $home, $drop]))->toBe([true, false, false]);
    $this->gate->denied = ['view-network-maps'];
    expect(array_map($allows, [$open, $home, $drop]))->toBe([false, false, false]);
});

it('deletes the files with their place or cable, and keeps them when the delete is refused', function () {
    $this->photos->add('place', 1, ($this->picture)(), 1);
    $this->photos->add('place', 2, ($this->picture)(), 1);
    $this->photos->add('cable', 3, ($this->picture)(), 1);

    expect($this->page->deletePlace(1, 1)['error'])->toBe('Remove its cables and radio links first.')->and($this->disk->allFiles())->toHaveCount(3)
        ->and($this->page->deleteCable(3, 9)['stale'])->toBeTrue()->and($this->disk->allFiles())->toHaveCount(3)
        ->and($this->page->deleteCable(3, 1)['error'])->toBeNull()->and($this->disk->allFiles())->toHaveCount(2)
        ->and($this->page->deletePlace(2, (int) ($this->table)('places')->find(2)->revision)['error'])->toBeNull()->and($this->disk->allFiles())->toHaveCount(1)
        ->and(($this->table)('photos')->count())->toBe(1);
});

it('copies the note to both halves of a cut cable and keeps the photos on the first', function () {
    ($this->table)('places')->where('id', 1)->update(['latitude' => 21, 'longitude' => 79]);
    ($this->table)('places')->where('id', 2)->update(['latitude' => 21, 'longitude' => 79.01]);
    $this->store->saveNote('cable', 1, 'Tension wire is loose', 1);
    $this->photos->add('cable', 1, ($this->picture)(), 1);
    $closure = $this->store->savePlace(['kind' => 'closure', 'name' => 'JC-Mid', 'latitude' => 21, 'longitude' => 79.005, 'network_id' => 1]);

    $cut = (new CableCutInService($this->database->getConnection()))->cutIn(1, (int) $closure['id'], 'A', 'B', 2, 1);

    expect(($this->table)('cables')->whereIn('id', [$cut['first'], $cut['second']])->pluck('notes')->all())->toBe(['Tension wire is loose', 'Tension wire is loose'])
        ->and(($this->table)('photos')->pluck('cable_id')->map(intval(...))->all())->toBe([$cut['first']])
        ->and($this->disk->allFiles())->toHaveCount(1);
});

it('moves the note and photos of a loose end to the equipment that takes its place', function () {
    $pole = (int) $this->store->savePlace(['kind' => 'pole', 'name' => 'Pole 1', 'latitude' => 21, 'longitude' => 79, 'network_id' => 1])['id'];
    $end = (int) $this->store->savePlace(['kind' => 'end', 'name' => 'Loose end', 'latitude' => 21, 'longitude' => 79, 'mounted_on_id' => $pole])['id'];
    $this->store->saveNote('place', $end, 'Coil tied to the pole', 1);
    $this->photos->add('place', $end, ($this->picture)(), 1);

    $closure = $this->store->savePlace(['kind' => 'closure', 'name' => 'JC-9', 'latitude' => 21, 'longitude' => 79, 'mounted_on_id' => $pole]);

    expect($closure['notes'])->toBe('Coil tied to the pole')->and((int) ($this->table)('photos')->value('place_id'))->toBe((int) $closure['id']);
});

it('takes the hidden location out of a photo, also when the page did not', function (string $type) {
    // Exif with one GPS field, as a phone writes it.
    $exif = "II*\0".pack('VvvvVVV', 8, 1, 0x8825, 4, 1, 26, 0).pack('vvvV', 1, 1, 2, 2)."N\0\0\0".pack('V', 0);
    $plain = base64_decode(PICTURES[$type]);
    $chunk = fn (string $name, string $data): string => pack('N', strlen($data)).$name.$data.pack('N', crc32($name.$data));
    $content = match ($type) {
        'jpg' => substr($plain, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 8)."Exif\0\0".$exif.substr($plain, 2),
        'png' => substr($plain, 0, 33).$chunk('eXIf', $exif).substr($plain, 33),
        'webp' => 'RIFF'.pack('V', 4 + 18 + strlen($plain) - 12 + 8 + strlen($exif)).'WEBPVP8X'.pack('V', 10)."\x08\0\0\0\1\0\0\1\0\0".substr($plain, 12).'EXIF'.pack('V', strlen($exif)).$exif,
    };
    expect($content)->toContain($exif)->and(getimagesizefromstring($content)[0])->toBe(2);

    $photo = $this->photos->add('place', 2, ($this->picture)($content), 1);

    $kept = $this->disk->get(($this->table)('photos')->find($photo['id'])->path);
    expect($kept)->not->toContain($exif)->not->toContain('Exif')->not->toContain('eXIf')->not->toContain('EXIF')
        ->and(getimagesizefromstring($kept)[0])->toBe(2);
})->with(['jpg', 'png', 'webp']);

it('refuses a photo that cannot be read and one with too many pixels', function () {
    $broken = substr(base64_decode(PICTURES['png']), 0, 40);
    expect(fn () => $this->photos->add('place', 2, ($this->picture)($broken), 1))->toThrow(InvalidArgumentException::class, 'This photo cannot be read. Try another one.');

    $huge = substr_replace(base64_decode(PICTURES['png']), pack('NN', 5000, 5000), 16, 8);
    expect(fn () => $this->photos->add('place', 2, ($this->picture)($huge), 1))->toThrow(InvalidArgumentException::class, 'This photo is too large. Make it smaller first.')
        ->and($this->disk->allFiles())->toBe([])->and(($this->table)('photos')->count())->toBe(0);
});

it('holds the place or cable from before it lists the photos until it is gone', function (string $type, int $id) {
    // A photo that someone adds at the same time then waits, and finds nothing to belong to.
    $this->photos->add($type, $id, ($this->picture)(), 1);
    $log = [];
    $connection = $this->database->getConnection();
    $connection->setEventDispatcher(new Dispatcher);
    $connection->listen(function ($query) use (&$log, $connection): void {
        $log[] = [$connection->transactionLevel(), $query->sql];
    });

    $this->photos->deleting($type, $id, function () use (&$log): void {
        $log[] = [$this->database->getConnection()->transactionLevel(), 'delete'];
        expect($this->disk->allFiles())->toHaveCount(1);
    });

    expect(array_column($log, 0))->toBe([1, 1, 1])
        ->and($log[0][1])->toContain("network_map_{$type}s")->and($log[1][1])->toContain('network_map_photos')->and($log[2][1])->toBe('delete')
        ->and($this->disk->allFiles())->toBe([]);
})->with([['place', 2], ['cable', 3]]);

it('writes every photo that is opened in the Activity log', function () {
    $app = Application::getInstance();
    $core = $this->database->schema('default');
    $core->create('activity_log', function (Blueprint $table): void {
        $table->id();
        foreach (['log_name', 'description', 'subject_type', 'event', 'causer_type', 'attribute_changes', 'properties', 'batch_uuid'] as $column) {
            $table->text($column)->nullable();
        }
        $table->unsignedBigInteger('subject_id')->nullable();
        $table->unsignedBigInteger('causer_id')->nullable();
        $table->timestamps();
    });
    $staff = (new ReflectionClass(CauserResolver::class))->newInstanceWithoutConstructor();
    $staff->setCauser((new User)->forceFill(['id' => 1]));
    $app->instance('config', new Repository(['activitylog' => ['enabled' => true, 'default_log_name' => 'default', 'activity_model' => Activity::class, 'actions' => ['log_activity' => LogActivityAction::class]]]));
    $app->instance(ConfigContract::class, $app->make('config'));
    $app->instance(CauserResolver::class, $staff);
    $app->instance('filesystem', new class($this->disk)
    {
        public function __construct(private readonly object $disk) {}

        public function disk(string $name): object
        {
            return $this->disk;
        }
    });
    $this->store->savePlace(['name' => 'JC-02'] + (array) ($this->table)('places')->find(2), 2, 1);
    ($this->table)('cables')->where('id', 1)->update(['name' => '']);
    $photo = fn (string $type, int $id): int => $this->photos->add($type, $id, ($this->picture)(), 1)['id'];
    [$closure, $cable, $home, $drop, $lost] = [$photo('place', 2), $photo('cable', 1), $photo('place', 4), $photo('cable', 4), $photo('place', 2)];
    $this->disk->delete(($this->table)('photos')->find($lost)->path);

    foreach ([$closure, $cable, $home, $drop] as $id) {
        expect((new PhotoController)($id)->getStatusCode())->toBe(200);
    }
    // Nothing was opened here: the file is gone, or this person may not see it.
    expect(fn () => (new PhotoController)($lost))->toThrow(NotFoundHttpException::class);
    $this->gate->denied = ['view-customers'];
    expect(fn () => (new PhotoController)($home))->toThrow(AuthorizationException::class);

    $customer = (int) ($this->table)('places')->find(4)->account_id;
    $entries = $this->database->table('activity_log')->orderBy('id')->get()
        ->map(fn (object $row): array => [$row->event, (int) $row->causer_id, $row->subject_type, $row->subject_id === null ? null : (int) $row->subject_id, json_decode($row->attribute_changes, true)])->all();
    expect($entries)->toBe([
        ['network-map-photo-opened', 1, null, null, ['attributes' => ['place' => 'JC-02', 'photo' => $closure]]],
        ['network-map-photo-opened', 1, null, null, ['attributes' => ['cable' => '#1', 'photo' => $cable]]],
        ['network-map-photo-opened', 1, Account::class, $customer, ['attributes' => ['photo' => $home]]],
        ['network-map-photo-opened', 1, Account::class, $customer, ['attributes' => ['photo' => $drop]]],
    ]);
});

it('finds the files that no photo uses, but not one that is being added', function () {
    $this->photos->add('place', 2, ($this->picture)(), 1);
    $this->disk->put('network-maps/photos/old.jpg', 'x');
    $this->disk->put('network-maps/photos/new.jpg', 'x');
    $this->disk->put('documents/1.jpg', 'x');
    touch($this->folder.'/network-maps/photos/old.jpg', time() - 7200);
    touch($this->disk->path(($this->table)('photos')->value('path')), time() - 7200);

    expect($this->photos->leftovers())->toBe(['network-maps/photos/old.jpg']);

    $this->photos->removeLeftovers($this->photos->leftovers());
    expect($this->photos->leftovers())->toBe([])->and($this->disk->allFiles())->toHaveCount(3)->and($this->disk->exists('documents/1.jpg'))->toBeTrue();
});

it('erases the whole map with its photos at once and leaves the rest', function () {
    $this->photos->add('place', 2, ($this->picture)(), 1);
    $this->disk->put('network-maps/photos/old.jpg', 'x');
    $this->disk->put('documents/1.jpg', 'x');
    ($this->table)('places')->where('id', 3)->update(['mounted_on_id' => 1]);
    $accounts = $this->database->table('accounts')->count();
    $old = new OldMap($this->database->getConnection('default'), $this->database->getConnection());
    installOldMap();
    $old->move(fn (): bool => true);
    $eraser = new MapEraser($this->database->getConnection(), $this->disk, $old);
    expect($eraser->counts())->toBe(['places' => ($this->table)('places')->count(), 'cables' => ($this->table)('cables')->count(), 'photos' => 1]);

    $eraser->erase();

    foreach (['places', 'cables', 'waypoints', 'connections', 'core_ends', 'devices', 'photos'] as $name) {
        expect(($this->table)($name)->count())->toBe(0);
    }
    expect(($this->table)('networks')->pluck('name')->all())->toBe(['Main network'])
        ->and($this->disk->allFiles())->toBe(['documents/1.jpg'])
        ->and($this->database->table('accounts')->count())->toBe($accounts)
        ->and($old->exists())->toBeFalse();
});

it('asks before it erases the map or old photo files, and a no deletes nothing', function () {
    $this->photos->add('place', 2, ($this->picture)(), 1);
    $this->disk->put('network-maps/photos/old.jpg', 'x');
    touch($this->folder.'/network-maps/photos/old.jpg', time() - 7200);
    $app = Application::getInstance();
    $app->instance(MapEraser::class, new MapEraser($this->database->getConnection(), $this->disk, new OldMap($this->database->getConnection('default'), $this->database->getConnection())));
    $app->instance(PhotoStore::class, $this->photos);
    $run = function (Command $command, string $answer, array $options = []) use ($app): array {
        $command->setLaravel($app);
        $tester = new CommandTester($command);
        $tester->setInputs([$answer]);

        return [$tester->execute($options), $tester->getDisplay()];
    };
    $places = ($this->table)('places')->count();

    [$code, $said] = $run(new EraseCommand, 'no');
    expect($code)->toBe(1)->and($said)->toContain("$places places")->toContain('1 photos')->toContain('Nothing was deleted.');
    expect($run(new CleanPhotosCommand, 'no')[0])->toBe(1)->and($this->disk->allFiles())->toHaveCount(2)->and(($this->table)('places')->count())->toBe($places);

    expect($run(new CleanPhotosCommand, 'yes')[0])->toBe(0)->and($this->disk->allFiles())->toHaveCount(1)
        ->and($run(new CleanPhotosCommand, '')[1])->toContain('Every photo file belongs to something on the map.');

    expect($run(new EraseCommand, '', ['--force' => true])[0])->toBe(0)->and($this->disk->allFiles())->toBe([])->and(($this->table)('places')->count())->toBe(0);
});

it('deletes the old copy of the map after asking, and never before it has moved', function () {
    $app = Application::getInstance();
    $old = new OldMap($this->database->getConnection('default'), $this->database->getConnection());
    $app->instance(OldMap::class, $old);
    $run = function (string $answer) use ($app): array {
        $command = new DeleteOldCopyCommand;
        $command->setLaravel($app);
        $tester = new CommandTester($command);
        $tester->setInputs([$answer]);

        return [$tester->execute([]), $tester->getDisplay()];
    };
    expect($run('yes'))->toBe([0, 'There is no old copy of the map.'.PHP_EOL]);

    installOldMap();
    expect($run('yes')[0])->toBe(1)->and($old->exists())->toBeTrue();
    $old->move(fn (): bool => true);
    expect($run('no')[0])->toBe(1)->and($old->exists())->toBeTrue();
    $places = ($this->table)('places')->count();
    expect($run('yes')[0])->toBe(0)->and($old->exists())->toBeFalse()->and(($this->table)('places')->count())->toBe($places);
});
