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

use Ampache\Module\System\Dba;

final class WantedQuery implements QueryInterface
{
    public const array FILTERS = [
        'like',
        'user',
        'wanted_status',
    ];

    protected string $base   = "SELECT %%SELECT%% FROM `wanted` ";
    protected string $select = "`wanted`.`id`";

    /** @var string[] $sorts */
    protected array $sorts = [
        'accepted',
        'artist',
        'date',
        'id',
        'name',
        'rand',
        'title',
        'user',
        'year',
    ];

    /**
     * get_base_sql
     *
     * Base SELECT query string without filters or joins
     */
    public function get_base_sql(): string
    {
        return $this->base;
    }

    /**
     * get_select
     *
     * This method returns the columns a query will user for SELECT
     */
    public function get_select(): string
    {
        return $this->select;
    }

    /**
     * get_sorts
     *
     * List of valid sorts for this query
     * @return string[]
     */
    public function get_sorts(): array
    {
        return $this->sorts;
    }

    /**
     * get_sql_filter
     *
     * SQL filters for WHERE and required table joins for the selected $filter
     */
    public function get_sql_filter(Query $query, string $filter, mixed $value): string
    {
        return match ($filter) {
            'like' => " `wanted`.`name` LIKE '%" . Dba::escape((string) $value) . "%' AND ",
            'user' => sprintf(' `wanted`.`user` = %d AND ', (int) $value),
            'wanted_status' => sprintf(' `wanted`.`accepted` = %d AND ', (int) $value),
            default => '',
        };
    }

    /**
     * get_sql_sort
     *
     * Sorting SQL for ORDER BY
     */
    public function get_sql_sort(Query $query, ?string $field = null, ?string $order = null): string
    {
        $sql = match ($field) {
            'name', 'title' => "`wanted`.`name`",
            'artist' => "(SELECT `artist`.`name` FROM `artist` WHERE `artist`.`id` = `wanted`.`artist`)",
            'accepted', 'date', 'id', 'user', 'year' => sprintf('`wanted`.`%s`', $field),
            default => '',
        };

        if ($sql === '') {
            return '';
        }

        return sprintf('%s %s,', $sql, $order);
    }
}
