<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Support\BookingIntake;
use Pdaleramirez\LaravelBookings\Support\IntakeLimits;

/* Turnstile, the rate limits, reservations and the idempotency lock. Cloudflare is faked. */

const SITEVERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

function turnstileOn(): void
{
    bookingSetting('integrations.turnstile_site_key', '1x00000000000000000000AA');
    bookingSetting('integrations.turnstile_secret_key', 'test-turnstile-secret');
}

function from(object $test, string $ip, array $body = []): TestResponse
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/v1/bookings', requestBody(['turnstile_token' => 'test-token', ...$body]));
}

function spamCheckOf(string $id): string
{
    return BookingRequest::query()->where('ulid', $id)->value('spam_check');
}

// Turnstile

it('passes a request Cloudflare confirms, sending it the secret, token and visitor IP', function () {
    turnstileOn();
    Http::fake([SITEVERIFY => Http::response(['success' => true, 'hostname' => 'localhost', 'action' => 'booking'])]);

    $id = from($this, '203.0.113.9')->assertCreated()->json('data.id');

    expect(spamCheckOf($id))->toBe('passed');
    Http::assertSent(fn (HttpRequest $request) => $request->url() === SITEVERIFY
        && $request['secret'] === 'test-turnstile-secret'
        && $request['response'] === 'test-token'
        && $request['remoteip'] === '203.0.113.9');
});

it('refuses a request Cloudflare doesn\'t confirm', function (array $reply) {
    turnstileOn();
    Http::fake([SITEVERIFY => Http::response($reply)]);

    from($this, '203.0.113.10')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'turnstile_failed')
        ->assertJsonPath('message', 'We couldn\'t confirm you\'re not a robot. Please try again.');

    expect(BookingRequest::query()->count())->toBe(0);
})->with([
    'not a success' => [['success' => false, 'error-codes' => ['invalid-input-response']]],
    'another host' => [['success' => true, 'hostname' => 'other.test', 'action' => 'booking']],
    'another action' => [['success' => true, 'hostname' => 'localhost', 'action' => 'login']],
]);

it('refuses a request without a token once Turnstile is set up, without calling Cloudflare', function () {
    turnstileOn();
    Http::fake();

    from($this, '203.0.113.11', ['turnstile_token' => null])->assertUnprocessable()->assertJsonPath('code', 'turnstile_failed');

    Http::assertNothingSent();
});

it('accepts and flags a request when Cloudflare can\'t answer, logging the owner context', function (Closure $reply) {
    turnstileOn();
    Http::fake([SITEVERIFY => $reply]);
    Log::spy();

    $id = from($this, '203.0.113.12')->assertCreated()->json('data.id');

    expect(spamCheckOf($id))->toBe('unverified');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_starts_with($message, 'Turnstile'));
})->with([
    'unreachable' => [fn () => fn () => throw new ConnectionException('Connection timed out')],
    'a server error' => [fn () => fn () => Http::response('Bad gateway', 502)],
]);

it('skips Turnstile when no keys are set', function () {
    Http::fake();

    $id = from($this, '203.0.113.13', ['turnstile_token' => null])->assertCreated()->json('data.id');

    expect(spamCheckOf($id))->toBe('off');
    Http::assertNothingSent();
});

it('uses the configured siteverify URL', function () {
    turnstileOn();
    config(['bookings.turnstile.siteverify_url' => 'https://verify.example.test/check']);
    Http::fake(['https://verify.example.test/check' => Http::response(['success' => true, 'hostname' => 'localhost', 'action' => 'booking'])]);

    from($this, '203.0.113.14')->assertCreated();

    Http::assertSentCount(1);
});

it('answers a double submit that lost the race with the stored request, not turnstile_failed', function () {
    turnstileOn();
    $body = requestBody(['turnstile_token' => 'test-token']);
    $winner = null;

    Http::fake(function () use ($body, &$winner) {
        $winner = BookingRequest::factory()->create(['idempotency_key' => $body['idempotency_key']]);

        return Http::response(['success' => false, 'error-codes' => ['timeout-or-duplicate']]);
    });

    $this->postJson('/api/v1/bookings', $body)
        ->assertCreated()
        ->assertJsonPath('data.id', $winner->ulid)
        ->assertJsonPath('data.reference', $winner->reference);
});

// Limits

it('refuses the sixth stored request from one IP in an hour, and allows it an hour later', function () {
    foreach (range(1, 5) as $n) {
        from($this, '203.0.113.20')->assertCreated();
    }

    $refused = from($this, '203.0.113.20')->assertStatus(429)
        ->assertJsonPath('code', 'rate_limited')
        ->assertJsonPath('message', 'Too many requests. Please try again later.');

    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(3600)
        ->and($refused->json('retry_after'))->toBe((int) $refused->headers->get('Retry-After'))
        ->and(BookingRequest::query()->count())->toBe(5);

    from($this, '203.0.113.21')->assertCreated();

    $this->travel(61)->minutes();
    from($this, '203.0.113.20')->assertCreated();
});

it('refuses the thirty-first attempt from one IP in an hour, counting invalid ones', function () {
    foreach (range(1, IntakeLimits::ATTEMPTS_PER_IP) as $n) {
        from($this, '203.0.113.30', ['email' => 'not-an-email'])->assertUnprocessable();
    }

    from($this, '203.0.113.30')->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    from($this, '203.0.113.31')->assertCreated();
});

it('refuses a stored request over the owner\'s daily limit, and allows it the next day', function () {
    config(['bookings.limits.stored_per_owner' => 3]);

    foreach (range(1, 3) as $n) {
        from($this, "198.51.100.{$n}")->assertCreated();
    }

    from($this, '192.0.2.200')->assertStatus(429)->assertJsonPath('code', 'rate_limited');

    $this->travel(1)->days();
    from($this, '192.0.2.200')->assertCreated();
});

it('reads the per-IP limits from config', function () {
    config(['bookings.limits.stored_per_ip' => 2]);

    from($this, '203.0.113.25')->assertCreated();
    from($this, '203.0.113.25')->assertCreated();
    from($this, '203.0.113.25')->assertStatus(429);
});

it('doesn\'t count replays or honeypot hits against the visitor', function () {
    $body = requestBody();

    foreach (range(1, 6) as $n) {
        from($this, '203.0.113.40', $body)->assertCreated();
    }

    foreach (range(1, 6) as $n) {
        from($this, '203.0.113.40', ['company' => 'Acme'])->assertCreated();
    }

    foreach (range(2, 5) as $n) {
        from($this, '203.0.113.40')->assertCreated();
    }

    expect(BookingRequest::query()->count())->toBe(5);
});

it('gives the reservation back when storing fails in a way nobody planned for', function () {
    $failures = 6;
    BookingRequest::creating(function () use (&$failures) {
        if ($failures-- > 0) {
            throw new RuntimeException('A bug inside the transaction');
        }
    });

    foreach (range(1, 6) as $n) {
        from($this, '203.0.113.60')->assertStatus(500);
    }

    foreach (range(1, 5) as $n) {
        from($this, '203.0.113.60')->assertCreated();
    }

    expect(BookingRequest::query()->count())->toBe(5);
});

it('never drops a counter below zero when a reservation is given back after its window', function () {
    $hash = IntakeLimits::ipHash('203.0.113.61');

    expect(IntakeLimits::reserveStored($hash))->toBeNull();

    $this->travel(61)->minutes();
    IntakeLimits::releaseStored($hash);

    foreach (range(1, IntakeLimits::STORED_PER_IP) as $n) {
        expect(IntakeLimits::reserveStored($hash))->toBeNull();
    }

    expect(IntakeLimits::reserveStored($hash))->toBeGreaterThan(0);
});

it('lets a double submit wait for its twin and answers with it, without Turnstile or a count', function () {
    turnstileOn();
    Http::fake();
    $body = requestBody(['turnstile_token' => 'test-token']);
    $twin = BookingIntake::lock($body['idempotency_key']);
    expect($twin->get())->toBeTrue();
    $winner = null;

    foreach (range(1, IntakeLimits::ATTEMPTS_PER_IP - 1) as $n) {
        from($this, '203.0.113.62', ['email' => 'not-an-email'])->assertUnprocessable();
    }

    Sleep::fake();
    Sleep::whenFakingSleep(function () use ($twin, $body, &$winner) {
        if ($winner === null) {
            $winner = BookingRequest::factory()->create(['idempotency_key' => $body['idempotency_key']]);
            $twin->release();
        }
    });

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.62'])->postJson('/api/v1/bookings', $body)
        ->assertCreated()
        ->assertJsonPath('data.id', $winner->ulid);

    Http::assertNothingSent();
    expect(BookingRequest::query()->count())->toBe(1);

    // The replay gave its attempt back: this is the thirtieth, not the thirty-first.
    from($this, '203.0.113.62', ['email' => 'not-an-email'])->assertUnprocessable();
});

it('answers 503 when the twin never lets go, storing nothing', function () {
    $body = requestBody();
    expect(BookingIntake::lock($body['idempotency_key'])->get())->toBeTrue();
    Sleep::fake(syncWithCarbon: true);

    $this->postJson('/api/v1/bookings', $body)->assertStatus(503)->assertJsonPath('code', 'unavailable');

    expect(BookingRequest::query()->count())->toBe(0);
});
