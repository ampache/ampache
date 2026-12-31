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

use Ampache\Module\Database\Query\Search;
use Ampache\Module\Database\Query\UserQuery;

final class UserSearch implements SearchInterface
{
    /**
     * Handles the generation of the SQL for user searches.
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
        $table      = [];
        $join       = [];
        $parameters = [];

        $combined = RuleGroupCombiner::combine(
            $search->rules,
            $search->logic_operator ?? 'and',
            function (array $rules) use ($search, &$parameters): array {
                return $this->evaluateRules($rules, $search, $parameters);
            },
        );

        ksort($table);

        return [
            'base' => 'SELECT DISTINCT(`user`.`id`), `user`.`username` FROM `user`',
            'join' => $join,
            'where' => $combined['where'],
            'where_sql' => $combined['where_sql'],
            'table' => $table,
            'table_sql' => '',
            'group_sql' => '',
            'having_sql' => $combined['having_sql'],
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
        $where   = [];
        $isAdmin = UserQuery::isAdmin($search->search_user->getId());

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
                case 'name':
                case 'title':
                    // 'name' reads the user browse's name fields; 'title' is what a generic search sends
                    [$negative, $positive] = TagFilter::split($operator_sql);
                    $matches               = [];
                    foreach (UserQuery::nameFields($isAdmin) as $field) {
                        $matches[]    = sprintf("COALESCE(%s, '') %s ?", $field, $positive);
                        $parameters[] = $input;
                    }

                    $columns = implode(' OR ', $matches);

                    $where[] = ($negative)
                        ? sprintf('NOT (%s)', $columns)
                        : sprintf('(%s)', $columns);
                    break;
                case 'username':
                    $where[] = SetFilter::columnMatch('`user`.`username`', $operator_sql);

                    $parameters[] = $input;
                    break;
                case 'fullname':
                case 'email':
                    // a non-admin finds no account by email, where skipping the rule kept them all
                    if ($rule[0] === 'email' && !$isAdmin) {
                        $where[] = 'FALSE';
                        break;
                    }

                    $field = UserQuery::fullname($isAdmin);
                    if ($rule[0] === 'email') {
                        $field = '`user`.`email`';
                    }

                    // both columns are nullable, so a negative operator would drop a NULL row instead of matching it
                    $column = sprintf("COALESCE(%s, '')", $field);

                    $where[] = ($operator_sql === 'NOT SOUNDS LIKE')
                        ? sprintf('NOT (%s SOUNDS LIKE ?)', $column)
                        : sprintf('%s %s ?', $column, $operator_sql);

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
