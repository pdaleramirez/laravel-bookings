<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Models\CalendarConnection;

/*
 * The Google callback is reached by Google's redirect: a top-level browser GET from accounts.google.com, with the
 * session cookie but none of the app's Referer or Origin. It signs in by the session (`bookings.routes.google_callback`,
 * the `web` group by default), and a browser that can't connect is sent back with a code, never a 401 or 403 page.
 */

beforeEach(function () {
    config(['bookings.google.client_id' => 'test-client-id', 'bookings.google.client_secret' => 'test-client-secret']);
    Http::preventStrayRequests();
    $this->actingAs(staff());

    $url = $this->postJson('/api/v1/admin/integrations/google/connect')->assertOk()->json('data.redirect_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $this->callbackState = $query['state'];
});

it('runs the callback in the web group, apart from the admin API\'s middleware', function () {
    $route = Route::getRoutes()->getByName('api.v1.admin.integrations.google.callback');

    expect(config('bookings.routes.google_callback.middleware'))->toBe(['web'])
        ->and($route->uri())->toBe('api/v1/admin/integrations/google/callback')
        ->and($route->gatherMiddleware())->toContain('web')
        ->and($route->gatherMiddleware())->not->toContain('api')
        ->and($route->gatherMiddleware())->not->toContain('auth');
});

it('sends a signed-out browser back with signed_out, calling nothing and storing nothing', function () {
    Auth::logout();

    $this->withHeader('Referer', 'https://accounts.google.com/')
        ->get("/api/v1/admin/integrations/google/callback?state={$this->callbackState}&code=test-code")
        ->assertRedirect('/?google=error&code=signed_out');

    expect(Bookings::model('calendar_connection')::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('sends a user who lost the integrations ability back with forbidden, storing nothing', function () {
    Gate::before(fn ($user, string $ability) => $ability === Bookings::ability('integrations') ? false : null);

    $this->get("/api/v1/admin/integrations/google/callback?state={$this->callbackState}&code=test-code")
        ->assertRedirect('/?google=error&code=forbidden');

    expect(CalendarConnection::query()->count())->toBe(0);
    Http::assertNothingSent();
});
