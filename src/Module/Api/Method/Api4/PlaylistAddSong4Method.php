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
use Ampache\Module\Api\Api4;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Catalog\Catalog;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

final class PlaylistAddSong4Method implements MethodInterface
{
    public const string ACTION = 'playlist_add_song';

    /**
     * playlist_add_song
     * MINIMUM_API_VERSION=380001
     *
     * This adds a song to a playlist
     *
     * filter = (string) UID of playlist
     * song = (string) UID of song to add to playlist
     * check = (integer) 0,1 Check for duplicates //optional, default = 0
     *
     * @param array{
     *     filter: string,
     *     song: string,
     *     check?: int,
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
        if (!Api4::check_parameter($input, ['filter', 'song'], self::ACTION)) {
            return $response;
        }
        ob_end_clean();
        $playlist = new Playlist((int) $input['filter']);
        $song     = (int) $input['song'];
        // a missing playlist answers as an access failure
        if ($playlist->isNew()) {
            Api4::message('error', 'Access denied to this playlist', '401', $input['api_format']);

            return $response;
        }

        if (!$playlist->has_collaborate($user)) {
            Api4::message('error', 'Access denied to this playlist', '401', $input['api_format']);

            return $response;
        }
        // media in a catalog the caller is filtered from is refused like a missing id
        if (AmpConfig::get('catalog_filter') && !Catalog::has_access(new Song($song)->catalog, $user->getId())) {
            Api4::message('error', 'Not Found', '404', $input['api_format']);

            return $response;
        }

        if ((AmpConfig::get('unique_playlist') || (array_key_exists('check', $input) && (int) $input['check'] == 1)) && $playlist->has_item($song)) {
            Api4::message('error', "Can't add a duplicate item when check is enabled", '400', $input['api_format']);

            return $response;
        }
        $playlist->add_songs([$song]);
        Api4::message('success', 'song added to playlist', null, $input['api_format']);

        return $response;
    }
}
