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
use Ampache\Module\Statistics\Rating;
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\playlist_object;
use Ampache\Repository\Model\ShownItemInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

final class Rate4Method implements MethodInterface
{
    public const string ACTION = 'rate';

    /**
     * rate
     * MINIMUM_API_VERSION=380001
     *
     * This rates a library item
     *
     * type = (string) 'song', 'album', 'artist', 'playlist', 'podcast', 'podcast_episode', 'video' $type
     * id = (integer) $object_id
     * rating = (integer) 0|1|2|3|4|5 $rating
     *
     * @param array{
     *     type: string,
     *     id: string,
     *     rating: int,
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
        if (!AmpConfig::get('ratings')) {
            Api4::message('error', 'Access Denied: Rating features are not enabled.', '400', $input['api_format']);

            return $response;
        }
        if (!Api4::check_parameter($input, ['type', 'id', 'rating'], self::ACTION)) {
            return $response;
        }
        ob_end_clean();
        $type      = strtolower((string) $input['type']);
        $object_id = (int) $input['id'];
        $rating    = (string) $input['rating'];
        // confirm the correct data
        if (!Rating::is_valid(strtolower($type))) {
            Api4::message('error', 'Incorrect object type' . ' ' . $type, '401', $input['api_format']);

            return $response;
        }
        if (!in_array($rating, ['0', '1', '2', '3', '4', '5'])) {
            Api4::message('error', 'Ratings must be between [0-5]. ' . $rating . ' is invalid', '401', $input['api_format']);

            return $response;
        }

        $className = ObjectTypeToClassNameMapper::map($type);
        if ($className === $type || !$object_id) {
            Api4::message('error', 'Wrong library item type', '401', $input['api_format']);
        } else {
            /** @var library_item $item */
            $item = new $className($object_id);
            if ($item->getId() === 0 || ($item instanceof playlist_object && !$item->isVisible($user)) || ($item instanceof ShownItemInterface && !$item->isShownTo($user))) {
                Api4::message('error', 'Library item not found', '404', $input['api_format']);

                return $response;
            }
            $rate = new Rating($object_id, $type);
            $rate->set_rating((int) $rating, $user->id);
            Api4::message('success', 'rating set to ' . $rating . ' for ' . $object_id, null, $input['api_format']);
        }

        return $response;
    }
}
