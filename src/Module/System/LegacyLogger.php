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

use Ampache\Config\ConfigContainerInterface;
use Psr\Log\LoggerInterface;
use Stringable;

/**
 * This is a legacy implementation in order to replace the global `log_event` and `debug_event` methods
 */
final readonly class LegacyLogger implements LoggerInterface
{
    public const string CONTEXT_TYPE = 'event_type';

    /**
     * This emulates the Ampache log levels
     */
    public const int LOG_LEVEL_CRITICAL = 1;

    public const int LOG_LEVEL_DEBUG = 5;

    public const int LOG_LEVEL_ERROR = 2;

    public const int LOG_LEVEL_NOTICE = 4;

    public const int LOG_LEVEL_WARNING = 3;

    private const string FALLBACK_DATETIME = 'c';

    private const string FALLBACK_USERNAME = 'ampache';

    private const string LOG_NAME = 'ampache';

    public function __construct(private ConfigContainerInterface $configContainer) {}

    /**
     * @see LegacyLogger::critical (Required function to implement LoggerInterface)
     */
    public function alert(string|Stringable $message, array $context = []): void
    {
        $this->log(
            self::LOG_LEVEL_CRITICAL,
            $message,
            $context
        );
    }

    /**
     * debug_level = 1
     */
    public function critical(string|Stringable $message, array $context = []): void
    {
        $this->log(
            self::LOG_LEVEL_CRITICAL,
            $message,
            $context
        );
    }

    /**
     * debug_level = 5
     */
    public function debug(string|Stringable $message, array $context = []): void
    {
        $this->log(
            self::LOG_LEVEL_DEBUG,
            $message,
            $context
        );
    }

    /**
     * @see LegacyLogger::critical (Required function to implement LoggerInterface)
     */
    public function emergency(string|Stringable $message, array $context = []): void
    {
        $this->log(
            self::LOG_LEVEL_CRITICAL,
            $message,
            $context
        );
    }

    /**
     * debug_level = 2
     */
    public function error(string|Stringable $message, array $context = []): void
    {
        $this->log(
            self::LOG_LEVEL_ERROR,
            $message,
            $context
        );
    }

    /**
     * @see LegacyLogger::notice (Required function to implement LoggerInterface)
     */
    public function info(string|Stringable $message, array $context = []): void
    {
        $this->log(
            self::LOG_LEVEL_NOTICE,
            $message,
            $context
        );
    }

    /**
     * Replaces debug_event()
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (!$this->configContainer->get('debug') || $level > $this->configContainer->get('debug_level')) {
            return;
        }

        $time_format = $this->configContainer->get('log_time_format');
        $log_time    = match ($time_format) {
            'DATE_ATOM' => date(DATE_ATOM, time()),
            'DATE_COOKIE' => date(DATE_COOKIE, time()),
            'DATE_ISO8601' => date("Y-m-d\TH:i:sO", time()),
            'DATE_ISO8601_EXPANDED' => date(DATE_ISO8601_EXPANDED, time()),
            'DATE_RFC822' => date(DATE_RFC822, time()),
            'DATE_RFC850' => date(DATE_RFC850, time()),
            'DATE_RFC1036' => date(DATE_RFC1036, time()),
            'DATE_RFC1123' => date(DATE_RFC1123, time()),
            'DATE_RFC7231' => gmdate('D, d M Y H:i:s \\G\\M\\T', time()),
            'DATE_RFC2822' => date(DATE_RFC2822, time()),
            'DATE_RFC3339' => date(DATE_RFC3339, time()),
            'DATE_RFC3339_EXTENDED' => date(DATE_RFC3339_EXTENDED, time()),
            'DATE_RSS' => date(DATE_RSS, time()),
            'DATE_W3C' => date(DATE_W3C, time()),
            default => (empty($time_format) || !is_string($time_format))
                ? date(self::FALLBACK_DATETIME, time())
                : date($time_format, time()),
        };

        $log_filename = $this->configContainer->get('log_filename');
        if (empty($log_filename) || !is_string($log_filename)) {
            $log_filename = "%name.%Y%m%d.log";
        }

        if (str_contains($log_filename, '%')) {
            $log_filename = str_replace("%name", self::LOG_NAME, $log_filename);
            $log_filename = str_replace("%Y", date('Y'), $log_filename);
            $log_filename = str_replace("%m", date('m'), $log_filename);
            $log_filename = str_replace("%d", date('d'), $log_filename);
        }

        $log_filename = rtrim((string) $this->configContainer->get('log_path'), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $log_filename;

        $event_name = $context[self::CONTEXT_TYPE] ?? '';
        $username   = $context['username'] ?? null;
        if (empty($username)) {
            $user     = Core::get_global('user');
            $username = $user->username ?? self::FALLBACK_USERNAME;
        }

        if (
            !error_log(sprintf('%s [%s] (%s) -> %s%s', $log_time, $username, $event_name, $message, PHP_EOL), 3, $log_filename)
            && !defined('SSE_OUTPUT')
            && !defined('CLI')
            && !defined('API')
            && !defined('AJAX_INCLUDE')
        ) {
            echo sprintf(T_('Warning: Unable to write to log (%s). Please check your log_path variable in ampache.cfg.php'), $log_filename);
        }
    }

    /**
     * debug_level = 4
     */
    public function notice(string|Stringable $message, array $context = []): void
    {
        $this->log(
            self::LOG_LEVEL_NOTICE,
            $message,
            $context
        );
    }

    /**
     * debug_level = 3
     */
    public function warning(string|Stringable $message, array $context = []): void
    {
        $this->log(
            self::LOG_LEVEL_WARNING,
            $message,
            $context
        );
    }
}
