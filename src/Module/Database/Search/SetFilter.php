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
 * Tests that read a negative operator as "has no match", so one matching child excludes the parent.
 */
final class SetFilter
{
    /**
     * A column matching; a negative operator also lists the rows where the column is NULL.
     */
    public static function columnMatch(string $column, string $operatorSql): string
    {
        [$negate] = TagFilter::split($operatorSql);
        if ($negate) {
            $column = sprintf("COALESCE(%s, '')", $column);
        }

        // MySQL has no NOT SOUNDS LIKE operator
        if ($operatorSql === 'NOT SOUNDS LIKE') {
            return sprintf('NOT (%s SOUNDS LIKE ?)', $column);
        }

        return sprintf('%s %s ?', $column, $operatorSql);
    }

    /**
     * An empty or wildcard input tests for a missing value; null when the rule must match the input instead.
     */
    public static function emptyMatch(string $column, string $operatorSql, bool|int|string|null $input): ?string
    {
        if ($input && $input !== '%' && $input !== '%%') {
            return null;
        }

        return match ($operatorSql) {
            '=', 'LIKE', 'SOUNDS LIKE' => $column . ' IS NULL',
            '!=', 'NOT LIKE', 'NOT SOUNDS LIKE' => $column . ' IS NOT NULL',
            default => null,
        };
    }

    /**
     * Joins the flags of `$userId` on `$on` once, however many rules ask for them, and returns the test that the item is one.
     *
     * @param array<string, string> $table
     */
    public static function joinFavorite(array &$table, string $on, string $objectType, int $userId): string
    {
        $alias = sprintf('favorite_%s_%d', $objectType, $userId);
        self::joinOnce($table, 'favorite', $alias, sprintf("LEFT JOIN (SELECT `object_id`, `object_type`, `user` FROM `user_flag` WHERE `user` = %1\$d) AS `%2\$s` ON %3\$s = `%2\$s`.`object_id` AND `%2\$s`.`object_type` = '%4\$s'", $userId, $alias, $on, $objectType));

        return sprintf("`%1\$s`.`user` = %2\$d AND `%1\$s`.`object_type` = '%3\$s'", $alias, $userId, $objectType);
    }

    /**
     * Joins the `$objectType` flags of `$userId` on `$on` once, one row per item however the flags repeat.
     *
     * @param array<string, string> $table
     */
    public static function joinMyFlagged(array &$table, string $on, string $objectType, int $userId): void
    {
        $alias = sprintf('my_flagged__%s_%d', $objectType, $userId);
        self::joinOnce($table, 'my_flagged_', $alias, sprintf("LEFT JOIN (SELECT `object_id`, `object_type`, `user` FROM `user_flag` WHERE `user_flag`.`object_type` = '%4\$s' AND `user_flag`.`user` = %1\$d GROUP BY `object_id`, `object_type`, `user`) AS `%2\$s` ON %3\$s = `%2\$s`.`object_id` AND `%2\$s`.`object_type` = '%4\$s'", $userId, $alias, $on, $objectType));
    }

    /**
     * Adds `$join` under `$key` unless a join aliased `$alias` is already there, so each rule's join comes once.
     *
     * @param array<string, string> $table
     */
    public static function joinOnce(array &$table, string $key, string $alias, string $join): void
    {
        $table[$key] ??= '';
        if (str_contains($table[$key], '`' . $alias . '`')) {
            return;
        }

        $table[$key] .= $join;
    }

    /**
     * A name, or its prefixed form, matching; a negative operator negates the whole pair, not each half.
     */
    public static function nameMatch(string $alias, string $operatorSql): string
    {
        [$negate, $operator] = TagFilter::split($operatorSql);

        $match = sprintf("(`%1\$s`.`name` %2\$s ? OR LTRIM(CONCAT(COALESCE(`%1\$s`.`prefix`, ''), ' ', `%1\$s`.`name`)) %2\$s ?)", $alias, $operator);

        return ($negate) ? 'NOT ' . $match : $match;
    }

    /**
     * IS NOT TRUE also keeps a NULL id in the subquery from emptying the result, and stops MariaDB turning the test into a slow semijoin.
     */
    public static function notIn(string $column, string $subquery): string
    {
        return sprintf('(%s IN (%s)) IS NOT TRUE', $column, $subquery);
    }
}
