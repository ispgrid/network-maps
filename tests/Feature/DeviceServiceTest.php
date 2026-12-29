<?php

use Ispgrid\NetworkMaps\Topology\DeviceService;
use Ispgrid\NetworkMaps\Topology\StaleTopology;

require_once __DIR__.'/../support.php';

beforeEach(function () {
    $this->database = mapDatabase();
    fillFromFixture($this->database);
    $this->devices = new DeviceService($this->database->getConnection());
    $this->row = fn (int $id): object => $this->database->table('network_map_devices')->where('id', $id)->first();
});

it('adds equipment with the sizes in the design and refuses others', function (string $kind, int $ports, int $inputs, bool $ok) {
    $input = ['kind' => $kind, 'name' => 'New one', 'rack' => ' Rack 2 ', 'ports' => $ports, 'inputs' => $inputs];
    if (! $ok) {
        expect(fn () => $this->devices->save(1, $input, null, 1))->toThrow(InvalidArgumentException::class);

        return;
    }
    $saved = $this->devices->save(1, $input, null, 1);
    expect([$saved['name'], $saved['rack'], (int) $saved['ports'], (int) $saved['inputs']])->toBe(['New one', 'Rack 2', $ports, $kind === 'olt' ? $inputs : 0])
        ->and((int) $this->database->table('network_map_places')->where('id', 1)->value('revision'))->toBe(2);
})->with([
    ['liu', 6, 0, true], ['liu', 96, 0, true], ['liu', 7, 0, false], ['olt', 4, 1, true], ['olt', 16, 8, true], ['olt', 8, 3, false],
    ['olt', 12, 4, false], ['switch', 48, 0, true], ['switch', 5, 0, false], ['router', 8, 0, false],
]);

it('keeps equipment in a POP', function () {
    expect(fn () => $this->devices->save(2, ['kind' => 'liu', 'name' => 'LIU', 'ports' => 12], null, 1))->toThrow(InvalidArgumentException::class, 'Equipment belongs in a POP.');
});

it('refuses a missing name, a long one and two with one name in a place', function () {
    $liu = ['kind' => 'liu', 'ports' => 12];
    expect(fn () => $this->devices->save(1, $liu + ['name' => ' '], null, 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->devices->save(1, $liu + ['name' => str_repeat('a', 121)], null, 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->devices->save(1, $liu + ['name' => 'liu 1'], null, 1))->toThrow(InvalidArgumentException::class, 'Something here is already called liu 1.');
    // Its own name is no conflict.
    expect($this->devices->save(1, $liu + ['name' => 'LIU 1'], 1, 1)['name'])->toBe('LIU 1');
});

it('refuses to remove or shrink equipment below a port in use', function () {
    $this->database->table('network_map_core_ends')->where('id', 6)->update(['socket_number' => 7]);
    $this->database->table('network_map_devices')->where('id', 3)->update(['ports' => 24]);
    expect(fn () => $this->devices->remove(1, 3, 1))->toThrow(InvalidArgumentException::class, 'Take its joints off first.');
    $this->database->table('network_map_core_ends')->where('id', 6)->update(['socket_number' => 9]);
    expect(fn () => $this->devices->save(1, ['kind' => 'switch', 'name' => 'Switch 1', 'ports' => 8], 3, 1))->toThrow(InvalidArgumentException::class, 'Port 9 is in use.');
    expect(fn () => $this->devices->save(1, ['kind' => 'liu', 'name' => 'Switch 1', 'ports' => 24], 3, 1))->toThrow(InvalidArgumentException::class);

    $this->devices->remove(1, 4, 1);
    expect($this->database->table('network_map_devices')->where('id', 4)->exists())->toBeFalse();
});

it('keeps the size of a converted OLT that is not on the list', function () {
    $this->database->table('network_map_devices')->where('id', 2)->update(['ports' => 20]);
    expect((int) $this->devices->save(1, ['kind' => 'olt', 'name' => 'Main OLT', 'ports' => 20, 'inputs' => 4], 2, 1)['ports'])->toBe(20);
});

it('saves the VLANs of an OLT input', function () {
    $this->devices->saveVlans(1, 2, 2, ' 300,310 ', 1);
    expect(json_decode(($this->row)(2)->settings, true))->toBe(['vlans' => [1 => '100, 200', 2 => '300, 310']]);
    $this->devices->saveVlans(1, 2, 1, '', 2);
    expect(json_decode(($this->row)(2)->settings, true))->toBe(['vlans' => [2 => '300, 310']]);
    // A smaller OLT forgets the VLANs of inputs it no longer has.
    $this->devices->save(1, ['kind' => 'olt', 'name' => 'OLT 1', 'ports' => 8, 'inputs' => 1], 2, 3);
    expect(json_decode(($this->row)(2)->settings, true))->toBe(['vlans' => []]);
});

it('refuses VLANs that do not exist', function (string $vlans) {
    expect(fn () => $this->devices->saveVlans(1, 2, 1, $vlans, 1))->toThrow(InvalidArgumentException::class, 'Write VLAN numbers from 1 to 4094, with commas between them.');
})->with(['0', '4095', 'office', '100 200', '100,,200', '-5', '1.5']);

it('refuses VLANs on anything but an OLT input', function () {
    expect(fn () => $this->devices->saveVlans(1, 3, 1, '100', 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->devices->saveVlans(1, 2, 5, '100', 1))->toThrow(InvalidArgumentException::class);
});

it('refuses changes when someone else changed the place', function () {
    expect(fn () => $this->devices->save(1, ['kind' => 'liu', 'name' => 'LIU 9', 'ports' => 12], null, 7))->toThrow(StaleTopology::class)
        ->and(fn () => $this->devices->remove(1, 4, 7))->toThrow(StaleTopology::class)
        ->and(fn () => $this->devices->saveVlans(1, 2, 1, '5', 7))->toThrow(StaleTopology::class);
});

it('says so when only the database sees two names as the same', function () {
    // MySQL and MariaDB read "Jose" and "José" as one name. Here an index on the first three letters stands in for that.
    $this->database->getConnection()->statement('create unique index same_name on network_map_devices (place_id, substr(name, 1, 3)) where name like \'Jos%\'');
    $liu = ['kind' => 'liu', 'ports' => 12];
    $saved = $this->devices->save(1, $liu + ['name' => 'Jose'], null, 1);

    expect(fn () => $this->devices->save(1, $liu + ['name' => 'José'], null, 2))->toThrow(InvalidArgumentException::class, 'Something here is already called José.')
        ->and((int) $this->database->table('network_map_places')->where('id', 1)->value('revision'))->toBe(2)
        ->and($this->database->table('network_map_devices')->where('name', 'José')->exists())->toBeFalse();
});
