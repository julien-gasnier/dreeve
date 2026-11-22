<?php

declare(strict_types=1);

namespace App\Tests\Domain\Activity\Lap;

use App\Domain\Activity\ActivityId;
use App\Domain\Activity\Lap\ActivityLap;
use App\Domain\Activity\Lap\ActivityLapDetector;
use App\Domain\Activity\Lap\ActivityLapId;
use App\Domain\Activity\Lap\ActivityLapIdFactory;
use App\Domain\Activity\Lap\ActivityLapRepository;
use App\Domain\Activity\Lap\ActivityLaps;
use App\Domain\Activity\Stream\ActivityStream;
use App\Domain\Activity\Stream\ActivityStreamRepository;
use App\Domain\Activity\Stream\ActivityStreams;
use App\Domain\Activity\Stream\StreamType;
use App\Tests\Domain\Activity\Stream\ActivityStreamBuilder;
use PHPUnit\Framework\TestCase;

final class ActivityLapDetectorTest extends TestCase
{
    public function testItDetectsCompleteLoopsFromTheGpsTrace(): void
    {
        $activityId = ActivityId::fromUnprefixed('activity-1234');
        $streams = ActivityStreams::fromArray([
            $this->stream(StreamType::LAT_LNG, $this->twoLoopsCoordinates()),
            $this->stream(StreamType::DISTANCE, [0, 500, 1000, 1500, 2000, 2500, 3000, 3500, 4000]),
            $this->stream(StreamType::TIME, [0, 60, 120, 180, 240, 300, 360, 420, 480]),
            $this->stream(StreamType::VELOCITY, array_fill(0, 9, 8.3)),
            $this->stream(StreamType::HEART_RATE, array_fill(0, 9, 150)),
            $this->stream(StreamType::ALTITUDE, array_fill(0, 9, 100)),
        ]);

        $detector = $this->detector($streams, ActivityLaps::empty());

        $laps = $detector->detect($activityId);

        $this->assertCount(2, $laps);
        $firstLap = $laps->getFirst();
        $lastLap = $laps->getLast();
        $this->assertInstanceOf(ActivityLap::class, $firstLap);
        $this->assertInstanceOf(ActivityLap::class, $lastLap);
        $this->assertSame(1, $firstLap->getLapNumber());
        $this->assertSame(2000, $firstLap->getDistance()->toInt());
        $this->assertSame(240, $firstLap->getMovingTimeInSeconds());
        $this->assertSame(150, $firstLap->getAverageHeartRate());
        $this->assertSame(2, $lastLap->getLapNumber());
        $this->assertSame(2000, $lastLap->getDistance()->toInt());
    }

    /**
     * A VO2 max workout records one lap message per interval transition. The route itself is only
     * ridden once, so those messages must not be displayed as laps.
     */
    public function testItIgnoresDeviceLapsWhenTheRouteWasOnlyRiddenOnce(): void
    {
        $activityId = ActivityId::fromUnprefixed('activity-1234');
        $coordinates = $this->twoLoopsCoordinates();
        $streams = ActivityStreams::fromArray([
            $this->stream(StreamType::LAT_LNG, array_slice($coordinates, 0, 5)),
            $this->stream(StreamType::DISTANCE, [0, 500, 1000, 1500, 2000]),
            $this->stream(StreamType::TIME, [0, 60, 120, 180, 240]),
        ]);
        $recordedLaps = ActivityLaps::fromArray(
            array_map(static fn (): ActivityLap => ActivityLapBuilder::fromDefaults()->build(), range(1, 20)),
        );

        $detector = $this->detector($streams, $recordedLaps);

        $this->assertTrue($detector->detect($activityId)->isEmpty());
    }

    public function testItFallsBackToRecordedLapsWhenThereIsNoGps(): void
    {
        $activityId = ActivityId::fromUnprefixed('activity-1234');
        $recordedLaps = ActivityLaps::fromArray([
            ActivityLapBuilder::fromDefaults()->build(),
            ActivityLapBuilder::fromDefaults()->build(),
        ]);

        $detector = $this->detector(ActivityStreams::empty(), $recordedLaps);

        $this->assertSame($recordedLaps, $detector->detect($activityId));
    }

    /**
     * @return array<int, array{0: float, 1: float}>
     */
    private function twoLoopsCoordinates(): array
    {
        $loop = [
            [47.0, 0.2],
            [47.01, 0.2],
            [47.01, 0.215],
            [47.0, 0.215],
            [47.0, 0.2],
        ];

        return array_merge($loop, array_slice($loop, 1));
    }

    /**
     * @param array<int, mixed> $data
     */
    private function stream(StreamType $streamType, array $data): ActivityStream
    {
        return ActivityStreamBuilder::fromDefaults()
            ->withStreamType($streamType)
            ->withData($data)
            ->build();
    }

    private function detector(ActivityStreams $streams, ActivityLaps $recordedLaps): ActivityLapDetector
    {
        $streamRepository = $this->createStub(ActivityStreamRepository::class);
        $streamRepository->method('findByActivityId')->willReturn($streams);

        $lapRepository = $this->createStub(ActivityLapRepository::class);
        $lapRepository->method('findBy')->willReturn($recordedLaps);

        $idFactory = $this->createStub(ActivityLapIdFactory::class);
        $idFactory->method('random')->willReturnCallback(
            static fn (): ActivityLapId => ActivityLapId::fromUnprefixed(sprintf('lap-%s', bin2hex(random_bytes(4)))),
        );

        return new ActivityLapDetector($streamRepository, $lapRepository, $idFactory);
    }
}
