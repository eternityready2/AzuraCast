<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ\LinearLog;

use App\Container\ContainerAwareTrait;
use App\Container\EntityManagerAwareTrait;
use App\Container\LoggerAwareTrait;
use App\Entity\Station;
use App\Entity\StationLogEntry;
use App\Event\Radio\RevalidateQueuedSong;
use App\Radio\AutoDJ\LinearLogPreviewContext;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

/**
 * Hit the post on air: a log line that has not started when its hour ends does
 * not air, and the new hour opens on its own first line.
 *
 * The plan is built that way (Queue::buildQueue() drops a seeded line once its
 * hour has ended), and playout drops the lines an ended hour never queued. But
 * the live queue fills about an hour ahead, so the lines an hour had no room
 * for were queued long before it ended, and nothing took them back. They aired
 * after the Station ID, ahead of the next hour's own lines, and pushed that
 * hour's last lines into the one after it. At 8:40pm on Sun 2026-10-11 four
 * songs of the 8pm hour were queued for 9:00-9:16, the 9pm hour's sixty minutes
 * of lines started 16 minutes late, and its last four songs were listed inside
 * the 10pm Life Perspectives show.
 *
 * Runs on every re-check of a queued row that is not loaded yet: the queue's
 * own pass, and the final check before a row is handed to Liquidsoap. The row
 * is removed and its line goes back to the log. Playout offers it only for a
 * slot in its own hour, and closes it out when that hour ends
 * (LinearLogPlayout::closeOutEndedHours()).
 *
 * The other way round, a row the Top-of-Hour swap has given a short item that
 * ends on the ID no longer plays its line, and airs before the hour that line
 * is in. The line goes back to the log, and the hour opens on it after the ID.
 * Left on the row, the next hour's opener was used up by a liner before the ID
 * (Sidewalk Prophets, 11:59:52am Mon 2026-10-12).
 *
 * Which hour an item airs in is LinearLogHour's answer, the same one playout
 * offers lines by.
 */
final class LinearLogHourGuard implements EventSubscriberInterface
{
    use ContainerAwareTrait;
    use EntityManagerAwareTrait;
    use LoggerAwareTrait;

    /** Note on a line whose song the Top-of-Hour swap changed at air time so the hour lands on the ID. */
    public const string RETIMED_NOTE = 'Re-timed at air time to land on the ID; planned: ';

    public function __construct(
        private readonly LinearLogPreviewContext $previewContext,
        private readonly LinearLogHour $hour,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After the Top-of-Hour listener (-1), so a row it holds for the new
        // hour is judged where it opens. Before ScheduleWindowGuard (-10): a
        // leftover that would open a show's hour is a leftover, and its line
        // goes back to the log instead of being thrown out as a schedule fault.
        return [
            RevalidateQueuedSong::class => ['onRevalidateQueuedSong', -9],
        ];
    }

    /**
     * True for a line that belongs to its hour: a song, a spot, a liner. A
     * show is a timed event with a window of its own, not a line of an hour.
     */
    public static function isHourBound(StationLogEntry $entry): bool
    {
        return 'scheduled_programme' !== ($entry->payload['source_type'] ?? null)
            && true !== $entry->playlist?->is_programme;
    }

    public function onRevalidateQueuedSong(RevalidateQueuedSong $event): void
    {
        // The plan's simulation applies the rule itself, from the saved times
        // it seeds the queue with.
        if ($this->previewContext->isActive()) {
            return;
        }

        $row = $event->getQueueRow();
        if (!$this->em->contains($row) || $row->sent_to_autodj || $row->is_played) {
            return;
        }

        // A request is the listener's choice, not a line of the hour.
        if (null === $row->log_entry_id || null !== $row->request) {
            return;
        }

        $station = $event->getStation();
        if (!LinearLogPlayout::isPlayoutEnabled($station)) {
            return;
        }

        $entry = $this->em->find(StationLogEntry::class, $row->log_entry_id);
        if (
            !$entry instanceof StationLogEntry
            || !in_array($entry->status, [StationLogEntry::STATUS_PLANNED, StationLogEntry::STATUS_QUEUED], true)
            || !self::isHourBound($entry)
        ) {
            return;
        }

        $startsAt = $event->getOpensAfter() ?? $event->getExpectedPlayAt();
        if ($startsAt < $event->getExpectedPlayAt()) {
            $startsAt = $event->getExpectedPlayAt();
        }

        if ($this->hour->isFillerBeforeLine($station, $row, $startsAt->getTimestamp(), $entry)) {
            $this->logger->notice(
                'Linear Log: a short item before the ID took the slot of the next hour\'s line; '
                . 'the line goes back to the log.',
                ['queue_id' => $row->id, 'log_entry_id' => $entry->id, 'item' => $row->text]
            );
            $row->log_entry_id = null;
            $this->em->persist($row);
            $this->returnToLog($entry);
            $this->em->flush();
            return;
        }

        $rowHourEnd = $this->hour->endOf($station, $startsAt->getTimestamp(), (float)($row->duration ?? INF));
        if ($rowHourEnd <= $this->hour->endOf($station, $entry->planned_at)) {
            // The line airs in its hour. When the Top-of-Hour swap has given
            // its row another song so the hour lands on the ID, the log takes
            // that song: the 24-hour log stays the record of what airs, and
            // nothing reads the line as unplayed and offers it again.
            if (null !== $row->media && $entry->media?->id !== $row->media->id) {
                $this->logger->notice(
                    'Linear Log: the hour\'s line was re-timed to land on the ID; the log takes its song.',
                    ['queue_id' => $row->id, 'log_entry_id' => $entry->id, 'planned' => $entry->text, 'airs' => $row->text]
                );
                if (null === $entry->note || !str_starts_with($entry->note, self::RETIMED_NOTE)) {
                    $entry->note = self::RETIMED_NOTE . ($entry->text ?? '');
                }
                $entry->media = $row->media;
                if (null !== $row->playlist) {
                    $entry->playlist = $row->playlist;
                }
                $entry->text = $row->text;
                $entry->title = $row->title;
                $entry->artist = $row->artist;
                $entry->duration = (float)($row->duration ?? $row->media->length);
                $this->em->persist($entry);
                $this->em->flush();

                // The swap aired this song early: a later planned line of it
                // would only be dropped at air time and leave its hour short.
                // Replace it now, while there is time (LinearLogRefill). Fetched
                // here, not injected: the refill needs the event dispatcher this
                // subscriber is built for.
                try {
                    $this->di->get(LinearLogRefill::class)
                        ->replaceLaterRepeats($station, $row->media, $startsAt->getTimestamp());
                } catch (Throwable $e) {
                    $this->logger->warning(
                        'Linear Log: replacing later repeats of the swap\'s song failed.',
                        ['exception' => $e->getMessage()]
                    );
                }
            }
            return;
        }

        $this->logger->notice(
            'Linear Log: a queued line would start after its hour has ended; it goes back to the log.',
            [
                'queue_id' => $row->id,
                'log_entry_id' => $entry->id,
                'song' => $row->text,
                'planned_at' => $entry->planned_at,
                'starts_at' => $startsAt->format(DATE_ATOM),
            ]
        );

        $this->returnToLog($entry);
        $this->em->remove($row);
        $this->em->flush();
    }

    private function returnToLog(StationLogEntry $entry): void
    {
        if (null !== $entry->note && str_starts_with($entry->note, 'Live:')) {
            // A song the AutoDJ picked itself was never on the plan; its line
            // was written as it was picked and describes nothing now.
            $this->em->remove($entry);
            return;
        }

        $entry->status = StationLogEntry::STATUS_PLANNED;
        $entry->queue_id = null;
        $this->em->persist($entry);
    }
}
