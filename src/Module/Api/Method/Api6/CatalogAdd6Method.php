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

namespace Ampache\Module\Api\Method\Api6;

use Ampache\Module\Api\Api6;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Json6_Data;
use Ampache\Module\Api\Xml6_Data;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Catalog\Catalog_local;
use Ampache\Repository\Model\Catalog;
use Ampache\Repository\Model\User;

/**
 * Class CatalogAdd6Method
 * @package Lib\Api6Methods
 */
final class CatalogAdd6Method
{
    public const ACTION = 'catalog_add';

    /**
     * catalog_add
     * MINIMUM_API_VERSION=6.0.0
     *
     * Create a new catalog
     *
     * name = (string) catalog_name
     * path = (string) URL or folder path for your catalog
     * type = (string) catalog_type default: local ('local', 'beets', 'remote', 'subsonic', 'seafile', 'beetsremote') //optional
     * media_type = (string) Default: 'music' ('music', 'podcast', 'video') //optional
     * file_pattern = (string) Pattern used identify tags from the file name. Default '%T - %t' //optional
     * folder_pattern = (string) Pattern used identify tags from the folder name. Default '%a/%A' //optional
     * username = (string) login to remote catalog ('remote', 'subsonic', 'seafile') //optional
     * password = (string) password to remote catalog ('remote', 'subsonic', 'seafile', 'beetsremote') //optional
     *
     * @param array{
     *     name: string,
     *     path: string,
     *     type?: string,
     *     beetsdb?: string,
     *     media_type?: string,
     *     file_pattern?: string,
     *     folder_pattern?: string,
     *     username?: string,
     *     password?: string,
     *     api_format: string,
     *     auth: string,
     * } $input
     */
    public static function catalog_add(array $input, User $user): bool
    {
        if (!Api6::check_access(AccessTypeEnum::INTERFACE, AccessLevelEnum::MANAGER, $user->id, self::ACTION, $input['api_format'])) {
            return false;
        }
        if (!Api6::check_parameter($input, ['name', 'path'], self::ACTION)) {
            return false;
        }

        $path           = (string) $input['path'];
        $name           = (string) $input['name'];
        $type           = (string) ($input['type'] ?? 'local');
        $rename_pattern = (string) ($input['file_pattern'] ?? '%T - %t');
        $sort_pattern   = (string) ($input['folder_pattern'] ?? '%a/%A');
        $username       = (isset($input['username'])) ? (string) $input['username'] : null;
        $password       = (isset($input['password'])) ? (string) $input['password'] : null;
        $gather_types   = (string) ($input['media_type'] ?? 'music');
        if (in_array($gather_types, ['clip', 'tvshow', 'movie', 'personal_video'])) {
            $gather_types = 'video';
        }

        // confirm the correct data
        if (!in_array(strtolower($type), ['local', 'beets', 'remote', 'subsonic', 'seafile'])) {
            /* HINT: Requested object string/id/type ("album", "myusername", "some song title", 1298376) */
            Api6::error(ErrorCodeEnum::BAD_REQUEST, sprintf('Bad Request: %s', $type), self::ACTION, 'type', $input['api_format']);

            return false;
        }
        $is_remote = in_array($type, ['remote', 'subsonic', 'beetsremote', 'seafile']);
        if ($is_remote) {
            if (!$username) {
                Api6::error(ErrorCodeEnum::BAD_REQUEST, 'Bad Request', self::ACTION, 'username', $input['api_format']);

                return false;
            }
            if (!$password) {
                Api6::error(ErrorCodeEnum::BAD_REQUEST, 'Bad Request', self::ACTION, 'password', $input['api_format']);

                return false;
            }
        }
        $path_ok = ($is_remote)
            ? filter_var(urldecode($path), FILTER_VALIDATE_URL)
            : Catalog_local::check_path($path);
        if (!$path_ok) {
            /* HINT: Requested object string/id/type ("album", "myusername", "some song title", 1298376) */
            Api6::error(ErrorCodeEnum::BAD_REQUEST, sprintf('Bad Request: %s', $path), self::ACTION, 'path', $input['api_format']);

            return false;
        }

        $object = [
            'name' => $name,
            'path' => $path, // local, beets
            'uri' => $path, // remote, subsonic, beetsremote
            'type' => $type,
            'rename_pattern' => $rename_pattern,
            'sort_pattern' => $sort_pattern,
            'gather_media' => $gather_types,
            'username' => $username,
            'password' => $password,
        ];
        if ($type == 'seafile') {
            $object['library_name'  ] = $name;
            $object['server_uri']     = $path;
            $object['api_call_delay'] = 250;
        }
        if ($type == 'beetsdb') {
            $object['beetsdb'] = (string) ($input['beetsdb'] ?? '');
        }

        // create it then retrieve it
        $catalog_id = Catalog::create($object);
        if ($catalog_id == 0) {
            Api6::error(ErrorCodeEnum::BAD_REQUEST, 'Bad Request', self::ACTION, 'system', $input['api_format']);

            return false;
        }

        // a catalog missing from the default group is hidden from everyone while catalog_filter is on
        Catalog::add_catalog_filter_group_map($catalog_id);

        $catalog = Catalog::create_from_id($catalog_id);
        if ($catalog === null) {
            Api6::empty(null, $input['api_format']);

            return false;
        }
        $results = [$catalog->id];

        ob_end_clean();
        switch ($input['api_format']) {
            case 'json':
                echo Json6_Data::catalogs($results, false);
                break;
            default:
                echo Xml6_Data::catalogs($results, $user);
        }

        return true;
    }
}
