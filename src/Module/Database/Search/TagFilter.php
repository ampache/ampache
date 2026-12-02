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
 * The genre and mood rules, in one place, so every negative operator excludes the objects that match.
 */
final class TagFilter
{
    private const array NEGATIONS = [
        '!=' => '=',
        'NOT LIKE' => 'LIKE',
        'NOT SOUNDS LIKE' => 'SOUNDS LIKE',
        'NOT REGEXP' => 'REGEXP',
    ];

    /**
     * `$kind` is `tag` (genre) or `mood`; the condition takes the rule input as its single parameter.
     */
    public static function condition(string $column, string $objectType, string $operatorSql, string $kind = 'tag'): string
    {
        $negate   = isset(self::NEGATIONS[$operatorSql]);
        $operator = self::NEGATIONS[$operatorSql] ?? $operatorSql;
        $hidden   = ($kind === 'tag') ? ' AND `tag`.`is_hidden` = 0' : '';

        return sprintf(
            "%1\$s %2\$sIN (SELECT `%3\$s_map`.`object_id` FROM `%3\$s_map` JOIN `%3\$s` ON `%3\$s_map`.`%3\$s_id` = `%3\$s`.`id`%4\$s WHERE `%3\$s_map`.`object_type` = '%5\$s' AND `%3\$s`.`name` %6\$s ?)",
            $column,
            ($negate) ? 'NOT ' : '',
            $kind,
            $hidden,
            $objectType,
            $operator
        );
    }
}
