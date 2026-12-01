# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added
- Public booking request endpoint: JSON only, 8 KB limit, idempotency keys, a honeypot, Cloudflare
  Turnstile and per-visitor and per-owner rate limits.
- Booking references `{PREFIX}-{YYMM}-{NNNN}`, numbered per owner and month in the location's time zone.
- Status rules (pending, confirmed, declined, cancelled) and the admin API: list with counts, detail,
  day view, summary, email templates and the Google Calendar status.
- Staff decisions save: accept (with a chosen or new customer, and overlapping bookings as clashes),
  decline, reschedule and cancel, each under a row lock, with a history row, an audit entry and the
  customer's email after commit; delete soft-deletes. The list filters by request and slot days and
  orders each status tab; the export writes real rows, guarded against spreadsheet formulas.
- Calendar invites (RFC 5545) on the confirmed and rescheduled emails (`METHOD:REQUEST`) and the
  cancelled email (`METHOD:CANCEL`), one UID per booking with a rising sequence; resending a booking's
  latest email when it failed.
- Google Calendar: each owner connects its own account (scopes `calendar.app.created`, `openid`,
  `email`; the refresh token encrypted), the app creates or reuses its calendar, and confirmed bookings
  sync one way (insert, patch, delete) on the bookings queue, with retry, failure codes and
  `needs_reconnect` when Google revokes the grant.
- Email templates: saving per owner (placeholders checked against what each email offers), reset to the
  default wording, and a test send to oneself (sample values, 5 a minute). The summary's `today` items
  carry their location's time zone.
- `CustomerResolver` contract: customer candidates by email or phone, and new customers numbered per
  owner.
- Contracts for owners (tenancy), locations, services, settings, audit, rich text and user display,
  with single-site defaults.
