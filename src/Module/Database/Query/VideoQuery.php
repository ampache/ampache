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

final class VideoQuery implements QueryInterface
{
    public const array FILTERS = [
        'add_gt',
        'add_lt',
        'alpha_match',
        'catalog_enabled',
        'catalog',
        'equal',
        'exact_match',
        'genre',
        'id',
        'like',
        'no_genre',
        'no_tag',
        'not_like',
        'not_starts_with',
        'flagged',
        'flagged_by',
        'flagged_gt',
        'flagged_lt',
        'rated_by',
        'rated_gt',
        'rated_lt',
        'rated',
        'played_by',
        'played_days',
        'played_gt',
        'played_lt',
        'played',
        'unplayed',
        'regex_match',
        'regex_not_match',
        'starts_with',
        'mood',
        'tag',
        'update_gt',
        'update_lt',
        'user_catalog',
        'user_flag',
        'user_rating',
    ];

    protected string $base   = "SELECT %%SELECT%% FROM `video` ";
    protected string $select = "`video`.`id`";

    /** @var string[] $sorts */
    protected array $sorts = [
        'addition_time',
        'catalog',
        'codec',
        'id',
        'last_played',
        'length',
        'name',
        'play_count',
        'play_date',
        'flag_date',
        'rating_avg',
        'rand',
        'rating',
        'release_date',
        'resolution',
        'title',
        'total_count',
        'total_skip',
        'update_time',
        'user_flag_rating',
        'user_flag',
        'userflag',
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
            case 'flagged':
            case 'flagged_by':
            case 'flagged_gt':
            case 'flagged_lt':
            case 'rated':
            case 'rated_by':
            case 'rated_gt':
            case 'rated_lt':
                $filter_sql = ObjectActivityFilter::filter($query, $filter, $value, 'video', 'video');
                break;
            case 'played':
            case 'played_by':
            case 'played_days':
            case 'played_gt':
            case 'played_lt':
            case 'unplayed':
                $filter_sql = PlayHistoryFilter::filter($query, $filter, $value, 'video', 'video');
                break;
            case 'id':
                $filter_sql = " `video`.`id` IN (";
                foreach ($value as $uid) {
                    $filter_sql .= (int) $uid . ',';
                }

                $filter_sql = rtrim($filter_sql, ',') . ") AND ";
                break;
            case 'no_genre':
            case 'no_tag':
                $filter_sql = " (`video`.`id` NOT IN (SELECT `object_id` FROM `tag_map` WHERE `object_type`='video')) AND ";
                break;
            case 'mood':
                $filter_sql = TagMapFilter::all('mood_map', 'video', '`video`.`id`', $value);
                break;
            case 'genre':
            case 'tag':
                $filter_sql = TagMapFilter::all('tag_map', 'video', '`video`.`id`', $value);
                break;
            case 'equal':
            case 'exact_match':
                $filter_sql = " `video`.`title` = '" . Dba::escape($value) . "' AND ";
                break;
            case 'like':
            case 'alpha_match':
                $filter_sql = " `video`.`title` LIKE '%" . Dba::escape($value) . "%' AND ";
                break;
            case 'not_like':
                $filter_sql = " `video`.`title` NOT LIKE '%" . Dba::escape($value) . "%' AND ";
                break;
            case 'regex_match':
                if (!empty($value)) {
                    $filter_sql = " `video`.`title` REGEXP '" . Dba::escape($value) . "' AND ";
                }

                break;
            case 'regex_not_match':
                if (!empty($value)) {
                    $filter_sql = " `video`.`title` NOT REGEXP '" . Dba::escape($value) . "' AND ";
                }

                break;
            case 'starts_with':
                $filter_sql = " `video`.`title` LIKE '" . Dba::escape($value) . "%' AND ";
                break;
            case 'not_starts_with':
                $filter_sql = " `video`.`title` NOT LIKE '" . Dba::escape($value) . "%' AND ";
                break;
            case 'add_lt':
                $filter_sql = " `video`.`addition_time` <= '" . Dba::escape($value) . "' AND ";
                break;
            case 'add_gt':
                $filter_sql = " `video`.`addition_time` >= '" . Dba::escape($value) . "' AND ";
                break;
            case 'update_lt':
                $filter_sql = " `video`.`update_time` <= '" . Dba::escape($value) . "' AND ";
                break;
            case 'update_gt':
                $filter_sql = " `video`.`update_time` >= '" . Dba::escape($value) . "' AND ";
                break;
            case 'catalog':
                if ($value != 0) {
                    $filter_sql = " `video`.`catalog` = '" . Dba::escape($value) . "' AND ";
                }

                break;
            case 'user_catalog':
                $filter_sql = " `video`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $query->user_id, true)) . ") AND ";
                break;
            case 'user_flag':
                $filter_sql = ((int) $value === 0)
                    ? " `video`.`id` NOT IN (SELECT `object_id` FROM `user_flag` WHERE `object_type` = 'video' AND `user` = " . (int) $query->user_id . ") AND "
                    : " `video`.`id` IN (SELECT `object_id` FROM `user_flag` WHERE `object_type` = 'video' AND `user` = " . (int) $query->user_id . ") AND ";
                break;
            case 'user_rating':
                $filter_sql = ((int) $value === 0)
                    ? " `video`.`id` NOT IN (SELECT `object_id` FROM `rating` WHERE `object_type` = 'video' AND `user` = " . (int) $query->user_id . ") AND "
                    : " `video`.`id` IN (SELECT `object_id` FROM `rating` WHERE `object_type` = 'video' AND `user` = " . (int) $query->user_id . " AND `rating` = '" . Dba::escape($value) . "') AND ";
                break;
            case 'catalog_enabled':
                $query->set_join('LEFT', '`catalog`', '`catalog`.`id`', '`video`.`catalog`', 100);
                $filter_sql = " `catalog`.`enabled` = '1' AND ";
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
        $sql = "";
        switch ($field) {
            case 'flag_date':
            case 'rating_avg':
                $sql   = ObjectActivityFilter::sort($query, $field, 'video', 'video', $order);
                $order = '';
                break;
            case 'play_count':
            case 'play_date':
                $sql = PlayHistoryFilter::sort($query, $field, 'video', 'video');
                break;
            case 'name':
            case 'title':
                $sql = "`video`.`title`";
                break;
            case 'addition_time':
            case 'catalog':
            case 'id':
            case 'last_played':
            case 'total_count':
            case 'total_skip':
            case 'update_time':
                $sql = "`video`.`$field`";
                break;
            case 'codec':
                $sql = "`video`.`video_codec`";
                break;
            case 'length':
                $sql = "`video`.`time`";
                break;
            case 'rating':
                $sql   = sprintf('`rating`.`rating` %s, `rating`.`id`', $order);
                $order = '';
                $query->set_join_and_and('LEFT', "`rating`", "`rating`.`object_id`", "`video`.`id`", "`rating`.`object_type`", "'video'", "`rating`.`user`", (string) $query->user_id, 100);
                break;
            case 'release_date':
                $sql = "`video`.`release_date`";
                break;
            case 'resolution':
                $sql = "`video`.`resolution_x`";
                break;
            case 'user_flag':
            case 'userflag':
                $sql = "`user_flag`.`date`";
                $query->set_join_and_and('LEFT', "`user_flag`", "`user_flag`.`object_id`", "`video`.`id`", "`user_flag`.`object_type`", "'video'", "`user_flag`.`user`", (string) $query->user_id, 100);
                break;
            case 'user_flag_rating':
                $sql   = sprintf('`user_flag`.`date` %s, `rating`.`rating` %s, `rating`.`date`', $order, $order);
                $order = '';
                $query->set_join_and_and('LEFT', "`user_flag`", "`user_flag`.`object_id`", "`video`.`id`", "`user_flag`.`object_type`", "'video'", "`user_flag`.`user`", (string) $query->user_id, 100);
                $query->set_join_and_and('LEFT', "`rating`", "`rating`.`object_id`", "`video`.`id`", "`rating`.`object_type`", "'video'", "`rating`.`user`", (string) $query->user_id, 100);
                break;
        }

        if ($sql === '') {
            return '';
        }

        return sprintf('%s %s,', $sql, $order);
    }
}
