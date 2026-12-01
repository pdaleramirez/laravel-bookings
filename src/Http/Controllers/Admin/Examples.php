<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Http\Controllers\Admin;

/** Example replies for the Scribe annotations of the bookings admin routes (synthetic data). */
final class Examples
{
    public const ITEM_FIELDS = <<<'JSON'
        "id": "01jeb2c3d4e5f6g7h8j9k0m1n2", "reference": "BK-2612-0042", "status": "confirmed",
        "name": "Test Customer", "email": "customer@example.test", "phone": "+1 555 000 0000",
        "service": {"id": null, "name": "Consultation"},
        "preferred_date": "2026-12-08", "preferred_time": "14:00", "requested_at": "2026-12-01T02:15:00Z",
        "slot": {"starts_at": "2026-12-08T06:00:00Z", "ends_at": "2026-12-08T07:00:00Z", "length_min": 60},
        "google_sync_status": "ok", "email_status": "sent", "timezone": "UTC"
        JSON;

    public const DETAIL_FIELDS = <<<'JSON'
        "consent": {"text": "I agree that my contact details and booking preferences are stored and that I may be contacted about this request.", "at": "2026-12-01T02:15:00Z"},
        "spam_check": "passed", "location": {"id": 1, "name": "Test Location"},
        "customer": {"id": "01jeb2c3d4e5f6g7h8j9k0m1p3", "customer_no": "CUS-000001", "name": "Test Customer"},
        "customer_candidates": [],
        "suggested": {"date": "2026-12-08", "time": "14:00", "length_min": 60},
        "decline_reason": null, "cancel_reason": null,
        "history": [
          {"id": 2, "action": "confirmed", "from_status": "pending", "to_status": "confirmed", "old_starts_at": null,
           "new_starts_at": "2026-12-08T06:00:00Z", "note_to_customer": null, "email_status": "sent", "emailed_at": "2026-12-01T03:00:05Z",
           "user": {"id": "01jdz8m4q7b2c3d4e5f6g7h8j9", "name": "Test Staff"}, "created_at": "2026-12-01T03:00:00Z"},
          {"id": 1, "action": "requested", "from_status": null, "to_status": "pending", "old_starts_at": null,
           "new_starts_at": null, "note_to_customer": null, "email_status": "sent", "emailed_at": "2026-12-01T02:15:04Z",
           "user": null, "created_at": "2026-12-01T02:15:00Z"}
        ],
        "same_day": [],
        "can": {"accept": false, "decline": false, "reschedule": true, "cancel": true, "delete": false, "retry_calendar": false, "retry_email": false}
        JSON;

    public const BOOKING = '{"data": {'.self::ITEM_FIELDS.', '.self::DETAIL_FIELDS.'}}';

    public const BOOKING_WITH_CLASHES = '{"data": {'.self::ITEM_FIELDS.', '.self::DETAIL_FIELDS.'}, "clashes": [{"id": "01jeb2c3d4e5f6g7h8j9k0m1q4", "reference": "BK-2612-0040", "name": "Test Customer Two", "starts_at": "2026-12-08T06:30:00Z", "ends_at": "2026-12-08T07:30:00Z"}]}';

    public const PAGINATION = <<<'JSON'
        "links": {"first": "https://example.test/api/v1/admin/bookings?page=1", "last": "https://example.test/api/v1/admin/bookings?page=1", "prev": null, "next": null},
        "meta": {"current_page": 1, "from": 1, "last_page": 1, "path": "https://example.test/api/v1/admin/bookings", "per_page": 25, "to": 1, "total": 1,
          "links": [{"url": null, "label": "&laquo; Previous", "active": false}],
          "counts": {"pending": 3, "confirmed": 1, "declined": 0, "cancelled": 2}}
        JSON;

    public const BOOKING_LIST = '{"data": [{'.self::ITEM_FIELDS.'}], '.self::PAGINATION.'}';

    public const DAY = '{"data": [{"id": "01jeb2c3d4e5f6g7h8j9k0m1q4", "reference": "BK-2612-0040", "name": "Test Customer Two", "starts_at": "2026-12-08T06:30:00Z", "ends_at": "2026-12-08T07:30:00Z"}], "timezone": "UTC"}';

    public const SUMMARY = '{"data": {"pending_count": 3, "oldest_pending_at": "2026-11-30T23:40:00Z", "today": [{"id": "01jeb2c3d4e5f6g7h8j9k0m1q4", "reference": "BK-2612-0040", "name": "Test Customer Two", "service": "Cleaning", "starts_at": "2026-12-01T01:30:00Z", "ends_at": "2026-12-01T02:30:00Z", "timezone": "Australia/Perth"}], "calendar": {"status": "connected", "failed_count": 0}, "email": {"failed_count_7d": 1}, "spam_check": "on"}}';

    public const INVALID_TRANSITION = '{"message": "This booking is already confirmed.", "code": "invalid_transition", "status": "confirmed"}';

    public const NOTHING_TO_RETRY = '{"message": "There is nothing to retry.", "code": "nothing_to_retry"}';

    public const QUEUED = '{"message": "Queued. It runs in a moment.", "code": "queued"}';

    public const NOT_IMPLEMENTED = '{"message": "Not implemented yet", "code": "not_implemented"}';

    public const NOT_FOUND = '{"message": "Not found.", "code": "not_found"}';

    public const UNAUTHENTICATED = '{"message": "Unauthenticated.", "code": "unauthenticated"}';

    public const FORBIDDEN = '{"message": "This action is unauthorized.", "code": "forbidden"}';
}
