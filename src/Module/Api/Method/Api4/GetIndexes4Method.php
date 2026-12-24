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

namespace Ampache\Module\Api\Method\Api4;

use Ampache\Config\AmpConfig;
use Ampache\Module\Api\Api;
use Ampache\Module\Api\Api4;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class GetIndexes4Method implements MethodInterface
{
    public const string ACTION = 'get_indexes';

    public function __construct(
        private StreamFactoryInterface $streamFactory,
    ) {}

    /**
     * get_indexes
     * MINIMUM_API_VERSION=400001
     *
     * This takes a collection of inputs and returns ID + name for the object type
     *
     * type = (string) 'song', 'album', 'artist', 'album_artist', 'playlist', 'podcast', 'podcast_episode', 'share', 'video'
     * filter = (string) //optional
     * exact = (integer) 0,1, if true filter is exact rather then fuzzy //optional
     * add = $browse->set_api_filter(date) //optional
     * update = $browse->set_api_filter(date) //optional
     * include = (integer) 0,1 include songs if available for that object //optional
     * offset = (integer) //optional
     * limit = (integer) //optional
     * hide_search = (integer) 0,1, if true do not include searches/smartlists in the result //optional
     *
     * @param array{
     *     type: string,
     *     filter?: string,
     *     hide_search?: int,
     *     exact?: int,
     *     add?: string,
     *     update?: string,
     *     include?: int,
     *     offset?: int,
     *     limit?: int,
     *     cond?: string,
     *     sort?: string,
     *     api_format: string,
     *     auth: string,
     * } $input
     * @param 4 $apiVersion
     */
    public function handle(
        GatekeeperInterface $gatekeeper,
        ResponseInterface $response,
        ApiOutputInterface $output,
        array $input,
        User $user,
        int $apiVersion,
    ): ResponseInterface {
        if (!Api4::check_parameter($input, ['type'], self::ACTION)) {
            return $response;
        }

        $album_artist = (strtolower((string) $input['type']) == 'album_artist');
        $type         = ($album_artist) ? 'artist' : strtolower((string) $input['type']);

        if (!AmpConfig::get('allow_video') && $type == 'video') {
            Api4::message('error', 'Access Denied: allow_video is not enabled.', '400', $input['api_format']);

            return $response;
        }

        if (!AmpConfig::get('podcast') && ($type == 'podcast' || $type == 'podcast_episode')) {
            Api4::message('error', 'Access Denied: podcast features are not enabled.', '400', $input['api_format']);

            return $response;
        }

        if (!AmpConfig::get('share') && $type == 'share') {
            Api4::message('error', 'Access Denied: sharing features are not enabled.', '400', $input['api_format']);

            return $response;
        }

        $include = (array_key_exists('include', $input) && (int) $input['include'] == 1);
        $hide    = (array_key_exists('hide_search', $input) && (int) $input['hide_search'] == 1) || AmpConfig::get('hide_search', false);

        if (!in_array(strtolower($type), ['song', 'album', 'artist', 'album_artist', 'playlist', 'podcast', 'podcast_episode', 'share', 'video'])) {
            Api4::message('error', 'Incorrect object type' . ' ' . $type, '401', $input['api_format']);

            return $response;
        }

        $browse = Api::getBrowse($user);
        if (
            $type === 'playlist'
            && $hide === false
        ) {
            $browse->set_type('playlist_search');
        } elseif ($album_artist) {
            $browse->set_type('album_artist');
        } else {
            $browse->set_type($type);
        }

        if ($type === 'catalog') {
            $browse->set_filter('user', $user->getId());
        }

        $browse->set_sort('name', 'ASC', false);
        $method = (array_key_exists('exact', $input) && (int) $input['exact'] == 1)
            ? 'exact_match'
            : 'alpha_match';
        $browse->set_api_filter($method, $input['filter'] ?? '');
        $browse->set_api_filter('add', $input['add'] ?? '');
        $browse->set_api_filter('update', $input['update'] ?? '');
        if ($type == 'playlist') {
            $browse->set_filter('playlist_open', $user->getId());
        }

        $results = $browse->get_objects();

        $output->setOffset($apiVersion, $input['offset'] ?? 0);
        $output->setLimit($apiVersion, $input['limit'] ?? 0);

        return $response->withBody(
            $this->streamFactory->createStream(
                $output->indexes($apiVersion, $results, $type, $user, $input['auth'], true, $include)
            )
        );
    }
}
