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
use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Search\WithdrawnFilter;
use Ampache\Module\System\Dba;

/**
 * One row per play, skip or other counted event from `object_count`, of any object type
 *
 * The browse ids are `object_count`.`id`. What the viewer may see is added by `Query`, so no caller can leave it out.
 */
final class PlayHistoryQuery implements QueryInterface
{
    /** The most plays a page count goes on counting, so paging a long history never reads all of it */
    public const int COUNT_LIMIT = 10000;
    public const array FILTERS   = [
        'album',
        'album_disk',
        'artist',
        'count_all',
        'count_type',
        'media',
        'object_id',
        'object_type',
        'user',
    ];

    /** @var list<string> */
    public const array MEDIA_TYPES = ['live_stream', 'podcast_episode', 'song', 'video'];

    private const int MAX_EXCLUDED_USERS = 20000;

    private const int MAX_LISTED_USERS = 500;

    /** @var list<int>|null */
    private static ?array $sharingUsers = null;

    protected string $base   = "SELECT %%SELECT%% FROM `object_count` ";
    protected string $select = "`object_count`.`id`";

    /** @var string[] $sorts */
    protected array $sorts = [
        'agent',
        'date',
        'id',
        'object_type',
        'user',
    ];

    /**
     * The objects of a type the user played most recently, newest first, read from the newest `$window` plays
     *
     * Fewer than `$window` plays came back means every play was read, so the list is complete.
     *
     * @return array{ids: list<int>, complete: bool}
     */
    public static function recentObjectIds(int $userId, string $objectType, int $window): array
    {
        $sql = sprintf(
            "SELECT `object_id`, COUNT(*) FROM (SELECT `object_id`, `date` FROM `object_count` FORCE INDEX (`object_count_user_date_IDX`) WHERE `object_type` = ? AND `count_type` = 'stream' AND `user` = ? ORDER BY `date` DESC LIMIT %d) AS `window` GROUP BY `object_id` ORDER BY MAX(`date`) DESC;",
            $window
        );
        $ids   = [];
        $plays = 0;
        $query = Dba::read($sql, [$objectType, $userId]);
        while ($row = Dba::fetch_row($query)) {
            $ids[] = (int) $row[0];
            $plays += (int) $row[1];
        }

        return ['ids' => $ids, 'complete' => $plays < $window];
    }

    /**
     * The objects of a type the user played most, most played first, counted over the plays between `$since` and `$before`
     *
     * Fewer than `$limit` objects came back means every played object was read, so the list is complete.
     *
     * @return array{ids: list<int>, complete: bool}
     */
    public static function topObjectIds(int $userId, string $objectType, int $limit, int $since = 0, int $before = 0): array
    {
        $sql    = "SELECT `object_id` FROM `object_count` WHERE `object_type` = ? AND `count_type` = 'stream' AND `user` = ?";
        $params = [$objectType, $userId];
        if ($since > 0) {
            $sql .= ' AND `date` >= ?';
            $params[] = $since;
        }

        if ($before > 0) {
            $sql .= ' AND `date` <= ?';
            $params[] = $before;
        }

        $ids   = [];
        $query = Dba::read($sql . sprintf(' GROUP BY `object_id` ORDER BY COUNT(*) DESC, `object_id` LIMIT %d;', $limit), $params);
        while ($row = Dba::fetch_row($query)) {
            $ids[] = (int) $row[0];
        }

        return ['ids' => $ids, 'complete' => count($ids) < $limit];
    }

    /**
     * The user restriction as an AND clause: a short list is matched, a long one is turned around into the users left out
     *
     * Past a few hundred values `IN` flips the plan to one that sorts every play, and `NOT IN` keeps the date index in order.
     *
     * @param list<int> $allowed
     * @param list<int> $everyone every user id, only needed when `$allowed` is longer than MAX_LISTED_USERS
     */
    public static function userCondition(array $allowed, array $everyone): string
    {
        if (count($allowed) > self::MAX_LISTED_USERS) {
            $left = array_values(array_diff($everyone, $allowed));
            if ($left === []) {
                return "`object_count`.`user` > 0 AND ";
            }

            if (count($left) <= self::MAX_EXCLUDED_USERS) {
                return "`object_count`.`user` > 0 AND `object_count`.`user` NOT IN (" . implode(', ', $left) . ") AND ";
            }
        }

        return "`object_count`.`user` IN (" . implode(', ', $allowed) . ") AND ";
    }

    /**
     * The conditions that keep a viewer to the plays they may see, each ending in AND
     */
    public static function viewerCondition(?int $viewerId): string
    {
        $viewerId ??= -1;
        $sql        = '';

        // a scalar probe is never turned into a semijoin, so the date index keeps ordering the rows and the LIMIT stops the walk early
        if (AmpConfig::get('catalog_filter')) {
            $sql .= "IFNULL((SELECT 1 FROM `catalog_map` WHERE `catalog_map`.`object_type` = `object_count`.`object_type` AND `catalog_map`.`object_id` = `object_count`.`object_id` AND `catalog_map`.`catalog_id` IN (" . implode(',', Catalog::get_catalogs('', $viewerId, true)) . ") LIMIT 1), 0) = 1 AND ";
        }

        // an admin sees every play, private ones included
        if (!Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN, $viewerId)) {
            $allowed = array_values(array_unique(array_merge(self::getSharingUsers(), [$viewerId])));
            $sql .= self::userCondition($allowed, (count($allowed) > self::MAX_LISTED_USERS) ? self::getAllUsers() : []);
        }

        // each flag is asked for only of the rows that carry that type
        foreach (['album', 'album_disk', 'artist', 'song'] as $type) {
            $withdrawn = WithdrawnFilter::conditionFor($type, '`object_count`.`object_id`', ($viewerId > 0) ? $viewerId : null);
            if ($withdrawn !== '') {
                // a scalar probe is never turned into a materialized subquery that reads the whole table
                $withdrawn = (string) preg_replace('/^EXISTS \((.*)\)$/s', 'IFNULL(($1), 0) = 1', $withdrawn);
                $sql .= sprintf("(`object_count`.`object_type` <> '%s' OR %s) AND ", $type, $withdrawn);
            }
        }

        return $sql;
    }

    /**
     * @return list<int>
     */
    private static function getAllUsers(): array
    {
        $results    = [];
        $db_results = Dba::read("SELECT `id` FROM `user`;");
        while ($row = Dba::fetch_row($db_results)) {
            $results[] = (int) $row[0];
        }

        return $results;
    }

    /**
     * The users who let others see their recent plays
     *
     * @return list<int>
     */
    private static function getSharingUsers(): array
    {
        // one page asks for each media type in turn and the answer cannot change inside a request
        if (self::$sharingUsers !== null) {
            return self::$sharingUsers;
        }

        $results = [];
        // reach the rows through `preference`.`id`; no key starts with `user_preference`.`name`, so filtering on it reads the whole table
        $db_results = Dba::read("SELECT `user_preference`.`user` FROM `preference` INNER JOIN `user_preference` ON `user_preference`.`preference` = `preference`.`id` WHERE `preference`.`name` = 'allow_personal_info_recent' AND `user_preference`.`value` = '1';");
        while ($row = Dba::fetch_row($db_results)) {
            $results[] = (int) $row[0];
        }

        return self::$sharingUsers = $results;
    }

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
            'album' => " `object_count`.`object_type` = 'song' AND `object_count`.`object_id` IN (SELECT `song`.`id` FROM `song` WHERE `song`.`album` = " . (int) $value . ") AND ",
            'album_disk' => " `object_count`.`object_type` = 'song' AND `object_count`.`object_id` IN (SELECT `song`.`id` FROM `song` INNER JOIN `album_disk` ON `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk` WHERE `album_disk`.`id` = " . (int) $value . ") AND ",
            'artist' => " `object_count`.`object_type` = 'song' AND `object_count`.`object_id` IN (SELECT `artist_map`.`object_id` FROM `artist_map` WHERE `artist_map`.`artist_id` = " . (int) $value . " AND `artist_map`.`object_type` = 'song') AND ",
            'count_type' => " `object_count`.`count_type` = '" . Dba::escape($value) . "' AND ",
            'media' => " `object_count`.`object_type` IN ('" . implode("', '", self::MEDIA_TYPES) . "') AND ",
            'object_id' => " `object_count`.`object_id` = " . (int) $value . " AND ",
            'object_type' => " `object_count`.`object_type` = '" . Dba::escape($value) . "' AND ",
            'user' => " `object_count`.`user` = " . (int) $value . " AND ",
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
            'agent', 'date', 'id', 'object_type', 'user' => sprintf('`object_count`.`%s`', $field),
            default => '',
        };

        if ($sql === '') {
            return '';
        }

        return sprintf('%s %s,', $sql, $order);
    }
}
