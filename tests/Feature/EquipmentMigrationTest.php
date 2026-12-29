<?php

use Illuminate\Database\QueryException;

require_once __DIR__.'/../support.php';

beforeEach(function () {
    $this->database = mapDatabase(2);
    $this->migration = require mapMigrations()[2];
    $this->database->table('accounts')->insert([['id' => 1], ['id' => 2]]);
    $this->place = fn (string $kind, array $more = []): int => (int) $this->database->table('network_map_places')
        ->insertGetId(['network_id' => 1, 'kind' => $kind, 'name' => $kind, 'latitude' => 25, 'longitude' => 81] + $more);
    $this->cable = fn (string $kind, int $from, int $to, array $more = []): int => (int) $this->database->table('network_map_cables')
        ->insertGetId(['kind' => $kind, 'from_place_id' => $from, 'to_place_id' => $to, 'cores' => 12] + $more);
});

it('turns recorded PONs into an OLT', function () {
    ($this->cable)('feeder', ($this->place)('pop'), ($this->place)('closure'), ['pon_cores' => '{"1":1,"12":3}']);

    $this->migration->up();

    $olt = $this->database->table('network_map_devices')->sole();
    expect([$olt->kind, $olt->name, (int) $olt->ports, (int) $olt->inputs])->toBe(['olt', 'OLT 1', 16, 4])
        ->and(mapJoints($this->database))->toBe(['c1.1 d1.pon.1', 'c1.3 d1.pon.12'])
        ->and($this->database->schema()->hasColumn('network_map_cables', 'pon_cores'))->toBeFalse();
});

it('makes one OLT for all cables of a POP and none for a POP without PONs', function () {
    $pop = ($this->place)('pop');
    ($this->place)('pop');
    ($this->cable)('feeder', $pop, ($this->place)('closure'), ['pon_cores' => '{"1":1}']);
    ($this->cable)('feeder', ($this->place)('closure'), $pop, ['pon_cores' => '{"20":5}']);

    $this->migration->up();

    $olt = $this->database->table('network_map_devices')->sole();
    expect([(int) $olt->place_id, (int) $olt->ports])->toBe([$pop, 20])
        ->and(mapJoints($this->database))->toBe(['c1.1 d1.pon.1', 'c2.5 d1.pon.20']);
});

it('keeps the port of each drop on the splitter of its box', function () {
    $box = ($this->place)('splitter');
    $splitter = $this->database->table('network_map_connections')->insertGetId(['place_id' => $box, 'kind' => 'splitter', 'ratio' => 8]);
    $joined = ($this->cable)('drop', $box, ($this->place)('customer', ['account_id' => 1]), ['port' => 2]);
    $this->database->table('network_map_core_ends')->insert(['connection_id' => $splitter, 'place_id' => $box, 'cable_id' => $joined, 'core_number' => 1, 'role' => 'output', 'port_number' => 2]);
    ($this->cable)('drop', $box, ($this->place)('customer', ['account_id' => 2]), ['port' => 3, 'customer_core' => 4]);

    $this->migration->up();

    expect(mapJoints($this->database))->toBe(['c1.1 s1.2', 'c2.4 s1.3'])
        ->and($this->database->schema()->hasColumn('network_map_cables', 'port'))->toBeFalse();
});

it('leaves out a port that the box does not have', function () {
    $box = ($this->place)('splitter');
    ($this->cable)('drop', $box, ($this->place)('customer', ['account_id' => 1]), ['port' => 9]);
    ($this->cable)('drop', ($this->place)('splitter'), ($this->place)('customer', ['account_id' => 2]), ['port' => 1]);
    $this->database->table('network_map_connections')->insert(['place_id' => $box, 'kind' => 'splitter', 'ratio' => 8]);

    $this->migration->up();

    expect(mapJoints($this->database))->toBe([]);
});

it('puts PONs and ports back when undone', function () {
    $box = ($this->place)('splitter');
    $pop = ($this->place)('pop');
    ($this->cable)('feeder', $pop, $box, ['pon_cores' => '{"1":1,"12":3}']);
    $this->database->table('network_map_connections')->insert(['place_id' => $box, 'kind' => 'splitter', 'ratio' => 8]);
    ($this->cable)('drop', $box, ($this->place)('customer', ['account_id' => 1]), ['port' => 3]);
    $this->migration->up();
    // One core now goes through an LIU, and a splitter feeds another one. The old record has no place for the second.
    $this->database->table('network_map_devices')->insert(['id' => 5, 'place_id' => $pop, 'kind' => 'liu', 'name' => 'LIU 1', 'ports' => 12]);
    $this->database->table('network_map_core_ends')->whereNotNull('device_id')->where('socket_number', 12)->update(['device_id' => 5, 'socket' => 'back', 'socket_number' => 7]);
    $patch = $this->database->table('network_map_connections')->insertGetId(['place_id' => $pop, 'kind' => 'patch']);
    foreach ([[5, 'front', 7], [1, 'pon', 12]] as [$device, $socket, $number]) {
        $this->database->table('network_map_core_ends')->insert(['connection_id' => $patch, 'place_id' => $pop, 'device_id' => $device, 'socket' => $socket, 'socket_number' => $number]);
    }
    $second = $this->database->table('network_map_connections')->insertGetId(['place_id' => $box, 'kind' => 'splitter', 'ratio' => 4]);
    $this->database->table('network_map_core_ends')->insert(['connection_id' => 1, 'place_id' => $box, 'splitter_id' => $second, 'role' => 'output', 'port_number' => 5]);

    $this->migration->down();

    expect(json_decode($this->database->table('network_map_cables')->where('id', 1)->value('pon_cores'), true))->toBe([1 => 1, 12 => 3])
        ->and((int) $this->database->table('network_map_cables')->where('id', 2)->value('port'))->toBe(3)
        ->and($this->database->schema()->hasTable('network_map_devices'))->toBeFalse()
        ->and($this->database->schema()->hasColumn('network_map_core_ends', 'socket'))->toBeFalse()
        ->and($this->database->table('network_map_core_ends')->count())->toBe(1);
});

it('runs on an empty map', function () {
    $this->migration->up();
    expect($this->database->table('network_map_devices')->count())->toBe(0);
    $this->migration->down();
    expect($this->database->schema()->hasColumns('network_map_cables', ['pon_cores', 'port']))->toBeTrue();
});

it('stops one port or one splitter input being used twice', function () {
    $this->migration->up();
    $pop = ($this->place)('pop');
    $this->database->table('network_map_devices')->insert(['id' => 1, 'place_id' => $pop, 'kind' => 'olt', 'name' => 'OLT 1', 'ports' => 8]);
    foreach ([1, 2, 3] as $id) {
        $this->database->table('network_map_connections')->insert(['id' => $id, 'place_id' => $pop, 'kind' => 'patch']);
    }
    $port = ['place_id' => $pop, 'device_id' => 1, 'socket' => 'pon', 'socket_number' => 1];
    $this->database->table('network_map_core_ends')->insert(['connection_id' => 1] + $port);
    expect(fn () => $this->database->table('network_map_core_ends')->insert(['connection_id' => 2] + $port))->toThrow(QueryException::class);
    $feed = ['place_id' => $pop, 'splitter_id' => 3];
    $this->database->table('network_map_core_ends')->insert(['connection_id' => 1] + $feed);
    expect(fn () => $this->database->table('network_map_core_ends')->insert(['connection_id' => 2] + $feed))->toThrow(QueryException::class);
});
