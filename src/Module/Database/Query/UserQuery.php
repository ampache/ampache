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

final class UserQuery implements QueryInterface
{
    public const array FILTERS = [
        'access',
        'alpha_match',
        'disabled',
        'email',
        'equal',
        'exact_match',
        'follow_user',
        'followed_by',
        'follower_of',
        'fullname',
        'id',
        'like',
        'name',
        'not_like',
        'not_starts_with',
        'regex_match',
        'regex_not_match',
        'starts_with',
        'user',
        'username',
    ];

    protected string $base   = "SELECT %%SELECT%% FROM `user` ";
    protected string $select = "`user`.`id`";

    /** @var string[] $sorts */
    protected array $sorts = [
        'access',
        'city',
        'create_date',
        'disabled',
        'email',
        'follow_date',
        'fullname_public',
        'fullname',
        'id',
        'last_seen',
        'rand',
        'state',
        'username',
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
            case 'id':
                $filter_sql = " `user`.`id` IN (";
                foreach ($value as $uid) {
                    $filter_sql .= (int) $uid . ',';
                }

                $filter_sql = rtrim($filter_sql, ',') . ") AND ";
                break;
            case 'equal':
            case 'exact_match':
                $filter_sql = " (`user`.`fullname` = '" . Dba::escape($value) . "' OR `user`.`username` = '" . Dba::escape($value) . "' OR `user`.`email` = '" . Dba::escape($value) . "') AND ";
                break;
            case 'like':
            case 'alpha_match':
            case 'name':
                $filter_sql = " (`user`.`fullname` LIKE '%" . Dba::escape($value) . "%' OR `user`.`username` LIKE '%" . Dba::escape($value) . "%' OR `user`.`email` LIKE '%" . Dba::escape($value) . "%') AND ";
                break;
            case 'not_like':
                $filter_sql = $this->_no_name_field_matches("NOT LIKE '%" . Dba::escape($value) . "%'");
                break;
            case 'email':
            case 'fullname':
            case 'username':
                $filter_sql = sprintf(" `user`.`%s` LIKE '%%%s%%' AND ", $filter, Dba::escape($value));
                break;
            case 'regex_match':
                if (!empty($value)) {
                    $filter_sql = " (`user`.`fullname` REGEXP '" . Dba::escape($value) . "' OR "
                        . "`user`.`username` REGEXP '" . Dba::escape($value) . "' OR "
                        . "`user`.`email` REGEXP '" . Dba::escape($value) . "') AND ";
                }

                break;
            case 'regex_not_match':
                if (!empty($value)) {
                    $filter_sql = $this->_no_name_field_matches("NOT REGEXP '" . Dba::escape($value) . "'");
                }

                break;
            case 'starts_with':
                $filter_sql = " (`user`.`fullname` LIKE '" . Dba::escape($value) . "%' OR `user`.`username` LIKE '" . Dba::escape($value) . "%' OR `user`.`email` LIKE '" . Dba::escape($value) . "%') AND ";
                break;
            case 'not_starts_with':
                $filter_sql = $this->_no_name_field_matches("NOT LIKE '" . Dba::escape($value) . "%'");
                break;
            case 'follow_user':
            case 'follower_of':
                // accounts following this user
                $query->set_join_and('INNER', '`user_follower`', '`user_follower`.`user`', '`user`.`id`', '`user_follower`.`follow_user`', (string) (int) $value, 100);
                break;
            case 'user':
            case 'followed_by':
                // accounts this user follows
                $query->set_join_and('INNER', '`user_follower`', '`user_follower`.`follow_user`', '`user`.`id`', '`user_follower`.`user`', (string) (int) $value, 100);
                break;
            case 'access':
            case 'disabled':
                $filter_sql = sprintf(' `user`.`%s` = ', $filter) . (int) $value . " AND ";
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
        // the follow date only exists once a follow filter has joined the follow
        $followed = array_any(['follower_of', 'follow_user', 'followed_by', 'user'], static fn(string $name): bool => $query->get_filter($name) !== null);
        $sql      = match ($field) {
            'follow_date' => ($followed) ? '`user_follower`.`follow_date`' : '',
            'access', 'city', 'create_date', 'disabled', 'email', 'fullname_public', 'fullname', 'id', 'last_seen', 'state', 'username', 'website' => sprintf('`user`.`%s`', $field),
            default => '',
        };

        if ($sql === '') {
            return '';
        }

        return sprintf('%s %s,', $sql, $order);
    }

    /**
     * A negative filter keeps an account only when no name field matches, a NULL field counting as no match
     */
    private function _no_name_field_matches(string $condition): string
    {
        return sprintf(
            " (COALESCE(`user`.`fullname`, '') %1\$s AND COALESCE(`user`.`username`, '') %1\$s AND COALESCE(`user`.`email`, '') %1\$s) AND ",
            $condition
        );
    }
}
