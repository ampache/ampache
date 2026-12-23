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

use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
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

    // a full name the account keeps private reads as NULL to everyone but an admin
    private const string PUBLIC_FULLNAME = 'IF(`user`.`fullname_public` = 1, `user`.`fullname`, NULL)';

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
     * The full name as the browsing user may read it
     */
    public static function fullname(bool $isAdmin): string
    {
        if ($isAdmin) {
            return '`user`.`fullname`';
        }

        return self::PUBLIC_FULLNAME;
    }

    /**
     * Only an admin may find or order accounts by their email or private full name. Without a login, the
     * default_auth_level every visitor gets decides, so a server that makes everyone an admin shows them.
     */
    public static function isAdmin(?int $userId): bool
    {
        if ($userId !== null && $userId <= 0) {
            $userId = null;
        }

        return Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN, $userId);
    }

    /**
     * The name fields the browsing user may search: the email stays with admins
     *
     * @return list<string>
     */
    public static function nameFields(bool $isAdmin): array
    {
        $fields = [self::fullname($isAdmin), '`user`.`username`'];
        if ($isAdmin) {
            $fields[] = '`user`.`email`';
        }

        return $fields;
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
        $filter_sql = '';
        $isAdmin    = self::isAdmin($query->user_id);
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
                $filter_sql = $this->_name_field_matches($isAdmin, "= '" . Dba::escape($value) . "'");
                break;
            case 'like':
            case 'alpha_match':
            case 'name':
                $filter_sql = $this->_name_field_matches($isAdmin, "LIKE '%" . Dba::escape($value) . "%'");
                break;
            case 'not_like':
                $filter_sql = $this->_no_name_field_matches(
                    $isAdmin,
                    "NOT LIKE '%" . Dba::escape($value) . "%'"
                );
                break;
            case 'email':
                // an email nobody else may read finds no account, rather than a filter dropped for all
                $filter_sql = ' FALSE AND ';
                if ($isAdmin) {
                    $filter_sql = " `user`.`email` LIKE '%" . Dba::escape($value) . "%' AND ";
                }

                break;
            case 'fullname':
                $filter_sql = ' ' . self::fullname($isAdmin) . " LIKE '%" . Dba::escape($value) . "%' AND ";
                break;
            case 'username':
                $filter_sql = " `user`.`username` LIKE '%" . Dba::escape($value) . "%' AND ";
                break;
            case 'regex_match':
                if (!empty($value)) {
                    $filter_sql = $this->_name_field_matches(
                        $isAdmin,
                        "REGEXP '" . Dba::escape($value) . "'"
                    );
                }

                break;
            case 'regex_not_match':
                if (!empty($value)) {
                    $filter_sql = $this->_no_name_field_matches(
                        $isAdmin,
                        "NOT REGEXP '" . Dba::escape($value) . "'"
                    );
                }

                break;
            case 'starts_with':
                $filter_sql = $this->_name_field_matches($isAdmin, "LIKE '" . Dba::escape($value) . "%'");
                break;
            case 'not_starts_with':
                $filter_sql = $this->_no_name_field_matches(
                    $isAdmin,
                    "NOT LIKE '" . Dba::escape($value) . "%'"
                );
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
        if ($field === 'email' && !self::isAdmin($query->user_id)) {
            return '';
        }

        // the follow date only exists once a follow filter has joined the follow
        $followed = array_any(['follower_of', 'follow_user', 'followed_by', 'user'], static fn(string $name): bool => $query->get_filter($name) !== null);
        $sql      = match ($field) {
            'follow_date' => ($followed) ? '`user_follower`.`follow_date`' : '',
            'fullname' => self::fullname(self::isAdmin($query->user_id)),
            'access', 'city', 'create_date', 'disabled', 'email', 'fullname_public', 'id', 'last_seen',
            'state', 'username', 'website' => sprintf('`user`.`%s`', $field),
            default => '',
        };

        if ($sql === '') {
            return '';
        }

        return sprintf('%s %s,', $sql, $order);
    }

    /**
     * A positive filter keeps an account when any name field matches
     */
    private function _name_field_matches(bool $isAdmin, string $condition): string
    {
        $matches = array_map(
            static fn(string $field): string => $field . ' ' . $condition,
            self::nameFields($isAdmin)
        );

        return ' (' . implode(' OR ', $matches) . ') AND ';
    }

    /**
     * A negative filter keeps an account only when no name field matches, a NULL field counting as no match
     */
    private function _no_name_field_matches(bool $isAdmin, string $condition): string
    {
        $matches = array_map(
            static fn(string $field): string => 'COALESCE(' . $field . ", '') " . $condition,
            self::nameFields($isAdmin)
        );

        return ' (' . implode(' AND ', $matches) . ') AND ';
    }
}
