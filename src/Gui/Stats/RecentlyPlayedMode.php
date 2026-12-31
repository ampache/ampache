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

namespace Ampache\Gui\Stats;

use Ampache\Config\AmpConfig;

/**
 * Which of the three recently-played lists is being rendered.
 */
enum RecentlyPlayedMode
{
    /** every media type, as the home page shows when `home_recently_played_all` is on */
    case ALL_TYPES;

    /** skipped songs, from the stats page */
    case SKIPPED;

    /** songs only, with an rss link and a "More" link */
    case SONGS;

    /**
     * The played list `home_recently_played_all` asks for
     */
    public static function played(): self
    {
        if (AmpConfig::get('home_recently_played_all')) {
            return self::ALL_TYPES;
        }

        return self::SONGS;
    }
}
