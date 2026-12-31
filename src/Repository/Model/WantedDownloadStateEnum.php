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

namespace Ampache\Repository\Model;

/**
 * Where a download for a wanted release stands; pending and downloading are the two that are still in flight
 */
enum WantedDownloadStateEnum: string
{
    case COMPLETED   = 'completed';
    case DOWNLOADING = 'downloading';
    case FAILED      = 'failed';
    case NOT_FOUND   = 'not_found';
    case PENDING     = 'pending';

    /**
     * @return list<string>
     */
    public static function activeValues(): array
    {
        return [self::PENDING->value, self::DOWNLOADING->value];
    }

    public function label(): string
    {
        return match ($this) {
            self::COMPLETED => T_('completed'),
            self::DOWNLOADING => T_('Downloading'),
            self::FAILED => T_('Failed'),
            self::NOT_FOUND => T_('Not Found'),
            self::PENDING => T_('pending'), // @TODO all status strings should be upper/lower but lets worry about that later (Ampache 9)
        };
    }
}
