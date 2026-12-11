<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Ampache.org, 2001-2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 */

namespace Ampache\Config;

use Ampache\Module\System\AmpError;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Config Class
 *
 * used to store static arrays of
 * config values, can read from ini files
 *
 * has static methods, this uses the global config
 * creating a 'Config' object will allow for local
 * config overrides and/or local configs (for like dba)
 * The class should be a static var in the other classes
 */
class AmpConfig
{
    /** @var array<string, mixed> $_global */
    private static array $_global = [];

    /**
     * get
     *
     * This returns a config value.
     * @return mixed|null
     */
    public static function get(string $name, mixed $default = null): mixed
    {
        if (isset(self::$_global[$name])) {
            return self::$_global[$name];
        }

        return $default;
    }

    /**
     * get_all
     *
     * This returns all of the current config variables as an array.
     * @return array<string, mixed>
     */
    public static function get_all(): array
    {
        return self::$_global;
    }

    /**
     * get_array
     *
     * A config value read as the list it is meant to be.
     * @return list<string>
     */
    public static function get_array(string $name): array
    {
        return self::to_array(self::get($name));
    }

    /**
     * get_bool
     *
     * A config value read as the flag it is meant to be.
     */
    public static function get_bool(string $name, bool $default = false): bool
    {
        return self::to_bool(self::get($name, $default), $default);
    }

    /**
     * get_int
     *
     * A config value read as the number it is meant to be.
     */
    public static function get_int(string $name, int $default = 0): int
    {
        return self::to_int(self::get($name, $default), $default);
    }

    /**
     * get_local_web_path
     *
     * This returns the web path as the server itself reaches it, with the same suffix argument as get_web_path
     */
    public static function get_local_web_path(?string $suffix = ''): string
    {
        return self::get('local_web_path', '') . $suffix;
    }

    /**
     * get_rating_filter
     * Find out whether you are filtering ratings on your search
     * This function is used in mashup and random queries
     */
    public static function get_rating_filter(): int
    {
        $rating_filter = 0;
        if (self::get('rating_browse_filter')) {
            $rating_filter = (int) self::get('rating_browse_minimum_stars');
        }
        if ($rating_filter > 0 && $rating_filter <= 5) {
            return $rating_filter;
        }

        return 0;
    }

    /**
     * get_skip_timer
     *
     * pull the timer and check using the time of the song for %complete skips
     */
    public static function get_skip_timer(int $previous_time): int
    {
        $timekeeper = self::get('skip_timer');
        $skip_time  = 20;
        if ((int) $timekeeper > 1) {
            $skip_time = (int) $timekeeper;
        }
        if ($timekeeper < 1 && $timekeeper > 0) {
            $skip_time = (int) ($previous_time * (float) $timekeeper);
        }

        return $skip_time;
    }

    /**
     * get_theme_color_base
     *
     * Whether the active theme_color is a "light" or "dark" color, per the theme's own
     * theme.cfg.php color_bases list, so code that picks an asset or highlight by light/dark
     * (rather than by the color's exact name) keeps working for a color it has never heard of.
     */
    public static function get_theme_color_base(): string
    {
        $colorName = strtolower((string) self::get('theme_color', 'dark'));
        $theme     = get_theme((string) self::get('theme_name', 'reborn'));
        $colors    = $theme['colors'] ?? [];
        $bases     = $theme['color_bases'] ?? [];

        $index = array_search($colorName, array_map('strtolower', $colors), true);
        if ($index !== false && isset($bases[$index]) && $bases[$index] !== '') {
            return $bases[$index];
        }

        return ($colorName === 'light') ? 'light' : 'dark';
    }

    /**
     * get_web_path
     *
     * This return web_path for the site. This is used to allow creating custom configs and web locations
     */
    public static function get_web_path(?string $suffix = ''): string
    {
        return self::get('web_path', '') . $suffix;
    }

    /**
     * get_local_web_path
     *
     * This returns the web path as the server itself reaches it, with the same suffix argument as get_web_path
     */
    public static function get_local_web_path(?string $suffix = ''): string
    {
        return self::get('local_web_path', '') . $suffix;
    }

    /**
     * set
     *
     * This sets config values.
     */
    public static function set(string $name, mixed $value, bool $clobber = false): bool
    {
        if (isset(self::$_global[$name]) && !$clobber) {
            debug_event(self::class, "Tried to overwrite existing key $name without setting clobber", 5);
            AmpError::add('Config Global', sprintf(T_('Tried to clobber \'%s\' without setting clobber'), $name));

            return false;
        }
        self::$_global[$name] = $value;

        return true;
    }

    /**
     * set_by_array
     *
     * This is the same as the set function except it takes an array as input.
     * @param array<string, mixed> $array
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public static function set_by_array(array $array, bool $clobber = false): void
    {
        foreach ($array as $name => $value) {
            self::set($name, $value, $clobber);
        }

        // @todo refactor
        global $dic;
        if (!$dic) {
            return ;
        }

        $dic->get(ConfigContainerInterface::class)->updateConfig($array);
    }

    /**
     * to_array
     *
     * @return list<string>
     */
    public static function to_array(mixed $value): array
    {
        if (!is_array($value)) {
            $value = ($value === null || $value === '')
                ? []
                : explode(',', (string) $value);
        }

        return array_values(
            array_filter(
                array_map(static fn(mixed $item): string => trim((string) $item), $value),
                static fn(string $item): bool => $item !== ''
            )
        );
    }

    /**
     * to_bool
     *
     * The flag a config value stands for, for a caller holding the value already.
     */
    public static function to_bool(mixed $value, bool $default = false): bool
    {
        if (is_array($value)) {
            return $value !== [];
        }

        if (is_bool($value) || is_int($value) || is_string($value) || $value === null) {
            return make_bool($value);
        }

        return $default;
    }

    /**
     * to_int
     *
     * The number a config value stands for, for a caller holding the value already.
     */
    public static function to_int(mixed $value, int $default = 0): int
    {
        if (is_bool($value)) {
            return (int) $value;
        }

        return (is_numeric($value))
            ? (int) $value
            : $default;
    }
}
