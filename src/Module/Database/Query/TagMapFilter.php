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

namespace Ampache\Module\Database\Query;

/**
 * Browse filter for items that carry every one of several genres or moods; one joined row holds a single id,
 * so the ids are counted per item instead. The plain `IN` is used because `IS TRUE` keeps the planner from probing the id list.
 */
final class TagMapFilter
{
    /**
     * @param 'tag_map'|'mood_map' $map
     * @param array<int|string, mixed> $ids
     */
    public static function all(string $map, string $objectType, string $column, array $ids): string
    {
        $ids = array_values(array_unique(array_map(intval(...), array_filter($ids, is_numeric(...)))));
        if ($ids === []) {
            return '';
        }

        $key = ($map === 'mood_map') ? 'mood_id' : 'tag_id';

        return sprintf(
            " %s IN (SELECT `object_id` FROM `%s` WHERE `object_type` = '%s' AND `%s` IN (%s) GROUP BY `object_id` HAVING COUNT(DISTINCT `%s`) = %d) AND ",
            $column,
            $map,
            $objectType,
            $key,
            implode(',', $ids),
            $key,
            count($ids)
        );
    }
}
