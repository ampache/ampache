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
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Search;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;

/**
 * Class PlaylistAdd6Method
 * @package Lib\Api6Methods
 */
final class PlaylistAdd6Method
{
    public const ACTION = 'playlist_add';

    public const REST_ACTION = 'playlist_add_edit';

    /**
     * playlist_add
     * MINIMUM_API_VERSION=6.3.0
     *
     * This adds a song to a playlist, allowing different song parent types
     *
     * filter = (string) UID of playlist
     * id = (string) $object_id
     * object_type = (string) 'song', 'album', 'artist', 'playlist'
     * type = (string) DEPRECATED, use `object_type` instead. Will be removed in API9
     *
     * @param array{
     *     filter: string,
     *     id?: string,
     *     song?: string,
     *     object_type?: string,
     *     type?: string,
     *     api_format: string,
     *     auth: string,
     * } $input
     */
    public static function playlist_add(array $input, User $user): bool
    {
        $input['id']          = $input['song'] ?? $input['id'] ?? null;
        $input['object_type'] = $input['object_type'] ?? $input['type'] ?? null;
        if (!Api6::check_parameter($input, ['filter', 'id', 'object_type'], self::ACTION)) {
            return false;
        }
        ob_end_clean();
        $playlist    = new Playlist((int) $input['filter']);
        $object_id   = $input['id'];
        $object_type = (string) $input['object_type'];

        // confirm the correct data
        if (!$playlist->has_collaborate($user)) {
            Api6::error(ErrorCodeEnum::FAILED_ACCESS_CHECK, 'Require: 100', self::ACTION, 'account', $input['api_format']);

            return false;
        }

        if (!in_array(strtolower($object_type), ['song', 'album', 'artist', 'playlist'])) {
            Api6::error(ErrorCodeEnum::BAD_REQUEST, sprintf('Bad Request: %s', $object_type), self::ACTION, 'object_type', $input['api_format']);

            return false;
        }

        if ($object_type === 'playlist' && ((int) $object_id) === 0) {
            $object_id   = str_replace('smart_', '', (string) $object_id);
            $object_type = 'search';
        }

        $className = ObjectTypeToClassNameMapper::map($object_type);
        /** @var Artist|Album|Song|Playlist|Search $item */
        $item = new $className((int) $object_id);
        if ($item->isNew()) {
            /* HINT: Requested object string/id/type ("album", "myusername", "some song title", 1298376) */
            Api6::error(ErrorCodeEnum::NOT_FOUND, sprintf('Not Found: %s', $object_id), self::ACTION, 'id', $input['api_format']);

            return false;
        }

        // a private list you cannot see is not yours to expand into a playlist
        if (
            ($item instanceof Playlist || $item instanceof Search)
            && $item->type !== 'public'
            && !$item->has_collaborate($user)
        ) {
            /* HINT: Requested object string/id/type ("album", "myusername", "some song title", 1298376) */
            Api6::error(ErrorCodeEnum::NOT_FOUND, sprintf('Not Found: %s', $object_id), self::ACTION, 'id', $input['api_format']);

            return false;
        }

        $results = [];
        switch ($object_type) {
            case 'song':
                /** @var Song $item */
                $results = [$item->getId()];
                break;
            case 'album':
            case 'artist':
            case 'playlist':
            case 'search':
                /** @var Artist|Album|Playlist|Search $item */
                $results = $item->get_songs();
                break;
        }
        if ($results === []) {
            /* HINT: Requested object string/id/type ("album", "myusername", "some song title", 1298376) */
            Api6::error(ErrorCodeEnum::BAD_REQUEST, sprintf('Bad Request: %s', $object_id), self::ACTION, 'system', $input['api_format']);

            return false;
        }

        if ($playlist->add_songs($results)) {
            Api6::message('songs added to playlist', $input['api_format']);

            return true;
        }
        Api6::message('nothing was added to the playlist', $input['api_format']);

        return false;
    }

    /**
     * @param array{
     *     filter: string,
     *     id: string,
     *     type: string,
     *     api_format: string,
     *     auth: string,
     * } $input
     */
    public static function playlist_add_edit(array $input, User $user): bool
    {
        return self::playlist_add($input, $user);
    }
}
