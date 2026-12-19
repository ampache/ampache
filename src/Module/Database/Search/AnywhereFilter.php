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

/**
 * The song `anywhere` rule as one set of matching song ids, so a negative operator excludes a song matching anywhere.
 */
final class AnywhereFilter
{
    public const int PARAMETER_COUNT = 9;

    /**
     * Each branch starts from the table holding the text; the placeholders are PARAMETER_COUNT, in order.
     */
    public static function condition(string $operatorSql): string
    {
        [$negate, $operator] = TagFilter::split($operatorSql);

        $branches = [
            'SELECT `id` FROM `song` WHERE `title` {op} ?',
            'SELECT `id` FROM `song` WHERE `file` {op} ?',
            "SELECT `artist_map`.`object_id` FROM `artist` JOIN `artist_map` ON `artist_map`.`artist_id` = `artist`.`id` AND `artist_map`.`object_type` = 'song' WHERE `artist`.`name` {op} ? OR LTRIM(CONCAT(COALESCE(`artist`.`prefix`, ''), ' ', `artist`.`name`)) {op} ?",
            "SELECT `song`.`id` FROM `album` JOIN `song` ON `song`.`album` = `album`.`id` WHERE `album`.`name` {op} ? OR LTRIM(CONCAT(COALESCE(`album`.`prefix`, ''), ' ', `album`.`name`)) {op} ?",
            'SELECT `song_id` FROM `song_data` WHERE `comment` {op} ? OR `label` {op} ?',
            // STRAIGHT_JOIN reads the few `tag` rows first, so a term that is no genre never scans `tag_map`
            "SELECT STRAIGHT_JOIN `tag_map`.`object_id` FROM `tag` JOIN `tag_map` ON `tag_map`.`tag_id` = `tag`.`id` WHERE `tag`.`is_hidden` = 0 AND `tag_map`.`object_type` = 'song' AND `tag`.`name` {op} ?",
        ];

        // the derived table is built once; a bare IN is turned into a semijoin that sorts every song first, so test the result with IS [NOT] TRUE
        return sprintf(
            '(`song`.`id` IN (SELECT `anywhere`.`id` FROM (%s) AS `anywhere`)) IS %sTRUE',
            str_replace('{op}', $operator, implode(' UNION ', $branches)),
            ($negate) ? 'NOT ' : ''
        );
    }
}
