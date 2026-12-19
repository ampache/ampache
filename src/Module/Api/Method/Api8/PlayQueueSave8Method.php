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

namespace Ampache\Module\Api\Method\Api8;

use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\CollectionRepositoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Saves the play queue of a client, replacing the one it saved before
 */
final class PlayQueueSave8Method implements MethodInterface
{
    use PlayQueueTrait;

    public const string ACTION = 'play_queue_save';

    public const string REST_ACTION = 'play_queues_create';

    private const string DEFAULT_CLIENT = 'Ampache';

    public function __construct(
        private readonly UserPlaylistRepositoryInterface $playQueueRepository,
        private readonly CollectionRepositoryInterface $collectionRepository,
    ) {}

    /**
     * play_queue_save
     * MINIMUM_API_VERSION=800000
     *
     * Save the queue a client is playing so it can be restored later, by any client.
     * Saving again with the same `client` replaces that queue; an empty `id` clears it.
     * A queue keeps the name it was given unless `name` is sent.
     *
     * id       = (string) comma-separated object ids; a different type per item is written `type:id`
     * type     = (string) object type of ids written without one (song, podcast_episode, video, live_stream) //optional, default song
     * client   = (string) name of the queue, normally the client //optional, default 'Ampache'
     * name     = (string) display name of the queue //optional
     * current  = (integer) 1-based position of the item being played //optional
     * position = (integer) seconds played of the current item, 65535 at most //optional
     *
     * @param array{
     *     id?: string,
     *     type?: string,
     *     client?: string,
     *     name?: string,
     *     current?: string,
     *     position?: string,
     *     api_format: string,
     *     auth: string,
     * } $input
     *
     * @throws RequestParamMissingException
     * @throws ResultEmptyException
     */
    public function handle(
        GatekeeperInterface $gatekeeper,
        ResponseInterface $response,
        ApiOutputInterface $output,
        array $input,
        User $user,
        int $apiVersion,
    ): ResponseInterface {
        if (!array_key_exists('id', $input)) {
            throw new RequestParamMissingException(
                sprintf('Bad Request: %s', 'id')
            );
        }

        $userId  = $user->getId();
        $client  = (isset($input['client']) && (string) $input['client'] !== '')
            ? substr(scrub_in((string) $input['client']), 0, 254)
            : self::DEFAULT_CLIENT;
        $default = (string) ($input['type'] ?? 'song');
        if (!in_array($default, UserPlaylistRepositoryInterface::VALID_TYPES, true)) {
            throw new RequestParamMissingException(
                sprintf('Bad Request: %s', 'type')
            );
        }

        $items = [];
        foreach (explode(',', (string) $input['id']) as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }

            [$type, $id] = str_contains($token, ':') ? explode(':', $token, 2) : [$default, $token];
            if (
                !in_array($type, UserPlaylistRepositoryInterface::VALID_TYPES, true)
                || !ctype_digit($id)
                || (int) $id < 1
            ) {
                throw new RequestParamMissingException(
                    sprintf('Bad Request: %s', 'id')
                );
            }

            // checked before the saved queue is cleared, so a bad id cannot leave the user with an empty queue
            if (!$this->collectionRepository->objectExists($type, (int) $id)) {
                throw new ResultEmptyException($id);
            }

            $items[] = ['object_type' => $type, 'object_id' => (int) $id, 'track' => count($items) + 1];
        }

        $current = (isset($input['current'])) ? (int) $input['current'] : 0;
        if (isset($input['current']) && ($current < 1 || $current > count($items))) {
            throw new RequestParamMissingException(
                sprintf('Bad Request: %s', 'current')
            );
        }

        $name = (isset($input['name']))
            ? scrub_in((string) $input['name'])
            : $this->playQueueRepository->getName($userId, $client);

        $this->playQueueRepository->clear($userId, $client);
        if ($items === []) {
            $response->getBody()->write(
                $output->success($apiVersion, 'play queue cleared')
            );

            return $response;
        }

        $this->playQueueRepository->addItems($userId, $client, time(), $items);
        $this->playQueueRepository->setName($userId, $client, $name);

        $queue = $this->loadQueue($userId, $client);
        if ($current > 0) {
            $this->applyCurrent($userId, $client, $queue['contents'], $current, (int) ($input['position'] ?? 0));
            $queue = $this->loadQueue($userId, $client);
        }

        $response->getBody()->write(
            $output->playQueues($apiVersion, [$queue], false)
        );

        return $response;
    }
}
