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

namespace Ampache\Module\System;

/**
 * Error class
 *
 * This is the basic error class, its better now that we can use php5
 * hello static functions and variables
 */
class AmpError
{
    /** @var array<string, string> $errors  */
    public static array $errors = []; // Errors array key'd array with errors that have occurred

    private static bool $state = false; // set to one when an error occurs

    /**
     * add
     * This is a public static function it adds a new error message to the array
     * It can optionally clobber rather then adding to the error message
     */
    public static function add(string $name, string $message, int $clobber = 0): void
    {
        // Make sure its set first
        if (!isset(self::$errors[$name])) {
            self::$errors[$name]       = $message;
            self::$state               = true;
            $_SESSION['errors'][$name] = $message;
        } elseif ($clobber !== 0) {
            // They want us to clobber it
            self::$state               = true;
            self::$errors[$name]       = $message;
            $_SESSION['errors'][$name] = $message;
        } else {
            // They want us to append the error, add a BR\n and then the message
            self::$state = true;
            self::$errors[$name] .= "<br />\n" . $message;
            $_SESSION['errors'][$name] .= "<br />\n" . $message;
        }

        // If on SSE worker, output the error directly.
        if (defined('SSE_OUTPUT')) {
            echo "data: " . json_encode(['fn' => 'display_sse_error', 'args' => [unhtmlentities($message)]]) . "\n\n";
            ob_flush();
            flush();
        }
    }

    /**
     * display
     * This prints the error out with a standard Error class span
     * Ben Goska: Renamed from print to display, print is reserved
     */
    public static function display(string $name): string
    {
        // Be smart about this, if no error don't print
        if (isset(self::$errors[$name])) {
            return self::getErrorsFormatted($name);
        }

        return '';
    }

    /**
     * get
     * This returns an error by name
     */
    public static function get(string $name): string
    {
        if (!isset(self::$errors[$name])) {
            return '';
        }

        return self::$errors[$name];
    }

    public static function getErrorsFormatted(string $name): string
    {
        if (isset(self::$errors[$name])) {
            // a message can name a file or a url, so only the breaks add() joins them with stay markup
            $messages = array_map(scrub_out(...), explode("<br />\n", T_(self::$errors[$name])));

            return '<p class="alert alert-danger">' . implode("<br />\n", $messages) . '</p>';
        }

        return '';
    }

    /**
     * occurred
     * This returns true / false if an error has occurred anywhere
     */
    public static function occurred(): bool
    {
        return self::$state == '1';
    }

    /**
     * __destruct
     * This saves all of the errors that are left into the session
     */
    public function __destruct()
    {
        foreach (self::$errors as $key => $error) {
            $_SESSION['errors'][$key] = $error;
        }
    }
}
