<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ;

use App\Container\ContainerAwareTrait;
use App\Container\EntityManagerAwareTrait;
use App\Container\LoggerAwareTrait;
use App\Entity\StationLogEntry;
use App\Entity\StationMedia;
use App\Event\Radio\RevalidateQueuedSong;
use App\Radio\AutoDJ\LinearLog\LinearLogRefill;
use Carbon\CarbonImmutable;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

/**
 * Removes a queued, not-yet-sent song when the same song airs again within the
 * station's duplicate-prevention window ahead of it.
 *
 * The pickers check duplicates only against what was already queued BEFORE the
 * slot they fill. The queue now runs about an hour ahead, so a pick that fills a
 * slot in the middle of it never sees the copy queued later: "There Is None Like
 * You" was picked into 14:12 while the same song already closed the 14:00 hour
 * and then opened 15:00 (Mon 2026-10-05). This re-checks every queued row on
 * each revalidation pass, the same point where ScheduleWindowGuard runs.
 */
final class QueuedRepeatGuard implements EventSubscriberInterface
{
    use ContainerAwareTrait;
    use EntityManagerAwareTrait;
    use LoggerAwareTrait;

    /** A song ending this close to :59:59 is treated as the hour's final, swap-landed song. */
    private const int FINAL_SONG_TOLERANCE_SECONDS = 10;

    /** A song that aired this recently is never played again, not even as the hour's final song. */
    private const int BACK_TO_BACK_MINUTES = 30;

    /**
     * A repeat dropped this close to its hour's ID leaves a hole nothing may
     * fill: it is replaced from its own rotation instead (same length +/-30s,
     * full separation rules), when its programme allows it.
     */
    private const int REPLACE_INSTEAD_WITHIN_SECONDS = 900;

    public static function getSubscribedEvents(): array
    {
        // After the Top-of-Hour listener (-1) and ScheduleWindowGuard (-10).
        return [
            RevalidateQueuedSong::class => ['onRevalidateQueuedSong', -11],
        ];
    }

    public function onRevalidateQueuedSong(RevalidateQueuedSong $event): void
    {
        $row = $event->getQueueRow();
        if (!$this->em->contains($row) || $row->sent_to_autodj || $row->is_played) {
            return;
        }

        // Music only: promos, IDs, talk and shows repeat by design. Requests are
        // the listener's choice.
        if (
            $row->top_of_hour_legal_id
            || $row->clock_wheel_legal_id_substitute
            || null !== $row->request
            || null === $row->media
            || 'music' !== $row->media->type
        ) {
            return;
        }

        // A smart block with "Avoid repeats" off plays its own songs again on
        // purpose; DMCA limits and the no-back-to-back rule still apply.
        if (null !== $row->smart_block && !$row->smart_block->avoid_duplicates) {
            return;
        }

        $station = $event->getStation();
        $minutes = $station->backend_config->duplicate_prevention_time_range;
        if ($minutes <= 0) {
            return;
        }

        $airsAt = CarbonImmutable::instance($event->getOpensAfter() ?? $event->getExpectedPlayAt())
            ->max(CarbonImmutable::instance($event->getExpectedPlayAt()));

        // The Top-of-Hour swap may take a repeat on purpose when it is the only
        // song that lands the :59:59 ID. Pulling that song would leave the
        // gap or cut the swap exists to prevent, so a final song is left alone.
        $idTarget = $airsAt->setTimezone($station->getTimezoneObject())
            ->startOfHour()
            ->addMinutes(59)
            ->addSeconds(59);
        $endsAt = $airsAt->addSeconds((int)round((float)($row->duration ?? $row->media->length)));
        $isFinalSong = abs($endsAt->getTimestamp() - $idTarget->getTimestamp()) <= self::FINAL_SONG_TOLERANCE_SECONDS;

        $since = $airsAt->subMinutes($minutes);
        $conn = $this->em->getConnection();

        $aired = $conn->fetchOne(
            'SELECT timestamp_start FROM song_history
            WHERE station_id = ? AND song_id = ? AND timestamp_start >= ?
            ORDER BY timestamp_start DESC LIMIT 1',
            [$station->id, $row->song_id, $since->utc()->format('Y-m-d H:i:s')]
        );

        // Never back to back, final song or not: the same song aired three
        // times running at 12:54, 12:57 and 12:59 (Mon 2026-11-16), each copy
        // the swap's landing pick. A repeat from earlier in the window is
        // still the swap's to take as the hour's final song.
        $backToBack = false !== $aired
            && (int)strtotime($aired . ' UTC') >= $airsAt->subMinutes(self::BACK_TO_BACK_MINUTES)->getTimestamp();
        if ($isFinalSong && !$backToBack) {
            return;
        }

        $queuedAhead = false === $aired
            ? $conn->fetchOne(
                'SELECT timestamp_played FROM station_queue
                WHERE station_id = ? AND song_id = ? AND id <> ? AND is_played = 0
                AND timestamp_played >= ? AND timestamp_played < ?
                ORDER BY timestamp_played ASC LIMIT 1',
                [
                    $station->id,
                    $row->song_id,
                    $row->id,
                    $since->utc()->format('Y-m-d H:i:s'),
                    $airsAt->utc()->format('Y-m-d H:i:s'),
                ]
            )
            : false;

        if (false === $aired && false === $queuedAhead) {
            return;
        }

        // Close to the ID a dropped line leaves its hour short with nothing
        // allowed to fill it (11pm Tue 2026-12-29: 75s of dry air): give the
        // row another song of the same length from its own rotation instead.
        if (
            null !== $row->log_entry_id
            && $idTarget->getTimestamp() - $airsAt->getTimestamp() <= self::REPLACE_INSTEAD_WITHIN_SECONDS
        ) {
            // This runs on the air-time queue path: any failure here falls
            // back to the drop, exactly as before, so it can never starve the queue.
            try {
                if ($this->replaceNearId($station, $row, $airsAt, (int)$minutes)) {
                    return;
                }
            } catch (Throwable $e) {
                $this->logger->warning(
                    'Replacing a queued repeat near the ID failed; it is dropped as before.',
                    ['queue_id' => $row->id, 'exception' => $e->getMessage()]
                );
            }
        }

        $this->logger->notice(
            'Removed a queued song that already airs within the duplicate-prevention window.',
            [
                'queue_id' => $row->id,
                'song' => trim(($row->artist ?? '') . ' - ' . ($row->title ?? ''), ' -'),
                'airs_at' => $airsAt->toAtomString(),
                'other_airing' => false !== $aired ? $aired : $queuedAhead,
                'window_minutes' => $minutes,
            ]
        );

        if (null !== $row->log_entry_id) {
            $entry = $this->em->find(StationLogEntry::class, $row->log_entry_id);
            if (
                $entry instanceof StationLogEntry
                && in_array($entry->status, [StationLogEntry::STATUS_PLANNED, StationLogEntry::STATUS_QUEUED], true)
            ) {
                $entry->status = StationLogEntry::STATUS_DROPPED;
                $entry->note = sprintf('Dropped: the same song airs within %d minutes', $minutes);
                $entry->queue_id = null;
                $this->em->persist($entry);
            }
        }

        $this->em->remove($row);
        $this->em->flush();
    }

    /**
     * Give a queued repeat near its hour's ID another song of the same length
     * from its own rotation (LinearLogRefill rules). Picks first, changes the
     * row and its log line only once a song is found.
     *
     * @return bool true when the row was given another song
     */
    private function replaceNearId(
        \App\Entity\Station $station,
        \App\Entity\StationQueue $row,
        CarbonImmutable $airsAt,
        int $minutes,
    ): bool {
        $entry = $this->em->find(StationLogEntry::class, $row->log_entry_id);
        $refill = $this->di->get(LinearLogRefill::class);
        if (
            $entry instanceof StationLogEntry
            && in_array($entry->status, [StationLogEntry::STATUS_PLANNED, StationLogEntry::STATUS_QUEUED], true)
            && !$refill->isProtectedFromRepeatReplace($entry)
        ) {
            $new = $refill->pickSameRotationReplacement(
                $station,
                $entry,
                $airsAt->getTimestamp(),
                (float)($row->duration ?? $row->media->length),
                $row->media?->id
            );
            if ($new instanceof StationMedia) {
                $planned = $entry->text ?? '';
                $row->setSong($new);
                $row->media = $new;
                $row->duration = (float)$new->getCalculatedLength();
                $this->em->persist($row);

                $entry->media = $new;
                $entry->text = $new->text;
                $entry->title = $new->title;
                $entry->artist = $new->artist;
                $entry->duration = (float)$new->getCalculatedLength();
                $entry->note = sprintf(
                    'Replaced at air time: the same song airs within %d minutes; planned: %s',
                    $minutes,
                    $planned
                );
                $this->em->persist($entry);
                $this->em->flush();

                $this->logger->notice(
                    'Replaced a queued repeat near the ID with a song of the same length from its rotation.',
                    ['queue_id' => $row->id, 'planned' => $planned, 'now' => $new->text]
                );
                return true;
            }
        }
        return false;
    }
}
