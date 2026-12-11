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

use Ampache\Config\AmpConfig;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\System\Dba;

final class AlbumDiskQuery implements QueryInterface
{
    public const array FILTERS = [
        'add_gt',
        'add_lt',
        'album_artist',
        'album',
        'alpha_match',
        'artist',
        'catalog_enabled',
        'catalog',
        'enabled',
        'equal',
        'exact_match',
        'genre',
        'id',
        'like',
        'mood',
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
        'regex_match',
        'regex_not_match',
        'song_artist',
        'starts_with',
        'tag',
        'unplayed',
        'update_gt',
        'update_lt',
        'user_catalog',
        'user_flag',
        'user_rating',
    ];

    protected string $base   = "SELECT %%SELECT%% AS `id` FROM `album_disk` ";
    protected string $select = "`album_disk`.`id`";

    /** @var string[] $sorts */
    protected array $sorts = [
        'addition_time',
        'album_artist_album_sort',
        'album_artist_title',
        'album_artist',
        'album_id',
        'artist',
        'barcode',
        'catalog_number',
        'catalog',
        'disk_count',
        'disk',
        'disksubtitle',
        'generic_artist',
        'id',
        'last_played',
        'name_original_year',
        'name_year',
        'name',
        'original_year',
        'play_count',
        'play_date',
        'flag_date',
        'rating_avg',
        'rand',
        'rating',
        'release_status',
        'release_type',
        'song_count',
        'subtitle',
        'time',
        'title',
        'total_count',
        'total_skip',
        'user_flag_rating',
        'user_flag',
        'userflag',
        'version',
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
        $filter_sql = '';
        $query->set_join('LEFT', '`album`', '`album_disk`.`album_id`', '`album`.`id`', 10);
        switch ($filter) {
            case 'flagged':
            case 'flagged_by':
            case 'flagged_gt':
            case 'flagged_lt':
            case 'rated':
            case 'rated_by':
            case 'rated_gt':
            case 'rated_lt':
                $filter_sql = ObjectActivityFilter::filter($query, $filter, $value, 'album_disk', 'album_disk');
                break;
            case 'played':
            case 'played_by':
            case 'played_days':
            case 'played_gt':
            case 'played_lt':
            case 'unplayed':
                $filter_sql = PlayHistoryFilter::filter($query, $filter, $value, 'album_disk', 'album', '`album_disk`.`album_id`');
                break;
            case 'enabled':
                $filter_sql = " `album`.`enabled` = " . (int) $value . " AND ";
                break;
            case 'id':
                $filter_sql = " `album_disk`.`id` IN (";
                foreach ($value as $uid) {
                    $filter_sql .= (int) $uid . ',';
                }

                $filter_sql = rtrim($filter_sql, ',') . ") AND ";
                break;
            case 'no_genre':
            case 'no_tag':
                $filter_sql = " (`album`.`id` NOT IN (SELECT `object_id` FROM `tag_map` WHERE `object_type`='album')) AND ";
                break;
            case 'mood':
                $filter_sql = TagMapFilter::all('mood_map', 'album', '`album`.`id`', $value);
                break;
            case 'genre':
            case 'tag':
                $filter_sql = TagMapFilter::all('tag_map', 'album', '`album`.`id`', $value);
                break;
            case 'equal':
            case 'exact_match':
                $filter_sql = " `album`.`name` = '" . Dba::escape($value) . "' AND ";
                break;
            case 'like':
            case 'alpha_match':
                $filter_sql = " `album`.`name` LIKE '%" . Dba::escape($value) . "%' AND ";
                break;
            case 'not_like':
                $filter_sql = " `album`.`name` NOT LIKE '%" . Dba::escape($value) . "%' AND ";
                break;
            case 'regex_match':
                if (!empty($value)) {
                    $filter_sql = " `album`.`name` REGEXP '" . Dba::escape($value) . "' AND ";
                }

                break;
            case 'regex_not_match':
                if (!empty($value)) {
                    $filter_sql = " `album`.`name` NOT REGEXP '" . Dba::escape($value) . "' AND ";
                }

                break;
            case 'starts_with':
                $filter_sql = " `album`.`name` LIKE '" . Dba::escape($value) . "%' AND ";
                if ($query->catalog !== 0) {
                    $filter_sql .= " `album`.`id` IN (SELECT `song`.`album` FROM `song` WHERE `song`.`catalog` = '" . $query->catalog . "') AND ";
                }

                break;
            case 'not_starts_with':
                $filter_sql = " `album`.`name` NOT LIKE '" . Dba::escape($value) . "%' AND ";
                if ($query->catalog !== 0) {
                    $filter_sql .= " `album`.`id` IN (SELECT `song`.`album` FROM `song` WHERE `song`.`catalog` = '" . $query->catalog . "') AND ";
                }

                break;
            case 'album':
                $filter_sql = " `album_disk`.`album_id` = '" . Dba::escape($value) . "' AND ";
                break;
            case 'artist':
                $filter_sql = " `album`.`id` IN (SELECT `album_id` FROM `album_map` WHERE `album_map`.`object_id` = '" . Dba::escape($value) . "') AND ";
                break;
            case 'album_artist':
                $filter_sql = ($value == 0)
                    ? " `album`.`id` NOT IN (SELECT `album_id` FROM `album_map` WHERE `album_map`.`object_id` = '" . Dba::escape($value) . "' AND `album_map`.`object_type` = 'album') AND "
                    : " `album`.`id` IN (SELECT `album_id` FROM `album_map` WHERE `album_map`.`object_id` = '" . Dba::escape($value) . "' AND `album_map`.`object_type` = 'album') AND ";
                break;
            case 'song_artist':
                $filter_sql = ($value == 0)
                    ? " `album`.`id` NOT IN (SELECT `album_id` FROM `album_map` WHERE `album_map`.`object_id` = '" . Dba::escape($value) . "' AND `album_map`.`object_type` = 'song') AND "
                    : " `album`.`id` IN (SELECT `album_id` FROM `album_map` WHERE `album_map`.`object_id` = '" . Dba::escape($value) . "' AND `album_map`.`object_type` = 'song') AND ";
                break;
            case 'add_lt':
                $filter_sql = " `album`.`id` IN (SELECT `song`.`album` FROM `song` WHERE `song`.`addition_time` <= '" . Dba::escape($value) . "') AND ";
                break;
            case 'add_gt':
                $filter_sql = " `album`.`id` IN (SELECT `song`.`album` FROM `song` WHERE `song`.`addition_time` >= '" . Dba::escape($value) . "') AND ";
                break;
            case 'update_lt':
                $filter_sql = " `album`.`id` IN (SELECT `song`.`album` FROM `song` WHERE `song`.`update_time` <= '" . Dba::escape($value) . "') AND ";
                break;
            case 'update_gt':
                $filter_sql = " `album`.`id` IN (SELECT `song`.`album` FROM `song` WHERE `song`.`update_time` >= '" . Dba::escape($value) . "') AND ";
                break;
            case 'catalog':
                if ($value != 0) {
                    $filter_sql = " (`album_disk`.`catalog` = '" . Dba::escape($value) . "') AND ";
                }

                break;
            case 'user_catalog':
                $filter_sql = " `album_disk`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $query->user_id, true)) . ") AND ";
                break;
            case 'user_flag':
                $filter_sql = ((int) $value === 0)
                    ? " `album_disk`.`id` NOT IN (SELECT `object_id` FROM `user_flag` WHERE `object_type` = 'album_disk' AND `user` = " . (int) $query->user_id . ") AND "
                    : " `album_disk`.`id` IN (SELECT `object_id` FROM `user_flag` WHERE `object_type` = 'album_disk' AND `user` = " . (int) $query->user_id . ") AND ";
                break;
            case 'user_rating':
                $filter_sql = ((int) $value === 0)
                    ? " `album_disk`.`id` NOT IN (SELECT `object_id` FROM `rating` WHERE `object_type` = 'album_disk' AND `user` = " . (int) $query->user_id . ") AND "
                    : " `album_disk`.`id` IN (SELECT `object_id` FROM `rating` WHERE `object_type` = 'album_disk' AND `user` = " . (int) $query->user_id . " AND `rating` = '" . Dba::escape($value) . "') AND ";
                break;
            case 'catalog_enabled':
                $filter_sql = Catalog::id_list_filter('`album_disk`.`catalog`', Catalog::get_enabled_catalog_ids()) . ' AND ';
                break;
        }

        return $filter_sql . " `album`.`id` IS NOT NULL AND ";
    }

    /**
     * get_sql_sort
     *
     * Sorting SQL for ORDER BY
     */
    public function get_sql_sort(Query $query, ?string $field = null, ?string $order = null): string
    {
        $query->set_join('LEFT', '`album`', '`album_disk`.`album_id`', '`album`.`id`', 10);
        switch ($field) {
            case 'flag_date':
            case 'rating_avg':
                $sql   = ObjectActivityFilter::sort($query, $field, 'album_disk', 'album_disk', $order);
                $order = '';
                break;
            case 'play_count':
            case 'play_date':
                $sql = PlayHistoryFilter::sort($query, $field, 'album_disk', 'album', '`album_disk`.`album_id`');
                break;
            case 'name':
            case 'title':
                $sql   = sprintf('`album`.`name` %s, `album_disk`.`disk`', $order);
                $order = '';
                break;
            case 'name_original_year':
                $sql = sprintf('`album`.`name` %s, IFNULL(`album`.`original_year`, `album`.`year`) %s, `album_disk`.`disk`', $order, $order);
                break;
            case 'name_year':
                $sql   = sprintf('`album`.`name` %s, `album`.`year` %s, `album_disk`.`disk`', $order, $order);
                $order = '';
                break;
            case 'generic_artist':
                // the album artist, or the first song artist by name, without joining every song of the disk
                $sql = "COALESCE(`artist`.`name`, (SELECT MIN(`song_artist_sort`.`name`) FROM `song` AS `song_sort` INNER JOIN `artist` AS `song_artist_sort` ON `song_artist_sort`.`id` = `song_sort`.`artist` WHERE `song_sort`.`album` = `album`.`id`))";
                $query->set_join('LEFT', '`artist`', '`album`.`album_artist`', '`artist`.`id`', 100);
                break;
            case 'album_artist_album_sort':
                $sql = sprintf('`artist`.`name` %s, ', $order);
                // sort the albums by arist AND default sort
                $original_year = (AmpConfig::get('use_original_year')) ? "original_year" : "year";
                $sort_type     = AmpConfig::get('album_sort');
                switch ($sort_type) {
                    case 'name_asc':
                        $sql .= '`album`.`name` ' . $order . ', `album_disk`.`disk`';
                        $order = 'ASC';
                        break;
                    case 'name_desc':
                        $sql .= '`album`.`name` ' . $order . ', `album_disk`.`disk`';
                        $order = 'DESC';
                        break;
                    case 'year_asc':
                        $sql .= '`album`.`' . $original_year . '` ' . $order . ', `album_disk`.`disk`';
                        $order = 'ASC';
                        break;
                    case 'year_desc':
                        $sql .= '`album`.`' . $original_year . '` ' . $order . ', `album_disk`.`disk`';
                        $order = 'DESC';
                        break;
                    case 'default':
                    default:
                        $sql .= '`album`.`name` ' . $order . ', `album_disk`.`disk`, `album`.`' . $original_year . '`';
                }

                $query->set_join('LEFT', '`artist`', '`album`.`album_artist`', '`artist`.`id`', 100);
                break;
            case 'album_artist_title':
                $sql = sprintf('`artist`.`name` %s, `album`.`name` %s, `album_disk`.`disk`', $order, $order);
                $query->set_join('LEFT', '`artist`', '`album`.`album_artist`', '`artist`.`id`', 100);
                break;
            case 'album_artist':
                $sql = "`artist`.`name`";
                $query->set_join('LEFT', '`artist`', '`album`.`album_artist`', '`artist`.`id`', 100);
                break;
            case 'artist':
                // the first artist by name among the album's songs, without joining every song of the library
                $sql = "(SELECT MIN(`song_artist_sort`.`name`) FROM `song` AS `song_sort` INNER JOIN `artist` AS `song_artist_sort` ON `song_artist_sort`.`id` = `song_sort`.`artist` WHERE `song_sort`.`album` = `album`.`id`)";
                break;
            case 'rating':
                $sql = sprintf('`rating`.`rating` %s, `rating`.`date`', $order);
                $query->set_join_and_and('LEFT', "`rating`", "`rating`.`object_id`", "`album_disk`.`id`", "`rating`.`object_type`", "'album_disk'", "`rating`.`user`", (string) $query->user_id, 100);
                break;
            case 'user_flag':
            case 'userflag':
                $sql = "`user_flag`.`date`";
                $query->set_join_and_and('LEFT', "`user_flag`", "`user_flag`.`object_id`", "`album_disk`.`id`", "`user_flag`.`object_type`", "'album_disk'", "`user_flag`.`user`", (string) $query->user_id, 100);
                break;
            case 'user_flag_rating':
                $sql = sprintf('`user_flag`.`date` %s, `rating`.`rating` %s, `rating`.`date`', $order, $order);
                $query->set_join_and_and('LEFT', "`user_flag`", "`user_flag`.`object_id`", "`album_disk`.`id`", "`user_flag`.`object_type`", "'album_disk'", "`user_flag`.`user`", (string) $query->user_id, 100);
                $query->set_join_and_and('LEFT', "`rating`", "`rating`.`object_id`", "`album_disk`.`id`", "`rating`.`object_type`", "'album_disk'", "`rating`.`user`", (string) $query->user_id, 100);
                break;
            case 'original_year':
                $sql   = sprintf('IFNULL(`album`.`original_year`, `album`.`year`) %s, `album`.`addition_time` %s, `album`.`name`, `album_disk`.`disk`', $order, $order);
                $order = '';
                break;
            case 'year':
                $sql   = sprintf('`album`.`year` %s, `album`.`addition_time` %s, `album`.`name`, `album_disk`.`disk`', $order, $order);
                $order = '';
                break;
            case 'album_id':
            case 'catalog':
            case 'disk_count':
            case 'disk':
            case 'disksubtitle':
            case 'last_played':
            case 'song_count':
            case 'time':
            case 'total_count':
            case 'total_skip':
                $sql   = sprintf('`album_disk`.`%s` %s, `album`.`name`, `album_disk`.`disk`', $field, $order);
                $order = '';
                break;
            case 'addition_time':
            case 'barcode':
            case 'catalog_number':
            case 'release_status':
            case 'release_type':
            case 'subtitle':
            case 'version':
                // a disk has no times of its own, so these all come from the album it belongs to via the join
                $sql   = sprintf('`album`.`%s` %s, `album`.`name`, `album_disk`.`disk`', $field, $order);
                $order = '';
                break;
            case 'id':
                $sql   = "`album_disk`.`id`";
                $order = '';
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
