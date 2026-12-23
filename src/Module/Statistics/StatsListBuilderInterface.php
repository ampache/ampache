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

namespace Ampache\Module\Statistics;

use Ampache\Repository\Model\User;

interface StatsListBuilderInterface
{
    /**
     * The most recently flagged objects of a type, optionally only one user's flags between two times
     *
     * @return list<int>
     */
    public function flagged(string $type, ?User $user = null, int $count = 0, int $offset = 0, int $since = 0, int $before = 0, bool $byUser = false, int $catalogId = 0): array;

    /**
     * The highest rated objects of a type, optionally only one user's ratings
     *
     * @return list<int>
     */
    public function highest(string $type, int $count = 0, int $offset = 0, ?int $userId = null, bool $byUser = false, int $catalogId = 0): array;

    /**
     * The newest objects of a type, a count of 0 meaning the popular_threshold setting and -1 meaning all of them
     *
     * @return list<int>
     */
    public function newest(string $type, int $count = 0, int $offset = 0, int $catalogId = 0, ?User $user = null): array;

    /**
     * The latest plays of one type, or of every media type, that the viewer is allowed to see, only those of
     * `$listenerId` when one is given
     *
     * @return list<array{
     *     object_id: int,
     *     user: int,
     *     object_type: string,
     *     date: int,
     *     agent: string,
     *     geo_latitude: ?float,
     *     geo_longitude: ?float,
     *     geo_name: ?string,
     *     user_recent: int,
     *     user_time: int,
     *     activity_id: int
     * }>
     */
    public function plays(
        ?User $viewer,
        string $countType = 'stream',
        ?string $objectType = null,
        int $listenerId = 0,
        int $count = 0,
    ): array;

    /**
     * The most recently rated objects of a type, optionally only one user's ratings between two times
     *
     * @return list<int>
     */
    public function rated(string $type, ?User $user = null, int $count = 0, int $offset = 0, int $since = 0, int $before = 0, int $catalogId = 0): array;

    /**
     * The objects of a type played most recently, optionally only the plays of one user, read as `$viewer`
     * when no user is given
     *
     * @return list<int>
     */
    public function recent(
        string $type,
        int $count = 0,
        int $offset = 0,
        ?User $user = null,
        bool $newest = true,
        int $catalogId = 0,
        ?User $viewer = null,
    ): array;

    /**
     * isShownTo for a whole list in one query, order kept, since a list built for another user or for no one
     * would name what the viewer's catalogs refuse, or another user's private playlists and smartlists.
     *
     * @param array<int|string> $objectIds
     * @return ($objectIds is array<int> ? list<int> : list<int|string>)
     */
    public function shownTo(string $type, array $objectIds, ?User $viewer): array;

    /**
     * The most played objects of a type over a window of days or between two times, optionally only the plays
     * of one user, read as `$viewer` when no user is given
     *
     * @return list<int>
     */
    public function top(
        string $type,
        int $count,
        int $threshold = 0,
        int $offset = 0,
        ?User $user = null,
        bool $random = false,
        int $since = 0,
        int $before = 0,
        bool $byUser = false,
        int $catalogId = 0,
        ?User $viewer = null,
    ): array;
}
