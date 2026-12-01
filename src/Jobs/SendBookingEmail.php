<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Mail\BookingEmail;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\Message;
use Throwable;

/**
 * Sends one booking email and records how it went on its `messages` row (and the history row it belongs
 * to). Queued after commit on `bookings.queue`, encrypted (it carries the customer's details), 3 tries.
 */
final class SendBookingEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /**
     * @param  array<string, ?string>  $recipients
     * @param  array{0: string, 1: ?string}  $sender
     * @param  array<string, ?string>  $replies
     * @param  array{name: string, data: string, mime: string}|null  $attachment  the calendar invite, if any
     */
    public function __construct(
        public readonly int $messageId,
        public readonly ?int $eventId,
        public readonly int|string $owner,
        public readonly string $templateKey,
        public readonly string $subject,
        public readonly string $html,
        public readonly string $text,
        public readonly array $recipients,
        public readonly array $sender,
        public readonly array $replies,
        public readonly ?string $brand = null,
        public readonly ?array $attachment = null,
    ) {
        $this->afterCommit = true;
        $this->onConnection(config('bookings.queue.connection'));
        $this->onQueue((string) config('bookings.queue.name', 'bookings'));
    }

    /** @return list<int> seconds before the second and third tries */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(): void
    {
        $message = $this->message();

        if ($message === null || $message->status === 'sent') {
            return;
        }

        try {
            $sent = Mail::send(new BookingEmail($this->templateKey, $this->subject, $this->html, $this->text, $this->recipients, $this->sender, $this->replies, $this->brand, $this->attachment));
        } catch (Throwable $e) {
            // On a real queue the exception brings the next try; it names only the class, since it reaches
            // the log and `failed_jobs`. Run synchronously (no worker), it would fail the request that was
            // already stored: record it as failed instead.
            if ($this->job !== null && ! $this->job instanceof SyncJob) {
                throw BookingEmailNotSent::from($e);
            }

            Log::warning('Booking email not sent', Bookings::logContext(['template_key' => $this->templateKey, 'exception' => $e::class]));
            $this->failed($e);

            return;
        }

        $message->forceFill([
            'status' => 'sent',
            'sent_at' => now(),
            'provider' => (string) config('mail.default'),
            'provider_message_id' => $sent?->getMessageId(),
            'error' => null,
        ])->save();

        $this->event()?->forceFill(['email_status' => 'sent', 'emailed_at' => now()])->save();
    }

    /** After the last try: the exception's class only, never its message (it may hold addresses). */
    public function failed(?Throwable $exception): void
    {
        $error = match (true) {
            $exception instanceof BookingEmailNotSent => $exception->cause(),
            $exception !== null => $exception::class,
            default => null,
        };

        $this->message()?->forceFill(['status' => 'failed', 'error' => $error])->save();
        $this->event()?->forceFill(['email_status' => 'failed'])->save();
    }

    private function message(): ?Message
    {
        return Bookings::model('message')::query()
            ->withoutGlobalScope('bookings.owner')
            ->where(Bookings::column('owner'), $this->owner)
            ->find($this->messageId);
    }

    private function event(): ?BookingEvent
    {
        return $this->eventId === null ? null : Bookings::model('booking_event')::query()
            ->withoutGlobalScope('bookings.owner')
            ->where(Bookings::column('owner'), $this->owner)
            ->find($this->eventId);
    }
}
