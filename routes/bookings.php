<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Http\Controllers\Admin\BookingActionController;
use Pdaleramirez\LaravelBookings\Http\Controllers\Admin\BookingController;
use Pdaleramirez\LaravelBookings\Http\Controllers\Admin\EmailTemplateController;
use Pdaleramirez\LaravelBookings\Http\Controllers\Admin\GoogleCalendarController;
use Pdaleramirez\LaravelBookings\Http\Controllers\Public\BookingRequestController;
use Pdaleramirez\LaravelBookings\Http\Middleware\IntakeGuard;
use Pdaleramirez\LaravelBookings\Http\Middleware\PublicIntake;

/*
 * The package's routes, grouped and prefixed from `bookings.routes`. Route names avoid Laravel's
 * resource suffixes (.show, .destroy …) and controllers take ULIDs as strings, so API documentation
 * generators keep {booking} as a path parameter.
 */

$public = (array) config('bookings.routes.public');
$admin = (array) config('bookings.routes.admin');
$can = fn (string $ability) => 'can:'.Bookings::ability($ability);

// The website's booking form: a guest, no session or cookie.
Route::prefix($public['prefix'] ?? 'api/v1')
    ->middleware($public['middleware'] ?? ['api'])
    ->withoutMiddleware($public['without_middleware'] ?? [])
    ->name($public['name'] ?? 'api.v1.public.')
    ->group(function (): void {
        Route::post('bookings', [BookingRequestController::class, 'store'])
            ->middleware([PublicIntake::class, IntakeGuard::class])
            ->name('bookings.request');
    });

// Staff: `view` reads, `act` decides and retries, `delete` deletes.
Route::prefix($admin['prefix'] ?? 'api/v1/admin')
    ->middleware($admin['middleware'] ?? ['api', 'auth'])
    ->withoutMiddleware($admin['without_middleware'] ?? [])
    ->name($admin['name'] ?? 'api.v1.admin.')
    ->group(function () use ($can): void {
        Route::middleware($can('view'))->group(function (): void {
            Route::get('bookings', [BookingController::class, 'index'])->name('bookings.list');
            Route::get('bookings/export', [BookingController::class, 'export'])->name('bookings.export');
            Route::get('bookings/summary', [BookingController::class, 'summary'])->name('bookings.summary');
            Route::get('bookings/day', [BookingController::class, 'day'])->name('bookings.day');
            Route::get('bookings/{booking}', [BookingController::class, 'detail'])->name('bookings.detail');
        });

        Route::delete('bookings/{booking}', [BookingController::class, 'remove'])->middleware($can('delete'))->name('bookings.remove');

        Route::middleware($can('act'))->group(function (): void {
            Route::post('bookings/{booking}/accept', [BookingActionController::class, 'accept'])->name('bookings.accept');
            Route::post('bookings/{booking}/decline', [BookingActionController::class, 'decline'])->name('bookings.decline');
            Route::post('bookings/{booking}/reschedule', [BookingActionController::class, 'reschedule'])->name('bookings.reschedule');
            Route::post('bookings/{booking}/cancel', [BookingActionController::class, 'cancel'])->name('bookings.cancel');
            Route::post('bookings/{booking}/calendar-sync', [BookingActionController::class, 'calendarSync'])->name('bookings.calendar-sync');
            Route::post('bookings/{booking}/events/{event}/resend-email', [BookingActionController::class, 'resendEmail'])->whereNumber('event')->name('bookings.resend-email');
        });

        // Customer emails: `settings_view` reads, `settings_edit` writes. The key is in the body.
        Route::get('email-templates', [EmailTemplateController::class, 'index'])->middleware($can('settings_view'))->name('email-templates.list');
        Route::middleware($can('settings_edit'))->group(function (): void {
            Route::put('email-templates', [EmailTemplateController::class, 'update'])->name('email-templates.save');
            Route::post('email-templates/reset', [EmailTemplateController::class, 'reset'])->name('email-templates.reset');
            Route::post('email-templates/test', [EmailTemplateController::class, 'test'])->name('email-templates.test');
        });

        // Google Calendar: the status for `settings_view` or `integrations`, the connection for `integrations`.
        // The status: `settings_view` or `integrations` (checked in the controller).
        Route::get('integrations/google', [GoogleCalendarController::class, 'status'])->name('integrations.google.status');
        Route::middleware($can('integrations'))->group(function (): void {
            Route::post('integrations/google/connect', [GoogleCalendarController::class, 'connect'])->name('integrations.google.connect');
            Route::delete('integrations/google', [GoogleCalendarController::class, 'disconnect'])->name('integrations.google.disconnect');
        });
    });

// Google's redirect back after sign-in: signed in by the session (`bookings.routes.google_callback`), under the
// admin's prefix and name. The controller checks the user and `integrations` and redirects either way.
$callback = (array) config('bookings.routes.google_callback');

Route::prefix($admin['prefix'] ?? 'api/v1/admin')
    ->middleware($callback['middleware'] ?? ['web'])
    ->withoutMiddleware($callback['without_middleware'] ?? [])
    ->name($admin['name'] ?? 'api.v1.admin.')
    ->group(function (): void {
        Route::get('integrations/google/callback', [GoogleCalendarController::class, 'callback'])->name('integrations.google.callback');
    });
