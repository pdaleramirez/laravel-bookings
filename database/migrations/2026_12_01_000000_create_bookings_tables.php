<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Support\BookingReferences;

/*
 * The package's tables, named from config. Every table has the owner column: never null, 0 (or '' for
 * string owner keys) in a single-site app, so the unique indexes that include it hold in every mode. No foreign keys to the
 * host's tables (users, locations, services): a host adds those in its own migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        $owner = Bookings::column('owner');
        $location = Bookings::column('location');
        $customer = Bookings::column('customer');
        $booking = Bookings::column('booking');

        Schema::create(Bookings::table('customers'), function (Blueprint $table) use ($owner) {
            $table->id();
            $this->owner($table);
            $table->char('ulid', 26)->unique();
            $table->string(Bookings::column('customer_no'), 16);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('first_name', 100);
            $table->string('last_name', 100)->default('');
            $table->string('email', 254)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('phone_e164', 20)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique([$owner, Bookings::column('customer_no')]);
            $table->index([$owner, 'email']);
            $table->index([$owner, 'phone_e164']);
        });

        Schema::create(Bookings::table('booking_types'), function (Blueprint $table) use ($owner) {
            $table->id();
            $this->owner($table);
            $table->string('name', 80);
            $table->string('color', 16)->nullable();
            $table->unsignedSmallInteger('default_duration_min')->default(60);
            $table->boolean('is_bookable_online')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index([$owner, 'sort_order']);
        });

        Schema::create(Bookings::table('bookings'), function (Blueprint $table) use ($owner, $location, $customer) {
            $table->id();
            $this->owner($table);
            $table->char('ulid', 26)->unique();
            $table->unsignedBigInteger($location);
            $table->unsignedBigInteger($customer);
            $table->unsignedBigInteger(Bookings::column('booking_type'))->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status', 16);
            $table->string('source', 16);
            $table->string('title')->nullable();
            $table->text('notes')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('arrived_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('google_event_id', 1024)->nullable();
            $table->string('google_sync_status', 16)->default('off');
            $table->string('google_sync_error', 32)->nullable();
            $table->dateTime('google_synced_at')->nullable();
            $table->string('ics_uid');
            $table->unsignedInteger('ics_sequence')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique([$owner, 'ics_uid']);
            $table->index([$owner, $location, 'starts_at']);
            $table->index([$owner, $customer, 'starts_at']);
        });

        Schema::create(Bookings::table('booking_requests'), function (Blueprint $table) use ($owner, $location, $customer, $booking) {
            $table->id();
            $this->owner($table);
            $table->char('ulid', 26)->unique();
            $table->string('reference', BookingReferences::COLUMN_LENGTH);
            $table->unsignedBigInteger($location);
            $table->string('name', 100);
            $table->string('email', 254);
            $table->string('phone', 32)->nullable();
            $table->string('service_id', 64)->nullable();
            $table->string('service_name');
            $table->date('preferred_date')->nullable();
            $table->time('preferred_time');
            $table->text('message')->nullable();
            $table->string('channel', 16)->default('email');
            $table->string('status', 16)->default('pending');
            $table->text('consent_text');
            $table->dateTime('consented_at');
            $table->char('idempotency_key', 36);
            $table->string('spam_check', 16)->default('off');
            $table->string('decline_reason', 500)->nullable();
            $table->unsignedBigInteger($customer)->nullable();
            $table->unsignedBigInteger($booking)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique([$owner, 'reference']);
            $table->unique([$owner, 'idempotency_key']);
            $table->index([$owner, 'status', 'created_at']);
        });

        Schema::create(Bookings::table('booking_events'), function (Blueprint $table) use ($owner, $booking) {
            $table->id();
            $this->owner($table);
            $table->unsignedBigInteger('booking_request_id')->nullable();
            $table->unsignedBigInteger($booking)->nullable();
            $table->string('action', 16);
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->dateTime('old_starts_at')->nullable();
            $table->dateTime('new_starts_at')->nullable();
            $table->text(Bookings::column('note'))->nullable();
            $table->string('email_status', 16)->default('none');
            $table->dateTime('emailed_at')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index([$owner, 'booking_request_id']);
            $table->index([$owner, $booking]);
        });

        Schema::create(Bookings::table('messages'), function (Blueprint $table) use ($owner, $customer, $booking) {
            $table->id();
            $this->owner($table);
            $table->unsignedBigInteger($customer)->nullable();
            $table->unsignedBigInteger($booking)->nullable();
            $table->unsignedBigInteger('booking_request_id')->nullable();
            $table->string('channel', 16);
            $table->string('direction', 8);
            $table->string('to', 1000);
            $table->string('subject')->nullable();
            $table->text('body')->nullable();
            $table->string('template_key', 64)->nullable();
            $table->string('status', 16);
            $table->string('provider', 32)->nullable();
            $table->string('provider_message_id')->nullable();
            $table->string('error')->nullable();
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            $table->index([$owner, 'booking_request_id']);
            $table->index([$owner, 'status', 'created_at']);
        });

        Schema::create(Bookings::table('email_templates'), function (Blueprint $table) use ($owner) {
            $table->id();
            $this->owner($table);
            $table->string('key', 64);
            $table->string('subject', 200);
            $table->json('body');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique([$owner, 'key']);
        });

        Schema::create(Bookings::table('calendar_connections'), function (Blueprint $table) use ($owner) {
            $table->id();
            $this->owner($table);
            $table->string('provider', 16);
            $table->string('account_email', 254)->nullable();
            $table->string('calendar_id')->nullable();
            $table->string('calendar_name')->nullable();
            $table->text('refresh_token')->nullable();
            $table->string('status', 24)->default('disconnected');
            $table->unsignedBigInteger('connected_by')->nullable();
            $table->dateTime('connected_at')->nullable();
            $table->string('last_error', 64)->nullable();
            $table->timestamps();

            $table->unique([$owner, 'provider']);
        });
    }

    public function down(): void
    {
        foreach (['calendar_connections', 'email_templates', 'messages', 'booking_events', 'booking_requests', 'bookings', 'booking_types', 'customers'] as $key) {
            Schema::dropIfExists(Bookings::table($key));
        }
    }

    private function owner(Blueprint $table): void
    {
        $column = Bookings::ownerIsString()
            ? $table->string(Bookings::column('owner'), 64)
            : $table->unsignedBigInteger(Bookings::column('owner'));

        $column->default(Bookings::noOwner())->index();
    }
};
