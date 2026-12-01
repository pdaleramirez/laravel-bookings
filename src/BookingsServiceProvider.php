<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Pdaleramirez\LaravelBookings\Contracts\AdminUrls;
use Pdaleramirez\LaravelBookings\Contracts\AuditTrail;
use Pdaleramirez\LaravelBookings\Contracts\CalendarNames;
use Pdaleramirez\LaravelBookings\Contracts\CustomerResolver;
use Pdaleramirez\LaravelBookings\Contracts\Locations;
use Pdaleramirez\LaravelBookings\Contracts\OwnerContext;
use Pdaleramirez\LaravelBookings\Contracts\RichText;
use Pdaleramirez\LaravelBookings\Contracts\SenderIdentity;
use Pdaleramirez\LaravelBookings\Contracts\ServiceCatalog;
use Pdaleramirez\LaravelBookings\Contracts\Settings;
use Pdaleramirez\LaravelBookings\Contracts\UserPresenter;
use Pdaleramirez\LaravelBookings\Defaults\ConfigAdminUrls;
use Pdaleramirez\LaravelBookings\Defaults\ConfigLocations;
use Pdaleramirez\LaravelBookings\Defaults\ConfigServiceCatalog;
use Pdaleramirez\LaravelBookings\Defaults\ConfigSettings;
use Pdaleramirez\LaravelBookings\Defaults\LocationCalendarNames;
use Pdaleramirez\LaravelBookings\Defaults\ModelCustomerResolver;
use Pdaleramirez\LaravelBookings\Defaults\NamePresenter;
use Pdaleramirez\LaravelBookings\Defaults\NullAuditTrail;
use Pdaleramirez\LaravelBookings\Defaults\SettingsSenderIdentity;
use Pdaleramirez\LaravelBookings\Defaults\SingleOwner;
use Pdaleramirez\LaravelBookings\Defaults\TiptapRichText;
use Pdaleramirez\LaravelBookings\Support\ServiceLookup;

/**
 * Binds the single-site defaults (a host's own bindings win), and loads the config, translations,
 * migrations and routes.
 */
final class BookingsServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    private const DEFAULTS = [
        OwnerContext::class => SingleOwner::class,
        Locations::class => ConfigLocations::class,
        ServiceCatalog::class => ConfigServiceCatalog::class,
        Settings::class => ConfigSettings::class,
        AuditTrail::class => NullAuditTrail::class,
        RichText::class => TiptapRichText::class,
        UserPresenter::class => NamePresenter::class,
        SenderIdentity::class => SettingsSenderIdentity::class,
        AdminUrls::class => ConfigAdminUrls::class,
        CustomerResolver::class => ModelCustomerResolver::class,
        CalendarNames::class => LocationCalendarNames::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/bookings.php', 'bookings');

        foreach (self::DEFAULTS as $contract => $default) {
            $this->app->singletonIf($contract, $default);
        }

        $this->app->scoped(ServiceLookup::class);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'bookings');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'bookings');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/bookings.php' => config_path('bookings.php')], 'bookings-config');
            $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'bookings-migrations');
            $this->publishes([__DIR__.'/../resources/lang' => $this->app->langPath('vendor/bookings')], 'bookings-lang');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/bookings')], 'bookings-views');
        }

        if (config('bookings.migrations.load', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if (config('bookings.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/bookings.php');
        }

        if (config('bookings.authorization.define_abilities', false)) {
            foreach ((array) config('bookings.authorization.abilities', []) as $ability) {
                Gate::define($ability, fn ($user) => $user !== null);
            }
        }
    }
}
