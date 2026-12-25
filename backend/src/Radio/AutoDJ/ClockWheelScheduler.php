<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ;

use App\Container\EntityManagerAwareTrait;
use App\Container\LoggerAwareTrait;
use App\Entity\Enums\ClockWheelFallbackReason;
use App\Entity\Repository\StationQueueRepository;
use App\Entity\Repository\StationScheduleRepository;
use App\Entity\Station;
use App\Entity\StationClockWheel;
use App\Entity\StationMedia;
use App\Entity\StationPlaylist;
use App\Entity\StationQueue;
use App\Entity\StationSchedule;
use App\Event\Radio\BuildQueue;
use App\Radio\AutoDJ\ClockWheel\ClockWheelEventLogger;
use App\Radio\AutoDJ\ClockWheel\ClockWheelPlaybackPlanner;
use App\Radio\AutoDJ\ClockWheel\ClockWheelSeparationSettings;
use App\Radio\Schedule\ScheduleConflictChecker;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Intercepts the AutoDJ queue building process to inject Clock Wheel playback.
 *
 * When a clock wheel schedule is active and no other calendar item takes priority,
 * resolves the next song from timed format-clock anchors.
 */
final class ClockWheelScheduler implements EventSubscriberInterface
{
    use LoggerAwareTrait;
    use EntityManagerAwareTrait;

    /** Station imaging (bumpers, verses, promos) plays after this many items in a wheel hour. */
    private const int IMAGING_EVERY_ITEMS = 3;

    /** Playlists whose name starts with this hold the station imaging. */
    private const string IMAGING_PREFIX = 'Imaging - ';

    /** No imaging this close to either end of the hour (the ID, the news, the final song). */
    private const int IMAGING_FIRST_SECOND = 120;
    private const int IMAGING_LAST_SECOND = 3240;

    /** The same spot does not come back sooner than this. */
    private const int IMAGING_REPEAT_MINUTES = 120;

    public function __construct(
        private readonly StationQueueRepository $queueRepo,
        private readonly StationScheduleRepository $scheduleRepo,
        private readonly Scheduler $scheduler,
        private readonly ClockWheelPlaybackPlanner $planner,
        private readonly ScheduleConflictChecker $conflictChecker,
        private readonly ClockWheelEventLogger $eventLogger,
        private readonly LinearLog\LinearLogPlayout $linearLogPlayout,
        private readonly LinearLogPreviewContext $previewContext,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Priority 3 — runs after requests (5) but before normal QueueBuilder (0)
            BuildQueue::class => [
                ['buildFromClockWheel', 3],
            ],
        ];
    }

    public function buildFromClockWheel(BuildQueue $event): void
    {
        if (!empty($event->getNextSongs())) {
            return;
        }

        // The saved linear log already holds this hour's clock-wheel items.
        if ($this->linearLogPlayout->ownsSelection($event)) {
            return;
        }

        $station = $event->getStation();
        $expectedPlayTime = $event->getExpectedPlayTime();

        if ($this->conflictChecker->hasEmergencyScheduleActive($station, $expectedPlayTime)) {
            $activeEvent = $this->findActiveClockWheelSchedule($station, $expectedPlayTime);

            $this->logger->debug(
                'Clock Wheel skipped: emergency schedule is active.'
            );
            $this->eventLogger->recordFallback(
                $station,
                $activeEvent?->clock_wheel,
                null,
                $expectedPlayTime,
                ClockWheelFallbackReason::EmergencyOverride,
            );
            $this->em->flush();

            return;
        }

        if ($this->conflictChecker->hasNonClockWheelScheduleActive($station, $expectedPlayTime)) {
            $this->logger->debug(
                'Clock Wheel skipped: another scheduled playlist or streamer is active.'
            );
            $this->eventLogger->recordFallback(
                $station,
                null,
                null,
                $expectedPlayTime,
                ClockWheelFallbackReason::ScheduleConflict,
            );
            $this->em->flush();

            return;
        }

        $activeEvent = $this->findActiveClockWheelSchedule($station, $expectedPlayTime);

        if (null === $activeEvent || null === $activeEvent->clock_wheel) {
            return;
        }

        $wheel = $activeEvent->clock_wheel;

        if (!$wheel->is_active) {
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                null,
                $expectedPlayTime,
                ClockWheelFallbackReason::WheelInactive,
            );
            $this->em->flush();

            return;
        }

        $this->logger->info(
            sprintf('Clock Wheel "%s" is active. Overriding normal AutoDJ queue.', $wheel->name),
            ['clock_wheel_id' => $wheel->id, 'schedule_id' => $activeEvent->id]
        );

        $separationSettings = ClockWheelSeparationSettings::resolveForWheel($wheel);
        $historyMinutes = $station->backend_config->duplicate_prevention_time_range;
        if ($separationSettings->enabled || $separationSettings->burnRateMaxPlays24h !== null) {
            $historyMinutes = max($historyMinutes, $separationSettings->historyLookbackMinutes());
        }

        $recentHistory = $this->queueRepo->getRecentlyPlayedWithCategoryByTimeRange(
            $station,
            $expectedPlayTime,
            $historyMinutes
        );

        // Never on the interrupting lane: a spot there cuts the song on air.
        $spot = $event->isInterrupting() ? null : $this->resolveImagingSpot($station, $wheel, $expectedPlayTime);
        if (null !== $spot) {
            if ($event->setNextSongs($spot)) {
                $this->em->flush();
                $this->logger->info('Clock Wheel: station imaging spot.', ['next_song' => (string)$event]);
            }

            return;
        }

        $nextSong = $this->planner->resolveNextQueueEntry($wheel, $recentHistory, $expectedPlayTime, $activeEvent);

        if (null !== $nextSong) {
            $set = $event->setNextSongs($nextSong);

            if ($set) {
                $this->em->flush();
                $this->logger->info(
                    'Clock Wheel resolved next song.',
                    ['next_song' => (string)$event]
                );
            }
        } else {
            $this->logger->warning(
                sprintf(
                    'Clock Wheel "%s" could not resolve a playable track. Falling through to normal AutoDJ.',
                    $wheel->name
                )
            );
            $this->em->flush();
        }
    }

    /**
     * Station imaging in a clock wheel's hour: after every IMAGING_EVERY_ITEMS items
     * one spot from the enabled "Imaging - " playlists. A playlist scheduled for
     * this time (a show's own liners, a "coming up" announcement) goes first; the
     * all-day playlist (no schedule) otherwise. The oldest-played spot that has not
     * aired in IMAGING_REPEAT_MINUTES is picked. Regular rotation hours get the same
     * playlists from QueueBuilder (they are Once per X Songs).
     */
    private function resolveImagingSpot(Station $station, StationClockWheel $wheel, DateTimeImmutable $at): ?StationQueue
    {
        $local = CarbonImmutable::instance($at)->setTimezone($station->getTimezoneObject());
        $intoHour = $local->minute * 60 + $local->second;
        if ($intoHour < self::IMAGING_FIRST_SECOND || $intoHour > self::IMAGING_LAST_SECOND) {
            return null;
        }

        $scheduled = [];
        $allDay = [];
        foreach ($station->playlists as $playlist) {
            if (!$playlist instanceof StationPlaylist || !$playlist->is_enabled || !str_starts_with($playlist->name, self::IMAGING_PREFIX)) {
                continue;
            }
            if (0 === $playlist->schedule_items->count()) {
                $allDay[$playlist->id] = $playlist;
            } elseif ($this->scheduler->isPlaylistScheduledToPlayNow($playlist, $at, true)) {
                $scheduled[$playlist->id] = $playlist;
            }
        }
        $pool = [] !== $scheduled ? $scheduled : $allDay;
        if ([] === $pool) {
            return null;
        }

        $conn = $this->em->getConnection();
        $utc = new \DateTimeZone('UTC');
        $atUtc = $at->setTimezone($utc)->format('Y-m-d H:i:s');

        // The items just before: imaging only after IMAGING_EVERY_ITEMS of anything else.
        $recent = $conn->fetchFirstColumn(
            'SELECT COALESCE(p.name, \'\') FROM station_queue q LEFT JOIN station_playlists p ON p.id = q.playlist_id
            WHERE q.station_id = ? AND q.timestamp_played <= ? ORDER BY q.timestamp_played DESC LIMIT ' . self::IMAGING_EVERY_ITEMS,
            [$station->id, $atUtc]
        );
        if (count($recent) < self::IMAGING_EVERY_ITEMS) {
            return null;
        }
        foreach ($recent as $name) {
            if (str_starts_with((string)$name, self::IMAGING_PREFIX)) {
                return null;
            }
        }

        $since = $at->setTimezone($utc)->modify(sprintf('-%d minutes', self::IMAGING_REPEAT_MINUTES))->format('Y-m-d H:i:s');
        $row = $conn->fetchAssociative(
            'SELECT spm.id, spm.media_id, spm.playlist_id FROM station_playlist_media spm
            WHERE spm.playlist_id IN (?)
            AND spm.media_id NOT IN (SELECT q.media_id FROM station_queue q WHERE q.station_id = ? AND q.media_id IS NOT NULL AND q.timestamp_played >= ? AND q.timestamp_played <= ?)
            ORDER BY spm.last_played ASC, RAND() LIMIT 1',
            [array_keys($pool), $station->id, $since, $atUtc],
            [ArrayParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING]
        );
        if (false === $row) {
            return null;
        }

        $media = $this->em->find(StationMedia::class, (int)$row['media_id']);
        if (!$media instanceof StationMedia) {
            return null;
        }
        $conn->executeStatement('UPDATE station_playlist_media SET last_played = ? WHERE id = ?', [$at->getTimestamp(), (int)$row['id']]);

        $queueEntry = StationQueue::fromMedia($station, $media);
        $queueEntry->playlist = $pool[(int)$row['playlist_id']];
        $this->em->persist($queueEntry);

        return $queueEntry;
    }

    /**
     * Find a StationSchedule that links to an active clock wheel for the station at the given time.
     *
     * Uses the same date/recurrence/overnight rules as playlist scheduling.
     */
    private function findActiveClockWheelSchedule(Station $station, DateTimeImmutable $now): ?StationSchedule
    {
        $tz = $station->getTimezoneObject();

        foreach ($this->scheduleRepo->getAllScheduledItemsForStation($station) as $schedule) {
            if ($schedule->clock_wheel === null) {
                continue;
            }

            if ($this->scheduler->shouldSchedulePlayNow($schedule, $tz, $now)) {
                return $schedule;
            }
        }

        return null;
    }
}
