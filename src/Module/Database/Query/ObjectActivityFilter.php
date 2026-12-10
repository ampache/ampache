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

            return ((int) $value === 1)
                ? sprintf(" %s IN (SELECT `object_id` FROM `%s` WHERE `object_type` = '%s'%s) AND ", $id, $source, $objectType, self::selection($query, $prefix))
                : sprintf(" %s NOT IN (SELECT `object_id` FROM `%s` WHERE `object_type` = '%s') AND ", $id, $source, $objectType);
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
     */
    public static function sort(Query $query, string $field, string $table, string $objectType, ?string $order, ?string $idColumn = null): string
    {
        $id = $idColumn ?? sprintf('`%s`.`id`', $table);
        if ($field === 'flag_date') {
            return sprintf(
                "(SELECT MAX(`user_flag`.`date`) FROM `user_flag` WHERE `user_flag`.`object_id` = %s AND `user_flag`.`object_type` = '%s'%s) %s",
                $id,
                $objectType,
                self::selection($query, 'flagged', true),
                $order
            );
        }

        if ($field !== 'rating_avg') {
            return '';
        }

        $subquery = static fn(string $select): string => sprintf(
            "(SELECT %s FROM `rating` WHERE `rating`.`object_id` = %s AND `rating`.`object_type` = '%s'%s)",
            $select,
            $id,
            $objectType,
            self::selection($query, 'rated', true)
        );

        return sprintf(
            '%s %s, %s %s, %s %s',
            $subquery('ROUND(AVG(`rating`.`rating`), 2)'),
            $order,
            $subquery('MAX(`rating`.`date`)'),
            $order,
            $subquery('COUNT(`rating`.`user`)'),
            $order
        );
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
    private static function selection(Query $query, string $prefix, bool $qualified = false): string
    {
        $table = ($qualified) ? sprintf('`%s`.', self::source($prefix)) : '';
        $sql   = '';
        $user  = (int) $query->get_filter($prefix . '_by');
        if ($user > 0) {
            $sql .= sprintf(' AND %s`user` = %d', $table, $user);
        }

        $since = (int) $query->get_filter($prefix . '_gt');
        if ($since > 0) {
            $sql .= sprintf(' AND %s`date` >= %d', $table, $since);
        }

        $before = (int) $query->get_filter($prefix . '_lt');
        if ($before > 0) {
            $sql .= sprintf(' AND %s`date` <= %d', $table, $before);
        }

        return $sql;
    }

    private static function source(string $prefix): string
    {
        return ($prefix === 'flagged') ? 'user_flag' : 'rating';
    }
}
