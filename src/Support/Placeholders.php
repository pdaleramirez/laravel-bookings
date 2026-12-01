<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

/**
 * Email placeholders such as {customer_name}. A host may give them its own names
 * (`bookings.templates.placeholder_aliases`, alias => package name): staff see the aliases, and a
 * template may use either name.
 */
final class Placeholders
{
    /** @return array<string, string> alias => package name */
    public static function aliases(): array
    {
        return array_filter((array) config('bookings.templates.placeholder_aliases', []), 'is_string');
    }

    /** The name staff see for a package placeholder: the host's alias when it has one. */
    public static function shown(string $name): string
    {
        return array_search($name, self::aliases(), true) ?: $name;
    }

    /** $text with each {package name} written as the host's {alias}. */
    public static function toShown(string $text): string
    {
        $map = [];

        foreach (self::aliases() as $alias => $name) {
            $map['{'.$name.'}'] = '{'.$alias.'}';
        }

        return strtr($text, $map);
    }

    /**
     * Fills {name} and {alias} placeholders from $values (keyed by package name). Unknown placeholders
     * stay as they are.
     *
     * @param  array<string, string>  $values
     */
    public static function fill(string $text, array $values): string
    {
        $map = [];

        foreach ($values as $name => $value) {
            $map['{'.$name.'}'] = $value;
        }

        foreach (self::aliases() as $alias => $name) {
            if (array_key_exists($name, $values)) {
                $map['{'.$alias.'}'] = $values[$name];
            }
        }

        return strtr($text, $map);
    }
}
