<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Calendar\Google\GoogleCalendar;
use Pdaleramirez\LaravelBookings\Calendar\Google\GoogleSyncFailed;
use Throwable;

/**
 * Brings one booking's Google Calendar event in line with the booking. Queued after commit on
 * `bookings.queue`; at most 3 Google failures, 10 s then 60 s apart, within a day; one at a time per
 * booking, each reading the booking as it is then, so a repeat is harmless. It carries only ids.
 */
final class SyncBookingToGoogle implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Real attempts are bounded by $maxExceptions; $retryUntil lets a sync wait behind another one. */
    public int $tries = 3;

    /** Google failures before the job fails (waiting behind another sync of the booking doesn't count). */
    public int $maxExceptions = 3;

    public function __construct(public readonly int $bookingId, public readonly int|string $owner)
    {
        $this->afterCommit = true;
        $this->onConnection(config('bookings.queue.connection'));
        $this->onQueue((string) config('bookings.queue.name', 'bookings'));
    }

    /**
     * Seconds before the second and third tries. A release while another sync holds the lock also counts as an
     * attempt for this array, so a try after such a wait may come 60 s later instead of 10 s: harmless.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    /**
     * Fixed at dispatch: long enough for a worker outage or a backlog (deploy, restart, a large backfill) and for
     * waiting behind another sync of the same booking, so a cancel's or delete's sync still reaches Google.
     * $maxExceptions caps the real Google attempts at 3.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("bookings-google:{$this->owner}:{$this->bookingId}"))->releaseAfter(10)->expireAfter(180)];
    }

    public function handle(): void
    {
        try {
            app(GoogleCalendar::class)->sync($this->bookingId, $this->owner);
        } catch (GoogleSyncFailed $e) {
            Log::warning('Booking calendar sync failed', Bookings::logContext(['booking_id' => $this->bookingId, 'code' => $e->code()]));

            // A revoked grant won't heal by trying again; the bookings are already marked.
            if ($e->code() === GoogleSyncFailed::AUTH_REVOKED) {
                return;
            }

            // On a real queue the exception brings the next try. Run synchronously, it would fail the
            // decision that was already saved: record it instead.
            if ($this->job !== null && ! $this->job instanceof SyncJob) {
                throw $e;
            }

            $this->failed($e);
        }
    }

    /** After the last try: the code only. */
    public function failed(?Throwable $exception): void
    {
        app(GoogleCalendar::class)->failed($this->bookingId, $this->owner, $exception instanceof GoogleSyncFailed ? $exception->code() : GoogleSyncFailed::SERVER_ERROR);
    }
}
