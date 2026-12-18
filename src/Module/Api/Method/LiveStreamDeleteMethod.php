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

namespace Ampache\Module\Api\Method;

use Ampache\Module\Api\Api;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\LiveStreamRepositoryInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

/**
 * Deletes an existing live_stream (radio station)
 */
final class LiveStreamDeleteMethod implements MethodInterface
{
    public const string ACTION = 'live_stream_delete';

    public const string REST_ACTION = 'live_streams_delete';

    private LiveStreamRepositoryInterface $liveStreamRepository;
    private PrivilegeCheckerInterface $privilegeChecker;

    public function __construct(
        LiveStreamRepositoryInterface $liveStreamRepository,
        PrivilegeCheckerInterface $privilegeChecker,
    ) {
        $this->liveStreamRepository = $liveStreamRepository;
        $this->privilegeChecker     = $privilegeChecker;
    }

    /**
     * MINIMUM_API_VERSION=6.0.0
     *
     * Delete an existing live_stream (radio station). (if it exists)
     *
     * filter = (string) object_id to delete
     *
     * @param array{
     *     filter?: string,
     *     api_format: string,
     *     auth: string,
     * } $input
     * @throws AccessFailedException|RequestParamMissingException|ResultEmptyException
     */
    public function handle(
        GatekeeperInterface $gatekeeper,
        ResponseInterface $response,
        ApiOutputInterface $output,
        array $input,
        User $user,
        int $apiVersion,
    ): ResponseInterface {
        if (
            !$this->privilegeChecker->check(
                AccessTypeEnum::INTERFACE,
                AccessLevelEnum::CONTENT_MANAGER,
                $user->getId()
            )
        ) {
            throw new AccessFailedException(
                sprintf('Require: %s', AccessLevelEnum::CONTENT_MANAGER->value)
            );
        }

        if (!array_key_exists('filter', $input) || ($apiVersion < 8 && Api::parameter_exists($input, ['filter']) !== true)) {
            throw new RequestParamMissingException(
                sprintf('Bad Request: %s', 'filter')
            );
        }

        $objectId = (int) $input['filter'];

        $liveStream = $this->liveStreamRepository->findById($objectId);
        if ($liveStream === null) {
            throw new ResultEmptyException(
                (string) $objectId
            );
        }

        $this->liveStreamRepository->delete($liveStream);

        $response->getBody()->write(
            $output->success($apiVersion, 'Deleted live_stream: ' . $objectId)
        );

        return $response;
    }
}
