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
use Ampache\Module\Api\Method\ArtVisibilityTrait;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Art\Art;
use Ampache\Module\Database\Query\Search;
use Ampache\Module\System\Session;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

final class GetArt4Method implements MethodInterface
{
    use ArtVisibilityTrait;

    public const string ACTION = 'get_art';

    public function __construct(
        private ModelFactoryInterface $modelFactory,
    ) {}

    /**
     * get_art
     * MINIMUM_API_VERSION=400001
     *
     * Get an art image.
     *
     * id = (string) $object_id
     * type = (string) 'song'|'artist'|'album'|'playlist'|'search'|'podcast'
     *
     * @param array{
     *     id: string,
     *     type: string,
     *     fallback?: int,
     *     size?: string,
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
        if (!Api4::check_parameter($input, ['id', 'type'], self::ACTION)) {
            http_response_code(400);

            return $response;
        }
        $object_id = (int) $input['id'];
        $type      = strtolower((string) $input['type']);
        $size      = (string) ($input['size'] ?? 'original');

        // confirm the correct data
        if (!in_array(strtolower($type), ['song', 'album', 'artist', 'playlist', 'search', 'podcast'])) {
            Api4::message('error', 'Incorrect object type' . ' ' . $type, '401', $input['api_format']);

            return $response;
        }

        // a hidden object answers like one with no art
        if (!$this->isArtVisible($this->modelFactory, $type, $object_id, $user)) {
            return $response->withStatus(404);
        }

        $art = new Art($object_id, $type);
        if ($type == 'song') {
            if (!Art::has_db($object_id, $type)) {
                // in most cases the song doesn't have a picture, but the album where it belongs to has
                // if this is the case, we take the album art
                $song = new Song($object_id);
                $art  = new Art($song->album, 'album');
            }
        } elseif ($type == 'search') {
            $smartlist = new Search($object_id, 'song', $user);
            $listitems = $smartlist->get_items();
            if ($listitems !== []) {
                $item      = $listitems[array_rand($listitems)];
                $art       = new Art($item['object_id'], $item['object_type']->value);
                if (!Art::has_db($item['object_id'], 'song')) {
                    $song = new Song($item['object_id']);
                    $art  = new Art($song->album, 'album');
                }
            }
        } elseif ($type == 'playlist' && !Art::has_db($object_id, $type)) {
            $playlist  = new Playlist($object_id);
            $listitems = $playlist->get_items();
            if ($listitems !== []) {
                $item      = $listitems[array_rand($listitems)];
                $song      = new Song($item['object_id']);
                $art       = new Art($song->album, 'album');
            }
        }

        Session::extend($input['auth'], 'api');

        $art->show($size, false);

        // the legacy path returned null and let php's own status stand; a psr-7 response would force 200
        return $response->withStatus((int) (http_response_code() ?: 200));
    }
}
