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

use Ampache\Module\Api\Api;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Api\Xml3_Data;
use Ampache\Module\Playback\Democratic;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class Democratic3Method implements MethodInterface
{
    public const string ACTION = 'democratic';

    public function __construct(
        private StreamFactoryInterface $streamFactory,
    ) {}

    /**
     * democratic
     * This is for controlling democratic play
     *
     * @param array{
     *     method: string,
     *     oid?: int,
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
        // Load up democratic information
        $democratic = Democratic::get_current_playlist($user);
        $democratic->set_parent();

        switch ($input['method']) {
            case 'vote':
                $media = new Song((int) ($input['oid'] ?? 0));
                if ($media->isNew()) {
                    echo Xml3_Data::error(400, 'Media Object Invalid or Not Specified');
                    break;
                }
                $democratic->add_vote(
                    [
                        [
                            'song',
                            $media->id
                        ]
                    ]
                );

                // If everything was ok
                $results = [
                    'method' => $input['method'],
                    'result' => true
                ];
                echo Api::keyed_array($results);
                break;
            case 'devote':
                $media = new Song((int) ($input['oid'] ?? 0));
                if ($media->isNew()) {
                    echo Xml3_Data::error(400, 'Media Object Invalid or Not Specified');
                }

                $uid = $democratic->get_uid_from_object_id($media->id);
                if ($uid) {
                    $democratic->remove_vote($uid);
                }

                // Everything was ok
                $results = [
                    'method' => $input['method'],
                    'result' => true
                ];
                echo Api::keyed_array($results);
                break;
            case 'playlist':
                $results = $democratic->get_items();
                Song::build_cache($democratic->object_ids);
                Democratic::build_vote_cache($democratic->vote_ids);

                return $response->withBody(
                    $this->streamFactory->createStream(
                        $output->democratic($apiVersion, $results, $user, $input['auth'])
                    )
                );
            case 'play':
                $url     = $democratic->play_url($user);
                $results = ['url' => $url];
                echo Api::keyed_array($results);
                break;
            default:
                echo Xml3_Data::error(405, 'Invalid Request');
                break;
        } // switch on method

        return $response;
    }
}
