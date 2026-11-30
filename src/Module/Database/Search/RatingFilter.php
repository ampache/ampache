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

namespace Ampache\Module\Database\Search;

use Ampache\Config\AmpConfig;

/**
 * The condition that hides what the user rated at or below their `rating_browse_minimum_stars`, in one place.
 */
final class RatingFilter
{
    /**
     * Empty when the filter is off, the viewer is unknown or the type has no rating to read.
     *
     * A disk has no rating of its own and reads the one on its album.
     */
    public static function condition(string $type, ?int $userId, ?string $idColumn = null): string
    {
        $stars = AmpConfig::get_rating_filter();
        if ($stars < 1 || $userId === null || $userId < 1) {
            return '';
        }

        [$table, $column] = ($type === 'album_disk')
            ? ['album', $idColumn ?? '`album_disk`.`album_id`']
            : [$type, $idColumn ?? sprintf('`%s`.`id`', $type)];

        if (!in_array($table, ['album', 'artist', 'song'], true)) {
            return '';
        }

        return sprintf(
            "%s NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = '%s' AND `rating`.`rating` <= %d AND `rating`.`user` = %d)",
            $column,
            $table,
            $stars,
            $userId
        );
    }
}
