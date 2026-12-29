<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ;

use App\Container\LoggerAwareTrait;
use App\Doctrine\ReloadableEntityManagerInterface;
use App\Entity\AiDj;
use App\Entity\AiDjSchedule;
use App\Entity\Song;
use App\Entity\Station;
use App\Entity\StationQueue;
use App\Event\Radio\BuildQueue;
use App\Radio\Adapters;
use App\Radio\Backend\Liquidsoap;
use App\Radio\Enums\LiquidsoapQueues;
use App\Service\AiDjGenerator;
use App\Service\AiDjScheduler;
use DateTimeImmutable;
use DateTimeZone;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

/**
 * Keeps AI DJ welcomes, sign-offs and schedule boundaries tied to one concrete
 * scheduled shift instead of volatile process state.
 */
final class AiDjShiftLifecycleListener implements EventSubscriberInterface
{
    use LoggerAwareTrait;

    private const int WELCOME_WINDOW_SECONDS = 1800;

    // Reserve a wider final window so normal songs, extended worship tracks and
    // bounded TTS cannot make a shift lose its required goodbye.
    private const int OUTRO_WINDOW_SECONDS = 900;

    private const int OUTRO_SCAN_SECONDS = 1800;

    private const int OUTRO_SCAN_STEP_SECONDS = 30;

    private const int OUTRO_TAIL_RESERVE_SECONDS = 60;

    // Keep the last 5m30s before the hour clear for TOH ID/news. Unlike the old
    // configurable lookahead guard, this is an actual speech exclusion window,
    // not a planning horizon that can unnecessarily silence the DJ for 10-30 min.
    private const int TOH_SPEECH_CUTOFF_SECONDS = 3270;

    private const int STATE_GRACE_SECONDS = 3600;

    /**
     * Shows that open right after an hour boundary get their DJ welcome staged
     * into the Top-of-Hour lane, straight after the Station ID (boss, 2026-12-28:
     * "kims intro opens hymns and favorites at night so it must play right after
     * id ends intro rather than 1 song before"). Hours are station-local; 0 =
     * the midnight ID that opens Hymns & Favorites.
     */
    private const array TOH_WELCOME_BOUNDARY_HOURS = [0];

    // A shift counts as opening at the boundary if it starts within this many
    // seconds after it (Kim's overnight shift starts at 00:01:00).
    private const int TOH_WELCOME_MAX_START_OFFSET_SECONDS = 120;

    // Stage the welcome in the last minutes before the boundary, once the ID is
    // staged in its own queue, and never in the final seconds before the ID.
    private const int TOH_WELCOME_STAGE_FROM_SECONDS = 300;
    private const int TOH_WELCOME_STAGE_UNTIL_SECONDS = 5;

    // A welcome that aired after the ID (before the shift's own start time)
    // still counts as this shift's welcome.
    public const int WELCOME_LOOKBACK_SECONDS = 600;

    // How long after the shift start the normal welcome path waits for a
    // pre-staged welcome to reach air before it recovers on its own.
    private const int TOH_WELCOME_WAIT_SECONDS = 300;

    public function __construct(
        private readonly AiDjScheduler $scheduler,
        private readonly AiDjGenerator $generator,
        private readonly Adapters $adapters,
        private readonly ReloadableEntityManagerInterface $em,
        private readonly CacheInterface $cache,
        private readonly LinearLogPreviewContext $linearLogPreviewContext,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Run before AiDjQueueListener (priority 1). Fires on real BuildQueue
        // song-boundary events (registered in events.php) so welcomes/sign-offs
        // are caught as early as possible during normal playback. The wall-clock
        // runtime task ALSO calls this method directly every minute, which is
        // still required: during Strict scheduled playlists (Hymns & Favorites)
        // no real BuildQueue event fires at all, so only the minute-by-minute
        // cron can catch shift boundaries there.
        return [
            BuildQueue::class => ['onBuildQueue', 2],
        ];
    }

    public function onBuildQueue(BuildQueue $event): void
    {
        if ($this->linearLogPreviewContext->isActive() || $event->isInterrupting()) {
            return;
        }

        if (!empty($event->getNextSongs())) {
            return;
        }

        $station = $event->getStation();
        $backend = $this->adapters->getBackendAdapter($station);
        if (!$backend instanceof Liquidsoap) {
            return;
        }

        $now = new DateTimeImmutable('now', $station->getTimezoneObject());
        $estimatedAirTime = $this->resolveDirectRequestAirTime($station, $now);

        $scheduleNow = $this->scheduler->findActiveSchedule($station->id, $now);
        if (!$scheduleNow instanceof AiDjSchedule) {
            return;
        }

        $scheduleAtAirTime = $this->scheduler->findActiveSchedule($station->id, $estimatedAirTime);
        $sameShiftOwnsAirTime = $scheduleAtAirTime instanceof AiDjSchedule
            && $scheduleNow->getId() === $scheduleAtAirTime->getId();

        $dj = $scheduleNow->getAiDj();
        $shift = $this->scheduler->getShiftWindow($station, $scheduleNow, $now);
        $startsAt = $shift['starts_at'];
        $endsAt = $shift['ends_at'];

        // Welcome is now owned by lifecycle itself instead of depending on the
        // ordinary talk listener's post-hour/request guards. Only stage an intro
        // when the next track boundary still belongs to this same concrete shift.
        if (
            $sameShiftOwnsAirTime
            && $this->ensureWelcome(
                $station,
                $backend,
                $scheduleNow,
                $dj,
                $startsAt,
                $endsAt,
                $now,
                $estimatedAirTime,
            )
        ) {
            return;
        }

        $outroWindow = $this->resolveOutroWindow($station, $startsAt, $endsAt);
        if (null === $outroWindow || $now < $outroWindow['starts_at']) {
            return;
        }

        $winddownKey = 'ai_dj_shift_winddown_until_' . $station->id;
        $ttl = $this->getStateTtl($endsAt, $now);
        $alreadySignedOff = $this->hasDurableShiftMarker(
            $station,
            $dj,
            'DJ Sign-off',
            $startsAt,
            $endsAt,
        );

        if ($alreadySignedOff) {
            $this->cache->set($winddownKey, $endsAt->getTimestamp(), $ttl);
            return;
        }

        // Once the wall clock enters the sign-off window, reserve the remaining
        // shift for the goodbye. Do not let a future-schedule projection bypass
        // wind-down before we even evaluate whether the next real boundary is safe.
        $this->cache->set($winddownKey, $endsAt->getTimestamp(), $ttl);

        if (!$sameShiftOwnsAirTime || $estimatedAirTime > $outroWindow['ends_at']) {
            $this->logger->warning('AI DJ: Shift sign-off boundary is not currently safe; retrying next minute.', [
                'dj' => $dj->getName(),
                'shift_end' => $endsAt->format(DATE_ATOM),
                'estimated_air_time' => $estimatedAirTime->format(DATE_ATOM),
            ]);
            return;
        }

        if (!$this->isSafeOutroAirTime($station, $estimatedAirTime)) {
            return;
        }

        // Sign-off has its own speech lane. A listener request must not suppress a
        // required shift goodbye, but a previous AI DJ clip still has to finish.
        if (!$this->isSpeechQueueEmpty($station, $backend)) {
            return;
        }

        // Do not mark the sign-off complete just because push succeeds. The speech
        // lane itself prevents duplicate pending clips, while SongHistory is the only
        // durable proof that the goodbye actually reached air. If Liquidsoap loses a
        // queued request during a restart, the next minute heartbeat can retry it.
        $this->pushOutroClip(
            $dj,
            $station,
            $backend,
            $scheduleNow,
            $outroWindow['starts_at'],
            $outroWindow['ends_at'],
        );
    }

    private function ensureWelcome(
        Station $station,
        Liquidsoap $backend,
        AiDjSchedule $schedule,
        AiDj $dj,
        DateTimeImmutable $startsAt,
        DateTimeImmutable $endsAt,
        DateTimeImmutable $now,
        DateTimeImmutable $estimatedAirTime,
    ): bool {
        $welcomeKey = 'ai_dj_welcomed_' . $station->id . '_' . $dj->getId();
        $identityKey = 'ai_dj_welcome_shift_' . $station->id . '_' . $dj->getId();
        $shiftIdentity = $schedule->getId() . ':' . $startsAt->getTimestamp();
        $cachedIdentity = $this->cache->get($identityKey);
        $ttl = $this->getStateTtl($endsAt, $now);

        if ($cachedIdentity === $shiftIdentity && null !== $this->cache->get($welcomeKey)) {
            return false;
        }

        $welcomeAlreadyExists = $this->hasDurableShiftMarker(
            $station,
            $dj,
            'DJ Welcome',
            $startsAt->modify('-' . self::WELCOME_LOOKBACK_SECONDS . ' seconds'),
            $endsAt,
        );

        if (!$welcomeAlreadyExists && $this->isPrestagedWelcomePending($station, $backend, $schedule, $startsAt, $now)) {
            // The welcome is waiting in (or playing from) the Top-of-Hour lane
            // right after the ID. Do not queue a second one.
            return false;
        }

        $welcomeWindowEndsAt = $startsAt->modify('+' . self::WELCOME_WINDOW_SECONDS . ' seconds');
        $welcomeWindowOpen = $now >= $startsAt
            && $now < $welcomeWindowEndsAt
            && $estimatedAirTime >= $startsAt
            && $estimatedAirTime < $welcomeWindowEndsAt;

        $this->cache->set($identityKey, $shiftIdentity, $ttl);

        if ($welcomeAlreadyExists) {
            $this->cache->set($welcomeKey, true, $ttl);
            $this->cache->set('ai_dj_last_active_' . $station->id, $dj->getId(), 3600);
            return false;
        }

        if (!$welcomeWindowOpen) {
            // Never produce a nonsensical mid-shift welcome after the recovery
            // window has closed.
            $this->cache->set($welcomeKey, true, $ttl);
            return false;
        }

        if (!$this->isSpeechQueueEmpty($station, $backend)) {
            // Another AI DJ clip is still pending. Leave welcome state unset so the
            // next minute heartbeat retries instead of consuming the opportunity.
            return false;
        }

        if (!$this->pushWelcomeClip($dj, $station, $backend)) {
            return false;
        }

        $this->cache->set($welcomeKey, true, $ttl);
        $this->cache->set('ai_dj_last_active_' . $station->id, $dj->getId(), 3600);
        $this->cache->set('ai_dj_talk_cooldown_' . $station->id, time(), 300);

        return true;
    }

    /**
     * Stage the welcome of a shift that opens at an hour boundary into the
     * Top-of-Hour lane, so it airs straight after the Station ID and before the
     * first song of the new hour. The lane (top_of_hour_id -> top_of_hour_news
     * -> hold) already plays a news bulletin that way: the item follows the ID
     * with no gap and the held first song starts when it ends. Pushing the
     * welcome into the normal Requests queue instead would either play it
     * muted under the ID or one song late.
     */
    public function prestageTopOfHourWelcome(Station $station, Liquidsoap $backend, DateTimeImmutable $now): void
    {
        if ($this->linearLogPreviewContext->isActive()) {
            return;
        }

        $tz = $station->getTimezoneObject();
        $now = $now->setTimezone($tz);
        $boundary = $now->setTime((int)$now->format('G'), 0, 0)->modify('+1 hour');
        $secondsToBoundary = $boundary->getTimestamp() - $now->getTimestamp();

        if (
            !in_array((int)$boundary->format('G'), self::TOH_WELCOME_BOUNDARY_HOURS, true)
            || $secondsToBoundary > self::TOH_WELCOME_STAGE_FROM_SECONDS
            || $secondsToBoundary < self::TOH_WELCOME_STAGE_UNTIL_SECONDS
        ) {
            return;
        }

        $probe = $boundary->modify('+' . self::TOH_WELCOME_MAX_START_OFFSET_SECONDS . ' seconds');
        $schedule = $this->scheduler->findActiveSchedule($station->id, $probe);
        if (!$schedule instanceof AiDjSchedule) {
            return;
        }

        $shift = $this->scheduler->getShiftWindow($station, $schedule, $probe);
        $startsAt = $shift['starts_at'];
        $endsAt = $shift['ends_at'];
        $startOffset = $startsAt->getTimestamp() - $boundary->getTimestamp();
        if ($startOffset < 0 || $startOffset > self::TOH_WELCOME_MAX_START_OFFSET_SECONDS) {
            return;
        }

        // A shift already running across the boundary has had its welcome.
        $scheduleNow = $this->scheduler->findActiveSchedule($station->id, $now);
        if ($scheduleNow instanceof AiDjSchedule && $scheduleNow->getId() === $schedule->getId()) {
            return;
        }

        $dj = $schedule->getAiDj();
        if (
            $this->hasDurableShiftMarker(
                $station,
                $dj,
                'DJ Welcome',
                $startsAt->modify('-' . self::WELCOME_LOOKBACK_SECONDS . ' seconds'),
                $endsAt,
            )
        ) {
            return;
        }

        try {
            $idStaged = !$backend->isQueueEmpty($station, LiquidsoapQueues::TopOfHour);
            $laneActive = 'true' === trim(implode('', $backend->command($station, 'top_of_hour_id_control.active')));
            $newsQueue = $this->readQueueIds($backend->command($station, 'top_of_hour_news.queue'));
        } catch (Throwable $e) {
            $this->logger->error('AI DJ: Top-of-Hour welcome staging could not read the lane.', [
                'exception' => $e->getMessage(),
            ]);
            return;
        }

        // Nothing to follow: without a staged ID the lane never plays, so the
        // normal welcome path after the shift start takes over.
        if (!$idStaged && !$laneActive) {
            return;
        }

        $stageKey = $this->getPrestageKey($station, $schedule, $startsAt);
        $stagedRid = $this->cache->get($stageKey);
        if (null !== $stagedRid) {
            // Already staged and still waiting, or the ID is on air and the lane
            // owns it now: never push a second copy.
            if ($laneActive || in_array((string)$stagedRid, $newsQueue, true)) {
                return;
            }
            // The ID was re-staged and the lane queue was cleared: stage again.
        }

        $clipPath = $this->generator->generateShiftIntro($dj, $station);
        if (null === $clipPath) {
            return;
        }

        // TTS is synchronous; re-check the boundary and the lane after rendering.
        $freshNow = new DateTimeImmutable('now', $tz);
        if ($boundary->getTimestamp() - $freshNow->getTimestamp() < self::TOH_WELCOME_STAGE_UNTIL_SECONDS) {
            $this->logger->warning('AI DJ: Top-of-Hour welcome rendered too late to stage; normal welcome path will run.', [
                'dj' => $dj->getName(),
            ]);
            return;
        }

        $title = 'DJ Welcome';
        $track = sprintf(
            'annotate:title="%s",artist="%s",liq_cross_duration="0",' .
            'liq_fade_in="0",liq_fade_out="0",liq_cue_in="0",' .
            'jingle_mode="true",azuracast_autocue="false":%s',
            $title,
            $dj->getName(),
            $clipPath,
        );

        try {
            $result = $backend->command($station, 'top_of_hour_news.push ' . $track);
        } catch (Throwable $e) {
            $this->logger->error('AI DJ: Failed to stage Top-of-Hour welcome.', [
                'dj' => $dj->getName(),
                'exception' => $e->getMessage(),
            ]);
            return;
        }

        $rid = trim(implode('', $result));
        if ('' === $rid || !ctype_digit($rid)) {
            $this->logger->error('AI DJ: Top-of-Hour lane refused the welcome.', [
                'dj' => $dj->getName(),
                'result' => $rid,
            ]);
            return;
        }

        $ttl = $this->getStateTtl($endsAt, $freshNow);
        $this->cache->set($stageKey, $rid, $ttl);
        $this->cache->set('ai_dj_talk_cooldown_' . $station->id, time(), 600);
        $this->createQueueEntry($station, $dj->getName(), $clipPath, $title);

        $this->logger->info('AI DJ: Staged shift welcome in the Top-of-Hour lane, straight after the Station ID.', [
            'dj' => $dj->getName(),
            'clip' => basename($clipPath),
            'rid' => $rid,
            'boundary' => $boundary->format(DATE_ATOM),
        ]);
    }

    /**
     * True while a welcome staged in the Top-of-Hour lane may still reach air.
     * Once the wait is over and it has not aired, the stranded request is
     * removed from the lane so it can never play at a later hour, and the
     * normal welcome path recovers.
     */
    public function isPrestagedWelcomePending(
        Station $station,
        Liquidsoap $backend,
        AiDjSchedule $schedule,
        DateTimeImmutable $startsAt,
        DateTimeImmutable $now,
    ): bool {
        $stageKey = $this->getPrestageKey($station, $schedule, $startsAt);
        $stagedRid = $this->cache->get($stageKey);
        if (null === $stagedRid) {
            return false;
        }

        if ($now->getTimestamp() < $startsAt->getTimestamp() + self::TOH_WELCOME_WAIT_SECONDS) {
            return true;
        }

        try {
            $laneActive = 'true' === trim(implode('', $backend->command($station, 'top_of_hour_id_control.active')));
            if ($laneActive) {
                return true;
            }

            $newsQueue = $this->readQueueIds($backend->command($station, 'top_of_hour_news.queue'));
            if (in_array((string)$stagedRid, $newsQueue, true)) {
                $backend->command($station, 'top_of_hour_news.remove ' . $stagedRid);
                $this->logger->warning('AI DJ: Removed a Top-of-Hour welcome that never aired; recovering normally.', [
                    'rid' => $stagedRid,
                ]);
            }
        } catch (Throwable $e) {
            $this->logger->error('AI DJ: Could not check the staged Top-of-Hour welcome.', [
                'exception' => $e->getMessage(),
            ]);
        }

        $this->cache->delete($stageKey);
        return false;
    }

    private function getPrestageKey(Station $station, AiDjSchedule $schedule, DateTimeImmutable $startsAt): string
    {
        return 'ai_dj_toh_welcome_' . $station->id . '_' . $schedule->getId() . '_' . $startsAt->getTimestamp();
    }

    /**
     * @param string[] $result
     * @return string[]
     */
    private function readQueueIds(array $result): array
    {
        $ids = preg_split('/\s+/', trim(implode(' ', $result))) ?: [];
        return array_values(array_filter($ids, static fn(string $id): bool => ctype_digit($id)));
    }

    private function resolveDirectRequestAirTime(
        Station $station,
        DateTimeImmutable $now,
    ): DateTimeImmutable {
        $currentSongEnd = $this->getCurrentSongEndTime($station);

        if ($currentSongEnd instanceof DateTimeImmutable && $currentSongEnd > $now) {
            return $currentSongEnd;
        }

        return $now;
    }

    /**
     * Find the latest sign-off window that stays clear of actual TOH/news airtime.
     *
     * @return array{starts_at: DateTimeImmutable, ends_at: DateTimeImmutable}|null
     */
    private function resolveOutroWindow(
        Station $station,
        DateTimeImmutable $shiftStartsAt,
        DateTimeImmutable $shiftEndsAt,
    ): ?array {
        $latestSafe = null;

        for (
            $secondsBeforeEnd = self::OUTRO_TAIL_RESERVE_SECONDS;
            $secondsBeforeEnd <= self::OUTRO_SCAN_SECONDS;
            $secondsBeforeEnd += self::OUTRO_SCAN_STEP_SECONDS
        ) {
            $candidate = $shiftEndsAt->modify('-' . $secondsBeforeEnd . ' seconds');
            if ($candidate < $shiftStartsAt) {
                break;
            }

            if ($this->isSafeOutroAirTime($station, $candidate)) {
                $latestSafe = $candidate;
                break;
            }
        }

        if (null === $latestSafe) {
            return null;
        }

        $startsAt = $latestSafe->modify('-' . self::OUTRO_WINDOW_SECONDS . ' seconds');
        if ($startsAt < $shiftStartsAt) {
            $startsAt = $shiftStartsAt;
        }

        // ends_at is the SHIFT end, not the scan candidate. The candidate tells us
        // the latest time at which it is SAFE for the sign-off to air (no TOH/news
        // overlap). But the actual air time is the current song's end, which can be
        // anywhere between the candidate and shiftEndsAt. Using latestSafe as ends_at
        // caused the post-render guard (freshAirTime > outroWindowEndsAt) and the
        // pre-render guard (estimatedAirTime > outroWindow['ends_at']) to reject any
        // sign-off whose current song ends even a few seconds past the candidate —
        // exactly what happened when a hymn ended at :54:39 and the window closed
        // at :54:00 (shift end :55:00, OUTRO_TAIL_RESERVE_SECONDS=60).
        return [
            'starts_at' => $startsAt,
            'ends_at' => $shiftEndsAt,
        ];
    }

    private function isSafeOutroAirTime(Station $station, DateTimeImmutable $candidate): bool
    {
        $minute = (int)$candidate->format('i');
        $second = (int)$candidate->format('s');
        $secondsIntoHour = ($minute * 60) + $second;

        if ($minute <= 3 || $secondsIntoHour >= self::TOH_SPEECH_CUTOFF_SECONDS) {
            return false;
        }

        return !$this->isNearNewsBulletin($station, $minute);
    }

    private function isNearNewsBulletin(Station $station, int $minute): bool
    {
        $backendConfig = $station->backend_config;

        if (!$backendConfig->ai_news_enabled) {
            return false;
        }

        if ($backendConfig->ai_news_top_of_hour && ($minute >= 57 || $minute <= 3)) {
            return true;
        }

        return $backendConfig->ai_news_bottom_of_hour && $minute >= 27 && $minute <= 33;
    }

    private function isSpeechQueueEmpty(Station $station, Liquidsoap $backend): bool
    {
        try {
            return $backend->isQueueEmpty($station, LiquidsoapQueues::AiDj);
        } catch (Throwable) {
            // Compatibility for a station that has not regenerated its Liquidsoap
            // configuration yet. The enqueue path also falls back to Requests.
            return $backend->isQueueEmpty($station, LiquidsoapQueues::Requests);
        }
    }

    private function getCurrentSongEndTime(Station $station): ?DateTimeImmutable
    {
        try {
            // Allow any visible on-air item with a positive duration, not only
            // media-linked songs. During a strict scheduled playlist (e.g. Hymns &
            // Favorites) songs arrive via Liquidsoap feedback without a media_id and
            // have SongHistory.media = NULL. Excluding them caused estimatedAirTime to
            // always collapse to $now, making sign-off and welcome window math
            // inaccurate during strict programme blocks. AI DJ clip rows have no
            // duration and are excluded by the duration > 0 guard below.
            $last = $this->em->createQuery(
                <<<'DQL'
                    SELECT sh FROM App\Entity\SongHistory sh
                    WHERE sh.station = :station
                    AND sh.is_visible = 1
                    ORDER BY sh.timestamp_start DESC
                DQL
            )->setParameter('station', $station)
                ->setMaxResults(1)
                ->getOneOrNullResult();

            if (null === $last || null === $last->duration || $last->duration <= 0.0) {
                return null;
            }

            $endTs = $last->timestamp_start->getTimestamp() + (int)ceil($last->duration);

            return (new DateTimeImmutable('@' . $endTs))
                ->setTimezone($station->getTimezoneObject());
        } catch (Throwable $e) {
            $this->logger->error('AI DJ: Shift lifecycle could not resolve current song end.', [
                'exception' => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function hasDurableShiftMarker(
        Station $station,
        AiDj $dj,
        string $title,
        DateTimeImmutable $startsAt,
        DateTimeImmutable $endsAt,
    ): bool {
        try {
            $utc = new DateTimeZone('UTC');
            $startsAtUtc = $startsAt->setTimezone($utc);
            $endsAtUtc = $endsAt->setTimezone($utc);

            // Direct AI DJ queue rows are consumed from AutoDJ immediately but do
            // not carry an on-air timestamp. Only SongHistory proves that speech
            // actually reached air, so queued rows never suppress recovery.
            $historyCount = (int)$this->em->createQuery(
                <<<'DQL'
                    SELECT COUNT(sh.id) FROM App\Entity\SongHistory sh
                    WHERE sh.station = :station
                    AND sh.artist = :artist
                    AND sh.title IN (:titles)
                    AND sh.timestamp_start >= :startsAt
                    AND sh.timestamp_start < :endsAt
                DQL
            )->setParameter('station', $station)
                ->setParameter('artist', $dj->getName())
                ->setParameter('titles', [$title, 'AI ' . $title, substr($title, 3)])
                ->setParameter('startsAt', $startsAtUtc)
                ->setParameter('endsAt', $endsAtUtc)
                ->getSingleScalarResult();

            return $historyCount > 0;
        } catch (Throwable $e) {
            $this->logger->error('AI DJ: Shift marker lookup failed.', [
                'title' => $title,
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    private function getStateTtl(DateTimeImmutable $endsAt, DateTimeImmutable $now): int
    {
        return max(60, $endsAt->getTimestamp() - $now->getTimestamp() + self::STATE_GRACE_SECONDS);
    }

    private function pushWelcomeClip(
        AiDj $dj,
        Station $station,
        Liquidsoap $backend,
    ): bool {
        try {
            $clipPath = $this->generator->generateShiftIntro($dj, $station);
            if (null === $clipPath) {
                return false;
            }

            $title = 'DJ Welcome';
            $track = sprintf(
                'annotate:title="%s",artist="%s",liq_cross_duration="0",' .
                'liq_fade_in="0",liq_fade_out="0",liq_cue_in="0",' .
                'jingle_mode="true",azuracast_autocue="false":%s',
                $title,
                $dj->getName(),
                $clipPath,
            );

            // Liquidsoap::enqueue routes generated /ai_dj/ files into the dedicated
            // speech lane, with legacy Requests fallback if the config has not yet
            // regenerated.
            $backend->enqueue($station, LiquidsoapQueues::Requests, $track);
            $this->createQueueEntry($station, $dj->getName(), $clipPath, $title);
            $this->logger->info('AI DJ: Queued deterministic shift welcome.', [
                'dj' => $dj->getName(),
                'clip' => basename($clipPath),
            ]);

            return true;
        } catch (Throwable $e) {
            $this->logger->error('AI DJ: Failed to queue deterministic shift welcome.', [
                'dj' => $dj->getName(),
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    private function pushOutroClip(
        AiDj $dj,
        Station $station,
        Liquidsoap $backend,
        AiDjSchedule $schedule,
        DateTimeImmutable $outroWindowStartsAt,
        DateTimeImmutable $outroWindowEndsAt,
    ): bool {
        try {
            $clipPath = $this->generator->generateShiftOutro($dj, $station);
            if (null === $clipPath) {
                return false;
            }

            // TTS is synchronous. Recheck the actual next boundary after rendering,
            // but keep the widened window and dedicated lane so a slow render is
            // retried rather than silently losing the goodbye.
            $freshNow = new DateTimeImmutable('now', $station->getTimezoneObject());
            $freshAirTime = $this->resolveDirectRequestAirTime($station, $freshNow);
            $scheduleNow = $this->scheduler->findActiveSchedule($station->id, $freshNow);
            $scheduleAtAirTime = $this->scheduler->findActiveSchedule($station->id, $freshAirTime);

            if (
                !$scheduleNow instanceof AiDjSchedule
                || !$scheduleAtAirTime instanceof AiDjSchedule
                || $scheduleNow->getId() !== $schedule->getId()
                || $scheduleAtAirTime->getId() !== $schedule->getId()
                || $freshAirTime < $outroWindowStartsAt
                || $freshAirTime > $outroWindowEndsAt
                || !$this->isSafeOutroAirTime($station, $freshAirTime)
                || !$this->isSpeechQueueEmpty($station, $backend)
            ) {
                $this->logger->info('AI DJ: Deferred late or unsafe shift sign-off render for retry.', [
                    'dj' => $dj->getName(),
                    'fresh_air_time' => $freshAirTime->format(DATE_ATOM),
                ]);
                return false;
            }

            $title = 'DJ Sign-off';
            $track = sprintf(
                'annotate:title="%s",artist="%s",liq_cross_duration="0",' .
                'liq_fade_in="0",liq_fade_out="0",liq_cue_in="0",' .
                'jingle_mode="true",azuracast_autocue="false":%s',
                $title,
                $dj->getName(),
                $clipPath,
            );

            $backend->enqueue($station, LiquidsoapQueues::Requests, $track);
            $this->createQueueEntry($station, $dj->getName(), $clipPath, $title);

            $this->logger->info('AI DJ: Queued scheduled shift sign-off.', [
                'dj' => $dj->getName(),
                'clip' => basename($clipPath),
            ]);

            return true;
        } catch (Throwable $e) {
            $this->logger->error('AI DJ: Failed to queue scheduled shift sign-off.', [
                'dj' => $dj->getName(),
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    private function createQueueEntry(
        Station $station,
        string $djName,
        string $clipPath,
        string $title,
    ): void {
        $song = Song::createFromText(sprintf('%s - %s', $djName, $title));
        $song->title = $title;
        $song->artist = $djName;

        $queueEntry = new StationQueue($station, $song);
        $queueEntry->is_visible = true;
        $queueEntry->autodj_custom_uri = $clipPath;
        // This row represents a direct Liquidsoap submission, not a pending AutoDJ
        // selection. Mark it consumed so getUnplayedQueue()/upcoming-song logic cannot
        // suppress later DJ breaks. The StationQueue setter assigns a timestamp when
        // is_played becomes true, so clear that timestamp immediately: only
        // SongHistory is authoritative proof that the clip actually reached air.
        $queueEntry->is_played = true;
        $queueEntry->timestamp_played = null;

        $this->em->persist($queueEntry);
        $this->em->flush();
    }
}
