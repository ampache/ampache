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

namespace Ampache\Module\Authentication\Ldap;

use Ampache\Config\AmpConfig;
use LDAP\Connection;
use LDAP\Result;

/**
 * This class handles all the contacts with a LDAP server
 */
class Ldap
{
    /**
     * Constructor
     *
     * This should never be called
     */
    public function __construct()
    {
        debug_event(self::class, '__construct has been called. This should not happen', 2);
    }

    /**
     * auth
     *
     * This handles authentication against a LDAP server.
     *
     * @return array{
     *     success: bool,
     *     type?: string,
     *     username?: string,
     *     name?: string,
     *     email?: string,
     *     error?: string
     * }
     */
    public static function auth(string $username, string $password): array
    {
        // an empty password makes the user bind anonymous, which many servers accept
        if ($password === '') {
            return [
                'success' => false,
                'error' => 'empty password',
            ];
        }

        try {
            $link = self::_connect();
            self::_bind($link);

            /* Search for the user with given base_dn, filter, objectclass and username */

            if (!$filter = AmpConfig::get('ldap_filter')) {
                throw new LdapException('Required configuration value missing: ldap_filter');
            }

            if (!$objectclass = AmpConfig::get('ldap_objectclass')) {
                throw new LdapException('Required configuration value missing: ldap_objectclass');
            }

            $search = self::build_search((string) $filter, (string) $objectclass, $username);
            debug_event(self::class, 'search: ' . $search, 5);

            if (!$base_dn = AmpConfig::get('ldap_search_dn')) {
                throw new LdapException('Required configuration value missing: ldap_search_dn');
            }

            $user_entry = self::_search($link, $base_dn, $search);
            $user_dn    = $user_entry['dn'];

            self::_bind($link, $user_dn, $password);

            /* Test if the user is in the required group (optional) */

            if ($group_dn = AmpConfig::get('ldap_require_group')) {
                $member_attribute = (string) AmpConfig::get('ldap_member_attribute', 'member');

                $group_infos = self::_read($link, $group_dn, [$member_attribute]);

                // check username and full distinguished name for membership
                $usernamePattern = sprintf('/^%s$/i', preg_quote($username, '/'));
                $userDnPattern   = sprintf('/^%s$/i', preg_quote((string) $user_dn, '/'));
                if (!preg_grep($usernamePattern, $group_infos[$member_attribute]) && !preg_grep($userDnPattern, $group_infos[$member_attribute])) {
                    throw new LdapException(sprintf('`%s` is not member of the group `%s`', $username, $group_dn));
                }
            }

            // Obtain name and email field. Reconstruct name field to allow custom things like "givenName sn"
            $name_field = AmpConfig::get('ldap_name_field', 'cn');
            $name       = $user_entry[strtolower((string) $name_field)][0];

            $email_field = AmpConfig::get('ldap_email_field', 'mail');
            $email       = $user_entry[strtolower((string) $email_field)][0];

            $return_value = [
                'success' => true,
                'type' => 'ldap',
                'username' => $username,
                'name' => $name,
                'email' => $email
            ];

            if (($state_field = AmpConfig::get('ldap_state_field')) !== null) {
                $return_value['state'] = $user_entry[strtolower((string) $state_field)][0];
            }

            if (($city_field = AmpConfig::get('ldap_city_field')) !== null) {
                $return_value['city'] = $user_entry[strtolower((string) $city_field)][0];
            }

            if (($avatar_field = AmpConfig::get('ldap_avatar_field')) !== null) {
                $return_value['avatar'] = [
                    'data' => $user_entry[strtolower((string) $avatar_field)][0],
                    'mime' => AmpConfig::get('ldap_avatar_mime', 'image/jpeg'),
                ];
            }
        } catch (LdapException $ldapException) {
            $message = $ldapException->getMessage();

            debug_event(self::class, 'Error during authentication: ' . $message, 3);

            $return_value = [
                'success' => false,
                'error' => $message
            ];
        }

        if (isset($link)) {
            self::_unbind($link);
        }

        debug_event(self::class, 'Return value of authentication: ' . json_encode($return_value), 5);

        return $return_value;
    }

    /**
     * Builds the LDAP search filter, escaping the untrusted username so it cannot alter the filter.
     *
     * `%v` in the configured filter is replaced with the escaped username; the legacy form treats the whole
     * configured value as an attribute name and builds `(attr=username)`. Either way the username is passed
     * through ldap_escape() first, so filter metacharacters like `*`, `(`, `)` and `\\` are inert.
     */
    public static function build_search(string $filter, string $objectclass, string $username): string
    {
        $escaped = ldap_escape($username, '', LDAP_ESCAPE_FILTER);
        $filter  = (str_contains($filter, '%v'))
            ? str_replace('%v', $escaped, $filter)
            : sprintf('(%s=%s)', $filter, $escaped);

        return sprintf('(&(objectclass=%s)%s)', $objectclass, $filter);
    }

    /**
     * array_filter_key
     *
     * @param array<array-key, mixed> $array
     * @param callable-string $callback
     * @return array<array-key, mixed>
     */
    private static function _array_filter_key(array $array, string $callback): array
    {
        return array_filter($array, $callback, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Binds to the LDAP
     * @throws LdapException
     */
    private static function _bind(Connection $link, ?string $username = null, ?string $password = null): void
    {
        if ($username === null && $password === null) {
            $username = AmpConfig::get('ldap_username', '');
            $password = AmpConfig::get('ldap_password', '');
        }

        debug_event(self::class, sprintf('binding with username `%s`', $username), 5);

        if (!ldap_bind($link, $username, $password)) {
            throw new LdapException(sprintf('Could not bind to server using username `%s`', $username));
        }
    }

    /**
     * _clean_search_results
     *
     * This function is here to return a real array {number} => {field} => {value array}
     * instead of the custom LDAP search results provided by the ldap_* library.
     * @param array<array-key, mixed> $searchresult
     * @return array<array-key, mixed>
     */
    private static function _clean_search_results(array $searchresult): array
    {
        $sr_clean = [];

        foreach (self::_array_filter_key($searchresult, 'is_int') as $key => $result) {
            $sr_clean[$key] = [];

            foreach ($result as $field => $values) {
                if ($field == 'count' || is_int($field)) {
                    continue;
                }

                if ($field == 'dn') {
                    $sr_clean[$key][$field] = $values;
                } else {
                    $sr_clean[$key][$field] = self::_array_filter_key($values, 'is_int');
                }
            }
        }

        return $sr_clean;
    }

    /**
     * Connect to the LDAP
     * Note: This does not open a connection. It checks whether
     * the given parameters are plausible and can be used to open a
     * connection as soon as one is needed.
     * @throws LdapException
     */
    private static function _connect(): Connection
    {
        if (!$url = AmpConfig::get('ldap_url')) {
            throw new LdapException('Required configuration value missing: ldap_url');
        }

        if (!$link = ldap_connect($url)) {
            throw new LdapException('Could not connect to ' . $url);
        }

        $protocol_version = AmpConfig::get('ldap_protocol_version', 3);
        if (!ldap_set_option($link, LDAP_OPT_PROTOCOL_VERSION, $protocol_version)) {
            throw new LdapException('Could not set option PROTOCOL_VERSION to ' . $protocol_version);
        }

        // AD and Samba answer a search from the domain root with referrals, which fail as "Operations error"
        ldap_set_option($link, LDAP_OPT_REFERRALS, 0);

        if (AmpConfig::get('ldap_start_tls', "false") != "false" && !ldap_start_tls($link)) {
            throw new LdapException('Could not use StartTLS');
        }

        return $link;
    }

    /**
     * Read attributes for a DN from the LDAP
     * @param string[] $attrs
     * @return array<array-key, mixed>
     * @throws LdapException
     */
    private static function _read(Connection $link, string $base_dn, array $attrs = [], string $filter = 'objectClass=*'): array
    {
        $attrs_json = json_encode($attrs);
        debug_event(self::class, sprintf('reading attributes %s in `%s`', $attrs_json, $base_dn), 5);

        $result = ldap_read($link, $base_dn, $filter, $attrs);
        if (!$result instanceof Result) {
            throw new LdapException(sprintf('Could not read attributes `%s` for dn `%s`', $attrs_json, $base_dn));
        }

        if (!$infos = ldap_get_entries($link, $result)) {
            throw new LdapException(sprintf('Empty search result for dn `%s`', $base_dn));
        }

        $entry = $infos[0];
        if (!is_array($entry)) {
            throw new LdapException(sprintf('Malformed search result for dn `%s`', $base_dn));
        }

        return $entry;
    }

    /**
     * Search for a DN in the LDAP
     * @return array<array-key, mixed>
     * @throws LdapException
     */
    private static function _search(Connection $link, string $base_dn, string $filter, bool $only_one_result = true): array
    {
        debug_event(self::class, sprintf('searching in `%s` for `%s`', $base_dn, $filter), 5);

        $result = ldap_search($link, $base_dn, $filter);
        if (!$result instanceof Result) {
            throw new LdapException(ldap_errno($link));
        }

        $entries = ldap_get_entries($link, $result) ?: [];

        $entries = self::_clean_search_results($entries);

        if ($only_one_result) {
            if (count($entries) < 1) {
                throw new LdapException(sprintf('Empty search results for filter `%s`', $filter));
            }

            if (count($entries) > 1) {
                throw new LdapException(sprintf('Too many search results for filter `%s`', $filter));
            }

            return $entries[0];
        }

        return $entries;
    }

    /**
     * Unbinds from the LDAP
     */
    private static function _unbind(Connection $link): void
    {
        ldap_unbind($link);
    }
}
