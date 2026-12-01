<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Pdaleramirez\LaravelBookings\Contracts\SenderIdentity;
use Pdaleramirez\LaravelBookings\Jobs\SendBookingEmail;
use Pdaleramirez\LaravelBookings\Mail\BookingEmail;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\EmailTemplate;
use Pdaleramirez\LaravelBookings\Models\Message;
use Pdaleramirez\LaravelBookings\Support\Mail\TemplateRenderer;
use Pdaleramirez\LaravelBookings\Values\Sender;
use Symfony\Component\Mailer\Exception\TransportException;

/* The "request received" email to the customer and the notification to the location's inboxes. */

beforeEach(function () {
    config(['mail.from.address' => 'bookings@example.test', 'mail.from.name' => 'Example App']);
    bookingSetting('booking.notification_emails', ['desk@example.test', 'owner@example.test']);
    bookingSetting('booking.sender_name', 'Test Location Team');
});

function customerEmail(): BookingEmail
{
    $sent = Mail::sent(BookingEmail::class, fn (BookingEmail $mail) => $mail->templateKey === 'booking.received');
    expect($sent)->toHaveCount(1);

    return $sent->first();
}

function notificationEmail(): BookingEmail
{
    $sent = Mail::sent(BookingEmail::class, fn (BookingEmail $mail) => $mail->templateKey === 'booking.notification');
    expect($sent)->toHaveCount(1);

    return $sent->first();
}

it('emails the customer and the location\'s inboxes once a request is stored, and records both as sent', function () {
    Mail::fake();

    $id = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.id');
    $request = BookingRequest::query()->where('ulid', $id)->firstOrFail();

    $rows = Message::query()->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('template_key')->all())->toBe(['booking.received', 'booking.notification'])
        ->and($rows->pluck('status')->unique()->all())->toBe(['sent'])
        ->and($rows->pluck('channel')->unique()->all())->toBe(['email'])
        ->and($rows->pluck('direction')->unique()->all())->toBe(['out'])
        ->and($rows->pluck('booking_request_id')->unique()->all())->toBe([$request->id])
        ->and($rows[0]->to)->toBe('customer@example.test')
        ->and($rows[1]->to)->toBe('desk@example.test, owner@example.test')
        ->and($rows[0]->subject)->toBe('We\'ve received your booking request ('.$request->reference.')')
        ->and($rows[0]->sent_by)->toBeNull()
        ->and($rows[0]->sent_at)->not->toBeNull();

    $event = BookingEvent::query()->where('booking_request_id', $request->id)->firstOrFail();

    expect($event->email_status)->toBe('sent')
        ->and($event->emailed_at)->not->toBeNull();

    expect(customerEmail()->hasTo('customer@example.test'))->toBeTrue();
});

it('sends the location one notification with every inbox, Reply-To the customer, the fields and the admin link', function () {
    Mail::fake();

    $id = $this->postJson('/api/v1/bookings', requestBody(['service_id' => 'cleaning', 'preferred_date' => '2026-12-08', 'preferred_time' => '14:00']))
        ->assertCreated()->json('data.id');
    $request = BookingRequest::query()->where('ulid', $id)->firstOrFail();
    $mail = notificationEmail();

    expect($mail->hasTo('desk@example.test'))->toBeTrue()
        ->and($mail->hasTo('owner@example.test'))->toBeTrue()
        ->and($mail->hasReplyTo('customer@example.test', 'Test Customer'))->toBeTrue()
        ->and($mail->subject)->toBe("New booking request {$request->reference}: Cleaning")
        ->and($mail->text)->toContain('Test Customer')
        ->toContain('customer@example.test')
        ->toContain('+1 555 000 0000')
        ->toContain('Cleaning')
        ->toContain('December 8, 2026')
        ->toContain('2:00 PM')
        ->toContain($request->reference)
        ->toContain("http://localhost/admin/bookings/{$request->ulid}");
});

it('says "Next available date" and "Not provided" when the visitor left them out', function () {
    Mail::fake();

    $this->postJson('/api/v1/bookings', requestBody(['phone' => null, 'preferred_date' => null]))->assertCreated();

    expect(notificationEmail()->text)->toContain('Next available date')->toContain('Not provided');
});

it('sends from the app\'s address with the sender name, and replies to the reply-to list', function () {
    Mail::fake();
    bookingSetting('booking.reply_to', ['front@example.test']);

    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();
    $mail = customerEmail();

    expect($mail->hasFrom('bookings@example.test', 'Test Location Team'))->toBeTrue()
        ->and($mail->hasReplyTo('front@example.test'))->toBeTrue()
        ->and($mail->hasReplyTo('desk@example.test'))->toBeFalse();
});

it('replies to the notification inboxes without a reply-to list, and names the app without a sender name', function () {
    Mail::fake();
    bookingSetting('booking.sender_name', null);

    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();

    expect(customerEmail()->hasReplyTo('desk@example.test'))->toBeTrue()
        ->and(customerEmail()->hasReplyTo('owner@example.test'))->toBeTrue()
        ->and(customerEmail()->hasFrom('bookings@example.test', 'Example App'))->toBeTrue();
});

it('replies to the location\'s own email when no list is set', function () {
    Mail::fake();
    bookingSetting('booking.notification_emails', []);
    config(['bookings.location.email' => 'location@example.test']);

    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();

    expect(customerEmail()->hasReplyTo('location@example.test'))->toBeTrue();
});

it('lets a host decide the sender', function () {
    Mail::fake();
    app()->instance(SenderIdentity::class, new class implements SenderIdentity
    {
        public function for(?Pdaleramirez\LaravelBookings\Values\Location $location): Sender
        {
            return new Sender('host@example.test', 'Host Sender', ['help@example.test' => 'Help']);
        }
    });

    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();

    expect(customerEmail()->hasFrom('host@example.test', 'Host Sender'))->toBeTrue()
        ->and(customerEmail()->hasReplyTo('help@example.test', 'Help'))->toBeTrue();
});

it('queues each email on the bookings queue, encrypted, after commit, with three tries', function () {
    Queue::fake();

    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();

    Queue::assertPushedOn('bookings', SendBookingEmail::class);
    Queue::assertPushed(SendBookingEmail::class, 2);

    $job = Queue::pushed(SendBookingEmail::class)->first();

    expect($job)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($job->afterCommit)->toBeTrue()
        ->and($job->tries)->toBe(3)
        ->and($job->backoff())->toBe([10, 60]);

    expect(Message::query()->pluck('status')->unique()->all())->toBe(['queued'])
        ->and(BookingEvent::query()->value('email_status'))->toBe('queued');
});

it('marks the email failed with the exception\'s class only, and keeps the request pending', function () {
    Queue::fake();

    $id = $this->postJson('/api/v1/bookings', requestBody())->assertCreated()->json('data.id');
    $job = Queue::pushed(SendBookingEmail::class, fn (SendBookingEmail $job) => $job->templateKey === 'booking.received')->first();

    $job->failed(new TransportException('Connection to smtp.example.test refused for customer@example.test'));

    $row = Message::query()->where('template_key', 'booking.received')->firstOrFail();

    expect($row->status)->toBe('failed')
        ->and($row->error)->toBe(TransportException::class)
        ->and(BookingEvent::query()->value('email_status'))->toBe('failed')
        ->and(BookingRequest::query()->where('ulid', $id)->value('status'))->toBe('pending');
});

it('sends nothing for a honeypot hit or a replay, and no notification without inboxes', function () {
    Mail::fake();
    $body = requestBody();

    $this->postJson('/api/v1/bookings', requestBody(['company' => 'Acme']))->assertCreated();
    expect(Message::query()->count())->toBe(0);
    Mail::assertNothingSent();

    $this->postJson('/api/v1/bookings', $body)->assertCreated();
    $this->postJson('/api/v1/bookings', $body)->assertCreated();
    expect(Message::query()->count())->toBe(2);

    bookingSetting('booking.notification_emails', []);
    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();

    expect(Message::query()->count())->toBe(3)
        ->and(Message::query()->where('template_key', 'booking.notification')->count())->toBe(1);
});

it('drops the hint after a dash in the service and escapes what the visitor typed', function () {
    Mail::fake();
    bookingSetting('booking.consultation_label', 'Consultation — help me choose');

    $this->postJson('/api/v1/bookings', requestBody(['name' => '<b>Test</b>']))->assertCreated();
    $mail = customerEmail();

    expect($mail->html)->toContain('Consultation')
        ->not->toContain('help me choose')
        ->toContain('&lt;b&gt;Test&lt;/b&gt;')
        ->not->toContain('<b>Test</b>')
        ->and($mail->text)->toContain('<b>Test</b>')
        ->and($mail->render())->toContain('&lt;b&gt;Test&lt;/b&gt;');
});

it('uses the owner\'s saved template, with the host\'s placeholder names', function () {
    Mail::fake();
    config(['bookings.templates.placeholder_aliases' => ['guest_name' => 'customer_name']]);
    EmailTemplate::factory()->create([
        'key' => 'booking.received',
        'subject' => 'Got it, {guest_name} ({reference})',
        'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Dear {guest_name}, we have {service} noted.']]]]],
    ]);

    $this->postJson('/api/v1/bookings', requestBody())->assertCreated();
    $mail = customerEmail();

    expect($mail->subject)->toStartWith('Got it, Test Customer (BK-2612-')
        ->and($mail->html)->toContain('Dear Test Customer, we have Consultation noted.')
        ->and($mail->text)->toContain('Dear Test Customer, we have Consultation noted.');
});

it('adds a staff note after the body under its heading', function () {
    $rendered = app(TemplateRenderer::class)->render('booking.received', ['customer_name' => 'Test Customer', 'reference' => 'BK-2612-0001'], 'Bring your card.');

    expect($rendered->text)->toContain("A note for you:\nBring your card.")
        ->and(strpos($rendered->text, 'Bring your card.'))->toBeGreaterThan(strpos($rendered->text, 'Hi Test Customer'))
        ->and($rendered->html)->toContain('A note for you:')
        ->toContain('Bring your card.');
});
