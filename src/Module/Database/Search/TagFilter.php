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
     * The albums with a song or an artist that has a genre carried by that many of its own kind, without joining the children.
     *
     * @param 'song'|'artist' $childType
     */
    public static function albumCountCondition(string $childType, string $operatorSql): string
    {
        $match = self::subquery($childType, sprintf('`tag`.`%s` %s ?', $childType, $operatorSql));
        if ($childType === 'song') {
            return sprintf('`album`.`id` IN (SELECT `song`.`album` FROM `song` WHERE `song`.`id` IN (%s))', $match);
        }

        return sprintf('`album`.`id` IN (SELECT `album_map`.`album_id` FROM `album_map` WHERE `album_map`.`object_id` IN (%s))', $match);
    }

    /**
     * A negative operator excludes every item that has a match: a Rock and Pop album is not "is not Rock".
     * `$searched` is true when `$objectType` is the table the search selects from.
     */
    public static function condition(string $objectType, string $operatorSql, string $kind = 'tag', bool $searched = false): string
    {
        [$negate, $operator] = self::split($operatorSql);

        $subquery = self::subquery($objectType, sprintf('`%s`.`name` %s ?', $kind, $operator), $kind);

        return ($negate)
            ? sprintf('`%s`.`id` NOT IN (%s)', $objectType, $subquery)
            : self::member($objectType, $subquery, $searched);
    }

    /**
     * The `genre_count_*` rules: the items that have a genre carried by that many of their own kind.
     */
    public static function countCondition(string $objectType, string $operatorSql, bool $searched = false): string
    {
        return self::member($objectType, self::subquery($objectType, sprintf('`tag`.`%s` %s ?', $objectType, $operatorSql)), $searched);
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

    /**
     * For the table being searched, IS TRUE keeps a bare IN from becoming a semijoin that sorts every row first; on a joined table it is slower.
     */
    private static function member(string $objectType, string $subquery, bool $searched): string
    {
        return sprintf(($searched) ? '(`%s`.`id` IN (%s)) IS TRUE' : '`%s`.`id` IN (%s)', $objectType, $subquery);
    }
}
