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

final class VideoSearch implements SearchInterface
{
    /**
     * Handles the generation of the SQL for video searches.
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
            function (array $rules) use ($search, &$parameters): array {
                return $this->evaluateRules($rules, $search, $parameters);
            },
        );

        $where      = $combined['where'];
        $where_sql  = $combined['where_sql'];
        $having_sql = $combined['having_sql'];

        $join['catalog_map'] = $catalog_filter;
        $join['catalog']     = $catalog_disable || $catalog_filter;

        if ($join['catalog']) {
            $table['1_catalog'] = "LEFT JOIN `catalog` AS `catalog_se` ON `catalog_se`.`id` = `video`.`catalog`";
            if ($catalog_disable) {
                if ($where_sql !== '' && $where_sql !== '0') {
                    $where_sql = "(" . $where_sql . ") AND `catalog_se`.`enabled` = '1' AND `video`.`enabled` = 1";
                } else {
                    $where_sql = "`catalog_se`.`enabled` = '1' AND `video`.`enabled` = 1";
                }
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
        $table_sql = implode(' ', $table);
        $group_sql = implode(',', $group);

        return [
            'base' => 'SELECT DISTINCT(`video`.`id`), `video`.`file`, `video`.`time`, `video`.`weight` FROM `video`',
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
     * @param list<array<int, mixed>> $rules
     * @param array<int, mixed> $parameters
     * @return array{where: string[], having: string[]}
     */
    private function evaluateRules(array $rules, Search $search, array &$parameters): array
    {
        $where = [];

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
                case 'file':
                    if ($operator_sql === 'NOT SOUNDS LIKE') {
                        $where[] = "NOT (`video`.`file` SOUNDS LIKE ?)";
                    } else {
                        $where[] = sprintf('`video`.`file` %s ?', $operator_sql);
                    }

                    $parameters[] = $input;
                    break;
                case 'id':
                    $where[]      = sprintf('`video`.`id` %s ?', $operator_sql);
                    $parameters[] = $input;
                    break;
                default:
                    debug_event(self::class, 'ERROR! rule not found: ' . $rule[0], 3);
                    break;
            } // switch on ruletype
        } // foreach rule

        return ['where' => $where, 'having' => []];
    }
}
