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

use Ampache\Config\AmpConfig;
use Ampache\Module\Api\Api;
use Ampache\Module\Api\Api6;
use Ampache\Module\Api\ApiVisibility;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\System\Plugin\PluginTypeEnum;
use Ampache\Plugin\PluginGetMetadataInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Label;
use Ampache\Repository\Model\Plugin;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;

/**
 * Class GetExternalMetadata6Method
 * @package Lib\Api6Methods
 */
final class GetExternalMetadata6Method
{
    public const ACTION = 'get_external_metadata';

    /**
     * get_external_metadata
     * MINIMUM_API_VERSION=6.6.7
     *
     * Return External plugin metadata searching by object id and type
     *
     * filter = (string) album id, artist id or song id
     * type = (string) 'song', 'artist', 'album', 'label'
     *
     * @param array{
     *     filter: string,
     *     type: string,
     *     api_format: string,
     *     auth: string,
     * } $input
     */
    public static function get_external_metadata(array $input, User $user): bool
    {
        if (!Api6::check_parameter($input, ['type', 'filter'], self::ACTION)) {
            return false;
        }
        $type      = (string) $input['type'];
        $object_id = (int) $input['filter'];
        // confirm the correct data
        if (!in_array(strtolower($type), ['song', 'album', 'artist', 'label'])) {
            Api6::error(ErrorCodeEnum::BAD_REQUEST, sprintf('Bad Request: %s', $type), self::ACTION, 'type', $input['api_format']);

            return false;
        }

        if ($type == 'label' && !AmpConfig::get('label')) {
            Api6::error(ErrorCodeEnum::ACCESS_DENIED, 'Enable: label', self::ACTION, 'system', $input['api_format']);

            return false;
        }

        switch ($type) {
            case 'song':
                $libitem = new Song($object_id);
                $data    = [
                    'artist' => $libitem->get_parent_fullname(),
                    'song' => $libitem->get_fullname(),
                    'mb_trackid' => $libitem->mbid,
                ];
                break;
            case 'album':
                $libitem = new Album($object_id);
                $data    = [
                    'albumartist' => $libitem->get_parent_fullname(),
                    'album' => $libitem->get_fullname(true),
                    'mb_albumid_group' => $libitem->mbid_group,
                ];
                break;
            case 'artist':
                $libitem = new Artist($object_id);
                $data    = [
                    'artist' => $libitem->get_fullname(),
                    'mb_artistid' => $libitem->mbid,
                ];
                break;
            case 'label':
                $libitem = new Label($object_id);
                $data    = [
                    'label' => $libitem->get_fullname(),
                    'mb_labelid' => $libitem->mbid,
                ];
        }
        if (
            !isset($data)
            || !isset($libitem)
            || $libitem->isNew()
            || (($libitem instanceof Song || $libitem instanceof Album) && !ApiVisibility::isMediaVisible($libitem, $user))
            || ($libitem instanceof Artist && !ApiVisibility::isArtistVisible($libitem->getId(), $user))
        ) {
            Api6::error(ErrorCodeEnum::BAD_REQUEST, sprintf('Bad Request: %s', $type), self::ACTION, 'filter', $input['api_format']);

            return false;
        }

        $results = [
            'object_id' => $object_id,
            'object_type' => $type,
            'plugin' => [],
        ];
        $plugin_names = Plugin::get_plugins(PluginTypeEnum::METADATA_RETRIEVER);
        foreach ($plugin_names as $tag_source) {
            $plugin = new Plugin($tag_source);
            if (
                $plugin->_plugin instanceof PluginGetMetadataInterface
                && Plugin::get_plugin_version($plugin->_plugin->name) > 0
                && $plugin->load($user)
            ) {
                $results['plugin'][$tag_source] = $plugin->_plugin->get_metadata(
                    ['music', $type],
                    $data,
                );
                if ($results['plugin'][$tag_source] === []) {
                    unset($results['plugin'][$tag_source]);
                }
            }
        }
        if ($results['plugin'] === []) {
            Api6::empty($type, $input['api_format']);

            return false;
        }

        ob_end_clean();
        switch ($input['api_format']) {
            case 'json':
                echo json_encode($results, JSON_PRETTY_PRINT);
                break;
            default:
                echo Api::keyed_array($results);
        }

        return true;
    }
}
