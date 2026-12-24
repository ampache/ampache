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
 * Renames a saved play queue or moves its resume point
 */
final class PlayQueueEdit8Method implements MethodInterface
{
    use PlayQueueTrait;

    public const string ACTION = 'play_queue_edit';

    public function __construct(
        private readonly UserPlaylistRepositoryInterface $playQueueRepository,
    ) {}

    /**
     * play_queue_edit
     * MINIMUM_API_VERSION=800000
     *
     * Rename a saved queue, or change the item and second it resumes from. An empty `name` removes the name.
     *
     * filter   = (string) id of the queue, or the name of the client that saved it
     * name     = (string) display name of the queue //optional
     * current  = (integer) 1-based position of the item to resume //optional
     * position = (integer) seconds played of the current item, 65535 at most //optional
     *
     * @param array{
     *     filter?: string,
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
        $userId = $user->getId();
        $client = $this->queueKey($input, $userId);
        $queue  = $this->loadQueue($userId, $client);

        if (!isset($input['name']) && !isset($input['current'])) {
            throw new RequestParamMissingException(
                sprintf('Bad Request: %s', 'name')
            );
        }

        if (isset($input['current'])) {
            $this->applyCurrent($userId, $client, $queue['contents'], (int) $input['current'], (int) ($input['position'] ?? 0));
        }

        if (isset($input['name'])) {
            $this->playQueueRepository->setName($userId, $client, scrub_in((string) $input['name']));
        }

        $response->getBody()->write(
            $output->playQueues($apiVersion, [$this->loadQueue($userId, $client)], false)
        );

        return $response;
    }
}
