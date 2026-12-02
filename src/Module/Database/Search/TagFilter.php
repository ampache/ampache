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
     * A negative operator excludes every item that has a match: a Rock and Pop album is not "is not Rock".
     */
    public static function condition(string $objectType, string $operatorSql, string $kind = 'tag'): string
    {
        [$negate, $operator] = self::split($operatorSql);

        return sprintf(
            '`%s`.`id` %sIN (%s)',
            $objectType,
            ($negate) ? 'NOT ' : '',
            self::subquery($objectType, sprintf('`%s`.`name` %s ?', $kind, $operator), $kind)
        );
    }

    /**
     * The `genre_count_*` rules: the items that have a genre carried by that many of their own kind.
     */
    public static function countCondition(string $objectType, string $operatorSql): string
    {
        return sprintf(
            '`%1$s`.`id` IN (%2$s)',
            $objectType,
            self::subquery($objectType, sprintf('`tag`.`%s` %s ?', $objectType, $operatorSql))
        );
    }

    /**
     * A negative operator as whether it negates and the positive operator to match with.
     *
     * @return array{bool, string}
     */
    public static function split(string $operatorSql): array
    {
        return [isset(self::NEGATIONS[$operatorSql]), self::NEGATIONS[$operatorSql] ?? $operatorSql];
    }

    /**
     * The ids of the items that have a visible genre (or a mood) passing `$match`, or any at all without one.
     */
    public static function subquery(string $objectType, string $match = '', string $kind = 'tag'): string
    {
        $hidden = ($kind === 'tag') ? ' AND `tag`.`is_hidden` = 0' : '';

        return sprintf(
            "SELECT `%1\$s_map`.`object_id` FROM `%1\$s_map` JOIN `%1\$s` ON `%1\$s_map`.`%1\$s_id` = `%1\$s`.`id`%2\$s WHERE `%1\$s_map`.`object_type` = '%3\$s'%4\$s",
            $kind,
            $hidden,
            $objectType,
            ($match === '') ? '' : ' AND ' . $match
        );
    }
}
