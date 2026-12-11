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
 * The flagged and rated filters and the flag_date and rating_avg sorts, shared by every type users can flag or rate.
 */
final class ObjectActivityFilter
{
    public const array FILTERS = ['flagged', 'flagged_by', 'flagged_gt', 'flagged_lt', 'rated', 'rated_by', 'rated_gt', 'rated_lt'];

    public const array SORTS = ['flag_date', 'rating_avg'];

    /**
     * SQL for a flagged or rated filter, empty when the filter is not one of FILTERS or has nothing to select
     *
     * `flagged` and `rated` take 1 for objects that have one and 0 for objects that have none, `_by`, `_gt` and `_lt` narrow whose, since when and until when.
     */
    public static function filter(Query $query, string $filter, mixed $value, string $table, string $objectType, ?string $idColumn = null): string
    {
        $prefix = self::prefix($filter);
        if ($prefix === null) {
            return '';
        }

        $source = self::source($prefix);
        $id     = $idColumn ?? sprintf('`%s`.`id`', $table);
        if ($filter === $prefix) {
            if ($value === '' || $value === null || !in_array((int) $value, [0, 1], true)) {
                return '';
            }

            if ((int) $value === 1) {
                self::join($query, $prefix, $objectType, $id);

                return '';
            }

            return sprintf(" %s NOT IN (SELECT `object_id` FROM `%s` WHERE `object_type` = '%s') AND ", $id, $source, $objectType);
        }

        if ((int) $value <= 0) {
            return '';
        }

        return sprintf(" %s IN (SELECT `object_id` FROM `%s` WHERE `object_type` = '%s'%s) AND ", $id, $source, $objectType, self::selection($query, $prefix));
    }

    /**
     * SQL to order by for flag_date or rating_avg, direction included, empty for any other sort
     *
     * The flag date is the latest of the selected flags; the average rating breaks ties on the latest rating, then on how many people rated.
     * Each is a grouped derived table joined once, because a correlated subquery per row sorts slower.
     */
    public static function sort(Query $query, string $field, string $table, string $objectType, ?string $order, ?string $idColumn = null): string
    {
        $id = $idColumn ?? sprintf('`%s`.`id`', $table);
        if ($field === 'flag_date') {
            return sprintf('%s.`latest` %s', self::join($query, 'flagged', $objectType, $id), $order);
        }

        if ($field !== 'rating_avg') {
            return '';
        }

        $alias = self::join($query, 'rated', $objectType, $id);

        return sprintf('%1$s.`average` %2$s, %1$s.`latest` %2$s, %1$s.`voters` %2$s', $alias, $order);
    }

    /**
     * Joins the grouped flags or ratings once, inner when the filter wants only objects that have one, and returns its alias
     */
    private static function join(Query $query, string $prefix, string $objectType, string $id): string
    {
        $source  = self::source($prefix);
        $alias   = ($prefix === 'flagged') ? '`sort_flag`' : '`sort_rating`';
        $columns = ($prefix === 'flagged')
            ? 'MAX(`date`) AS `latest`'
            : 'ROUND(AVG(`rating`), 2) AS `average`, MAX(`date`) AS `latest`, COUNT(`user`) AS `voters`';
        $selection = self::selection($query, $prefix);
        // every user's ratings over all time are already averaged in `rating_average`, so only a narrowed selection has to be grouped
        $derived = ($prefix === 'rated' && $selection === '')
            ? sprintf("(SELECT `object_id`, `average`, `latest`, `voters` FROM `rating_average` WHERE `object_type` = '%s') AS %s", $objectType, $alias)
            : sprintf("(SELECT `object_id`, %s FROM `%s` WHERE `object_type` = '%s'%s GROUP BY `object_id`) AS %s", $columns, $source, $objectType, $selection, $alias);
        $query->set_join(
            ((int) $query->get_filter($prefix) === 1) ? 'INNER' : 'LEFT',
            $derived,
            $alias . '.`object_id`',
            $id,
            100
        );

        return $alias;
    }

    private static function prefix(string $filter): ?string
    {
        return match ($filter) {
            'flagged', 'flagged_by', 'flagged_gt', 'flagged_lt' => 'flagged',
            'rated', 'rated_by', 'rated_gt', 'rated_lt' => 'rated',
            default => null,
        };
    }

    /**
     * The _by, _gt and _lt filters of one source as an AND clause on its table, empty when none is set
     */
    private static function selection(Query $query, string $prefix): string
    {
        $sql  = '';
        $user = (int) $query->get_filter($prefix . '_by');
        if ($user > 0) {
            $sql .= sprintf(' AND `user` = %d', $user);
        }

        $since = (int) $query->get_filter($prefix . '_gt');
        if ($since > 0) {
            $sql .= sprintf(' AND `date` >= %d', $since);
        }

        $before = (int) $query->get_filter($prefix . '_lt');
        if ($before > 0) {
            $sql .= sprintf(' AND `date` <= %d', $before);
        }

        return $sql;
    }

    private static function source(string $prefix): string
    {
        return ($prefix === 'flagged') ? 'user_flag' : 'rating';
    }
}
