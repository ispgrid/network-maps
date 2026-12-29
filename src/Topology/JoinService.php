<?php

namespace Ispgrid\NetworkMaps\Topology;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/** The only place that joins two things and takes them apart: cores, splitters, radio links, sectors, LIU, OLT and switch ports. */
final class JoinService
{
    use ChangesPlaces;

    private const TAKEN = 'That port or core is already connected.';

    private const CIRCLE = 'Splitters cannot feed each other in a circle.';

    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Makes all the joints, or none.
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     */
    public function join(int $placeId, array $pairs, int $revision): void
    {
        $pairs = $this->pairs($pairs);
        $this->database->transaction(function () use ($placeId, $pairs, $revision): void {
            $place = $this->lockPlace($placeId, $revision);
            foreach ($pairs as [$a, $b]) {
                $this->connect($place, $a, $b);
            }
            $this->advance($placeId);
        });
    }

    /**
     * Takes all the joints off, or none.
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     */
    public function disconnect(int $placeId, array $pairs, int $revision): void
    {
        $pairs = $this->pairs($pairs);
        $this->database->transaction(function () use ($placeId, $pairs, $revision): void {
            $this->lockPlace($placeId, $revision);
            foreach ($pairs as [$a, $b]) {
                $wanted = [(string) $a, (string) $b];
                $joint = null;
                foreach ($this->jointsAt($placeId) as $candidate) {
                    if (in_array([(string) $candidate['a'], (string) $candidate['b']], [$wanted, array_reverse($wanted)], true)) {
                        $joint = $candidate;
                    }
                }
                if (! $joint) {
                    throw new InvalidArgumentException('This joint no longer exists.');
                }
                $joint['end'] === null
                    ? $this->database->table('network_map_connections')->where('id', $joint['connection'])->delete()
                    : $this->database->table('network_map_core_ends')->where('id', $joint['end'])->delete();
            }
            $this->advance($placeId);
        });
    }

    /** Takes a radio customer off their sector and puts them on another one of the same tower. */
    public function moveToSector(int $placeId, string $line, string $sector, int $revision): void
    {
        $this->database->transaction(function () use ($placeId, $line, $sector, $revision): void {
            $this->lockPlace($placeId, $revision);
            foreach ($this->jointsAt($placeId) as $joint) {
                if ((string) $joint['a'] === $line && $joint['b']->name === 'air') {
                    $this->database->table('network_map_connections')->where('id', $joint['connection'])->delete();
                }
            }
            $this->join($placeId, [[$line, $sector]], $revision);
        });
    }

    /** What is on one splitter port goes to the other, and the other way round. One of them may be free. */
    public function swap(int $placeId, string $a, string $b, int $revision): void
    {
        [[$first, $second]] = $this->pairs([[$a, $b]]);
        $this->database->transaction(function () use ($placeId, $first, $second, $revision): void {
            $this->lockPlace($placeId, $revision);
            $rows = [];
            foreach ([$first, $second] as $port) {
                if ($port->type !== Socket::SPLITTER || $port->number === null) {
                    throw new InvalidArgumentException('Choose two ports of a splitter.');
                }
                $this->check($placeId, $port);
                $rows[] = $this->database->table('network_map_core_ends')->where('connection_id', $port->id)->where('role', 'output')
                    ->where('port_number', $port->number)->lockForUpdate()->first();
            }
            if ((string) $first === (string) $second || (! $rows[0] && ! $rows[1])) {
                throw new InvalidArgumentException('Choose a port that is in use, then another port.');
            }
            $table = $this->database->table('network_map_core_ends');
            $table->clone()->whereIn('id', array_column(array_filter($rows), 'id'))->delete();
            foreach ([[$rows[0], $second], [$rows[1], $first]] as [$row, $port]) {
                if (! $row) {
                    continue;
                }
                if ($row->splitter_id !== null && $this->feeds((int) $row->splitter_id, $port->id)) {
                    throw new InvalidArgumentException(self::CIRCLE);
                }
                $table->clone()->insert(['connection_id' => $port->id, 'port_number' => $port->number] + (array) $row);
            }
            $this->advance($placeId);
        });
    }

    /**
     * Joins every core that is free on both cables to the core with the same number.
     *
     * @return array{added: int, skipped: int, pairs: list<array{0: string, 1: string}>}
     */
    public function matching(int $placeId, int $cableA, int $cableB, int $revision): array
    {
        return $this->database->transaction(function () use ($placeId, $cableA, $cableB, $revision): array {
            $place = $this->lockPlace($placeId, $revision);
            $cores = [];
            foreach ([$cableA, $cableB] as $cable) {
                $cores[] = $this->check($placeId, Socket::core($cable, 1));
            }
            if (array_filter($cores, is_string(...))) {
                throw new InvalidArgumentException('Choose cores of two different cables.');
            }
            $pairs = [];
            for ($core = 1; $core <= min($cores); $core++) {
                $ends = [Socket::core($cableA, $core), Socket::core($cableB, $core)];
                if (! $this->taken($placeId, $ends[0]) && ! $this->taken($placeId, $ends[1])) {
                    $this->connect($place, ...$ends);
                    $pairs[] = array_map(strval(...), $ends);
                }
            }
            if ($pairs) {
                $this->advance($placeId);
            }

            return ['added' => count($pairs), 'skipped' => min($cores) - count($pairs), 'pairs' => $pairs];
        });
    }

    /**
     * The cables that a change to these sockets touches: their own, and those of what they are joined to now.
     *
     * @param  array<mixed>  $sockets
     * @return list<int>
     */
    public function cablesTouching(int $placeId, array $sockets): array
    {
        $names = array_filter($sockets, is_string(...));
        $touched = array_map(Socket::parse(...), $names);
        foreach ($this->jointsAt($placeId) as $joint) {
            if (in_array((string) $joint['a'], $names, true) || in_array((string) $joint['b'], $names, true)) {
                array_push($touched, $joint['a'], $joint['b']);
            }
        }

        return array_values(array_unique(array_map(fn (Socket $socket): int => $socket->id, array_filter($touched, fn (Socket $socket): bool => $socket->type === Socket::CORE))));
    }

    private function connect(object $place, Socket $a, Socket $b): void
    {
        // Cores first, then splitters, then equipment, so each kind of joint is described once.
        if (strpos('csd', $a->type) > strpos('csd', $b->type)) {
            [$a, $b] = [$b, $a];
        }
        $placeId = (int) $place->id;
        $kinds = array_map(fn (Socket $socket): string => is_int($kind = $this->check($placeId, $socket)) ? 'core' : $kind, [$a, $b]);

        if ($kinds[0] === 'link' && ($kinds[1] === 'link' || ($kinds[1] === 'sector' && $b->name === 'in'))) {
            $this->feed($placeId, $a, $b);

            return;
        }
        if ($b->type !== Socket::DEVICE && array_intersect($kinds, ['link', 'line'])) {
            throw new InvalidArgumentException('These two cannot be joined.');
        }
        if ($a->type === Socket::CORE && $b->type === Socket::CORE) {
            if ($a->id === $b->id || ! in_array($place->kind, ['closure', 'splitter', 'pop'], true)) {
                throw new InvalidArgumentException('Choose cores of two different cables.');
            }
            $this->refuseTaken($placeId, $a, $b);
            $this->pair($placeId, 'splice', $this->end($a), $this->end($b));

            return;
        }
        if ($a->type === Socket::CORE && $b->type === Socket::SPLITTER) {
            $this->refuseTaken($placeId, $a, $b);
            $this->onSplitter($placeId, $b, $this->end($a));
            if ($b->number !== null) {
                // The customer moves to this core, unless the one they use is joined here too.
                $drop = $this->database->table('network_map_cables')->where('id', $a->id)->where('kind', 'drop')->where('customer_core', '!=', $a->number)->first();
                if ($drop && ! $this->taken($placeId, new Socket(Socket::CORE, $a->id, 'core', (int) $drop->customer_core))) {
                    $this->database->table('network_map_cables')->where('id', $a->id)->update(['customer_core' => $a->number, 'revision' => $this->database->raw('revision + 1')]);
                }
            }

            return;
        }
        if ($a->type === Socket::SPLITTER && $b->type === Socket::SPLITTER) {
            [$port, $input] = $a->number === null ? [$b, $a] : [$a, $b];
            if ($port->number === null || $input->number !== null || $port->id === $input->id) {
                throw new InvalidArgumentException('Join a port of one splitter to the input of another.');
            }
            $this->refuseTaken($placeId, $port, $input);
            if ($this->feeds($input->id, $port->id)) {
                throw new InvalidArgumentException(self::CIRCLE);
            }
            $this->onSplitter($placeId, $port, ['splitter_id' => $input->id]);

            return;
        }
        // One of the two is equipment. An LIU port has a side for each: the fibre at the back, the patch cord in front.
        $sides = ["{$kinds[0]}.{$a->name}", "{$kinds[1]}.{$b->name}"];
        $allowed = $a->id !== $b->id || $a->type !== $b->type;
        sort($sides);
        $allowed = $allowed && in_array($sides, [
            ['core.core', 'liu.port'], ['core.core', 'olt.pon'], ['liu.port', 'olt.pon'], ['liu.port', 'switch.port'],
            ['olt.in', 'switch.port'], ['switch.port', 'switch.port'], ['link.core', 'switch.port'], ['line.core', 'sector.air'],
        ], true);
        if (! $allowed) {
            throw new InvalidArgumentException('These two cannot be joined.');
        }
        $side = $a->type === Socket::CORE ? 'back' : 'front';
        $ends = [$this->end($a, $kinds[0] === 'liu' ? $side : null), $this->end($b, $kinds[1] === 'liu' ? $side : null)];
        foreach ([$a, $b] as $i => $socket) {
            if ($this->taken($placeId, $socket, $ends[$i]['socket'] ?? null)) {
                throw new InvalidArgumentException(self::TAKEN);
            }
        }
        $this->pair($placeId, 'patch', ...$ends);
    }

    /** Joins a radio link to a sector or to another link. One link can feed several, so what is free goes to the other. */
    private function feed(int $placeId, Socket $link, Socket $fed): void
    {
        if ((string) $link === (string) $fed) {
            throw new InvalidArgumentException('These two cannot be joined.');
        }
        if ($fed->type === Socket::CORE && $this->taken($placeId, $fed)) {
            [$link, $fed] = [$fed, $link];
        }
        $this->refuseTaken($placeId, $fed);
        $ends = $this->database->table('network_map_core_ends');
        $own = $ends->clone()->where('place_id', $placeId)->where($this->end($link))->lockForUpdate()->first();
        if (! $own) {
            $this->pair($placeId, 'patch', $this->end($link), $this->end($fed));

            return;
        }
        $rows = $ends->clone()->where('connection_id', $own->connection_id)->orderBy('id')->lockForUpdate()->get();
        if ($rows[0]->id !== $own->id) {
            // The link was joined as the second of two. It feeds from now on, so it goes first.
            if ($rows->count() > 2 || $rows[0]->cable_id === null) {
                throw new InvalidArgumentException(self::TAKEN);
            }
            $ends->clone()->where('id', $rows[0]->id)->delete();
            $ends->clone()->insert(['id' => null] + (array) $rows[0]);
        } elseif ($rows[1]->socket === 'port') {
            throw new InvalidArgumentException(self::TAKEN);
        }
        $ends->clone()->insert($this->end($fed) + ['connection_id' => $own->connection_id, 'place_id' => $placeId]);
    }

    /**
     * Refuses a socket that this place does not have. Returns what it belongs to: the number of cores of a cable as an
     * integer when asked for a core, "link" or "line" (to a customer) for radio, or the kind of splitter or equipment.
     */
    private function check(int $placeId, Socket $socket): int|string
    {
        if ($socket->type === Socket::CORE) {
            $cable = $this->database->table('network_map_cables')->where('id', $socket->id)->lockForUpdate()->first();
            if (! $cable || ! in_array($placeId, [(int) $cable->from_place_id, (int) $cable->to_place_id], true) || $socket->number > (int) $cable->cores) {
                throw new InvalidArgumentException('Choose a core of a cable that ends here.');
            }

            if ($cable->kind === 'radio') {
                return $this->database->table('network_map_places')->whereIn('id', [$cable->from_place_id, $cable->to_place_id])->where('kind', 'customer')->exists() ? 'line' : 'link';
            }

            return (int) $cable->cores;
        }
        if ($socket->type === Socket::SPLITTER) {
            $splitter = $this->database->table('network_map_connections')->where('id', $socket->id)->where('place_id', $placeId)->where('kind', 'splitter')->first();
            if (! $splitter || $socket->number > (int) $splitter->ratio) {
                throw new InvalidArgumentException('Choose a splitter port that exists here.');
            }

            return 'splitter';
        }
        $device = $this->database->table('network_map_devices')->where('id', $socket->id)->where('place_id', $placeId)->first();
        $limit = match ("{$device?->kind}.{$socket->name}") {
            'liu.port', 'switch.port', 'olt.pon' => (int) $device->ports,
            'olt.in', 'sector.in' => (int) $device->inputs,
            'sector.air' => PHP_INT_MAX,
            default => 0,
        };
        if ($limit === 0 || $socket->number > $limit) {
            throw new InvalidArgumentException('Choose a port that exists here.');
        }

        return $device->kind;
    }

    /** @return array<string, int|string> the columns that hold this socket */
    private function end(Socket $socket, ?string $side = null): array
    {
        return $socket->type === Socket::CORE
            ? ['cable_id' => $socket->id, 'core_number' => $socket->number]
            : ['device_id' => $socket->id, 'socket' => $side ?? $socket->name, 'socket_number' => $socket->number];
    }

    private function refuseTaken(int $placeId, Socket ...$sockets): void
    {
        foreach ($sockets as $socket) {
            if ($this->taken($placeId, $socket)) {
                throw new InvalidArgumentException(self::TAKEN);
            }
        }
    }

    private function taken(int $placeId, Socket $socket, ?string $side = null): bool
    {
        if ($socket->name === 'air') {
            return false;
        }
        $ends = $this->database->table('network_map_core_ends')->where('place_id', $placeId);
        if ($socket->type !== Socket::SPLITTER) {
            return $ends->where($this->end($socket, $side))->exists();
        }
        if ($socket->number !== null) {
            return $ends->where('connection_id', $socket->id)->where('role', 'output')->where('port_number', $socket->number)->exists();
        }

        return $ends->where(fn ($query) => $query->where('splitter_id', $socket->id)
            ->orWhere(fn ($query) => $query->where('connection_id', $socket->id)->where('role', 'input')))->exists();
    }

    /** Whether the first splitter feeds the second, straight or through others. */
    private function feeds(int $first, int $second): bool
    {
        for ($splitter = $second, $seen = []; $splitter && ! isset($seen[$splitter]); $seen[$splitter] = true, $splitter = $above) {
            if ($splitter === $first) {
                return true;
            }
            $above = (int) $this->database->table('network_map_core_ends')->where('splitter_id', $splitter)->value('connection_id');
        }

        return false;
    }

    /** @param array<string, int|string> $end */
    private function onSplitter(int $placeId, Socket $port, array $end): void
    {
        $this->database->table('network_map_core_ends')->insert($end + ['connection_id' => $port->id, 'place_id' => $placeId,
            'role' => $port->number === null ? 'input' : 'output', 'port_number' => $port->number]);
    }

    /**
     * @param  array<string, int|string>  $a
     * @param  array<string, int|string>  $b
     */
    private function pair(int $placeId, string $kind, array $a, array $b): void
    {
        $now = date('Y-m-d H:i:s');
        $id = $this->database->table('network_map_connections')->insertGetId(['place_id' => $placeId, 'kind' => $kind, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([$a, $b] as $end) {
            $this->database->table('network_map_core_ends')->insert(['connection_id' => $id, 'place_id' => $placeId] + $end);
        }
    }

    /**
     * @param  array<mixed>  $pairs
     * @return non-empty-list<array{0: Socket, 1: Socket}>
     */
    private function pairs(array $pairs): array
    {
        $read = [];
        foreach ($pairs as $pair) {
            if (! is_array($pair) || count($pair) !== 2 || ! is_string($pair[0] ?? null) || ! is_string($pair[1] ?? null)) {
                throw new InvalidArgumentException('Choose something to join.');
            }
            $read[] = [Socket::parse($pair[0]), Socket::parse($pair[1])];
        }
        if (! $read || count($read) > 288) {
            throw new InvalidArgumentException('Choose something to join.');
        }

        return $read;
    }
}
