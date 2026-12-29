<?php

namespace Ispgrid\NetworkMaps\Topology;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/** The equipment in a POP: LIU, OLT and switch. And the sectors of a tower. */
final class DeviceService
{
    use ChangesPlaces;

    private const PORTS = ['liu' => [6, 12, 24, 48, 96], 'olt' => [4, 8, 16], 'switch' => [8, 16, 24, 48]];

    private const INPUTS = [1, 2, 4, 8];

    private const WIDTHS = [60, 90, 120, 360];

    /** In GHz. */
    private const BANDS = ['2.4', '5', '6', '60'];

    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function save(int $placeId, array $input, ?int $id, int $revision): array
    {
        $kind = (string) ($input['kind'] ?? '');
        $name = trim((string) ($input['name'] ?? ''));
        $rack = trim((string) ($input['rack'] ?? ''));
        $sector = $kind === 'sector' ? $this->sector($input) : null;
        $ports = $sector ? 0 : filter_var($input['ports'] ?? null, FILTER_VALIDATE_INT);
        $inputs = match ($kind) {
            'olt' => filter_var($input['inputs'] ?? 4, FILTER_VALIDATE_INT),
            'sector' => 1,
            default => 0,
        };
        if (! $sector && ! isset(self::PORTS[$kind])) {
            throw new InvalidArgumentException('Choose an LIU, an OLT or a switch.');
        }
        if ($name === '' || mb_strlen($name) > 120 || mb_strlen($rack) > 60) {
            throw new InvalidArgumentException('Enter a name of up to 120 characters and a rack of up to 60.');
        }

        $taken = new InvalidArgumentException(__('Something here is already called :name.', ['name' => $name]));
        $change = function () use ($placeId, $id, $revision, $kind, $name, $rack, $ports, $inputs, $sector, $taken): array {
            if ($this->lockPlace($placeId, $revision)->kind !== ($sector ? 'tower' : 'pop')) {
                throw new InvalidArgumentException($sector ? 'Sectors belong on a tower.' : 'Equipment belongs in a POP.');
            }
            $current = $id === null ? null : $this->device($placeId, $id);
            if ($current && $current->kind !== $kind) {
                throw new InvalidArgumentException('Equipment type cannot be changed.');
            }
            if ((! $sector && ! in_array($ports, self::PORTS[$kind], true) && (! $current || $ports !== (int) $current->ports))
                || ($kind === 'olt' && ! in_array($inputs, self::INPUTS, true) && (! $current || $inputs !== (int) $current->inputs))) {
                throw new InvalidArgumentException('Choose one of the sizes.');
            }
            foreach ($this->database->table('network_map_devices')->where('place_id', $placeId)->pluck('name', 'id') as $otherId => $other) {
                if ($otherId !== $id && mb_strtolower($other) === mb_strtolower($name)) {
                    throw $taken;
                }
            }
            $values = ['name' => $name, 'rack' => $rack === '' ? null : $rack, 'ports' => $ports, 'inputs' => $inputs, 'updated_at' => date('Y-m-d H:i:s')];
            if ($sector) {
                $values['settings'] = json_encode($sector, JSON_THROW_ON_ERROR);
            }
            if ($current) {
                foreach (['in' => [$inputs, 'Input :number is in use.'], 'port' => [$ports, 'Port :number is in use.'], 'pon' => [$ports, 'PON :number is in use.'],
                    'back' => [$ports, 'Port :number is in use.'], 'front' => [$ports, 'Port :number is in use.']] as $socket => [$limit, $message]) {
                    $used = $this->database->table('network_map_core_ends')->where('device_id', $id)->where('socket', $socket)->max('socket_number');
                    if ($used > $limit) {
                        throw new InvalidArgumentException(__($message, ['number' => $used]));
                    }
                }
                if ($kind === 'olt') {
                    $values['settings'] = $this->withVlans($current, array_filter($this->vlans($current), fn (int $input): bool => $input <= $inputs, ARRAY_FILTER_USE_KEY));
                }
                $this->database->table('network_map_devices')->where('id', $id)->update($values);
            } else {
                $id = (int) $this->database->table('network_map_devices')->insertGetId(['place_id' => $placeId, 'kind' => $kind, 'created_at' => $values['updated_at']] + $values);
            }
            $this->advance($placeId);

            return (array) $this->database->table('network_map_devices')->where('id', $id)->first();
        };
        try {
            return $this->database->transaction($change);
        } catch (UniqueConstraintViolationException) {
            // MySQL and MariaDB also treat names such as "Jose" and "José" as the same.
            throw $taken;
        }
    }

    /** @return array{direction: int, width: int, band: string} where a sector faces, in degrees from the north, how wide, and its band */
    private function sector(array $input): array
    {
        $direction = filter_var($input['direction'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 359]]);
        $width = filter_var($input['width'] ?? null, FILTER_VALIDATE_INT);
        $band = is_scalar($input['band'] ?? null) ? (string) $input['band'] : '';
        if ($direction === false || ! in_array($width, self::WIDTHS, true) || ! in_array($band, self::BANDS, true)) {
            throw new InvalidArgumentException('Choose a direction, a width and a band.');
        }

        return ['direction' => $direction, 'width' => $width, 'band' => $band];
    }

    public function remove(int $placeId, int $id, int $revision): void
    {
        $this->database->transaction(function () use ($placeId, $id, $revision): void {
            $this->lockPlace($placeId, $revision);
            $this->device($placeId, $id);
            if ($this->database->table('network_map_core_ends')->where('device_id', $id)->exists()) {
                throw new InvalidArgumentException('Take its joints off first.');
            }
            $this->database->table('network_map_devices')->where('id', $id)->delete();
            $this->advance($placeId);
        });
    }

    /** The VLANs that come in through one input of an OLT. An empty text forgets them. */
    public function saveVlans(int $placeId, int $id, int $input, string $vlans, int $revision): void
    {
        $numbers = trim($vlans) === '' ? [] : array_map(trim(...), explode(',', $vlans));
        foreach ($numbers as $number) {
            if (! ctype_digit($number) || strlen($number) > 4 || (int) $number < 1 || (int) $number > 4094) {
                throw new InvalidArgumentException('Write VLAN numbers from 1 to 4094, with commas between them.');
            }
        }
        $this->database->transaction(function () use ($placeId, $id, $input, $numbers, $revision): void {
            $this->lockPlace($placeId, $revision);
            $olt = $this->device($placeId, $id);
            if ($olt->kind !== 'olt' || $input < 1 || $input > (int) $olt->inputs) {
                throw new InvalidArgumentException('Choose an input of an OLT.');
            }
            $all = $this->vlans($olt);
            unset($all[$input]);
            if ($numbers) {
                $all[$input] = implode(', ', array_map(intval(...), $numbers));
            }
            ksort($all);
            $this->database->table('network_map_devices')->where('id', $id)->update(['settings' => $this->withVlans($olt, $all), 'updated_at' => date('Y-m-d H:i:s')]);
            $this->advance($placeId);
        });
    }

    private function device(int $placeId, int $id): object
    {
        return $this->database->table('network_map_devices')->where('id', $id)->where('place_id', $placeId)->lockForUpdate()->first()
            ?? throw new InvalidArgumentException('This equipment no longer exists.');
    }

    /** @return array<int, string> */
    private function vlans(object $olt): array
    {
        return json_decode($olt->settings ?? '{}', true)['vlans'] ?? [];
    }

    /** @param array<int, string> $vlans */
    private function withVlans(object $olt, array $vlans): string
    {
        return json_encode(['vlans' => (object) $vlans] + (json_decode($olt->settings ?? '{}', true) ?: []), JSON_THROW_ON_ERROR);
    }
}
