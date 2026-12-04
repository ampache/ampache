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
