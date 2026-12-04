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

use Ampache\Config\AmpConfig;
use Ampache\Module\Database\Query\Search;

final class PodcastSearch implements SearchInterface
{
    /**
     * Handles the generation of the SQL for podcast searches.
     * @return array{
     *     base: string,
     *     join: array<string, bool>,
     *     where: string[],
     *     where_sql: string,
     *     table: array<string, string>,
     *     table_sql: string,
     *     group_sql: string,
     *     having_sql: string,
     *     parameters: array<int, mixed>,
     * }
     */
    public function getSql(
        Search $search,
    ): array {
        $search_user_id  = $search->search_user->getId();
        $catalog_disable = AmpConfig::get('catalog_disable');
        $catalog_filter  = AmpConfig::get('catalog_filter');

        $table      = [];
        $join       = [];
        $group      = [];
        $parameters = [];

        $combined = RuleGroupCombiner::combine(
            $search->rules,
            $search->logic_operator ?? 'and',
            function (array $rules) use ($search, &$join, &$table, &$parameters): array {
                return $this->evaluateRules($rules, $search, $join, $table, $parameters);
            },
        );

        $where     = $combined['where'];
        $where_sql = $combined['where_sql'];

        $join['catalog']     = $catalog_disable || $catalog_filter;
        $join['catalog_map'] = $catalog_filter;

        if (array_key_exists('podcast_episode', $join)) {
            $table['0_podcast'] = "LEFT JOIN `podcast_episode` ON `podcast_episode`.`podcast` = `podcast`.`id`";
        }

        if ($join['catalog']) {
            $table['1_catalog'] = "LEFT JOIN `catalog` AS `catalog_se` ON `catalog_se`.`id` = `podcast`.`catalog`";
            if ($catalog_disable) {
                if ($where_sql !== '' && $where_sql !== '0') {
                    $where_sql = "(" . $where_sql . ") AND `catalog_se`.`enabled` = '1'";
                } else {
                    $where_sql = "`catalog_se`.`enabled` = '1'";
                }
            }
        }

        if ($search->catalog_id) {
            if ($where_sql !== '' && $where_sql !== '0') {
                $where_sql = "(" . $where_sql . ") AND `podcast`.`catalog` = " . $search->catalog_id;
            } else {
                $where_sql = "`podcast`.`catalog` = " . $search->catalog_id;
            }
        }

        if ($join['catalog_map']) {
            if ($where_sql !== '' && $where_sql !== '0') {
                $where_sql = ($search_user_id > 0)
                    ? "(" . $where_sql . ") AND `catalog_se`.`id` IN (SELECT `catalog_id` FROM `catalog_filter_group_map` INNER JOIN `user` ON `user`.`catalog_filter_group` = `catalog_filter_group_map`.`group_id` WHERE `user`.`id` = " . $search_user_id . " AND `catalog_filter_group_map`.`enabled`=1)"
                    : "(" . $where_sql . ") AND `catalog_se`.`id` IN (SELECT `catalog_id` FROM `catalog_filter_group_map` WHERE `catalog_filter_group_map`.`group_id` = 0 AND `catalog_filter_group_map`.`enabled`=1)";
            } else {
                $where_sql = ($search_user_id > 0)
                    ? "`catalog_se`.`id` IN (SELECT `catalog_id` FROM `catalog_filter_group_map` INNER JOIN `user` ON `user`.`catalog_filter_group` = `catalog_filter_group_map`.`group_id` WHERE `user`.`id` = " . $search_user_id . " AND `catalog_filter_group_map`.`enabled`=1)"
                    : "`catalog_se`.`id` IN (SELECT `catalog_id` FROM `catalog_filter_group_map` WHERE `catalog_filter_group_map`.`group_id` = 0 AND `catalog_filter_group_map`.`enabled`=1)";
            }
        }

        ksort($table);
        $table_sql  = implode(' ', $table);
        $group_sql  = implode(',', $group);
        $having_sql = $combined['having_sql'];

        return [
            'base' => 'SELECT DISTINCT(`podcast`.`id`), `podcast`.`title`, `podcast`.`weight` FROM `podcast`',
            'join' => $join,
            'where' => $where,
            'where_sql' => $where_sql,
            'table' => $table,
            'table_sql' => $table_sql,
            'group_sql' => $group_sql,
            'having_sql' => $having_sql,
            'parameters' => $parameters,
        ];
    }

    /**
     * Evaluates one group's worth of plain rule tuples (or the whole rule list, ungrouped).
     *
     * `$join` and `$table` are shared across every group call, not reset per group, so a
     * once-per-user join (e.g. `favorite`/`rating`) is never duplicated across group boundaries.
     * @param list<array<int, mixed>> $rules
     * @param array<string, bool> $join
     * @param array<string, string> $table
     * @param array<int, mixed> $parameters
     * @return array{where: string[], having: string[]}
     */
    private function evaluateRules(
        array $rules,
        Search $search,
        array &$join,
        array &$table,
        array &$parameters,
    ): array {
        $search_user_id = $search->search_user->getId();
        $where          = [];

        foreach ($rules as $rule) {
            $type     = $search->get_rule_type_by_name($rule[0]);
            $operator = [];
            if ($type === null) {
                continue;
            }

            foreach ($search->get_basetypes()[$type] as $baseOperator) {
                if ($baseOperator['name'] == $rule[1]) {
                    $operator = $baseOperator;
                    break;
                }
            }

            $input        = $search->filter_data((string) $rule[2], $type, $operator);
            $operator_sql = $operator['sql'] ?? '';

            switch ($rule[0]) {
                case 'title':
                    if ($operator_sql === 'NOT SOUNDS LIKE') {
                        $where[] = "NOT (`podcast`.`title` SOUNDS LIKE ?)";
                    } else {
                        $where[] = sprintf('`podcast`.`title` %s ?', $operator_sql);
                    }

                    $parameters[] = $input;
                    break;
                case 'episode_count':
                    $where[]      = sprintf('`podcast`.`episodes` %s ?', $operator_sql);
                    $parameters[] = $input;
                    break;
                case 'podcast_episode':
                case 'file':
                    $column                   = ($rule[0] === 'file') ? 'file' : 'title';
                    [$negative, $positiveSql] = TagFilter::split($operator_sql);
                    if ($negative) {
                        $where[] = SetFilter::notIn('`podcast`.`id`', sprintf('SELECT `podcast_episode`.`podcast` FROM `podcast_episode` WHERE `podcast_episode`.`%s` %s ?', $column, $positiveSql));
                    } else {
                        $where[]                 = sprintf('`podcast_episode`.`%s` %s ?', $column, $operator_sql);
                        $join['podcast_episode'] = true;
                    }

                    $parameters[] = $input;
                    break;
                case 'time':
                    $input                   = ((int) $input) * 60;
                    $where[]                 = sprintf('`podcast_episode`.`time` %s ?', $operator_sql);
                    $parameters[]            = $input;
                    $join['podcast_episode'] = true;
                    break;
                case 'state':
                    $where[] = sprintf('`podcast_episode`.`state` %s ?', $operator_sql);
                    switch ($input) {
                        case 0:
                            $parameters[] = 'skipped';
                            break;
                        case 1:
                            $parameters[] = 'pending';
                            break;
                        case 2:
                            $parameters[] = 'completed';
                    }

                    $join['podcast_episode'] = true;
                    break;
                case 'pubdate':
                    $input                   = strtotime((string) $input);
                    $where[]                 = sprintf('`podcast_episode`.`pubdate` %s ?', $operator_sql);
                    $parameters[]            = $input;
                    $join['podcast_episode'] = true;
                    break;
                case 'rating':
                    // average ratings only
                    $where[]          = sprintf('IFNULL(`average_rating`.`avg`, 0) %s ?', $operator_sql);
                    $parameters[]     = $input;
                    $table['average'] = "LEFT JOIN (SELECT `object_id`, ROUND(AVG(IFNULL(`rating`.`rating`,0))) AS `avg` FROM `rating` WHERE `rating`.`object_type`='podcast' GROUP BY `object_id`) AS `average_rating` ON `average_rating`.`object_id` = `podcast`.`id` ";
                    break;
                case 'favorite':
                    if ($operator_sql === 'NOT SOUNDS LIKE') {
                        $where[] = "NOT (`podcast`.`title` SOUNDS LIKE ? AND `favorite_podcast_" . $search_user_id . "`.`user` = " . $search_user_id . " AND `favorite_podcast_" . $search_user_id . "`.`object_type` = 'podcast')";
                    } else {
                        $where[] = sprintf('`podcast`.`title` %s ? AND `favorite_podcast_', $operator_sql) . $search_user_id . "`.`user` = " . $search_user_id . " AND `favorite_podcast_" . $search_user_id . "`.`object_type` = 'podcast'";
                    }

                    $parameters = array_merge($parameters, [$input]);
                    // flag once per user
                    if (!array_key_exists('favorite', $table)) {
                        $table['favorite'] = '';
                    }

                    $table['favorite'] .= (strpos($table['favorite'], "favorite_podcast_" . $search_user_id))
                        ? ""
                        : "LEFT JOIN (SELECT `object_id`, `object_type`, `user` FROM `user_flag` WHERE `user` = " . $search_user_id . ") AS `favorite_podcast_" . $search_user_id . "` ON `podcast`.`id` = `favorite_podcast_" . $search_user_id . "`.`object_id` AND `favorite_podcast_" . $search_user_id . "`.`object_type` = 'podcast'";
                    break;
                case 'myrating':
                case 'podcastrating':
                case 'podcast_episoderating':
                    // combine these as they all do the same thing just different tables
                    $looking = str_replace('rating', '', $rule[0]);
                    $column  = ($looking == 'my' || $looking == 'podcast') ? '`podcast`.`id`' : '`podcast_episode`.`id`';
                    $my_type = ($looking == 'my' || $looking == 'podcast') ? 'podcast' : $looking;
                    if ($input == 0 && $operator_sql == '>=') {
                        break;
                    }

                    if ($input == 0 && $operator_sql == '<') {
                        $input        = -1;
                        $operator_sql = '<=>';
                    }

                    if ($input == 0 && $operator_sql == '<>') {
                        $input        = 1;
                        $operator_sql = '>=';
                    }

                    $where[]      = "IFNULL(`rating_" . $my_type . "_" . $search_user_id . sprintf('`.`rating`, 0) %s ?', $operator_sql);
                    $parameters[] = $input;
                    // rating once per user
                    if (!array_key_exists('rating', $table)) {
                        $table['rating'] = '';
                    }

                    $table['rating'] .= (strpos($table['rating'], "rating_" . $my_type . "_" . $search_user_id))
                        ? ""
                        : "LEFT JOIN (SELECT `object_id`, `object_type`, `rating` FROM `rating` WHERE `user` = " . $search_user_id . " AND `object_type` = '" . $my_type . "') AS `rating_" . $my_type . "_" . $search_user_id . "` ON `rating_" . $my_type . "_" . $search_user_id . ('`.`object_id` = ' . $column);
                    if ($my_type == 'podcast_episode') {
                        $join['podcast_episode'] = true;
                    }

                    break;
                case 'my_flagged_podcast':
                case 'my_flagged_podcast_episode':
                    // combine these as they all do the same thing just different tables
                    $looking      = str_replace('my_flagged_', '', $rule[0]);
                    $column       = 'id';
                    $my_type      = $looking;
                    $operator_sql = ((int) $operator_sql === 0) ? 'IS NULL' : 'IS NOT NULL';
                    // played once per user
                    if (!array_key_exists('my_flagged_', $table)) {
                        $table['my_flagged_'] = '';
                    }

                    $table['my_flagged_'] .= (strpos($table['my_flagged_'], "my_flagged__" . $my_type . "_" . $search_user_id))
                        ? ""
                        : "LEFT JOIN (SELECT `object_id`, `object_type`, `user` FROM `user_flag` WHERE `user_flag`.`object_type` = '" . $my_type . "' AND `user_flag`.`user` = " . $search_user_id . " GROUP BY `object_id`, `object_type`, `user`) AS `my_flagged__" . $my_type . "_" . $search_user_id . "` ON `" . $my_type . sprintf('`.`%s` = `my_flagged__', $column) . $my_type . "_" . $search_user_id . "`.`object_id` AND `my_flagged__" . $my_type . "_" . $search_user_id . "`.`object_type` = '" . $my_type . "'";
                    // "not flagged" must hold for every episode of the podcast, so it cannot be a NULL test on a joined row
                    $where[] = ($operator_sql === 'IS NULL' && $my_type === 'podcast_episode')
                        ? "`podcast`.`id` NOT IN (SELECT `podcast_episode`.`podcast` FROM `podcast_episode` INNER JOIN `user_flag` ON `user_flag`.`object_id` = `podcast_episode`.`id` AND `user_flag`.`object_type` = 'podcast_episode' AND `user_flag`.`user` = " . $search_user_id . ")"
                        : "`my_flagged__" . $my_type . "_" . $search_user_id . ('`.`object_id` ' . $operator_sql);
                    if ($my_type == 'podcast_episode') {
                        $join['podcast_episode'] = true;
                    }

                    break;
                case 'weight_podcast':
                case 'weight_podcast_episode':
                    $my_type      = str_replace('weight_', '', $rule[0]);
                    $where[]      = "`" . $my_type . sprintf('`.`weight` %s ?', $operator_sql);
                    $parameters[] = $input;
                    if ($my_type == 'podcast_episode') {
                        $join['podcast_episode'] = true;
                    }

                    break;
                case 'recent_played':
                    $key                     = md5($input . $operator_sql);
                    $where[]                 = sprintf('`played_%s`.`object_id` IS NOT NULL', $key);
                    // the newest streams of each item once, read from the maintained `last_played` instead of the history rows
                    $table['played_' . $key] = sprintf('LEFT JOIN (SELECT `id` AS `object_id` FROM `podcast` WHERE `last_played` > 0 ORDER BY `last_played` DESC LIMIT %d) AS `played_%s` ON `podcast`.`id` = `played_%s`.`object_id`', (int) $input, $key, $key);
                    break;
                case 'played':
                    $where[]                 = sprintf("`podcast_episode`.`played` = '%s'", $operator_sql);
                    $join['podcast_episode'] = true;
                    break;
                case 'last_play':
                    $my_type = 'podcast';
                    if (!array_key_exists('last_play', $table)) {
                        $table['last_play'] = '';
                    }

                    $table['last_play'] .= (strpos($table['last_play'], "last_play_" . $my_type . "_" . $search_user_id))
                        ? ""
                        : "LEFT JOIN " . PlayHistorySubquery::lastDate($my_type, ['stream'], $search_user_id) . " AS `last_play_" . $my_type . "_" . $search_user_id . "` ON `podcast`.`id` = `last_play_" . $my_type . "_" . $search_user_id . "`.`object_id` AND `last_play_" . $my_type . "_" . $search_user_id . "`.`object_type` = '" . $my_type . "'";
                    $column  = "`last_play_" . $my_type . "_" . $search_user_id . "`.`date`";
                    $cutoff  = "(UNIX_TIMESTAMP() - (" . (int) $input . " * 86400))";
                    $where[] = match ($operator_sql) {
                        '!<' => "($column IS NULL OR $column >= $cutoff)",
                        '!>' => "($column IS NULL OR $column <= $cutoff)",
                        default => "$column $operator_sql $cutoff",
                    };
                    break;
                case 'last_skip':
                    $my_type = 'podcast_episode';
                    if (!array_key_exists('last_skip', $table)) {
                        $table['last_skip'] = '';
                    }

                    $table['last_skip'] .= (strpos($table['last_skip'], "last_skip_" . $my_type . "_" . $search_user_id))
                        ? ""
                        : "LEFT JOIN " . PlayHistorySubquery::lastDate($my_type, ['skip'], $search_user_id) . " AS `last_skip_" . $my_type . "_" . $search_user_id . "` ON `podcast_episode`.`id` = `last_skip_" . $my_type . "_" . $search_user_id . "`.`object_id` AND `last_skip_" . $my_type . "_" . $search_user_id . "`.`object_type` = '" . $my_type . "' ";
                    $column                  = "`last_skip_" . $my_type . "_" . $search_user_id . "`.`date`";
                    $cutoff                  = "(UNIX_TIMESTAMP() - (" . (int) $input . " * 86400))";
                    $where[]                 = match ($operator_sql) {
                        '!<' => "($column IS NULL OR $column >= $cutoff)",
                        '!>' => "($column IS NULL OR $column <= $cutoff)",
                        default => "$column $operator_sql $cutoff",
                    };
                    $join['podcast_episode'] = true;
                    break;
                case 'last_play_or_skip':
                    $my_type = 'podcast_episode';
                    if (!array_key_exists('last_play_or_skip', $table)) {
                        $table['last_play_or_skip'] = '';
                    }

                    $table['last_play_or_skip'] .= (strpos($table['last_play_or_skip'], "last_play_or_skip_" . $my_type . "_" . $search_user_id))
                        ? ""
                        : "LEFT JOIN " . PlayHistorySubquery::lastDate($my_type, ['stream', 'skip'], $search_user_id) . " AS `last_play_or_skip_" . $my_type . "_" . $search_user_id . "` ON `podcast_episode`.`id` = `last_play_or_skip_" . $my_type . "_" . $search_user_id . "`.`object_id` AND `last_play_or_skip_" . $my_type . "_" . $search_user_id . "`.`object_type` = '" . $my_type . "'";
                    $column                  = "`last_play_or_skip_" . $my_type . "_" . $search_user_id . "`.`date`";
                    $cutoff                  = "(UNIX_TIMESTAMP() - (" . (int) $input . " * 86400))";
                    $where[]                 = match ($operator_sql) {
                        '!<' => "($column IS NULL OR $column >= $cutoff)",
                        '!>' => "($column IS NULL OR $column <= $cutoff)",
                        default => "$column $operator_sql $cutoff",
                    };
                    $join['podcast_episode'] = true;
                    break;
                case 'days_added':
                    $cutoff                  = "(UNIX_TIMESTAMP() - (" . (int) $input . " * 86400))";
                    $where[]                 = match ($operator_sql) {
                        '!<' => "(`podcast_episode`.`addition_time` >= $cutoff)",
                        '!>' => "(`podcast_episode`.`addition_time` <= $cutoff)",
                        default => "`podcast_episode`.`addition_time` $operator_sql $cutoff",
                    };
                    $join['podcast_episode'] = true;
                    break;
                case 'days_updated':
                    $cutoff                  = "(UNIX_TIMESTAMP() - (" . (int) $input . " * 86400))";
                    $where[]                 = match ($operator_sql) {
                        '!<' => "(`podcast_episode`.`update_time` >= $cutoff)",
                        '!>' => "(`podcast_episode`.`update_time` <= $cutoff)",
                        default => "`podcast_episode`.`update_time` $operator_sql $cutoff",
                    };
                    $join['podcast_episode'] = true;
                    break;
                case 'played_times':
                    $where[]      = sprintf('(`podcast`.`total_count` %s ?)', $operator_sql);
                    $parameters[] = $input;
                    break;
                case 'skipped_times':
                    $where[]      = sprintf('(`podcast`.`total_skip` %s ?)', $operator_sql);
                    $parameters[] = $input;
                    break;
                case 'id':
                    $where[]      = sprintf('(`podcast`.`id` %s ?)', $operator_sql);
                    $parameters[] = $input;
                    break;
                case 'played_or_skipped_times':
                    $where[]      = sprintf('((`podcast`.`total_count` + `podcast`.`total_skip`) %s ?)', $operator_sql);
                    $parameters[] = $input;
                    break;
                case 'myplayed_times':
                    $my_type = 'podcast';
                    if (!array_key_exists('myplayed', $table)) {
                        $table['myplayed'] = '';
                    }

                    $table['myplayed'] .= (strpos($table['myplayed'], "myplayed_" . $my_type . "_" . $search_user_id))
                        ? ""
                        : "LEFT JOIN " . PlayHistorySubquery::count($my_type, ['stream'], $search_user_id) . " AS `myplayed_" . $my_type . "_" . $search_user_id . "` ON `podcast`.`id` = `myplayed_" . $my_type . "_" . $search_user_id . "`.`object_id` AND `myplayed_" . $my_type . "_" . $search_user_id . "`.`object_type` = '" . $my_type . "'";
                    $where[]      = "IFNULL(`myplayed_" . $my_type . "_" . $search_user_id . sprintf('`.`total`, 0) %s ?', $operator_sql);
                    $parameters[] = $input;
                    break;
                case 'myskipped_times':
                    $my_type = 'podcast_episode';
                    if (!array_key_exists('myskipped', $table)) {
                        $table['myskipped'] = '';
                    }

                    $table['myskipped'] .= (strpos($table['myskipped'], "myskipped_" . $my_type . "_" . $search_user_id))
                        ? ""
                        : "LEFT JOIN " . PlayHistorySubquery::count($my_type, ['skip'], $search_user_id) . " AS `myskipped_" . $my_type . "_" . $search_user_id . "` ON `podcast_episode`.`id` = `myskipped_" . $my_type . "_" . $search_user_id . "`.`object_id` AND `myskipped_" . $my_type . "_" . $search_user_id . "`.`object_type` = '" . $my_type . "' ";
                    $where[]                 = "`myskipped_" . $my_type . "_" . $search_user_id . sprintf('`.`total` %s ?', $operator_sql);
                    $parameters[]            = $input;
                    $join['podcast_episode'] = true;
                    break;
                case 'myplayed_or_skipped_times':
                    $my_type = 'podcast_episode';
                    if (!array_key_exists('myplayed_or_skip', $table)) {
                        $table['myplayed_or_skip'] = '';
                    }

                    $table['myplayed_or_skip'] .= (strpos($table['myplayed_or_skip'], "myplayed_or_skip_" . $my_type . "_" . $search_user_id))
                        ? ""
                        : "LEFT JOIN " . PlayHistorySubquery::count($my_type, ['stream', 'skip'], $search_user_id) . " AS `myplayed_or_skip_" . $my_type . "_" . $search_user_id . "` ON `podcast_episode`.`id` = `myplayed_or_skip_" . $my_type . "_" . $search_user_id . "`.`object_id` AND `myplayed_or_skip_" . $my_type . "_" . $search_user_id . "`.`object_type` = '" . $my_type . "'";
                    $where[]                 = "`myplayed_or_skip_" . $my_type . "_" . $search_user_id . sprintf('`.`total` %s ?', $operator_sql);
                    $parameters[]            = $input;
                    $join['podcast_episode'] = true;
                    break;
                case 'play_skip_ratio':
                    $where[]      = sprintf('(((`podcast`.`total_count`/GREATEST(`podcast`.`total_skip`, 1)) * 100) %s ?)', $operator_sql);
                    $parameters[] = $input;
                    break;
                case 'other_user':
                    $other_userid = (int) $input;
                    if ($operator_sql == 'userflag') {
                        $where[] = sprintf("`favorite_podcast_%s`.`user` = %s AND `favorite_podcast_%s`.`object_type` = 'podcast'", $other_userid, $other_userid, $other_userid);
                        // flag once per user
                        if (!array_key_exists('favorite', $table)) {
                            $table['favorite'] = '';
                        }

                        $table['favorite'] .= (strpos($table['favorite'], 'favorite_podcast_' . $other_userid))
                            ? ""
                            : sprintf("LEFT JOIN (SELECT `object_id`, `object_type`, `user` FROM `user_flag` WHERE `user` = %s) AS `favorite_podcast_%s` ON `podcast`.`id` = `favorite_podcast_%s`.`object_id` AND `favorite_podcast_%s`.`object_type` = 'podcast'", $other_userid, $other_userid, $other_userid, $other_userid);
                    } else {
                        $column  = 'id';
                        $my_type = 'podcast';
                        $unrated = ($operator_sql == 'unrated');
                        $where[] = ($unrated) ? "`" . $my_type . sprintf("`.`%s` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = '", $column) . $my_type . sprintf("' AND `rating`.`user` = %s)", $other_userid) : "`rating_" . $my_type . "_" . $other_userid . sprintf('`.%s AND `rating_', $operator_sql) . $my_type . "_" . $other_userid . sprintf('`.`user` = %s AND `rating_', $other_userid) . $my_type . "_" . $other_userid . "`.`object_type` = '" . $my_type . "'";
                        // rating once per user
                        if (!array_key_exists('rating', $table)) {
                            $table['rating'] = '';
                        }

                        $table['rating'] .= (strpos($table['rating'], "rating_" . $my_type . "_" . $other_userid))
                            ? ""
                            : "LEFT JOIN `rating` AS `rating_" . $my_type . "_" . $other_userid . "` ON `rating_" . $my_type . "_" . $other_userid . "`.`object_type` = '" . $my_type . "' AND `rating_" . $my_type . "_" . $other_userid . sprintf('`.`object_id` = `%s`.`%s` AND `rating_', $my_type, $column) . $my_type . "_" . $other_userid . "`.`user` = " . $other_userid;
                    }

                    break;
                case 'myplayed':
                    $my_type      = 'podcast';
                    $operator_sql = ((int) $operator_sql === 0) ? 'IS NULL' : 'IS NOT NULL';
                    // played once per user
                    if (!array_key_exists('myplayed', $table)) {
                        $table['myplayed'] = '';
                    }

                    $table['myplayed'] .= (strpos($table['myplayed'], "myplayed_" . $my_type . "_" . $search_user_id))
                        ? ""
                        : "LEFT JOIN " . PlayHistorySubquery::exists($my_type, ['stream'], $search_user_id) . " AS `myplayed_" . $my_type . "_" . $search_user_id . "` ON `podcast`.`id` = `myplayed_" . $my_type . "_" . $search_user_id . "`.`object_id` AND `myplayed_" . $my_type . "_" . $search_user_id . "`.`object_type` = '" . $my_type . "'";
                    $where[] = "`myplayed_" . $my_type . "_" . $search_user_id . ('`.`object_id` ' . $operator_sql);
                    break;
                case 'added':
                    $input                   = strtotime((string) $input);
                    $where[]                 = sprintf('`podcast_episode`.`addition_time` %s ?', $operator_sql);
                    $parameters[]            = $input;
                    $join['podcast_episode'] = true;
                    break;
                case 'updated':
                    $input                   = strtotime((string) $input);
                    $where[]                 = sprintf('`podcast_episode`.`update_time` %s ?', $operator_sql);
                    $parameters[]            = $input;
                    $join['podcast_episode'] = true;
                    break;
                default:
                    debug_event(self::class, 'ERROR! rule not found: ' . $rule[0], 3);
                    break;
            } // switch on ruletype
        } // foreach rule

        return ['where' => $where, 'having' => []];
    }
}
