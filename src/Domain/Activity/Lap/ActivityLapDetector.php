<?php

declare(strict_types=1);

namespace App\Domain\Activity\Lap;

use App\Domain\Activity\ActivityId;
use App\Domain\Activity\Stream\ActivityStream;
use App\Domain\Activity\Stream\ActivityStreamRepository;
use App\Domain\Activity\Stream\ActivityStreams;
use App\Domain\Activity\Stream\StreamType;
use App\Infrastructure\Measurement\Length\Meter;
use App\Infrastructure\Measurement\Velocity\MetersPerSecond;

/**
 * Detects laps from the GPS trace instead of relying on the lap messages written by the device.
 *
 * Some devices (Zwift in particular) emit a lap message at every interval transition. Those are workout
 * steps, not laps: a VO2 max session can contain 20 such "laps" while the route was only ridden once.
 * A real lap is a complete loop, which means the athlete came back close to the starting point after
 * having covered a meaningful distance. The metrics of each loop are then rebuilt from the streams.
 */
final readonly class ActivityLapDetector
{
    /** How close to the starting point a sample must be to close a loop. */
    private const int LOOP_RADIUS_IN_METER = 100;
    /** Minimum distance between two loop crossings, to avoid counting the same crossing twice. */
    private const int MIN_DISTANCE_BETWEEN_CROSSINGS_IN_METER = 500;
    /** Loops shorter than this are not laps. */
    private const int MIN_LOOP_DISTANCE_IN_METER = 1000;
    private const int EARTH_RADIUS_IN_METER = 6371000;

    public function __construct(
        private ActivityStreamRepository $activityStreamRepository,
        private ActivityLapRepository $activityLapRepository,
        private ActivityLapIdFactory $activityLapIdFactory,
    ) {
    }

    public function detect(ActivityId $activityId): ActivityLaps
    {
        $streams = $this->activityStreamRepository->findByActivityId($activityId);
        $latLngStream = $streams->filterOnType(StreamType::LAT_LNG);
        if (!$latLngStream instanceof ActivityStream || [] === $latLngStream->getData()) {
            // No GPS at all: keep the laps recorded by the device as a fallback.
            return $this->activityLapRepository->findBy($activityId);
        }

        $latLng = array_values($latLngStream->getData());
        $startPoint = $this->firstValidCoordinate($latLng);
        if (null === $startPoint) {
            return $this->activityLapRepository->findBy($activityId);
        }

        $distanceStream = $this->streamData($streams, StreamType::DISTANCE);
        $loopEndIndexes = $this->findLoopEndIndexes($latLng, $distanceStream, $startPoint);
        if (count($loopEndIndexes) < 2) {
            return ActivityLaps::empty();
        }

        $laps = [];
        $segmentStartIndex = 0;
        foreach ($loopEndIndexes as $loopEndIndex) {
            $lap = $this->buildLap($activityId, count($laps) + 1, $segmentStartIndex, $loopEndIndex, $streams);
            if ($lap instanceof ActivityLap) {
                $laps[] = $lap;
            }
            // The crossing point belongs to both the end of the previous loop and the start of the next one.
            $segmentStartIndex = $loopEndIndex;
        }

        if (count($laps) < 2) {
            return ActivityLaps::empty();
        }

        $averageSpeeds = array_map(
            static fn (ActivityLap $lap): float => $lap->getAverageSpeed()->toFloat(),
            $laps,
        );
        $minAverageSpeed = MetersPerSecond::from(min($averageSpeeds));
        $maxAverageSpeed = MetersPerSecond::from(max($averageSpeeds));

        $detectedLaps = ActivityLaps::empty();
        foreach ($laps as $lap) {
            $detectedLaps->add(ActivityLap::create(
                lapId: $this->activityLapIdFactory->random(),
                activityId: $lap->getActivityId(),
                lapNumber: $lap->getLapNumber(),
                name: $lap->getName(),
                elapsedTimeInSeconds: $lap->getElapsedTimeInSeconds(),
                movingTimeInSeconds: $lap->getMovingTimeInSeconds(),
                distance: $lap->getDistance(),
                averageSpeed: $lap->getAverageSpeed(),
                minAverageSpeed: $minAverageSpeed,
                maxAverageSpeed: $maxAverageSpeed,
                maxSpeed: $lap->getMaxSpeed(),
                elevationDifference: $lap->getElevationDifference(),
                averageHeartRate: $lap->getAverageHeartRate(),
            ));
        }

        return $detectedLaps;
    }

    /**
     * @param array<int, mixed> $latLng
     *
     * @return array{0: float, 1: float}|null
     */
    private function firstValidCoordinate(array $latLng): ?array
    {
        foreach ($latLng as $coordinate) {
            if (is_array($coordinate) && 2 === count($coordinate)
                && is_numeric($coordinate[0]) && is_numeric($coordinate[1])
                && 0.0 !== (float) $coordinate[0] && 0.0 !== (float) $coordinate[1]) {
                return [(float) $coordinate[0], (float) $coordinate[1]];
            }
        }

        return null;
    }

    /**
     * @param array<int, mixed>         $latLng
     * @param array<int, mixed>         $distanceStream
     * @param array{0: float, 1: float} $startPoint
     *
     * @return list<int>
     */
    private function findLoopEndIndexes(array $latLng, array $distanceStream, array $startPoint): array
    {
        $loopEndIndexes = [];
        $lastCrossingDistance = 0.0;

        foreach ($latLng as $index => $coordinate) {
            if (!is_array($coordinate) || 2 !== count($coordinate)
                || !is_numeric($coordinate[0]) || !is_numeric($coordinate[1])) {
                continue;
            }
            if (!isset($distanceStream[$index]) || !is_numeric($distanceStream[$index])) {
                continue;
            }

            $traveledDistance = (float) $distanceStream[$index];
            if ($traveledDistance - $lastCrossingDistance < self::MIN_DISTANCE_BETWEEN_CROSSINGS_IN_METER) {
                continue;
            }

            if ($this->distanceInMeter($startPoint, [(float) $coordinate[0], (float) $coordinate[1]]) <= self::LOOP_RADIUS_IN_METER) {
                $loopEndIndexes[] = $index;
                $lastCrossingDistance = $traveledDistance;
            }
        }

        return $loopEndIndexes;
    }

    private function buildLap(
        ActivityId $activityId,
        int $lapNumber,
        int $startIndex,
        int $endIndex,
        ActivityStreams $streams,
    ): ?ActivityLap {
        $distanceStream = $this->streamData($streams, StreamType::DISTANCE);
        if (!isset($distanceStream[$endIndex], $distanceStream[$startIndex])
            || !is_numeric($distanceStream[$endIndex]) || !is_numeric($distanceStream[$startIndex])) {
            return null;
        }

        $lapDistance = (float) $distanceStream[$endIndex] - (float) $distanceStream[$startIndex];
        if ($lapDistance < self::MIN_LOOP_DISTANCE_IN_METER) {
            return null;
        }

        $timeStream = $this->streamData($streams, StreamType::TIME);
        $elapsedTime = 0;
        if (isset($timeStream[$endIndex], $timeStream[$startIndex])
            && is_numeric($timeStream[$endIndex]) && is_numeric($timeStream[$startIndex])) {
            $elapsedTime = (int) round((float) $timeStream[$endIndex] - (float) $timeStream[$startIndex]);
        }

        $velocities = $this->valuesInRange($streams, StreamType::VELOCITY, $startIndex, $endIndex);
        if ($elapsedTime <= 0) {
            $elapsedTime = (int) round(0 < count($velocities) ? $lapDistance / (array_sum($velocities) / count($velocities)) : 0);
        }
        if ($elapsedTime <= 0) {
            return null;
        }

        $averageSpeed = MetersPerSecond::from($lapDistance / $elapsedTime);
        $maxSpeed = [] === $velocities ? $averageSpeed : MetersPerSecond::from(max($velocities));

        return ActivityLap::create(
            lapId: $this->activityLapIdFactory->random(),
            activityId: $activityId,
            lapNumber: $lapNumber,
            name: sprintf('Lap %d', $lapNumber),
            elapsedTimeInSeconds: $elapsedTime,
            movingTimeInSeconds: $elapsedTime,
            distance: Meter::from((int) round($lapDistance)),
            averageSpeed: $averageSpeed,
            minAverageSpeed: $averageSpeed,
            maxAverageSpeed: $maxSpeed,
            maxSpeed: $maxSpeed,
            elevationDifference: $this->elevationGain($streams, $startIndex, $endIndex),
            averageHeartRate: $this->averageHeartRate($streams, $startIndex, $endIndex),
        );
    }

    /**
     * @return array<int, float>
     */
    private function valuesInRange(ActivityStreams $streams, StreamType $streamType, int $startIndex, int $endIndex): array
    {
        $values = [];
        foreach ($this->streamData($streams, $streamType) as $index => $value) {
            if ($index >= $startIndex && $index <= $endIndex && is_numeric($value)) {
                $values[] = (float) $value;
            }
        }

        return $values;
    }

    private function elevationGain(ActivityStreams $streams, int $startIndex, int $endIndex): Meter
    {
        $altitudes = $this->valuesInRange($streams, StreamType::ALTITUDE, $startIndex, $endIndex);
        $gain = 0.0;
        $previous = null;
        foreach ($altitudes as $altitude) {
            if (null !== $previous && $altitude > $previous) {
                $gain += $altitude - $previous;
            }
            $previous = $altitude;
        }

        return Meter::from((int) round($gain));
    }

    private function averageHeartRate(ActivityStreams $streams, int $startIndex, int $endIndex): ?int
    {
        $heartRates = $this->valuesInRange($streams, StreamType::HEART_RATE, $startIndex, $endIndex);
        if ([] === $heartRates) {
            return null;
        }

        return (int) round(array_sum($heartRates) / count($heartRates));
    }

    /**
     * @return array<int, mixed>
     */
    private function streamData(ActivityStreams $streams, StreamType $streamType): array
    {
        $stream = $streams->filterOnType($streamType);

        return $stream instanceof ActivityStream ? array_values($stream->getData()) : [];
    }

    /**
     * @param array{0: float, 1: float} $from
     * @param array{0: float, 1: float} $to
     */
    private function distanceInMeter(array $from, array $to): float
    {
        $fromLat = deg2rad($from[0]);
        $toLat = deg2rad($to[0]);
        $deltaLat = $toLat - $fromLat;
        $deltaLng = deg2rad($to[1] - $from[1]);
        $a = sin($deltaLat / 2) ** 2 + cos($fromLat) * cos($toLat) * sin($deltaLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_IN_METER * asin(sqrt($a));
    }
}
