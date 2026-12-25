<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ\ClockWheel;

use App\Entity\AdOrder;
use App\Entity\Api\StationPlaylistQueue;
use App\Entity\Enums\ClockWheelFallbackReason;
use App\Entity\Enums\ClockWheelScheduleMode;
use App\Entity\Enums\ClockWheelSlotAlgorithms;
use App\Entity\Enums\ClockWheelSlotPoolModes;
use App\Entity\Enums\ClockWheelSlotTypes;
use App\Entity\Enums\PlaylistTypes;
use App\Entity\Enums\StationMediaTypes;
use App\Entity\Repository\StationQueueRepository;
use App\Entity\Station;
use App\Entity\StationClockWheel;
use App\Entity\StationClockWheelSlot;
use App\Entity\StationMedia;
use App\Entity\StationPlaylist;
use App\Entity\StationQueue;
use App\Entity\StationSchedule;
use App\Event\Radio\RevalidateQueuedSong;
use App\Radio\AutoDJ\AiredLength;
use App\Radio\AutoDJ\DmcaComplianceListener;
use App\Radio\AutoDJ\DuplicatePrevention;
use App\Radio\AutoDJ\HourBoundaryPlanner;
use App\Radio\AutoDJ\MediaPlayability;
use App\Radio\AutoDJ\QueueBuilder;
use App\Radio\AutoDJ\SponsorGuaranteedPlayoutService;
use App\Radio\AutoDJ\StretchSqueezeQueueTiming;
use App\Radio\AutoDJ\TopOfHour\TopOfHourClock;
use App\Radio\SmartBlock\SmartBlockAvailability;
use Carbon\CarbonImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Duration-aware format clock planner: selects the active anchor slot for the
 * current second in the hour and picks media that fits before the next anchor.
 */
final class ClockWheelPlaybackPlanner
{
    private const int HOUR_SECONDS = 3600;

    /** Minimum playable window (seconds) before deferring a flexible music slot. */
    private const int MIN_MUSIC_WINDOW_SECONDS = 30;

    private const int MIN_TALK_WINDOW_SECONDS = 45;

    private const int MIN_SHORT_FORM_WINDOW_SECONDS = 10;

    /** @deprecated Use HourBoundaryPlanner::DEFAULT_COMPLIANCE_TOLERANCE_SECONDS or station config. */
    public const int LEGAL_ID_COMPLIANCE_TOLERANCE_SECONDS = HourBoundaryPlanner::DEFAULT_COMPLIANCE_TOLERANCE_SECONDS;

    /** Custom field (short name) holding a song's energy: slow, mid or upbeat. */
    private const string ENERGY_FIELD = 'energy';

    /** Daytime, when the tempo rule applies (station time). */
    private const int TEMPO_RULE_FROM_HOUR = 6;
    private const int TEMPO_RULE_UNTIL_HOUR = 19;

    /** The last minutes of a flexible wheel hour, planned so the hour lands on the ID. */
    private const int LANDING_WINDOW_SECONDS = 900;

    /** The Top-of-Hour swap's stretch/squeeze band for the song that closes the hour. */
    private const float LANDING_STRETCH = 0.02;

    /** How far air time may run from the plan by the end of the hour. */
    private const array LANDING_DRIFT_SECONDS = [-24, -12, 0, 12, 24];

    /** How long a wheel's closer lengths are reused before they are read again. */
    private const int CLOSER_CACHE_SECONDS = 300;

    /** @var array<int, array{int, float[]}> wheel id => [read at, sorted closer lengths] */
    private array $closerLengthCache = [];

    /**
     * How far back "Oldest Track" looks for a song's last airing. Eight weeks: a
     * weekly block (Rock Ready Saturday, ~55 songs from 394) plays the whole
     * playlist before any song repeats. Song history is kept 60 days.
     */
    private const int OLDEST_TRACK_LOOKBACK_DAYS = 56;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StationQueueRepository $queueRepo,
        private readonly DuplicatePrevention $duplicatePrevention,
        private readonly SeparationRulesChecker $separationChecker,
        private readonly ClockWheelEventLogger $eventLogger,
        private readonly HourBoundaryPlanner $hourBoundaryPlanner,
        private readonly QueueBuilder $queueBuilder,
        private readonly SponsorGuaranteedPlayoutService $sponsorGuarantee,
        private readonly ClockWheelStretchCalculator $stretchCalculator,
        private readonly LoggerInterface $logger,
        private readonly SmartBlockAvailability $smartBlockAvailability,
        private readonly DmcaComplianceListener $dmca,
        private readonly TopOfHourClock $topOfHourClock,
        private readonly AiredLength $airedLength,
    ) {
    }

    /**
     * @param array<array{song_id:string, timestamp_played:mixed, title:string|null, artist:string|null}> $recentHistory
     */
    public function resolveNextQueueEntry(
        StationClockWheel $wheel,
        array $recentHistory,
        DateTimeImmutable $expectedPlayTime,
        StationSchedule $activeSchedule,
    ): ?StationQueue {
        $slots = $this->sortSlots($wheel->slots->toArray());

        $station = $wheel->station;

        if ($slots === []) {
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                null,
                $expectedPlayTime,
                ClockWheelFallbackReason::NoSlots,
            );

            return null;
        }
        $tz = $station->getTimezoneObject();
        $secondsIntoHour = $this->hourBoundaryPlanner->getPlannedSecondsIntoHour($station, $expectedPlayTime, $tz);

        $activeIndex = $this->getActiveSlotIndex($slots, $secondsIntoHour);
        $activeSlot = $slots[$activeIndex];
        $nextAnchor = $this->getNextAnchorSeconds($slots, $activeIndex);
        $availableSeconds = max(1, $nextAnchor - $secondsIntoHour);
        $minWindow = $this->getMinWindowSeconds($activeSlot);

        // A top-of-hour legal ID airs once. Its slot stays "active" by time until
        // the next slot's position, and every pick in that span used to queue the
        // ID again: nine IDs in a row at 6:00 for a template whose next slot sat
        // at 5:00 (2026-10-05). Once this hour's ID is in, move on to the next slot.
        while (
            ClockWheelSlotTypes::isMandatoryTopOfHourSlot($activeSlot->type, $activeSlot->position_seconds)
            && isset($slots[$activeIndex + 1])
            && $this->isLegalIdInThisHour($station, $activeSlot, $recentHistory, $expectedPlayTime)
        ) {
            $activeIndex++;
            $activeSlot = $slots[$activeIndex];
            $nextAnchor = $this->getNextAnchorSeconds($slots, $activeIndex);
            $availableSeconds = max(1, $nextAnchor - $secondsIntoHour);
            $minWindow = $this->getMinWindowSeconds($activeSlot);
        }

        $this->logger->info('Clock Wheel slot selection.', [
            'clock_wheel_id' => $wheel->id,
            'seconds_into_hour' => $secondsIntoHour,
            'expected_play_time' => $expectedPlayTime->format(DateTimeImmutable::ATOM),
            'active_slot_order' => $activeSlot->slot_order,
            'active_position_seconds' => $activeSlot->position_seconds,
            'next_anchor_seconds' => $nextAnchor,
            'available_seconds' => $availableSeconds,
            'min_window_seconds' => $minWindow,
            'slot_type' => $activeSlot->type?->value,
        ]);

        $scheduleMode = $activeSchedule->clock_wheel_mode ?? ClockWheelScheduleMode::Flexible;

        if (ClockWheelSlotTypes::isMandatoryTopOfHourSlot($activeSlot->type, $activeSlot->position_seconds)) {
            return $this->resolveMandatoryLegalIdSlot(
                $wheel,
                $activeSlot,
                $recentHistory,
                $scheduleMode,
                $station,
                $expectedPlayTime,
                $secondsIntoHour,
                $availableSeconds,
            );
        }

        // A soft slot whose time is up hands the clock to the next slot, as a
        // music log moves to its next category; the hour's last slot keeps
        // picking. Returning nothing here left a hole in the log.
        while (
            $this->isSoftSlot($activeSlot, $scheduleMode)
            && $availableSeconds < $minWindow
            && isset($slots[$activeIndex + 1])
        ) {
            $activeIndex++;
            $activeSlot = $slots[$activeIndex];
            $nextAnchor = $this->getNextAnchorSeconds($slots, $activeIndex);
            $availableSeconds = max(1, $nextAnchor - $secondsIntoHour);
            $minWindow = $this->getMinWindowSeconds($activeSlot);
        }

        if (
            $this->isFlexibleMusicSlot($activeSlot)
            && $availableSeconds < $minWindow
            && !$this->isSoftSlot($activeSlot, $scheduleMode)
        ) {
            if ($activeSlot->is_hard_anchor) {
                if ($availableSeconds < self::MIN_SHORT_FORM_WINDOW_SECONDS) {
                    $this->logger->warning(
                        'Clock Wheel: hard anchor missed — insufficient window before next anchor.',
                        [
                            'available_seconds' => $availableSeconds,
                            'position_seconds' => $activeSlot->position_seconds,
                        ]
                    );
                    $this->eventLogger->recordFallback(
                        $station,
                        $wheel,
                        $activeSlot,
                        $expectedPlayTime,
                        ClockWheelFallbackReason::HardAnchorMissed,
                        $secondsIntoHour,
                    );

                    return null;
                }

                $this->logger->info(
                    'Clock Wheel: hard anchor — forcing shortest fit in tight window.',
                    [
                        'available_seconds' => $availableSeconds,
                        'min_window_seconds' => $minWindow,
                    ]
                );
            } else {
                $this->logger->info(
                    'Clock Wheel: insufficient time before next anchor; deferring to next BuildQueue tick.',
                    [
                        'available_seconds' => $availableSeconds,
                        'min_window_seconds' => $minWindow,
                        'slot_type' => $activeSlot->type?->value,
                    ]
                );
                $this->eventLogger->recordDeferred(
                    $station,
                    $wheel,
                    $activeSlot,
                    $expectedPlayTime,
                    ClockWheelFallbackReason::DeferredInsufficientWindow,
                    $secondsIntoHour,
                );

                return null;
            }
        }

        if (
            $activeSlot->is_hard_anchor
            && $secondsIntoHour > $activeSlot->position_seconds + 5
        ) {
            $this->logger->warning(
                'Clock Wheel: hard anchor playhead is past anchor position.',
                [
                    'position_seconds' => $activeSlot->position_seconds,
                    'seconds_into_hour' => $secondsIntoHour,
                ]
            );
        }

        $isEndOfHour = $this->isEndOfHourMusicSlot($slots, $activeIndex);

        $queueEntry = $this->resolveSlot(
            $wheel,
            $activeSlot,
            $recentHistory,
            $availableSeconds,
            $scheduleMode,
            $station,
            $expectedPlayTime,
            $secondsIntoHour,
            $isEndOfHour,
        );

        if (null === $queueEntry && $activeSlot->is_hard_anchor) {
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                $activeSlot,
                $expectedPlayTime,
                ClockWheelFallbackReason::HardAnchorMissed,
                $secondsIntoHour,
            );
        }

        return $queueEntry;
    }

    /**
     * @param StationClockWheelSlot[] $slots
     *
     * @return StationClockWheelSlot[]
     */
    private function sortSlots(array $slots): array
    {
        usort(
            $slots,
            static fn (StationClockWheelSlot $a, StationClockWheelSlot $b): int =>
                $a->position_seconds <=> $b->position_seconds
                ?: $a->slot_order <=> $b->slot_order
        );

        return $slots;
    }

    /**
     * Planned position within the broadcast hour (0–3599), using expected play time
     * and already-queued items in the same hour so anchors stay aligned when the
     * AutoDJ queue is built ahead of wall clock time.
     */
    private function getPlannedSecondsIntoHour(
        Station $station,
        DateTimeImmutable $expectedPlayTime,
        DateTimeZone $tz,
    ): int {
        return $this->hourBoundaryPlanner->getPlannedSecondsIntoHour($station, $expectedPlayTime, $tz);
    }

    private function getMinWindowSeconds(StationClockWheelSlot $slot): int
    {
        if (!$this->isFlexibleMusicSlot($slot)) {
            return self::MIN_SHORT_FORM_WINDOW_SECONDS;
        }

        return match ($slot->type) {
            ClockWheelSlotTypes::Talk => self::MIN_TALK_WINDOW_SECONDS,
            ClockWheelSlotTypes::Music, null => self::MIN_MUSIC_WINDOW_SECONDS,
            default => self::MIN_MUSIC_WINDOW_SECONDS,
        };
    }

    /**
     * @param StationClockWheelSlot[] $slots
     */
    private function getActiveSlotIndex(array $slots, int $secondsIntoHour): int
    {
        $activeIndex = 0;

        foreach ($slots as $index => $slot) {
            if ($slot->position_seconds <= $secondsIntoHour) {
                $activeIndex = $index;
            } else {
                break;
            }
        }

        return $activeIndex;
    }

    /**
     * @param StationClockWheelSlot[] $slots
     */
    private function getNextAnchorSeconds(array $slots, int $activeIndex): int
    {
        if (isset($slots[$activeIndex + 1])) {
            return $slots[$activeIndex + 1]->position_seconds;
        }

        return self::HOUR_SECONDS;
    }

    private function isFlexibleMusicSlot(StationClockWheelSlot $slot): bool
    {
        if ($slot->duration_seconds !== null) {
            return false;
        }

        $type = $slot->type;

        return $type === null
            || $type === ClockWheelSlotTypes::Music
            || $type === ClockWheelSlotTypes::Talk;
    }

    /**
     * @param StationClockWheelSlot[] $slots
     */
    private function isEndOfHourMusicSlot(array $slots, int $activeIndex): bool
    {
        if (!isset($slots[$activeIndex])) {
            return false;
        }

        $slot = $slots[$activeIndex];
        if (!$this->isFlexibleMusicSlot($slot)) {
            return false;
        }

        return $this->getNextAnchorSeconds($slots, $activeIndex) >= HourBoundaryPlanner::HOUR_SECONDS;
    }

    /**
     * The top of the hour a legal-ID slot belongs to: this hour within 30s of
     * :00, otherwise the next one. HourBoundaryPlanner's method of the same name
     * was deleted with the legacy TOH planner (11f44590a) while this call stayed,
     * so the first wheel with a :00 legal-ID slot to be scheduled (a daypart,
     * 2026-10-05) failed every Linear Log build with "Call to undefined method".
     */
    private function resolveTopOfHourExpectedPlayAt(
        Station $station,
        DateTimeImmutable $expectedPlayTime,
    ): DateTimeImmutable {
        $local = CarbonImmutable::instance($expectedPlayTime)->setTimezone($station->getTimezoneObject());
        $hourStart = $local->startOf('hour');

        if ($local->getTimestamp() - $hourStart->getTimestamp() > 30) {
            return $hourStart->addHour()->toDateTimeImmutable();
        }

        return $hourStart->toDateTimeImmutable();
    }

    /**
     * @param array<array{song_id:string, timestamp_played:mixed, title:string|null, artist:string|null}> $recentHistory
     */
    private function resolveSlot(
        StationClockWheel $wheel,
        StationClockWheelSlot $slot,
        array $recentHistory,
        int $availableSeconds,
        ClockWheelScheduleMode $scheduleMode,
        Station $station,
        DateTimeImmutable $expectedPlayTime,
        int $secondsIntoHour,
        bool $isEndOfHour = false,
    ): ?StationQueue {
        $type = $slot->type;
        $categoryId = $slot->category_id;
        $playlistId = $slot->playlist_id;

        if ($type === null) {
            $this->logger->warning('Clock Wheel slot has no type — skipping.');
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                $slot,
                $expectedPlayTime,
                ClockWheelFallbackReason::NoSlotType,
                $secondsIntoHour,
            );

            return null;
        }

        if (
            ClockWheelSlotPoolModes::PlaylistRotation === $slot->pool_mode
            && $playlistId !== null
            && $playlistId > 0
        ) {
            return $this->resolveSlotViaPlaylistRotation(
                $wheel,
                $slot,
                $recentHistory,
                $availableSeconds,
                $scheduleMode,
                $station,
                $expectedPlayTime,
                $secondsIntoHour,
                $isEndOfHour,
            );
        }

        // An Ad slot with no pinned playlist serves the Advertising page's bookings:
        // approved orders inside their dates that still have plays left today, the one
        // furthest behind its daily count first. Pinning a playlist on the slot keeps
        // the old meaning, and with no live bookings the slot falls through to media
        // typed "ad", exactly as before.
        if (
            ClockWheelSlotTypes::Ad === $type
            && ($playlistId === null || $playlistId <= 0)
        ) {
            $fromOrders = $this->resolveAdSlotFromOrders(
                $wheel,
                $slot,
                $recentHistory,
                $availableSeconds,
                $scheduleMode,
                $station,
                $expectedPlayTime,
                $secondsIntoHour,
                $isEndOfHour,
            );

            if (null !== $fromOrders) {
                return $fromOrders;
            }
        }

        $params = ['storageLocation' => $station->media_storage_location];
        $dql = 'SELECT m FROM App\Entity\StationMedia m
             WHERE m.storage_location = :storageLocation';

        if (null !== $slot->smart_block) {
            // The smart block's songs that can play now (no repeat, DMCA ok).
            $smartBlockMediaIds = array_column(
                $this->smartBlockAvailability->getPlayablePool($slot->smart_block, $expectedPlayTime),
                'id'
            );
            $dql .= ' AND m.id IN (:smartBlockMediaIds)';
            $params['smartBlockMediaIds'] = [] !== $smartBlockMediaIds ? $smartBlockMediaIds : [0];
        } elseif ($playlistId !== null && $playlistId > 0) {
            $dql .= ' AND EXISTS (
                SELECT 1 FROM App\Entity\StationPlaylistMedia spm
                WHERE spm.media = m AND spm.playlist = :playlistId
            )';
            $params['playlistId'] = $playlistId;
        }

        $dql .= ' AND m.type = :type';
        $params['type'] = $type->value;

        if ($categoryId !== null) {
            $dql .= ' AND m.category_id = :categoryId';
            $params['categoryId'] = $categoryId;
        }

        /** @var StationMedia[] $candidates */
        $candidates = $this->em->createQuery($dql)
            ->setParameters($params)
            ->getResult();

        if ($candidates === []) {
            $this->logger->warning(
                sprintf(
                    'Clock Wheel slot: no media found (type=%s, category=%s, playlist=%s).',
                    $type?->value ?? '(any)',
                    $categoryId ?? '(any)',
                    $playlistId ?? '(any)',
                )
            );
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                $slot,
                $expectedPlayTime,
                ClockWheelFallbackReason::NoMediaCandidates,
                $secondsIntoHour,
            );

            return null;
        }

        $maxDuration = $this->resolveMaxDuration($slot, $availableSeconds);
        $strictSchedule = ClockWheelScheduleMode::Strict === $scheduleMode;

        $soft = $this->isSoftSlot($slot, $scheduleMode);
        if (!$soft) {
            $candidates = $this->filterByDuration(
                $candidates,
                $maxDuration,
                $slot,
                $strictSchedule || $isEndOfHour,
                $isEndOfHour,
            );
        }

        if (!$soft && $isEndOfHour && $candidates !== []) {
            usort(
                $candidates,
                static fn (StationMedia $a, StationMedia $b): int =>
                    $b->getCalculatedLength() <=> $a->getCalculatedLength()
            );
        }

        $separationSettings = ClockWheelSeparationSettings::resolveForSlot($slot, $wheel);
        $separationResult = $this->separationChecker->apply(
            $candidates,
            $recentHistory,
            $separationSettings,
            $expectedPlayTime,
            $slot->category_id,
        );
        $candidates = $separationResult->candidates;

        if ($soft && $candidates !== []) {
            $candidates = $this->notSlowAfterSlow($station, $candidates, $recentHistory, $expectedPlayTime);
        }

        if ($candidates === []) {
            $this->logger->warning(
                'Clock Wheel slot: no media fits the available window.',
                ['available_seconds' => $availableSeconds, 'max_duration' => $maxDuration]
            );
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                $slot,
                $expectedPlayTime,
                ClockWheelFallbackReason::NoMediaFitsWindow,
                $secondsIntoHour,
            );

            return null;
        }

        $mediaQueue = [];
        foreach ($candidates as $m) {
            $q = new StationPlaylistQueue();
            $q->media_id = $m->id;
            $q->spm_id = 0;
            $q->song_id = $m->song_id;
            $q->artist = $m->artist ?? '';
            $q->title = $m->title ?? '';
            $mediaQueue[] = $q;
        }

        // Nothing fits the window: filterByDuration() returned the candidates
        // shortest first, and that order is the choice -- the slot's algorithm
        // would put a long song first and the cap would cut most of it.
        $noneFit = !$soft && $candidates[0]->getCalculatedLength() > $maxDuration;
        if (!$noneFit) {
            $algorithm = $slot->algorithm ?? ClockWheelSlotAlgorithms::Random;
            $mediaQueue = $this->applyAlgorithm($mediaQueue, $candidates, $algorithm, $recentHistory, $station, $expectedPlayTime);
            if ($soft) {
                $mediaQueue = $this->orderToLandOnId($wheel, $slot, $mediaQueue, $candidates, $secondsIntoHour);
            }
        }

        // Past picks the DMCA rules would turn down (a third song in a row from
        // one album, say): the pick order is fixed, so every retry returned the
        // same rejected song and the log planned a hole.
        $validTrack = null;
        for ($dmcaTries = 0; $dmcaTries < 25; $dmcaTries++) {
            $validTrack = $this->duplicatePrevention->preventDuplicates($mediaQueue, $recentHistory, false)
                ?? $this->duplicatePrevention->preventDuplicates($mediaQueue, $recentHistory, true);
            if (null === $validTrack) {
                break;
            }

            $pick = $this->em->find(StationMedia::class, $validTrack->media_id);
            if (
                !$pick instanceof StationMedia
                || $this->dmca->allowsPick(StationQueue::fromMedia($station, $pick), $station, $expectedPlayTime)
            ) {
                break;
            }

            $rejectedId = $validTrack->media_id;
            $mediaQueue = array_values(array_filter(
                $mediaQueue,
                static fn (StationPlaylistQueue $q): bool => $q->media_id !== $rejectedId
            ));
            $validTrack = null;
        }

        if ($validTrack === null) {
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                $slot,
                $expectedPlayTime,
                ClockWheelFallbackReason::DuplicatePreventionEmpty,
                $secondsIntoHour,
            );

            return null;
        }

        $media = $this->em->find(StationMedia::class, $validTrack->media_id);
        if (!$media instanceof StationMedia) {
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                $slot,
                $expectedPlayTime,
                ClockWheelFallbackReason::MediaNotFound,
                $secondsIntoHour,
            );

            return null;
        }

        $queueEntry = StationQueue::fromMedia($station, $media);
        $queueEntry->clock_wheel = $slot->clock_wheel;
        $queueEntry->smart_block = $slot->smart_block;
        $queueEntry->clock_wheel_max_play_seconds = (int)floor($maxDuration);
        $queueEntry->clock_wheel_schedule_mode = $scheduleMode->value;
        $queueEntry->clock_wheel_enforce_cap = $this->shouldEnforcePlaybackCap(
            $slot,
            $scheduleMode,
            $media,
            $maxDuration,
            $isEndOfHour,
        );
        if ($soft) {
            $this->playInFull($queueEntry, $slot, null);
        } else {
            $this->guardHourBoundary($queueEntry, $media, $secondsIntoHour);

            // Every slot in the log is eligible for stretch/squeeze -- not just the
            // one before a mandatory anchor -- so gaps close smoothly station-wide.
            // Still only within the safe +/-5% range computed in the calculator.
            $queueEntry->clock_wheel_stretch_ratio = $this->stretchCalculator->calculate(
                $media->getCalculatedLength(),
                $availableSeconds,
            );
        }

        $this->em->persist($queueEntry);

        $this->eventLogger->recordTrackQueued(
            $station,
            $wheel,
            $slot,
            $media,
            $expectedPlayTime,
            $secondsIntoHour,
            $separationResult->separationRelaxed,
            $separationResult->burnRateWarning,
            $queueEntry,
        );

        $this->logger->info('Clock Wheel resolved track.', [
            'media_id' => $media->id,
            'title' => $media->title,
            'effective_length' => $media->getCalculatedLength(),
            'available_seconds' => $availableSeconds,
            'clock_wheel_schedule_mode' => $scheduleMode->value,
            'clock_wheel_enforce_cap' => $queueEntry->clock_wheel_enforce_cap,
        ]);

        return $queueEntry;
    }

    /**
     * True when an ID from this slot's pool has already aired or been queued in
     * the hour $expectedPlayTime falls in (history includes queued rows).
     *
     * @param array<array{song_id:string, timestamp_played:mixed, title:string|null, artist:string|null}> $recentHistory
     */
    private function isLegalIdInThisHour(
        Station $station,
        StationClockWheelSlot $slot,
        array $recentHistory,
        DateTimeImmutable $expectedPlayTime,
    ): bool {
        $hourStart = $this->resolveTopOfHourExpectedPlayAt($station, $expectedPlayTime)->getTimestamp();
        if ($hourStart > $expectedPlayTime->getTimestamp()) {
            // Past :00:30 the helper points at the next hour; this hour started one earlier.
            $hourStart -= HourBoundaryPlanner::HOUR_SECONDS;
        }

        $idSongs = [];
        foreach ($this->loadStationIdCandidates($station, $slot) as $media) {
            $idSongs[$media->song_id] = true;
        }

        foreach ($recentHistory as $row) {
            if (!isset($idSongs[$row['song_id'] ?? ''])) {
                continue;
            }
            $played = $row['timestamp_played'] ?? null;
            $playedTs = $played instanceof DateTimeInterface
                ? $played->getTimestamp()
                : (is_string($played) ? (int)strtotime($played) : 0);
            // The ID may start a moment before :00 (the station ID lane fires at :59:59).
            if ($playedTs >= $hourStart - 60) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mandatory legal_id at top of hour — never returns null; promo fallback if needed.
     *
     * @param array<array{song_id:string, timestamp_played:mixed, title:string|null, artist:string|null}> $recentHistory
     */
    private function resolveMandatoryLegalIdSlot(
        StationClockWheel $wheel,
        StationClockWheelSlot $slot,
        array $recentHistory,
        ClockWheelScheduleMode $scheduleMode,
        Station $station,
        DateTimeImmutable $expectedPlayTime,
        int $secondsIntoHour,
        int $availableSeconds,
    ): ?StationQueue {
        $legalIdExpectedAt = $this->resolveTopOfHourExpectedPlayAt($station, $expectedPlayTime);
        $usedSubstitute = false;
        $fallbackReason = null;

        $candidates = $this->loadStationIdCandidates($station, $slot);

        if ($candidates === []) {
            $candidates = $this->loadMediaCandidates($station, ClockWheelSlotTypes::Promo, $slot);
            $usedSubstitute = true;
            $fallbackReason = ClockWheelFallbackReason::LegalIdMissingUsedPromo;
        }

        if ($candidates === []) {
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                $slot,
                $legalIdExpectedAt,
                ClockWheelFallbackReason::NoMediaCandidates,
                $secondsIntoHour,
            );

            $this->logger->error(
                'Clock Wheel top-of-hour ID: no id or promo media available — cannot queue mandatory ID.',
                ['clock_wheel_id' => $wheel->id]
            );

            return null;
        }

        // A mandatory legal ID/promo still must not overrun into the next anchor
        // slot. Use the real window before the next anchor (with a small floor
        // so a very tight window doesn't reject every candidate outright); was
        // previously hardcoded to 120s regardless of actual available time,
        // which could let a >availableSeconds clip bleed into the next slot.
        $maxDuration = $this->resolveMaxDuration($slot, max(self::MIN_SHORT_FORM_WINDOW_SECONDS, $availableSeconds));
        $allCandidates = $candidates;
        $candidates = $this->filterByDuration($allCandidates, $maxDuration, $slot, true, false);

        if ($candidates === [] && $allCandidates !== []) {
            usort(
                $allCandidates,
                static fn (StationMedia $a, StationMedia $b): int =>
                    $a->getCalculatedLength() <=> $b->getCalculatedLength()
            );
            $candidates = [$allCandidates[0]];
        }

        $mediaQueue = [];
        foreach ($candidates as $m) {
            $q = new StationPlaylistQueue();
            $q->media_id = $m->id;
            $q->spm_id = 0;
            $q->song_id = $m->song_id;
            $q->artist = $m->artist ?? '';
            $q->title = $m->title ?? '';
            $mediaQueue[] = $q;
        }

        $algorithm = $slot->algorithm ?? ClockWheelSlotAlgorithms::Sequential;
        if ($algorithm === ClockWheelSlotAlgorithms::Random) {
            $algorithm = ClockWheelSlotAlgorithms::Sequential;
        }

        $mediaQueue = $this->applyAlgorithm($mediaQueue, $candidates, $algorithm, $recentHistory, $station, $expectedPlayTime);

        $validTrack = $this->duplicatePrevention->preventDuplicates($mediaQueue, $recentHistory, false)
            ?? $this->duplicatePrevention->preventDuplicates($mediaQueue, $recentHistory, true)
            ?? $mediaQueue[0] ?? null;

        if ($validTrack === null) {
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                $slot,
                $legalIdExpectedAt,
                ClockWheelFallbackReason::DuplicatePreventionEmpty,
                $secondsIntoHour,
            );

            return null;
        }

        $media = $this->em->find(StationMedia::class, $validTrack->media_id);
        if (!$media instanceof StationMedia) {
            return null;
        }

        if ($fallbackReason instanceof ClockWheelFallbackReason) {
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                $slot,
                $legalIdExpectedAt,
                $fallbackReason,
                $secondsIntoHour,
            );
        }

        $queueEntry = StationQueue::fromMedia($station, $media);
        $queueEntry->clock_wheel = $slot->clock_wheel;
        $queueEntry->clock_wheel_max_play_seconds = (int)floor($maxDuration);
        $queueEntry->clock_wheel_schedule_mode = $scheduleMode->value;
        $queueEntry->clock_wheel_enforce_cap = true;
        $queueEntry->clock_wheel_legal_id_substitute = $usedSubstitute;
        $this->em->persist($queueEntry);

        $this->eventLogger->recordTrackQueued(
            $station,
            $wheel,
            $slot,
            $media,
            $expectedPlayTime,
            $secondsIntoHour,
            false,
            false,
            $queueEntry,
            $legalIdExpectedAt,
        );

        $this->logger->info('Clock Wheel resolved mandatory legal_id.', [
            'media_id' => $media->id,
            'substitute' => $usedSubstitute,
            'expected_top_of_hour' => $legalIdExpectedAt->format(DateTimeImmutable::ATOM),
        ]);

        return $queueEntry;
    }

    /**
     * @param array<array{song_id:string, timestamp_played:mixed, title:string|null, artist:string|null}> $recentHistory
     */
    /**
     * The spots sold on the Advertising page, offered to an Ad slot. Only approved
     * orders inside their dates with plays still owed today are considered; anyone
     * behind the day's pace goes first, so the guarantee holds inside wheel hours
     * the same way it does outside them. Delegating to the rotation path keeps the
     * play attributed to the order's playlist, which is what the pace tracker and
     * the Sponsor Plays report both count.
     */
    private function resolveAdSlotFromOrders(
        StationClockWheel $wheel,
        StationClockWheelSlot $slot,
        array $recentHistory,
        int $availableSeconds,
        ClockWheelScheduleMode $scheduleMode,
        Station $station,
        DateTimeImmutable $expectedPlayTime,
        int $secondsIntoHour,
        bool $isEndOfHour = false,
    ): ?StationQueue {
        $now = CarbonImmutable::instance($expectedPlayTime);

        /** @var AdOrder[] $orders */
        $orders = $this->em->createQuery(
            <<<'DQL'
                SELECT o, p FROM App\Entity\AdOrder o
                JOIN o.playlist p
                WHERE o.station = :station
                AND o.status = 'approved'
                AND o.is_live_read = 0
                AND o.media IS NOT NULL
                AND p.is_enabled = 1
                AND (o.starts_at IS NULL OR o.starts_at <= :now)
                AND (o.ends_at IS NULL OR o.ends_at >= :now)
            DQL
        )->setParameter('station', $station)
            ->setParameter('now', $now->getTimestamp())
            ->getResult();

        $orders = array_filter($orders, static fn (AdOrder $o) => $o->getEffectiveSpotsPerDay() > 0);

        if ([] === $orders) {
            return null;
        }

        // Plays each order's playlist already has today, station-local midnight onward.
        $dayStartUtc = $now->setTimezone($station->getTimezoneObject())
            ->startOfDay()
            ->setTimezone(new DateTimeZone('UTC'));

        $playlistIds = array_map(static fn (AdOrder $o) => $o->playlist->id, $orders);
        $playCounts = [];
        $countRows = $this->em->createQuery(
            <<<'DQL'
                SELECT IDENTITY(sh.playlist) AS pid, COUNT(sh.id) AS plays
                FROM App\Entity\SongHistory sh
                WHERE sh.playlist IN (:playlists)
                AND sh.timestamp_start >= :dayStart
                GROUP BY sh.playlist
            DQL
        )->setParameter('playlists', $playlistIds)
            ->setParameter('dayStart', $dayStartUtc->getTimestamp())
            ->getArrayResult();
        foreach ($countRows as $row) {
            $playCounts[(int)$row['pid']] = (int)$row['plays'];
        }

        $remaining = [];
        foreach ($orders as $order) {
            $left = $order->getEffectiveSpotsPerDay() - ($playCounts[$order->playlist->id] ?? 0);
            if ($left > 0) {
                $remaining[$order->playlist->id] = ['order' => $order, 'left' => $left];
            }
        }

        if ([] === $remaining) {
            // Every booking already got its day. The slot owes nobody anything, so it
            // falls through to the station's own ad-typed media or the wheel's fallback.
            return null;
        }

        $behindPace = [];
        foreach ($this->sponsorGuarantee->getPlaylistsBehindPace($station, $expectedPlayTime) as $behind) {
            $behindPace[$behind->id] = true;
        }

        $pool = array_filter(
            $remaining,
            static fn (array $r, int $pid) => isset($behindPace[$pid]),
            ARRAY_FILTER_USE_BOTH
        );
        if ([] === $pool) {
            $pool = $remaining;
        }

        // The most owed goes first; a tie goes to whoever has aired less today.
        uasort($pool, static function (array $a, array $b): int {
            $aired = static fn (array $r): int => $r['order']->getEffectiveSpotsPerDay() - $r['left'];

            return [$b['left'], $aired($a)] <=> [$a['left'], $aired($b)];
        });

        foreach ($pool as $entry) {
            $row = $this->resolveSlotViaPlaylistRotation(
                $wheel,
                $slot,
                $recentHistory,
                $availableSeconds,
                $scheduleMode,
                $station,
                $expectedPlayTime,
                $secondsIntoHour,
                $isEndOfHour,
                $entry['order']->playlist,
            );

            if (null !== $row) {
                return $row;
            }
        }

        return null;
    }

    private function resolveSlotViaPlaylistRotation(
        StationClockWheel $wheel,
        StationClockWheelSlot $slot,
        array $recentHistory,
        int $availableSeconds,
        ClockWheelScheduleMode $scheduleMode,
        Station $station,
        DateTimeImmutable $expectedPlayTime,
        int $secondsIntoHour,
        bool $isEndOfHour = false,
        ?StationPlaylist $playlistOverride = null,
    ): ?StationQueue {
        $type = $slot->type;
        $playlist = $playlistOverride ?? $this->em->find(StationPlaylist::class, $slot->playlist_id);
        if (!$playlist instanceof StationPlaylist || $playlist->station->id !== $station->id) {
            $this->eventLogger->recordFallback(
                $station,
                $wheel,
                $slot,
                $expectedPlayTime,
                ClockWheelFallbackReason::NoMediaCandidates,
                $secondsIntoHour,
            );

            return null;
        }

        $maxDuration = $this->resolveMaxDuration($slot, $availableSeconds);
        $strictSchedule = ClockWheelScheduleMode::Strict === $scheduleMode;
        $separationSettings = ClockWheelSeparationSettings::resolveForSlot($slot, $wheel);
        $attemptHistory = $recentHistory;

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $validTrack = $this->queueBuilder->pickNextTrackFromPlaylist(
                $playlist,
                $attemptHistory,
                $attempt > 0,
            );

            if ($validTrack === null) {
                break;
            }

            $media = $this->em->find(StationMedia::class, $validTrack->media_id);
            if (!$media instanceof StationMedia) {
                continue;
            }

            // An override playlist comes from an ad order, which already vouches for the
            // file; order spots are stored as ordinary music, so the type gate stands down.
            if (null === $playlistOverride && $type !== null && $media->type !== $type->value) {
                $attemptHistory = $this->appendSyntheticHistory($attemptHistory, $media, $expectedPlayTime);
                continue;
            }

            if ($slot->category_id !== null && $media->category_id !== $slot->category_id) {
                $attemptHistory = $this->appendSyntheticHistory($attemptHistory, $media, $expectedPlayTime);
                continue;
            }

            if (!$this->dmca->allowsPick(StationQueue::fromMedia($station, $media), $station, $expectedPlayTime)) {
                $attemptHistory = $this->appendSyntheticHistory($attemptHistory, $media, $expectedPlayTime);
                continue;
            }

            $durationCandidates = $this->isSoftSlot($slot, $scheduleMode)
                ? [$media]
                : $this->filterByDuration(
                    [$media],
                    $maxDuration,
                    $slot,
                    $strictSchedule || $isEndOfHour,
                    $isEndOfHour,
                );

            if ($durationCandidates === []) {
                $attemptHistory = $this->appendSyntheticHistory($attemptHistory, $media, $expectedPlayTime);
                continue;
            }

            $separationResult = $this->separationChecker->apply(
                $durationCandidates,
                $attemptHistory,
                $separationSettings,
                $expectedPlayTime,
                $slot->category_id,
            );

            if ($separationResult->candidates === []) {
                $attemptHistory = $this->appendSyntheticHistory($attemptHistory, $media, $expectedPlayTime);
                continue;
            }

            $media = $separationResult->candidates[0];

            $queueEntry = StationQueue::fromMedia($station, $media);
            $queueEntry->clock_wheel = $slot->clock_wheel;
            $queueEntry->playlist = $playlist;
            $queueEntry->clock_wheel_max_play_seconds = (int)floor($maxDuration);
            $queueEntry->clock_wheel_schedule_mode = $scheduleMode->value;
            $queueEntry->clock_wheel_enforce_cap = $this->shouldEnforcePlaybackCap(
                $slot,
                $scheduleMode,
                $media,
                $maxDuration,
                $isEndOfHour,
            );
            if ($this->isSoftSlot($slot, $scheduleMode)) {
                $this->playInFull($queueEntry, $slot, $playlist);
            } else {
                $this->guardHourBoundary($queueEntry, $media, $secondsIntoHour);
                $queueEntry->clock_wheel_stretch_ratio = $this->stretchCalculator->calculate(
                    $media->getCalculatedLength(),
                    $availableSeconds,
                );
            }
            $this->em->persist($queueEntry);

            $this->eventLogger->recordTrackQueued(
                $station,
                $wheel,
                $slot,
                $media,
                $expectedPlayTime,
                $secondsIntoHour,
                $separationResult->separationRelaxed,
                $separationResult->burnRateWarning,
                $queueEntry,
            );

            return $queueEntry;
        }

        $this->eventLogger->recordFallback(
            $station,
            $wheel,
            $slot,
            $expectedPlayTime,
            ClockWheelFallbackReason::NoMediaCandidates,
            $secondsIntoHour,
        );

        return null;
    }

    /**
     * @param array<array{song_id:string, timestamp_played:mixed, title:string|null, artist:string|null}> $recentHistory
     *
     * @return array<array{song_id:string, timestamp_played:mixed, title:string|null, artist:string|null}>
     */
    private function appendSyntheticHistory(
        array $recentHistory,
        StationMedia $media,
        DateTimeImmutable $expectedPlayTime,
    ): array {
        array_unshift($recentHistory, [
            'song_id' => $media->song_id,
            'timestamp_played' => $expectedPlayTime->getTimestamp(),
            'title' => $media->title,
            'artist' => $media->artist,
        ]);

        return $recentHistory;
    }

    /**
     * @return StationMedia[]
     */
    private function loadStationIdCandidates(
        Station $station,
        StationClockWheelSlot $slot,
    ): array {
        $params = [
            'storageLocation' => $station->media_storage_location,
            'types' => StationMediaTypes::stationIdTypeValues(),
        ];

        $dql = 'SELECT m FROM App\Entity\StationMedia m
             WHERE m.storage_location = :storageLocation
             AND m.type IN (:types)';

        if ($slot->playlist_id !== null && $slot->playlist_id > 0) {
            $dql .= ' AND EXISTS (
                SELECT 1 FROM App\Entity\StationPlaylistMedia spm
                WHERE spm.media = m AND spm.playlist = :playlistId
            )';
            $params['playlistId'] = $slot->playlist_id;
        }

        if ($slot->category_id !== null) {
            $dql .= ' AND m.category_id = :categoryId';
            $params['categoryId'] = $slot->category_id;
        }

        /** @var StationMedia[] $result */
        $result = $this->em->createQuery($dql)
            ->setParameters($params)
            ->getResult();

        return array_values(array_filter(
            $result,
            static fn (StationMedia $media): bool => MediaPlayability::isEligibleForPlayback($media, null, $station->getTimezoneObject()),
        ));
    }

    /**
     * @return StationMedia[]
     */
    private function loadMediaCandidates(
        Station $station,
        ClockWheelSlotTypes $type,
        StationClockWheelSlot $slot,
    ): array {
        $params = [
            'storageLocation' => $station->media_storage_location,
            'type' => $type->value,
        ];

        $dql = 'SELECT m FROM App\Entity\StationMedia m
             WHERE m.storage_location = :storageLocation
             AND m.type = :type';

        if ($slot->playlist_id !== null && $slot->playlist_id > 0) {
            $dql .= ' AND EXISTS (
                SELECT 1 FROM App\Entity\StationPlaylistMedia spm
                WHERE spm.media = m AND spm.playlist = :playlistId
            )';
            $params['playlistId'] = $slot->playlist_id;
        }

        if ($slot->category_id !== null) {
            $dql .= ' AND m.category_id = :categoryId';
            $params['categoryId'] = $slot->category_id;
        }

        /** @var StationMedia[] $result */
        $result = $this->em->createQuery($dql)
            ->setParameters($params)
            ->getResult();

        return array_values(array_filter(
            $result,
            static fn (StationMedia $media): bool => MediaPlayability::isEligibleForPlayback($media, null, $station->getTimezoneObject()),
        ));
    }

    private function resolveMaxDuration(StationClockWheelSlot $slot, int $availableSeconds): float
    {
        if ($slot->duration_seconds !== null && $slot->duration_seconds > 0) {
            return (float)min($slot->duration_seconds, $availableSeconds);
        }

        return (float)$availableSeconds;
    }

    /**
     * When true, AutoDJ applies a cue_out cap (Liquidsoap) as a fallback after PHP track selection.
     */
    private function shouldEnforcePlaybackCap(
        StationClockWheelSlot $slot,
        ClockWheelScheduleMode $scheduleMode,
        StationMedia $media,
        float $maxDuration,
        bool $isEndOfHour = false,
    ): bool {
        if ($isEndOfHour) {
            return true;
        }

        if (ClockWheelScheduleMode::Strict === $scheduleMode) {
            return true;
        }

        // A slot with its own length set keeps its cap.
        if ($slot->duration_seconds !== null && $slot->duration_seconds > 0) {
            return $media->getCalculatedLength() > $maxDuration;
        }

        // Flexible: never cut mid-hour. A track longer than the window plays in full
        // and the next slot starts later; the hour boundary is still capped above.
        return false;
    }

    /**
     * FM tempo rule: in the daytime, a slow song is never followed by another
     * slow one. A song's energy (slow, mid, upbeat) is its "energy" custom field,
     * measured from the audio. When every candidate is slow, the slot plays one
     * anyway: a slow song beats no song.
     *
     * @param StationMedia[] $candidates
     * @param array<array{song_id:string, timestamp_played:mixed}> $recentHistory newest first
     * @return StationMedia[]
     */
    private function notSlowAfterSlow(Station $station, array $candidates, array $recentHistory, DateTimeImmutable $at): array
    {
        $hour = (int)CarbonImmutable::instance($at)->setTimezone($station->getTimezoneObject())->format('G');
        if ($hour < self::TEMPO_RULE_FROM_HOUR || $hour >= self::TEMPO_RULE_UNTIL_HOUR) {
            return $candidates;
        }

        // The songs just before: IDs, promos and DJ clips carry no energy and are passed over.
        $recentIds = [];
        foreach (array_slice($recentHistory, 0, 6) as $row) {
            if (!empty($row['song_id'])) {
                $recentIds[] = (string)$row['song_id'];
            }
        }
        $candidateIds = array_values(array_unique(array_map(static fn(StationMedia $m): string => (string)$m->song_id, $candidates)));
        if ([] === $recentIds) {
            return $candidates;
        }

        $energy = [];
        foreach (
            $this->em->getConnection()->fetchAllAssociative(
                'SELECT m.song_id, f.field_value FROM station_media_custom_field f
                JOIN custom_field c ON c.id = f.field_id AND c.short_name = ?
                JOIN station_media m ON m.id = f.media_id
                WHERE m.song_id IN (?)',
                [self::ENERGY_FIELD, array_values(array_unique([...$recentIds, ...$candidateIds]))],
                [ParameterType::STRING, ArrayParameterType::STRING]
            ) as $row
        ) {
            $energy[(string)$row['song_id']] = strtolower(trim((string)$row['field_value']));
        }

        $previous = null;
        foreach ($recentIds as $id) {
            if (isset($energy[$id])) {
                $previous = $energy[$id];
                break;
            }
        }
        if ('slow' !== $previous) {
            return $candidates;
        }

        $kept = array_values(array_filter(
            $candidates,
            static fn(StationMedia $m): bool => 'slow' !== ($energy[(string)$m->song_id] ?? null)
        ));

        return [] !== $kept ? $kept : $candidates;
    }

    /**
     * The end of a flexible wheel hour, planned as a set the way FM schedulers
     * backtime it. In the last 15 minutes the next song is the first one in the
     * slot's own order that leaves a gap the Top-of-Hour swap can close with a
     * song of this wheel's own: a gap a song fits even when the hour runs up to
     * 24s early or late, or room for two more songs, or no gap (the song itself
     * ends on the ID). Picked one at a time, a long song left 77s that nothing
     * of the wheel's could fill and the ID went 30s early (Sun 4:59pm,
     * 2026-11-29). With no such song the order is left as it was.
     *
     * @param StationPlaylistQueue[] $mediaQueue
     * @param StationMedia[] $candidates
     * @return StationPlaylistQueue[]
     */
    private function orderToLandOnId(
        StationClockWheel $wheel,
        StationClockWheelSlot $slot,
        array $mediaQueue,
        array $candidates,
        int $secondsIntoHour,
    ): array {
        $remaining = self::HOUR_SECONDS - 1 - $secondsIntoHour;
        if ($remaining <= 0 || $remaining > self::LANDING_WINDOW_SECONDS || count($mediaQueue) < 2) {
            return $mediaQueue;
        }

        $closerLengths = $this->closerLengthsFor($wheel, $slot);
        if ([] === $closerLengths) {
            return $mediaQueue;
        }
        $twoSongs = 2 * min(max(60.0, $closerLengths[0]), 600.0);

        $lengths = [];
        foreach ($candidates as $media) {
            $lengths[$media->id] = $this->airedLength->forMedia($media)['length'];
        }

        $best = null;
        $bestScore = 0;
        foreach ($mediaQueue as $index => $entry) {
            $length = $lengths[$entry->media_id] ?? 0.0;
            if ($length <= 0.0) {
                continue;
            }

            $gap = $remaining - $length;
            if (abs($gap) <= max(2.0, $remaining * self::LANDING_STRETCH)) {
                $score = count(self::LANDING_DRIFT_SECONDS) + 1;
            } elseif ($gap >= $twoSongs) {
                $score = count(self::LANDING_DRIFT_SECONDS);
            } elseif ($gap > 0) {
                $score = 0;
                foreach (self::LANDING_DRIFT_SECONDS as $drift) {
                    if ($this->hasLengthNear($closerLengths, $gap + $drift)) {
                        $score++;
                    }
                }
            } else {
                $score = 0;
            }

            if ($score > $bestScore) {
                $best = $index;
                $bestScore = $score;
            }
            if ($score >= count(self::LANDING_DRIFT_SECONDS)) {
                break;
            }
        }

        if (null === $best || $best === array_key_first($mediaQueue)) {
            return $mediaQueue;
        }

        $pick = $mediaQueue[$best];
        unset($mediaQueue[$best]);

        $this->logger->info('Clock Wheel: end of hour planned to land on the ID.', [
            'clock_wheel_id' => $wheel->id,
            'seconds_to_id' => $remaining,
            'media_id' => $pick->media_id,
            'length' => $lengths[$pick->media_id] ?? null,
            'score' => $bestScore,
        ]);

        return [$pick, ...array_values($mediaQueue)];
    }

    /**
     * True when a song in $sortedLengths can be stretched or squeezed onto $seconds.
     *
     * @param float[] $sortedLengths
     */
    private function hasLengthNear(array $sortedLengths, float $seconds): bool
    {
        if ($seconds <= 0.0) {
            return false;
        }

        $low = $seconds * (1 - self::LANDING_STRETCH);
        $high = $seconds * (1 + self::LANDING_STRETCH);
        $lo = 0;
        $hi = count($sortedLengths);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($sortedLengths[$mid] < $low) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo < count($sortedLengths) && $sortedLengths[$lo] <= $high;
    }


    /**
     * Aired lengths (shortest first) of the songs the Top-of-Hour swap may close
     * this wheel's hour with: the slot's own playlist and the wheel's enabled
     * rotation playlists (TopOfHourSongSwapSelector::getEligiblePlaylists).
     * Read once per wheel every few minutes: the log build asks for every pick.
     *
     * @return float[]
     */
    private function closerLengthsFor(StationClockWheel $wheel, StationClockWheelSlot $slot): array
    {
        $playlistIds = [];
        foreach ($wheel->slots as $wheelSlot) {
            $playlist = $wheelSlot->playlist;
            if (
                $playlist instanceof StationPlaylist
                && ($wheelSlot === $slot || ($playlist->is_enabled && !$playlist->is_jingle && PlaylistTypes::Standard === $playlist->type))
            ) {
                $playlistIds[$playlist->id] = $playlist->id;
            }
        }
        if ([] === $playlistIds) {
            return [];
        }
        ksort($playlistIds);

        $key = crc32($wheel->id . ':' . implode(',', $playlistIds));
        $cached = $this->closerLengthCache[$key] ?? null;
        if (null !== $cached && time() - $cached[0] < self::CLOSER_CACHE_SECONDS) {
            return $cached[1];
        }

        /** @var StationMedia[] $closers */
        $closers = $this->em->createQuery(
            'SELECT DISTINCT m FROM App\Entity\StationMedia m
            JOIN App\Entity\StationPlaylistMedia spm WITH spm.media = m
            WHERE spm.playlist IN (:playlists) AND m.type = :type'
        )->setParameter('playlists', array_values($playlistIds))
            ->setParameter('type', ClockWheelSlotTypes::Music->value)
            ->getResult();
        $lengths = array_values(array_filter(array_map(
            fn(StationMedia $m): float => $this->airedLength->forMedia($m)['length'],
            $closers
        ), static fn(float $length): bool => $length > 30.0));
        sort($lengths);

        $this->closerLengthCache[$key] = [time(), $lengths];

        return $lengths;
    }

    /**
     * A soft slot: a flexible wheel's music slot with no length of its own and
     * no hard anchor. It plays as a music log's category does -- the clock
     * picks the category and the order, the song plays in full, and the slot
     * starts when the song before it ends. The hour is landed on the ID the
     * way every other hour is (Linear Log hour fit, backtime, Top-of-Hour
     * swap), and any song they swap in comes from this slot's own playlist.
     */
    private function isSoftSlot(StationClockWheelSlot $slot, ClockWheelScheduleMode $scheduleMode): bool
    {
        return ClockWheelScheduleMode::Flexible === $scheduleMode
            && $this->isFlexibleMusicSlot($slot)
            && !$slot->is_hard_anchor;
    }

    /**
     * A soft slot's song: no cap, no tempo change, and the slot's playlist on
     * the row so a song swapped in for it comes from the same category.
     */
    private function playInFull(StationQueue $queueEntry, StationClockWheelSlot $slot, ?StationPlaylist $playlist): void
    {
        $queueEntry->clock_wheel_enforce_cap = false;
        $queueEntry->clock_wheel_max_play_seconds = null;
        $queueEntry->clock_wheel_stretch_ratio = null;

        if (null === $playlist && null === $slot->smart_block && null !== $slot->playlist_id && $slot->playlist_id > 0) {
            $playlist = $this->em->find(StationPlaylist::class, $slot->playlist_id);
        }
        if ($playlist instanceof StationPlaylist) {
            $queueEntry->playlist = $playlist;
        }
    }

    /**
     * Flexible tracks may run past their own window, never past the top of the hour:
     * a track that would cross :00 is capped there, as the last slot of the hour is.
     */
    private function guardHourBoundary(StationQueue $queueEntry, StationMedia $media, int $secondsIntoHour): void
    {
        $untilHour = HourBoundaryPlanner::HOUR_SECONDS - $secondsIntoHour;
        if (!$queueEntry->clock_wheel_enforce_cap && $media->getCalculatedLength() > $untilHour) {
            $queueEntry->clock_wheel_enforce_cap = true;
            $queueEntry->clock_wheel_max_play_seconds = max(1, $untilHour);
        }
    }

    private function filterByDuration(
        array $candidates,
        float $maxDuration,
        StationClockWheelSlot $slot,
        bool $strictSchedule,
        bool $isEndOfHour = false,
    ): array {
        $fitting = array_values(array_filter(
            $candidates,
            static fn (StationMedia $m): bool => $m->getCalculatedLength() <= $maxDuration
        ));

        if ($fitting !== []) {
            return $fitting;
        }

        if ($strictSchedule || $isEndOfHour) {
            $this->logger->warning(
                'Clock Wheel: no track fits before hour boundary; end-of-hour lookahead could not place a song.',
                [
                    'available_seconds' => $maxDuration,
                    'slot_type' => $slot->type?->value,
                ]
            );

            return [];
        }

        if ($candidates === []) {
            return [];
        }

        // Every candidate, shortest first, so duplicate prevention takes the
        // shortest one that has not just played. Returning the shortest alone
        // left it no choice: the same 2-minute song filled every tight slot of
        // the "Test" wheel, three times in a row at Sun 2026-10-04 21:00.
        usort(
            $candidates,
            static fn (StationMedia $a, StationMedia $b): int =>
                $a->getCalculatedLength() <=> $b->getCalculatedLength()
        );

        $shortest = $candidates[0];
        $logKey = $this->isFlexibleMusicSlot($slot)
            ? 'Clock Wheel: no track fits the available window; using shortest music/talk candidate.'
            : 'Clock Wheel: no short-form track fits the available window; using shortest candidate with playback cap.';

        $this->logger->warning(
            $logKey,
            [
                'available_seconds' => $maxDuration,
                'media_id' => $shortest->id,
                'effective_length' => $shortest->getCalculatedLength(),
                'slot_type' => $slot->type?->value,
            ]
        );

        return $candidates;
    }

    /**
     * @param StationPlaylistQueue[] $mediaQueue
     * @param StationMedia[] $candidates
     * @param array<array{song_id:string, timestamp_played:mixed, title:string|null, artist:string|null}> $recentHistory
     *
     * @return StationPlaylistQueue[]
     */
    private function applyAlgorithm(
        array $mediaQueue,
        array $candidates,
        ClockWheelSlotAlgorithms $algorithm,
        array $recentHistory,
        ?Station $station = null,
        ?DateTimeImmutable $at = null,
    ): array {
        if ($algorithm === ClockWheelSlotAlgorithms::Random) {
            shuffle($mediaQueue);
            return $mediaQueue;
        }

        if ($algorithm === ClockWheelSlotAlgorithms::Sequential) {
            $algorithm = ClockWheelSlotAlgorithms::OldestTrack;
        }

        $histTimestamp = [];
        $histArtist = [];
        foreach ($recentHistory as $h) {
            $songId = $h['song_id'];
            $ts = $h['timestamp_played'];
            if ($ts instanceof DateTimeInterface) {
                $ts = $ts->getTimestamp();
            }
            $ts = (int)$ts;
            if (!isset($histTimestamp[$songId]) || $ts > $histTimestamp[$songId]) {
                $histTimestamp[$songId] = $ts;
            }
            $histArtist[$songId] = $h['artist'] ?? '';
        }

        if ($algorithm === ClockWheelSlotAlgorithms::OldestTrack) {
            // The recent window is only the separation time (about 3 hours), so a
            // song last aired yesterday or last week looked "never played" and tied
            // with the songs that never aired; the stored order then won every time
            // and a weekly show replayed the same few songs. Rank by the last airing
            // in the past OLDEST_TRACK_LOOKBACK_DAYS too, and break ties at random.
            if (null !== $station && null !== $at) {
                foreach ($this->lastAiredSince($station, $mediaQueue, $at) as $songId => $ts) {
                    if ($ts > ($histTimestamp[$songId] ?? 0)) {
                        $histTimestamp[$songId] = $ts;
                    }
                }
            }
            shuffle($mediaQueue);
            usort(
                $mediaQueue,
                static function (StationPlaylistQueue $a, StationPlaylistQueue $b) use ($histTimestamp): int {
                    $tsA = $histTimestamp[$a->song_id] ?? 0;
                    $tsB = $histTimestamp[$b->song_id] ?? 0;
                    return $tsA <=> $tsB;
                }
            );
            return $mediaQueue;
        }

        $isAlbum = in_array($algorithm, [
            ClockWheelSlotAlgorithms::OldestAlbum,
            ClockWheelSlotAlgorithms::MostRecentAlbum,
        ], true);
        $isOldest = in_array($algorithm, [
            ClockWheelSlotAlgorithms::OldestAlbum,
            ClockWheelSlotAlgorithms::OldestArtist,
        ], true);

        $candidatesById = [];
        $candidatesBySongId = [];
        foreach ($candidates as $m) {
            $candidatesById[$m->id] = $m;
            $candidatesBySongId[$m->song_id] = $m;
        }

        $getGroupKey = static function (StationPlaylistQueue $q) use ($candidatesById, $isAlbum): string {
            $m = $candidatesById[$q->media_id] ?? null;
            if ($m === null) {
                return '';
            }
            return strtolower(trim((string)($isAlbum ? ($m->album ?? '') : ($m->artist ?? ''))));
        };

        $groups = [];
        foreach ($mediaQueue as $q) {
            $groups[$getGroupKey($q)][] = $q;
        }

        $groupLastPlayed = array_fill_keys(array_keys($groups), 0);

        if ($isAlbum) {
            $histSongIds = array_keys($histTimestamp);
            $histAlbum = [];

            foreach ($histSongIds as $songId) {
                if (isset($candidatesBySongId[$songId])) {
                    $histAlbum[$songId] = strtolower(trim((string)($candidatesBySongId[$songId]->album ?? '')));
                }
            }

            $missingSongIds = array_diff($histSongIds, array_keys($histAlbum));
            if ($missingSongIds !== []) {
                $rows = $this->em->createQuery(
                    'SELECT m.song_id, m.album FROM App\Entity\StationMedia m WHERE m.song_id IN (:ids)'
                )->setParameter('ids', array_values($missingSongIds))->getArrayResult();
                foreach ($rows as $row) {
                    $histAlbum[$row['song_id']] = strtolower(trim((string)($row['album'] ?? '')));
                }
            }

            foreach ($histSongIds as $songId) {
                $albumKey = $histAlbum[$songId] ?? '';
                if (!array_key_exists($albumKey, $groupLastPlayed)) {
                    continue;
                }
                $ts = $histTimestamp[$songId];
                if ($ts > $groupLastPlayed[$albumKey]) {
                    $groupLastPlayed[$albumKey] = $ts;
                }
            }
        } else {
            foreach ($histTimestamp as $songId => $ts) {
                $artistKey = strtolower(trim((string)($histArtist[$songId] ?? '')));
                if (!array_key_exists($artistKey, $groupLastPlayed)) {
                    continue;
                }
                if ($ts > $groupLastPlayed[$artistKey]) {
                    $groupLastPlayed[$artistKey] = $ts;
                }
            }
        }

        $groupKeys = array_keys($groups);
        shuffle($groupKeys);
        usort($groupKeys, static function (string $a, string $b) use ($groupLastPlayed, $isOldest): int {
            $tsA = $groupLastPlayed[$a];
            $tsB = $groupLastPlayed[$b];
            return $isOldest ? ($tsA <=> $tsB) : ($tsB <=> $tsA);
        });

        $sorted = [];
        foreach ($groupKeys as $key) {
            $groupItems = $groups[$key];
            shuffle($groupItems);
            foreach ($groupItems as $q) {
                $sorted[] = $q;
            }
        }

        return $sorted;
    }

    /**
     * Last airing (Unix time) of each queued song on this station in the
     * OLDEST_TRACK_LOOKBACK_DAYS before $at, from the song history.
     *
     * @param StationPlaylistQueue[] $mediaQueue
     *
     * @return array<string, int>
     */
    private function lastAiredSince(Station $station, array $mediaQueue, DateTimeImmutable $at): array
    {
        $songIds = array_values(array_unique(array_map(
            static fn (StationPlaylistQueue $q): string => (string)$q->song_id,
            $mediaQueue
        )));
        if ([] === $songIds) {
            return [];
        }

        $utc = new DateTimeZone('UTC');
        $until = $at->setTimezone($utc);
        $since = $until->modify(sprintf('-%d days', self::OLDEST_TRACK_LOOKBACK_DAYS));

        $lastAired = [];
        foreach (
            $this->em->getConnection()->fetchAllAssociative(
                'SELECT song_id, MAX(timestamp_start) AS last_at FROM song_history
                WHERE station_id = ? AND timestamp_start >= ? AND timestamp_start <= ? AND song_id IN (?)
                GROUP BY song_id',
                [$station->id, $since->format('Y-m-d H:i:s'), $until->format('Y-m-d H:i:s'), $songIds],
                [ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING]
            ) as $row
        ) {
            $lastAired[(string)$row['song_id']] = (new DateTimeImmutable((string)$row['last_at'], $utc))->getTimestamp();
        }

        return $lastAired;
    }
}
