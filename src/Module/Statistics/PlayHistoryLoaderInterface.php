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

interface PlayHistoryLoaderInterface
{
    /**
     * The `object_count` rows for these ids, in the order given, with the listener's sharing preferences
     *
     * @param list<int> $activityIds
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
    public function load(array $activityIds): array;
}
