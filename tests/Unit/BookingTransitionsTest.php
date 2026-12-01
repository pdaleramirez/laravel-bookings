<?php

declare(strict_types=1);

use Pdaleramirez\LaravelBookings\Support\BookingTransitions;

/* The status rules: pending → confirmed | declined; confirmed → confirmed (reschedule) | cancelled. */

it('allows the four transitions that exist', function (string $action, string $from, string $to) {
    expect(BookingTransitions::next($action, $from))->toBe($to);
})->with([
    ['accept', 'pending', 'confirmed'],
    ['decline', 'pending', 'declined'],
    ['reschedule', 'confirmed', 'confirmed'],
    ['cancel', 'confirmed', 'cancelled'],
]);

it('refuses every other action and status pair', function (string $action, string $from) {
    expect(fn () => BookingTransitions::next($action, $from))->toThrow(InvalidArgumentException::class);
})->with([
    ['accept', 'confirmed'], ['accept', 'declined'], ['accept', 'cancelled'],
    ['decline', 'confirmed'], ['decline', 'declined'], ['decline', 'cancelled'],
    ['reschedule', 'pending'], ['reschedule', 'declined'], ['reschedule', 'cancelled'],
    ['cancel', 'pending'], ['cancel', 'declined'], ['cancel', 'cancelled'],
]);

it('refuses an unknown action', function () {
    expect(fn () => BookingTransitions::next('archive', 'pending'))->toThrow(InvalidArgumentException::class);
});

it('lists the actions each status allows', function (string $status, array $actions) {
    expect(BookingTransitions::actions($status))->toBe($actions);
})->with([
    ['pending', ['accept', 'decline']],
    ['confirmed', ['reschedule', 'cancel']],
    ['declined', []],
    ['cancelled', []],
]);

it('answers whether an action is allowed', function () {
    expect(BookingTransitions::allows('accept', 'pending'))->toBeTrue()
        ->and(BookingTransitions::allows('accept', 'confirmed'))->toBeFalse();
});
