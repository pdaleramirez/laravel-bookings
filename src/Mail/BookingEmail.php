<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;

/**
 * One booking email, already rendered: an HTML part in the package's layout, a plain-text part and, for a
 * booking, its calendar invite.
 * Publish the views (`bookings-views`) to change the layout.
 */
final class BookingEmail extends Mailable implements ShouldBeEncrypted
{
    use Queueable;

    /** The HTML part, layout included (Mailable's own property, readable here). */
    public $html;

    /**
     * @param  array<string, ?string>  $recipients  address => name
     * @param  array{0: string, 1: ?string}  $sender  address and name
     * @param  array<string, ?string>  $replies  address => name
     * @param  array{name: string, data: string, mime: string}|null  $attachment  a calendar invite
     */
    public function __construct(
        public readonly string $templateKey,
        string $subject,
        string $bodyHtml,
        public readonly string $text,
        array $recipients,
        array $sender,
        array $replies = [],
        public readonly ?string $brand = null,
        ?array $attachment = null,
    ) {
        $this->subject($subject)->from($sender[0], $sender[1]);

        foreach ($recipients as $address => $name) {
            $this->to($address, $name);
        }

        foreach ($replies as $address => $name) {
            $this->replyTo($address, $name);
        }

        $this->html = view('bookings::mail.html', ['bodyHtml' => $bodyHtml, 'brand' => $brand])->render();
        $this->text('bookings::mail.text', ['bodyText' => $text]);

        if ($attachment !== null) {
            $this->attachData($attachment['data'], $attachment['name'], ['mime' => $attachment['mime']]);
        }
    }
}
