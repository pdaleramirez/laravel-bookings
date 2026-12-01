# Laravel Bookings

Booking requests for Laravel 12: a public endpoint that takes requests from your website, and an admin
API for staff to accept, decline, reschedule or cancel them.

- **Public endpoint** `POST /api/v1/bookings`: JSON only (8 KB), idempotency keys (a double submit is
  stored once), a honeypot, optional [Cloudflare Turnstile](https://developers.cloudflare.com/turnstile/),
  and rate limits per visitor and per owner. Visitors' IP addresses are kept only as an HMAC hash.
- **References** such as `BK-2612-0001`, numbered per month in the location's time zone.
- **Status rules**: pending → confirmed or declined; confirmed → rescheduled or cancelled.
- **Admin API**: the list with counts per status, a booking's page with its history, the day view, a
  summary for dashboards, customer email templates and the Google Calendar status.
- **Single-site out of the box, multi-tenant through contracts**: bind your own owner (tenant),
  locations, services, settings, audit trail and permissions.

> Status: 0.x, under active development.

## Install

```bash
composer require pdaleramirez/laravel-bookings
php artisan migrate
```

The service provider is discovered automatically. Publish the config to change anything:

```bash
php artisan vendor:publish --tag=bookings-config
```

## Quick start (single site)

In `config/bookings.php`:

```php
'location' => [
    'name' => 'Main office',
    'timezone' => 'Europe/London',
    'hours' => [
        ['day' => 'mon', 'open' => '09:00', 'close' => '17:00', 'closed' => false],
        // …
    ],
],

'services' => [
    ['id' => 'fitting', 'name' => 'Fitting', 'duration_minutes' => 45],
],

'routes' => [
    // …
    'admin' => [
        'prefix' => 'api/v1/admin',
        // Sanctum (an SPA or tokens). For session auth use ['web', 'auth'] instead: the `api` group
        // starts no session, so `auth` with a session guard would never see a signed-in user.
        'middleware' => ['api', 'auth:sanctum'],
        'without_middleware' => [],
        'name' => 'api.v1.admin.',
    ],
    // Google's redirect back after sign-in comes from accounts.google.com with the session cookie but no
    // Referer or Origin from your app, so Sanctum's SPA check would ignore the session. The callback signs
    // in by the session (the `web` group by default); add your own session middleware here.
    'google_callback' => [
        'middleware' => ['web'],
        'without_middleware' => [],
    ],
],

'authorization' => [
    'define_abilities' => true, // any signed-in user may use the admin API
],
```

Then post a request:

```http
POST /api/v1/bookings
Content-Type: application/json

{
  "idempotency_key": "3f6c1f9e-2b7a-4c1e-9a55-0d6b8f1e2a10",
  "service_id": "fitting",
  "preferred_date": "2026-12-08",
  "preferred_time": "2:00 PM",
  "name": "Test Customer",
  "email": "customer@example.test",
  "consent": true
}
```

The answer is `201 {"data": {"id": "…", "reference": "BK-2612-0001", "status": "pending"}}`.

## Configuration

| Key | What it does |
|---|---|
| `tables.*`, `columns.*` | Table and column names, so the package can use tables you already have. `columns.owner_type` is `integer` (default) or `string` for UUID owner keys. |
| `scope_by_owner` | Filter every query by the current owner. Turn off when your models scope themselves. |
| `models.*` | The model classes; extend them and point these keys at your subclasses. |
| `migrations.load` | Run the package's migrations. Turn off when you keep your own tables. |
| `routes.*` | Prefixes, middleware, removed middleware and name prefixes of the public and admin routes; `enabled` to register them yourself. `routes.google_callback` is the Google callback's own middleware (default `['web']`): it is signed in by the session cookie, and redirects a guest or a user without the `integrations` ability back with `?google=error&code=signed_out` or `forbidden`. |
| `authorization.*` | The ability names the admin routes check, and whether the package defines them. |
| `location`, `services` | The single-site location and the services visitors may pick. |
| `defaults` | Settings: time options, consent text, reference prefix (at most 10 characters; up to 99,999,999 references a month), Turnstile keys, … |
| `templates.defaults` | Changes to the customer emails' default wording. |
| `templates.sample` | The made-up name, service and reference a test email uses. |
| `templates.placeholder_aliases` | Your own names for the email placeholders (`'guest_name' => 'customer_name'`): staff see yours, and templates may use either. |
| `customers.*` | The new customer number's prefix, and `phone_country_code` to read national numbers starting with 0 when matching customers by phone. |
| `ics.*` | The calendar invite's file name and `PRODID`. The `booking.attach_ics` setting turns invites off. |
| `export.headings` | The export's header row, in column order. |
| `fallback_timezone` | The time zone for dates when no location is known; `null` uses `app.timezone`. |
| `limits` | Stored requests per IP per hour (5), attempts per IP per hour (30), stored requests per owner per day (200). |
| `turnstile.*` | The siteverify URL and timeout. |
| `google.*` | The OAuth client (`client_id`, `client_secret`, from env only: `BOOKINGS_GOOGLE_CLIENT_ID`, `BOOKINGS_GOOGLE_CLIENT_SECRET`), the calendar's name (`:name Bookings`, `:name` from the `CalendarNames` contract), and where the browser goes after connecting. Each owner connects its own Google account; add every host's `/api/v1/admin/integrations/google/callback` to the client's redirect URIs. |

Messages come from translations: publish them with `--tag=bookings-lang` and edit
`lang/vendor/bookings/{locale}/messages.php`.

## Several owners (multi-tenant)

Bind your own implementations in a service provider:

| Contract | Default | Bind your own to… |
|---|---|---|
| `OwnerContext` | no owner (stored as 0, or `''` for string keys) | return the current tenant's key and its log context |
| `Locations` | `bookings.location` | read locations from your tables |
| `ServiceCatalog` | `bookings.services` | offer services from your catalog |
| `Settings` | `bookings.defaults` | read settings per tenant and location |
| `AuditTrail` | records nothing | write to your activity log |
| `RichText` | Tiptap allow-list | validate template bodies with your editor's rules |
| `UserPresenter` | `{id, name}` | show users the way your API does |
| `CustomerResolver` | the customer model, numbered `{customers.number_prefix}-000001` | match and create customers in your own table |
| `CalendarNames` | the location's name | name the Google calendar after your tenant |
| `AdminUrls` | `bookings.mail.admin_url` on `admin_base_url` or `app.url` | build staff links (and calendar UIDs) on each tenant's own host |

```php
$this->app->singleton(OwnerContext::class, TenantOwner::class);
```

Every table has an owner column (`columns.owner`, default `owner_id`). It is never null: a single-site
app stores 0 (or `''` with `columns.owner_type` = `string`), so the unique references, idempotency keys
and customer numbers are enforced in both modes. In string mode every owner key is stored and compared
as a string. The owner is filled by a `creating` model event, so `saveQuietly()` and `createQuietly()`
skip it: set the owner column yourself when you use them.

## Security notes

- **The public endpoint is live as soon as the package is installed**: the default location is set (from
  `APP_NAME`) and Turnstile is off until you set its keys. To keep it closed, set `location` to `null`
  (the endpoint then answers 503) or `routes.enabled` to `false` (no routes at all), and turn on
  Turnstile before you open it.
- Keep `define_abilities` off when you have your own permissions, and define the configured abilities in
  your gate. With it on, **any** signed-in user can use the admin API.
- Set Turnstile keys through environment variables (`BOOKINGS_TURNSTILE_SITE_KEY`,
  `BOOKINGS_TURNSTILE_SECRET_KEY`), never in committed config.
- The raw IP address is never stored or logged; audit entries for visitors' requests ask your trail
  not to record the client (`recordClient: false`).

## Testing

```bash
composer install
vendor/bin/pest
```

The suite runs on SQLite in memory.

## License

MIT. See [LICENSE](LICENSE).
