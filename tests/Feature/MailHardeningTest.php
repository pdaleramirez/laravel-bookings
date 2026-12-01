<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Pdaleramirez\LaravelBookings\Contracts\AdminUrls;
use Pdaleramirez\LaravelBookings\Jobs\BookingEmailNotSent;
use Pdaleramirez\LaravelBookings\Jobs\SendBookingEmail;
use Pdaleramirez\LaravelBookings\Mail\BookingEmail;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\EmailTemplate;
use Pdaleramirez\LaravelBookings\Models\Message;
use Pdaleramirez\LaravelBookings\Support\LocationCalendar;
use Pdaleramirez\LaravelBookings\Support\Mail\BookingMailer;
use Symfony\Component\Mailer\Exception\TransportException;

/* What the booking emails must survive: long values, a forged Host header and a failing transport. */

beforeEach(function () {
    config(['mail.from.address' => 'bookings@example.test']);
    bookingSetting('booking.notification_emails', ['desk@example.test']);
});

function sentWithKey(string $key): BookingEmail
{
    $sent = Mail::sent(BookingEmail::class, fn (BookingEmail $mail) => $mail->templateKey === $key);
    expect($sent)->toHaveCount(1);

    return $sent->first();
}

it('stores a long subject cut to its column, whole characters only, and sends it in full', function () {
    Mail::fake();
    EmailTemplate::factory()->create([
        'key' => 'booking.received',
        'subject' => str_repeat('é', 150).' {customer_name} {customer_name}',
        'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello.']]]]],
    ]);
    $name = str_repeat('ñ', 100);

    $this->postJson('/api/v1/bookings', requestBody(['name' => $name]))->assertCreated();

    $full = str_repeat('é', 150)." {$name} {$name}";
    $stored = Message::query()->where('template_key', 'booking.received')->value('subject');

    expect(mb_strlen($stored))->toBe(255)
        ->and(mb_check_encoding($stored, 'UTF-8'))->toBeTrue()
        ->and($full)->toStartWith($stored)
        ->and(sentWithKey('booking.received')->subject)->toBe($full);
});

it('stores a long list of inboxes cut to its column, and still sends to every inbox', function () {
    Mail::fake();
    $inboxes = array_map(fn (int $i) => "front-desk-team-member-number-{$i}@inboxes.example.test", range(1, 25));
    bookingSetting('booking.notification_emails', $inboxes);

    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();

    $stored = Message::query()->where('template_key', 'booking.notification')->value('to');
    $mail = sentWithKey('booking.notification');

    expect(mb_strlen(implode(', ', $inboxes)))->toBeGreaterThan(1000)
        ->and(mb_strlen($stored))->toBe(1000)
        ->and(implode(', ', $inboxes))->toStartWith($stored)
        ->and(collect($inboxes)->every(fn (string $inbox) => $mail->hasTo($inbox)))->toBeTrue();
});

it('builds the admin link on the app\'s URL, whatever Host the request came in with', function () {
    Mail::fake();

    $id = $this->postJson('http://phishing.example.test/api/v1/bookings', requestBody())->assertCreated()->json('data.id');

    expect(sentWithKey('booking.notification')->text)->toContain("http://localhost/admin/bookings/{$id}")
        ->not->toContain('phishing.example.test');
});

it('builds the admin link on a configured base', function () {
    Mail::fake();
    config(['bookings.mail.admin_base_url' => 'https://admin.example.test/']);

    $id = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.id');

    expect(sentWithKey('booking.notification')->text)->toContain("https://admin.example.test/admin/bookings/{$id}");
});

it('lets a host build the admin link', function () {
    Mail::fake();
    app()->instance(AdminUrls::class, new class implements AdminUrls
    {
        public function bookingRequest(BookingRequest $request): string
        {
            return "https://host.example.test/requests/{$request->reference}";
        }
    });

    $id = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.id');
    $reference = BookingRequest::query()->where('ulid', $id)->value('reference');

    expect(sentWithKey('booking.notification')->text)->toContain("https://host.example.test/requests/{$reference}");
});

it('rethrows a failed send on a queue as a package exception naming only the original class', function () {
    Queue::fake();
    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();
    $job = Queue::pushed(SendBookingEmail::class, fn (SendBookingEmail $job) => $job->templateKey === 'booking.received')->first();
    $job->withFakeQueueInteractions();
    Mail::shouldReceive('send')->andThrow(new TransportException('Connection to smtp.example.test refused for customer@example.test'));

    try {
        $job->handle();
        $thrown = null;
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(BookingEmailNotSent::class)
        ->and($thrown->getMessage())->toBe(TransportException::class)
        ->and($thrown->getPrevious())->toBeNull()
        ->and((string) $thrown)->not->toContain('customer@example.test')
        ->and(Message::query()->where('template_key', 'booking.received')->value('status'))->toBe('queued');

    // After the last try the queue hands that exception to failed(): the row names the original class.
    $job->failed($thrown);

    expect(Message::query()->where('template_key', 'booking.received')->value('error'))->toBe(TransportException::class)
        ->and(BookingEvent::query()->value('email_status'))->toBe('failed');
});

it('says "Not provided" for the email when the request has no customer address', function () {
    Mail::fake();
    $request = BookingRequest::factory()->create(['email' => '']);
    $event = BookingEvent::factory()->for($request, 'bookingRequest')->create(['email_status' => 'none']);

    app(BookingMailer::class)->requested($request, LocationCalendar::current(), $event, 'http://localhost/admin/bookings/'.$request->ulid);

    expect(sentWithKey('booking.notification')->text)->toContain('Email: Not provided');
});
