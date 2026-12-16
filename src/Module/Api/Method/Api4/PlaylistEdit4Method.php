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
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

final class PlaylistEdit4Method implements MethodInterface
{
    public const string ACTION = 'playlist_edit';

    /**
     * playlist_edit
     * MINIMUM_API_VERSION=400001
     * CHANGED_IN_API_VERSION=400003
     *
     * This modifies name and type of playlist.
     * Changed name and type to optional and the playlist id is mandatory
     *
     * filter = (string) UID of playlist
     * name = (string) 'new playlist name' //optional
     * type = (string) 'public', 'private' //optional
     * items = (string) comma-separated song_id's (replace existing items with a new object_id) //optional
     * tracks = (string) comma-separated playlisttrack numbers matched to items in order //optional
     * sort = (integer) 0,1 sort the playlist by 'Artist, Album, Song' //optional
     *
     * @param array{
     *     filter: string,
     *     name?: string,
     *     type?: string,
     *     owner?: int|string,
     *     items?: string,
     *     tracks?: string,
     *     sort?: int,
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
        $items = explode(',', html_entity_decode((string) ($input['items'] ?? '')));
        $order = explode(',', html_entity_decode((string) ($input['tracks'] ?? '')));
        $sort  = (int) ($input['sort'] ?? 0);
        // calculate whether we are editing the track order too
        $playlist_edit = [];
        if (count($items) == count($order)) {
            $playlist_edit = array_combine($order, $items);
        }

        ob_end_clean();
        $object_id = (int) $input['filter'];
        $playlist  = new Playlist($object_id);

        if ($playlist->isNew()) {
            Api4::message('error', 'The requested item was not found', '404', $input['api_format']);

            return $response;
        }

        // don't continue if you didn't actually get a playlist or the access level
        if (!$playlist->has_access($user)) {
            Api4::message('error', 'Access denied to this playlist', '401', $input['api_format']);

            return $response;
        }
        if (isset($input['type']) && !in_array($input['type'], ['private', 'public'], true)) {
            Api4::message('error', 'Bad Request: type', '400', $input['api_format']);

            return $response;
        }

        // every song must exist before a track is replaced, so a bad id cannot cost the list a track
        foreach ($playlist_edit as $track => $song) {
            if ($song > 0 && $track > 0 && (new Song((int) $song))->isNew()) {
                Api4::message('error', 'Library item not found', '404', $input['api_format']);

                return $response;
            }
        }

        $name = $input['name'] ?? $playlist->name;
        $type = $input['type'] ?? $playlist->type;
        // update name/type
        if ($name !== $playlist->name || $type !== $playlist->type) {
            $array = [
                "name" => $name,
                "playlist_type" => $type,
            ];
            $playlist->update($array);
        }
        $change_made = false;
        // update track order with new id's
        if (!empty($playlist_edit)) {
            foreach ($playlist_edit as $track => $song) {
                if ($song > 0 && $track > 0) {
                    $playlist->set_by_track_number((int) $song, (int) $track);
                    $change_made = true;
                }
            }
        }
        if ($sort > 0) {
            $playlist->sort_tracks();
            $change_made = true;
        }
        // if you didn't make any changes; tell me
        if (!($name || $type) && !$change_made) {
            Api4::message('error', 'Nothing was changed', '401', $input['api_format']);

            return $response;
        }
        Api4::message('success', 'playlist changes saved', null, $input['api_format']);

        return $response;
    }
}
