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
use Ampache\Repository\Model\User;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Removes one item from a saved play queue
 */
final class PlayQueueRemove8Method implements MethodInterface
{
    use PlayQueueTrait;

    public const string ACTION = 'play_queue_remove';

    public const string REST_ACTION = 'play_queue_items_delete';

    public function __construct(
        private readonly UserPlaylistRepositoryInterface $playQueueRepository,
    ) {}

    /**
     * play_queue_remove
     * MINIMUM_API_VERSION=800000
     *
     * Remove the item at a position; the items after it move up by one. Removing the last item deletes the queue.
     *
     * filter = (string) id of the queue, or the name of the client that saved it
     * track  = (integer) 1-based position of the item to remove
     *
     * @param array{
     *     filter?: string,
     *     track?: string,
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
        $userId = $user->getId();
        $client = $this->queueKey($input, $userId);
        if (!isset($input['track'])) {
            throw new RequestParamMissingException(
                sprintf('Bad Request: %s', 'track')
            );
        }

        $this->loadQueue($userId, $client);
        if (!$this->playQueueRepository->removeItem($userId, $client, (int) $input['track'])) {
            throw new ResultEmptyException((string) $input['track'], 'track');
        }

        if ($this->playQueueRepository->getItems($userId, $client) === []) {
            $response->getBody()->write(
                $output->success($apiVersion, 'play queue deleted')
            );

            return $response;
        }

        $response->getBody()->write(
            $output->playQueues($apiVersion, [$this->loadQueue($userId, $client)], false)
        );

        return $response;
    }
}
