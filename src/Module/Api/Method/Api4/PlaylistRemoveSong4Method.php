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

use Ampache\Module\Api\Api4;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

final class PlaylistRemoveSong4Method implements MethodInterface
{
    public const string ACTION = 'playlist_remove_song';

    /**
     * playlist_remove_song
     * MINIMUM_API_VERSION=380001
     * CHANGED_IN_API_VERSION=400001
     * CHANGED_IN_API_VERSION=420000
     *
     * This removes a song from a playlist using track number in the list or song ID.
     * Pre-400001 the api required 'track' instead of 'song'.
     * 420000+: added clear to allow you to clear a playlist without getting all the tracks.
     *
     * filter = (string) UID of playlist
     * song = (string) UID of song to remove from the playlist //optional
     * track = (string) track number to remove from the playlist //optional
     * clear = (integer) 0,1 Clear the whole playlist //optional, default = 0
     *
     * @param array{
     *     filter: string,
     *     song?: string,
     *     track?: string,
     *     clear?: int,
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
        if (!Api4::check_parameter($input, ['filter'], self::ACTION)) {
            return $response;
        }
        ob_end_clean();
        $playlist = new Playlist((int) $input['filter']);
        // a missing playlist answers as an access failure
        if ($playlist->isNew()) {
            Api4::message('error', 'Access denied to this playlist', '401', $input['api_format']);

            return $response;
        }

        if (!$playlist->has_collaborate($user)) {
            Api4::message('error', 'Access denied to this playlist', '401', $input['api_format']);

            return $response;
        }

        if (array_key_exists('clear', $input) && (int) $input['clear'] === 1) {
            $playlist->delete_all();
            Api4::message('success', 'all songs removed from playlist', null, $input['api_format']);
        } elseif (array_key_exists('song', $input)) {
            $song = (int) scrub_in((string) $input['song']);
            if (!$playlist->has_item($song)) {
                Api4::message('error', 'Song not found in playlist', '404', $input['api_format']);

                return $response;
            }
            $playlist->delete_song($song);
            $playlist->regenerate_track_numbers();
            Api4::message('success', 'song removed from playlist', null, $input['api_format']);
        } elseif (array_key_exists('track', $input)) {
            $track = (int) scrub_in((string) $input['track']);
            if (!$playlist->has_item(null, $track)) {
                Api4::message('error', 'Track ID not found in playlist', '404', $input['api_format']);

                return $response;
            }
            $playlist->delete_track_number($track);
            $playlist->regenerate_track_numbers();
            Api4::message('success', 'song removed from playlist', null, $input['api_format']);
        }

        return $response;
    }
}
