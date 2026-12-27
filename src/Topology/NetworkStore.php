<?php

namespace Ispgrid\NetworkMaps\Topology;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

final class NetworkStore
{
    public const MISSING = 'This network no longer exists. Choose another.';

    private const TAKEN = 'There is already a network with this name.';

    public function __construct(private readonly ConnectionInterface $database) {}

    /** @return array<string, mixed> */
    public function create(string $name): array
    {
        $name = $this->name($name);

        return $this->unlessTaken(function () use ($name): array {
            $this->refuseTaken($name);
            $now = date('Y-m-d H:i:s');

            return $this->row((int) $this->database->table('network_map_networks')->insertGetId(['name' => $name, 'created_at' => $now, 'updated_at' => $now]));
        });
    }

    /** @return array<string, mixed> */
    public function rename(int $id, string $name, ?int $revision): array
    {
        $name = $this->name($name);

        return $this->unlessTaken(function () use ($id, $name, $revision): array {
            $this->expect($this->database->table('network_map_networks')->where('id', $id)->lockForUpdate()->first(), $revision);
            $this->refuseTaken($name, $id);
            $this->database->table('network_map_networks')->where('id', $id)->update([
                'name' => $name, 'revision' => $revision + 1, 'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return $this->row($id);
        });
    }

    public function delete(int $id, ?int $revision): void
    {
        $this->database->transaction(function () use ($id, $revision): void {
            // Every row is locked, so two people cannot delete the last two networks at the same moment.
            $networks = $this->database->table('network_map_networks')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $this->expect($networks->get($id), $revision);
            if ($networks->count() === 1) {
                throw new InvalidArgumentException('Keep at least one network.');
            }
            if ($this->database->table('network_map_places')->where('network_id', $id)->exists()) {
                throw new InvalidArgumentException('Move or delete everything in this network first.');
            }
            $this->database->table('network_map_networks')->where('id', $id)->delete();
        });
    }

    private function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Enter a network name of up to 120 characters.');
        }

        return $name;
    }

    private function refuseTaken(string $name, ?int $except = null): void
    {
        foreach ($this->database->table('network_map_networks')->pluck('name', 'id') as $id => $other) {
            if ((int) $id !== $except && mb_strtolower($other) === mb_strtolower($name)) {
                throw new InvalidArgumentException(self::TAKEN);
            }
        }
    }

    /**
     * MySQL also treats names such as "Jose" and "José" as the same, and two people can save one name at once.
     *
     * @return array<string, mixed>
     */
    private function unlessTaken(Closure $change): array
    {
        try {
            return $this->database->transaction($change);
        } catch (UniqueConstraintViolationException) {
            throw new InvalidArgumentException(self::TAKEN);
        }
    }

    private function expect(?object $network, ?int $revision): void
    {
        if (! $network) {
            throw new InvalidArgumentException(self::MISSING);
        }
        if ((int) $network->revision !== $revision) {
            throw new StaleTopology;
        }
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        return (array) $this->database->table('network_map_networks')->where('id', $id)->first();
    }
}
