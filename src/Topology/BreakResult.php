<?php

namespace Ispgrid\NetworkMaps\Topology;

/** Where a reading of so many metres of fibre ends up on the map. */
final readonly class BreakResult
{
    /**
     * One spot, or one for each drop after a splitter that is long enough.
     *
     * @param  list<array{cable_id: int, core: int, from_place_id: int, into_metres: float, latitude: float, longitude: float, near_place_id: ?int, near_metres: ?float, coil: bool, port: ?string, customer_place_id: ?int, coils: list<array{place_id: int, metres: float}>, line: list<array{latitude: float, longitude: float}>, stretch: list<array{latitude: float, longitude: float}>}>  $spots
     * @param  float  $total  how far the recorded fibre goes, up to the reading
     * @param  float  $over  what is left of the reading after that
     * @param  ?int  $stoppedAtPlaceId  where the recorded fibre ends, or where the splitter is
     * @param  int  $near  metres each way to look in first
     * @param  int  $wide  metres each way that the reading can be off at most
     * @param  bool  $hidden  the break can also be in a drop that this person may not see
     */
    public function __construct(
        public array $spots,
        public float $total,
        public float $over,
        public ?int $stoppedAtPlaceId,
        public ?int $splitterId,
        public int $near,
        public int $wide,
        public bool $hidden = false,
    ) {}
}
