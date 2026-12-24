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

namespace Ampache\Module\Api\Method\Api3;

use Ampache\Config\AmpConfig;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Api\Xml3_Data;
use Ampache\Module\Catalog\Catalog;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

final class PlaylistAddSong3Method implements MethodInterface
{
    public const string ACTION = 'playlist_add_song';

    /**
     * playlist_add_song
     * This adds a song to a playlist
     *
     * @param array{
     *     filter: string,
     *     song: string,
     *     check?: int,
     *     api_format: string,
     *     auth: string,
     * } $input
     * @param 3 $apiVersion
     */
    public function handle(
        GatekeeperInterface $gatekeeper,
        ResponseInterface $response,
        ApiOutputInterface $output,
        array $input,
        User $user,
        int $apiVersion,
    ): ResponseInterface {
        ob_end_clean();
        $playlist = new Playlist((int) $input['filter']);
        $song     = (int) $input['song'];
        // a missing playlist answers as an access failure
        if ($playlist->isNew()) {
            echo Xml3_Data::error(401, 'Access denied to this playlist.');

            return $response;
        }

        if (!$playlist->has_collaborate()) {
            echo Xml3_Data::error(401, 'Access denied to this playlist.');
        } elseif (AmpConfig::get('catalog_filter') && !Catalog::has_access(new Song($song)->catalog, $user->getId())) {
            echo Xml3_Data::error(404, 'Not Found');
        } else {
            $playlist->add_songs([$song]);
            echo Xml3_Data::success();
        }

        return $response;
    }
}
