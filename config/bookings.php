<?php

declare(strict_types=1);
use Pdaleramirez\LaravelBookings\Models\Booking;
use Pdaleramirez\LaravelBookings\Models\BookingEvent;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\BookingType;
use Pdaleramirez\LaravelBookings\Models\CalendarConnection;
use Pdaleramirez\LaravelBookings\Models\Customer;
use Pdaleramirez\LaravelBookings\Models\EmailTemplate;
use Pdaleramirez\LaravelBookings\Models\Message;

/*
 * Booking requests. A single-site app works with these defaults; a host with several owners
 * (tenants), its own locations, services, settings or permissions rebinds the contracts in
 * Pdaleramirez\LaravelBookings\Contracts and maps its tables and columns here.
 */
return [

    /*
     * Table names. A host that keeps its own migrations points these at its tables.
     */
    'tables' => [
        'booking_requests' => 'booking_requests',
        'customers' => 'booking_customers',
        'bookings' => 'bookings',
        'booking_types' => 'booking_types',
        'booking_events' => 'booking_events',
        'messages' => 'booking_messages',
        'email_templates' => 'booking_email_templates',
        'calendar_connections' => 'booking_calendar_connections',
    ],

    /*
     * Column names that differ between hosts. `owner` holds the owner (tenant) of every row: 0 in a
     * single-site app ('' for string keys), never null, so the unique indexes that include it are enforced.
     */
    'columns' => [
        'owner' => 'owner_id',
        // 'integer' or 'string' (UUIDs and other string keys); no owner is stored as 0 or ''.
        'owner_type' => 'integer',
        'location' => 'location_id',
        'customer' => 'customer_id',
        'booking' => 'booking_id',
        'booking_type' => 'booking_type_id',
        'customer_no' => 'customer_no',
        'note' => 'note_to_customer',
    ],

    /*
     * Filter every query by the current owner (OwnerContext). Turn it off when the host's models
     * scope themselves.
     */
    'scope_by_owner' => true,

    /*
     * The models. A host may extend them (for example to add its own scopes) and point these keys
     * at the subclasses.
     */
    'models' => [
        'booking_request' => BookingRequest::class,
        'customer' => Customer::class,
        'booking' => Booking::class,
        'booking_type' => BookingType::class,
        'booking_event' => BookingEvent::class,
        'message' => Message::class,
        'email_template' => EmailTemplate::class,
        'calendar_connection' => CalendarConnection::class,
        // null: the `auth.providers.users.model`.
        'user' => null,
    ],

    'migrations' => [
        // Run the package's migrations. Turn off when the host keeps its own tables.
        'load' => true,
    ],

    'routes' => [
        'enabled' => true,
        'public' => [
            'prefix' => 'api/v1',
            'middleware' => ['api'],
            'without_middleware' => [],
            'name' => 'api.v1.public.',
        ],
        'admin' => [
            'prefix' => 'api/v1/admin',
            'middleware' => ['api', 'auth'],
            'without_middleware' => [],
            'name' => 'api.v1.admin.',
        ],
        // Google's sign-in sends the browser back here: a top-level GET from accounts.google.com, with the
        // session cookie but not the app's Referer or Origin, so an API guard's "stateful SPA" check would
        // ignore the session. It signs in by the session itself (the `web` group) and keeps the admin's prefix
        // and name. A guest or a user without `integrations` is sent back with `?google=error&code=signed_out`
        // or `forbidden`; add the host's own session middleware (tenant, membership) here.
        'google_callback' => [
            'middleware' => ['web'],
            'without_middleware' => [],
        ],
    ],

    'authorization' => [
        // true: any signed-in user has every ability below. Leave false when the host has its own
        // permissions; then define these abilities in the host's gate.
        'define_abilities' => false,
        'abilities' => [
            'view' => 'bookings.view',
            'act' => 'bookings.act',
            'delete' => 'bookings.delete',
            'settings_view' => 'settings.view',
            'settings_edit' => 'settings.edit',
            'integrations' => 'integrations.manage',
        ],
    ],

    /*
     * The single-site location (the default Locations contract). null: no location, so the public
     * endpoint answers 503. `hours` is a list of {day: mon…sun, open: "09:00", close: "17:00", closed}.
     */
    'location' => [
        'id' => 1,
        'name' => env('APP_NAME', 'Bookings'),
        'timezone' => null,
        'address' => null,
        'phone' => null,
        'email' => null,
        'hours' => [],
    ],

    /*
     * The time zone for dates when no location is known (and for a location without one). null: the
     * app's `app.timezone`.
     */
    'fallback_timezone' => null,

    /*
     * Services a visitor may pick (the default ServiceCatalog): a list of
     * {id, name, duration_minutes}. "consultation" is always offered.
     */
    'services' => [],

    'customers' => [
        'number_prefix' => 'CUS',
        // Reads a national number starting with 0 as this country's (e.g. '44'), for matching by phone.
        // null: only numbers written with + (or 00) are matched.
        'phone_country_code' => null,
    ],

    /*
     * The settings the package reads (the default Settings contract).
     */
    'defaults' => [
        'booking.time_options' => ['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00'],
        'booking.consultation_label' => 'Consultation',
        'booking.consent_text' => 'I agree that my contact details and booking preferences are stored and that I may be contacted about this request.',
        'booking.max_days_ahead' => 180,
        'booking.default_duration_min' => 60,
        'booking.notification_emails' => [],
        'booking.reply_to' => [],
        'booking.sender_name' => null,
        'booking.reference_prefix' => 'BK',
        'booking.attach_ics' => true,
        'integrations.turnstile_site_key' => env('BOOKINGS_TURNSTILE_SITE_KEY'),
        'integrations.turnstile_secret_key' => env('BOOKINGS_TURNSTILE_SECRET_KEY'),
    ],

    /*
     * Changes to the customer emails' default wording, per key: {label, subject, paragraphs}.
     */
    'templates' => [
        'defaults' => [],
        // Your own names for placeholders, alias => package name, e.g. 'guest_name' => 'customer_name'.
        // Staff see the aliases; a template may use either name.
        'placeholder_aliases' => [],
        // The made-up values a test email uses.
        'sample' => ['customer_name' => 'Test Customer', 'service' => 'Test service', 'reference' => 'BK-0000-0000'],
    ],

    /*
     * The export's header row, in column order.
     */
    'export' => [
        'headings' => ['reference', 'status', 'requested_at', 'name', 'email', 'phone', 'service', 'preferred_date', 'preferred_time', 'slot_start', 'length_min', 'decided_by', 'google_sync_status'],
    ],

    /*
     * Where booking emails are queued (null: the default connection).
     */
    'queue' => [
        'connection' => null,
        'name' => 'bookings',
    ],

    'mail' => [
        // The link in the location's notification; {id} is the request's id. A path is made absolute on
        // `admin_base_url`, never on the Host the request came in with (the AdminUrls contract).
        'admin_url' => '/admin/bookings/{id}',
        // null: the app's `app.url`.
        'admin_base_url' => null,
        // The template key the location's notification is recorded under in `messages`.
        'notification_key' => 'booking.notification',
    ],

    'ics' => [
        // The invite's file name on the confirmed, rescheduled and cancelled emails.
        'filename' => 'booking.ics',
        'product_id' => '-//Laravel Bookings//EN',
    ],

    'limits' => [
        'stored_per_ip' => 5,
        'attempts_per_ip' => 30,
        'stored_per_owner' => 200,
    ],

    'google' => [
        // The OAuth client, from env only. Each owner connects its own Google account.
        'client_id' => env('BOOKINGS_GOOGLE_CLIENT_ID'),
        'client_secret' => env('BOOKINGS_GOOGLE_CLIENT_SECRET'),
        // The calendar the app creates in that account; :name from the CalendarNames contract (the location's
        // name by default). " ({env})" is added outside production.
        'calendar_name' => ':name Bookings',
        // Where the browser goes after connecting Google Calendar (with ?google=connected or ?google=error).
        'return_url' => '/',
    ],

    'turnstile' => [
        'siteverify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'timeout' => 3,
    ],

];
