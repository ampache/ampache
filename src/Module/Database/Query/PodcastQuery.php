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

use Ampache\Module\Catalog\Catalog;
use Ampache\Module\System\Dba;

final class PodcastQuery implements QueryInterface
{
    public const array FILTERS = [
        'alpha_match',
        'catalog_enabled',
        'catalog',
        'equal',
        'exact_match',
        'id',
        'like',
        'not_like',
        'not_starts_with',
        'played_by',
        'played_days',
        'played_gt',
        'played_lt',
        'played',
        'regex_match',
        'regex_not_match',
        'starts_with',
        'unplayed',
        'user_catalog',
        'user_flag',
        'user_rating',
    ];

    protected string $base   = "SELECT %%SELECT%% FROM `podcast` ";
    protected string $select = "`podcast`.`id`";

    /** @var string[] $sorts */
    protected array $sorts = [
        'play_count',
        'play_date',
        'lastsync',
        'catalog',
        'episodes',
        'id',
        'last_played',
        'name',
        'rand',
        'rating',
        'title',
        'total_count',
        'total_skip',
        'user_flag_rating',
        'user_flag',
        'userflag',
        'website',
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
        $filter_sql = '';
        switch ($filter) {
            case 'played':
            case 'played_by':
            case 'played_days':
            case 'played_gt':
            case 'played_lt':
            case 'unplayed':
                $filter_sql = PlayHistoryFilter::filter($query, $filter, $value, 'podcast', 'podcast');
                break;
            case 'id':
                $filter_sql = " `podcast`.`id` IN (";
                foreach ($value as $uid) {
                    $filter_sql .= (int) $uid . ',';
                }

                $filter_sql = rtrim($filter_sql, ',') . ") AND ";
                break;
            case 'equal':
            case 'exact_match':
                $filter_sql = " `podcast`.`title` = '" . Dba::escape($value) . "' AND ";
                break;
            case 'like':
            case 'alpha_match':
                $filter_sql = " `podcast`.`title` LIKE '%" . Dba::escape($value) . "%' AND ";
                break;
            case 'not_like':
                $filter_sql = " `podcast`.`title` NOT LIKE '%" . Dba::escape($value) . "%' AND ";
                break;
            case 'regex_match':
                if (!empty($value)) {
                    $filter_sql = " `podcast`.`title` REGEXP '" . Dba::escape($value) . "' AND ";
                }

                break;
            case 'regex_not_match':
                if (!empty($value)) {
                    $filter_sql = " `podcast`.`title` NOT REGEXP '" . Dba::escape($value) . "' AND ";
                }

                break;
            case 'starts_with':
                $filter_sql = " `podcast`.`title` LIKE '" . Dba::escape($value) . "%' AND ";
                break;
            case 'not_starts_with':
                $filter_sql = " `podcast`.`title` NOT LIKE '" . Dba::escape($value) . "%' AND ";
                break;
            case 'catalog':
                if ($value != 0) {
                    $filter_sql = " (`podcast`.`catalog` = '" . Dba::escape($value) . "') AND ";
                }

                break;
            case 'user_catalog':
                $filter_sql = " `podcast`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $query->user_id, true)) . ") AND ";
                break;
            case 'user_flag':
                $filter_sql = ((int) $value === 0)
                    ? " `podcast`.`id` NOT IN (SELECT `object_id` FROM `user_flag` WHERE `object_type` = 'podcast' AND `user` = " . (int) $query->user_id . ") AND "
                    : " `podcast`.`id` IN (SELECT `object_id` FROM `user_flag` WHERE `object_type` = 'podcast' AND `user` = " . (int) $query->user_id . ") AND ";
                break;
            case 'user_rating':
                $filter_sql = ((int) $value === 0)
                    ? " `podcast`.`id` NOT IN (SELECT `object_id` FROM `rating` WHERE `object_type` = 'podcast' AND `user` = " . (int) $query->user_id . ") AND "
                    : " `podcast`.`id` IN (SELECT `object_id` FROM `rating` WHERE `object_type` = 'podcast' AND `user` = " . (int) $query->user_id . " AND `rating` = '" . Dba::escape($value) . "') AND ";
                break;
            case 'catalog_enabled':
                $filter_sql = Catalog::id_list_filter('`podcast`.`catalog`', Catalog::get_enabled_catalog_ids()) . ' AND ';
                break;
        }

        return $filter_sql;
    }

    /**
     * get_sql_sort
     *
     * Sorting SQL for ORDER BY
     */
    public function get_sql_sort(Query $query, ?string $field = null, ?string $order = null): string
    {
        switch ($field) {
            case 'play_count':
            case 'play_date':
                $sql = PlayHistoryFilter::sort($query, $field, 'podcast', 'podcast');
                break;
            case 'lastsync':
                $sql = '`podcast`.`lastsync`';
                break;
            case 'name':
            case 'title':
                $sql = "`podcast`.`title`";
                break;
            case 'catalog':
            case 'episodes':
            case 'id':
            case 'last_played':
            case 'total_count':
            case 'total_skip':
            case 'website':
                $sql = sprintf('`podcast`.`%s`', $field);
                break;
            case 'rating':
                $sql = sprintf('`rating`.`rating` %s, `rating`.`date`', $order);
                $query->set_join_and_and('LEFT', "`rating`", "`rating`.`object_id`", "`podcast`.`id`", "`rating`.`object_type`", "'podcast'", "`rating`.`user`", (string) $query->user_id, 100);
                break;
            case 'user_flag':
            case 'userflag':
                $sql = "`user_flag`.`date`";
                $query->set_join_and_and('LEFT', "`user_flag`", "`user_flag`.`object_id`", "`podcast`.`id`", "`user_flag`.`object_type`", "'podcast'", "`user_flag`.`user`", (string) $query->user_id, 100);
                break;
            case 'user_flag_rating':
                $sql = sprintf('`user_flag`.`date` %s, `rating`.`rating` %s, `rating`.`date`', $order, $order);
                $query->set_join_and_and('LEFT', "`user_flag`", "`user_flag`.`object_id`", "`podcast`.`id`", "`user_flag`.`object_type`", "'podcast'", "`user_flag`.`user`", (string) $query->user_id, 100);
                $query->set_join_and_and('LEFT', "`rating`", "`rating`.`object_id`", "`podcast`.`id`", "`rating`.`object_type`", "'podcast'", "`rating`.`user`", (string) $query->user_id, 100);
                break;
            default:
                $sql = '';
        }

        if ($sql === '') {
            return '';
        }

        return sprintf('%s %s,', $sql, $order);
    }
}
