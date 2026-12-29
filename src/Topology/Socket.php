<?php

namespace Ispgrid\NetworkMaps\Topology;

use InvalidArgumentException;

/**
 * One thing that can be joined, in the short form that the page, the server and the tests share:
 * core 3 of cable 12 is "c12.3", the input and port 2 of splitter 7 are "s7.in" and "s7.2", and ports of equipment
 * are "d4.port.5" (LIU or switch), "d5.pon.1" and "d5.in.2" (OLT). A sector has an input, "d9.in.1", and "d9.air" for all
 * the customers it serves. A radio link counts as a cable with one core.
 */
final readonly class Socket
{
    public const CORE = 'c';

    public const SPLITTER = 's';

    public const DEVICE = 'd';

    public function __construct(public string $type, public int $id, public string $name, public ?int $number) {}

    public static function parse(string $text): self
    {
        $number = '[1-9]\d{0,8}';
        if (preg_match("/^c($number)\.($number)$/D", $text, $match)) {
            return new self(self::CORE, (int) $match[1], 'core', (int) $match[2]);
        }
        if (preg_match("/^s($number)\.(in|$number)$/D", $text, $match)) {
            return $match[2] === 'in' ? new self(self::SPLITTER, (int) $match[1], 'in', null) : new self(self::SPLITTER, (int) $match[1], 'port', (int) $match[2]);
        }
        if (preg_match("/^d($number)\.air$/D", $text, $match)) {
            return new self(self::DEVICE, (int) $match[1], 'air', null);
        }
        if (preg_match("/^d($number)\.(port|pon|in)\.($number)$/D", $text, $match)) {
            return new self(self::DEVICE, (int) $match[1], $match[2], (int) $match[3]);
        }
        throw new InvalidArgumentException('Choose something to join.');
    }

    public static function core(int $cableId, int $core): self
    {
        return new self(self::CORE, $cableId, 'core', $core);
    }

    public function __toString(): string
    {
        return match (true) {
            $this->type === self::CORE => "c{$this->id}.{$this->number}",
            $this->type === self::SPLITTER => "s{$this->id}.".($this->number ?? 'in'),
            $this->number === null => "d{$this->id}.{$this->name}",
            default => "d{$this->id}.{$this->name}.{$this->number}",
        };
    }

    /**
     * What a stored end is. The back and the front of an LIU port are one socket to the user.
     *
     * @param  array<string, mixed>  $end
     */
    public static function ofEnd(array $end): self
    {
        return match (true) {
            $end['cable_id'] !== null => self::core((int) $end['cable_id'], (int) $end['core_number']),
            $end['device_id'] !== null => new self(self::DEVICE, (int) $end['device_id'],
                in_array($end['socket'], ['back', 'front'], true) ? 'port' : (string) $end['socket'], $end['socket_number'] === null ? null : (int) $end['socket_number']),
            default => new self(self::SPLITTER, (int) $end['splitter_id'], 'in', null),
        };
    }

    /**
     * Every joint as a pair of sockets. A splitter's joints are one row each; any other joint is a connection of its own,
     * except that a radio link and all that it feeds in one place are one connection, with the link first.
     *
     * @param  iterable<array<string, mixed>>  $connections
     * @param  iterable<array<string, mixed>>  $ends
     * @return list<array{a: self, b: self, connection: int, end: ?int, place: int}>
     */
    public static function joints(iterable $connections, iterable $ends): array
    {
        $byConnection = [];
        foreach ($ends as $end) {
            $byConnection[(int) $end['connection_id']][] = $end;
        }
        $joints = [];
        foreach ($connections as $connection) {
            $id = (int) $connection['id'];
            $rows = $byConnection[$id] ?? [];
            if ($connection['kind'] === 'splitter') {
                foreach ($rows as $row) {
                    $port = $row['role'] === 'input' ? new self(self::SPLITTER, $id, 'in', null) : new self(self::SPLITTER, $id, 'port', (int) $row['port_number']);
                    $joints[] = ['a' => $port, 'b' => self::ofEnd($row), 'connection' => $id, 'end' => (int) $row['id'], 'place' => (int) $connection['place_id']];
                }

                continue;
            }
            foreach (array_slice($rows, 1) as $row) {
                $joints[] = ['a' => self::ofEnd($rows[0]), 'b' => self::ofEnd($row), 'connection' => $id, 'end' => count($rows) > 2 ? (int) $row['id'] : null, 'place' => (int) $connection['place_id']];
            }
        }

        return $joints;
    }
}
