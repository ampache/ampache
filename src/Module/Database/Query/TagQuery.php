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

final class TagQuery implements QueryInterface
{
    public const array FILTERS = [
        'alpha_match',
        'equal',
        'exact_match',
        'genre',
        'hidden',
        'id',
        'like',
        'not_like',
        'not_starts_with',
        'played_by',
        'played_days',
        'played_gt',
        'played_lt',
        'played',
        'unplayed',
        'object_type',
        'regex_match',
        'regex_not_match',
        'starts_with',
        'tag',
    ];

    protected string $base   = "SELECT %%SELECT%% FROM `tag` ";
    protected string $select = "`tag`.`id`";

    /** @var string[] $sorts */
    protected array $sorts = [
        'play_count',
        'play_date',
        'addition_time',
        'genre',
        'id',
        'name',
        'rand',
        'rating',
        'tag',
        'title',
        'user_flag_rating',
        'user_flag',
        'userflag',
        'artist',
        'album',
        'song',
        'video',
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
                $filter_sql = PlayHistoryFilter::filter($query, $filter, $value, 'tag', 'tag');
                break;
            case 'id':
                $filter_sql = " `tag`.`id` IN (";
                foreach ($value as $uid) {
                    $filter_sql .= (int) $uid . ',';
                }

                $filter_sql = rtrim($filter_sql, ',') . ") AND ";
                break;
            case 'equal':
            case 'exact_match':
                $filter_sql = " `tag`.`name` = '" . Dba::escape($value) . "' AND ";
                break;
            case 'like':
            case 'alpha_match':
                $filter_sql = " `tag`.`name` LIKE '%" . Dba::escape($value) . "%' AND ";
                break;
            case 'not_like':
                $filter_sql = " `tag`.`name` NOT LIKE '%" . Dba::escape($value) . "%' AND ";
                break;
            case 'regex_match':
                if (!empty($value)) {
                    $filter_sql = " `tag`.`name` REGEXP '" . Dba::escape($value) . "' AND ";
                }

                break;
            case 'regex_not_match':
                if (!empty($value)) {
                    $filter_sql = " `tag`.`name` NOT REGEXP '" . Dba::escape($value) . "' AND ";
                }

                break;
            case 'starts_with':
                $filter_sql = " `tag`.`name` LIKE '" . Dba::escape($value) . "%' AND ";
                break;
            case 'not_starts_with':
                $filter_sql = " `tag`.`name` NOT LIKE '" . Dba::escape($value) . "%' AND ";
                break;
            case 'genre':
            case 'tag':
                $filter_sql = " `tag`.`id` = '" . (int) $value . "' AND ";
                break;
            case 'hidden':
                $filter_sql = " `tag`.`is_hidden` = " . (int) $value . " AND ";
                break;
            case 'object_type':
                $query->set_join('LEFT', '`tag_map`', '`tag_map`.`tag_id`', '`tag`.`id`', 100);
                $filter_sql = " `tag_map`.`object_type` = '" . Dba::escape($value) . "' AND ";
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
                $sql = PlayHistoryFilter::sort($query, $field, 'tag', 'tag');
                break;
            case 'addition_time':
                $sql = "(SELECT MAX(`song`.`addition_time`) FROM `tag_map` INNER JOIN `song` ON `song`.`id` = `tag_map`.`object_id` WHERE `tag_map`.`tag_id` = `tag`.`id` AND `tag_map`.`object_type` = 'song')";
                break;
            case 'id':
            case 'genre':
            case 'tag':
                $sql = "`tag`.`id`";
                break;
            case 'name':
            case 'title':
                $sql = "`tag`.`name`";
                break;
            case 'artist':
            case 'album':
            case 'song':
            case 'video':
                $sql = sprintf('`tag`.`%s`', $field);
                break;
            case 'rating':
                $sql = sprintf('`rating`.`rating` %s, `rating`.`date`', $order);
                $query->set_join_and_and('LEFT', "`rating`", "`rating`.`object_id`", "`tag`.`id`", "`rating`.`object_type`", "'tag'", "`rating`.`user`", (string) $query->user_id, 100);
                break;
            case 'user_flag':
            case 'userflag':
                $sql = "`user_flag`.`date`";
                $query->set_join_and_and('LEFT', "`user_flag`", "`user_flag`.`object_id`", "`tag`.`id`", "`user_flag`.`object_type`", "'tag'", "`user_flag`.`user`", (string) $query->user_id, 100);
                break;
            case 'user_flag_rating':
                $sql = sprintf('`user_flag`.`date` %s, `rating`.`rating` %s, `rating`.`date`', $order, $order);
                $query->set_join_and_and('LEFT', "`user_flag`", "`user_flag`.`object_id`", "`tag`.`id`", "`user_flag`.`object_type`", "'tag'", "`user_flag`.`user`", (string) $query->user_id, 100);
                $query->set_join_and_and('LEFT', "`rating`", "`rating`.`object_id`", "`tag`.`id`", "`rating`.`object_type`", "'tag'", "`rating`.`user`", (string) $query->user_id, 100);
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
