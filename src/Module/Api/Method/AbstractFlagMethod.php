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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Api\Api;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\AccessDeniedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Statistics\Userflag;
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\playlist_object;
use Ampache\Repository\Model\ShownItemInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

/**
 * Flags a library item as a favorite
 *
 * The two live api versions only differ in how they name the object id: version 6 reports it as
 * `id` and version 8 as `filter`, each accepting the other as an alias. The version classes supply
 * that pair of names; everything else is shared.
 */
abstract class AbstractFlagMethod implements MethodInterface
{
    public const string ACTION = 'flag';

    // the alias the version prefers when both names are supplied; overridden per version
    protected const string FILTER_ALIAS = 'id';

    // the name the version reports the object id under; overridden per version
    protected const string FILTER_KEY = 'filter';

    private ConfigContainerInterface $configContainer;

    public function __construct(
        ConfigContainerInterface $configContainer,
    ) {
        $this->configContainer = $configContainer;
    }

    /**
     * MINIMUM_API_VERSION=400001
     *
     * This flags a library item as a favorite
     * Setting flag to true (1) will set the flag
     * Setting flag to false (0) will remove the flag
     *
     * id   = (string) $object_id
     * type = (string) 'song', 'album', 'artist', 'playlist', 'podcast', 'podcast_episode', 'video'
     * flag = (integer) 0,1 $flag
     * date = (integer) UNIXTIME() //optional
     *
     * @param array{
     *     filter?: string,
     *     id?: string,
     *     type?: string,
     *     flag?: int,
     *     date?: int,
     *     api_format: string,
     *     auth: string,
     * } $input
     * @throws AccessDeniedException|RequestParamMissingException|ResultEmptyException
     */
    public function handle(
        GatekeeperInterface $gatekeeper,
        ResponseInterface $response,
        ApiOutputInterface $output,
        array $input,
        User $user,
        int $apiVersion,
    ): ResponseInterface {
        if (!$this->configContainer->get(ConfigurationKeyEnum::RATINGS)) {
            throw new AccessDeniedException(
                'Enable: ratings'
            );
        }

        $filter = $input[static::FILTER_ALIAS] ?? $input[static::FILTER_KEY] ?? null;

        // versions below 8 report the first missing of type, id and flag
        $required = ($apiVersion < 8) ? ['type', static::FILTER_KEY, 'flag'] : [static::FILTER_KEY, 'type', 'flag'];
        foreach ($required as $parameter) {
            $missing = ($parameter === static::FILTER_KEY)
                ? ($filter === null || ($apiVersion < 8 && Api::parameter_exists([$parameter => $filter], [$parameter]) !== true))
                : (!array_key_exists($parameter, $input) || ($apiVersion < 8 && Api::parameter_exists($input, [$parameter]) !== true));
            if ($missing) {
                throw new RequestParamMissingException(
                    sprintf('Bad Request: %s', $parameter)
                );
            }
        }

        $type     = strtolower((string) ($input['type'] ?? ''));
        $objectId = (int) $filter;
        // versions below 8 read any other value as true
        $flag     = ($apiVersion < 8) ? make_bool((string) ($input['flag'] ?? '')) : filter_var($input['flag'] ?? '', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $date     = (int) ($input['date'] ?? time());

        if ($flag === null) {
            $response->getBody()->write(
                $output->error(
                    $apiVersion,
                    ErrorCodeEnum::BAD_REQUEST,
                    sprintf('Bad Request: %s', (string) ($input['flag'] ?? '')),
                    static::ACTION,
                    'flag'
                )
            );

            return $response;
        }

        // confirm the correct data
        if (!Userflag::is_valid(strtolower($type))) {
            return $this->writeTypeError($response, $output, $apiVersion, $type);
        }

        // searches are playlists but not in the database
        if (
            $type === 'playlist'
            && $objectId === 0
        ) {
            $type     = 'search';
            $objectId = (int) str_replace('smart_', '', (string) $filter);
        }

        $className = ObjectTypeToClassNameMapper::map($type);
        if ($className === $type || !$objectId) {
            return $this->writeTypeError($response, $output, $apiVersion, $type);
        }

        /** @var library_item $item */
        $item = new $className($objectId);
        if ($item->isNew()) {
            throw new ResultEmptyException(
                (string) $objectId,
                'id'
            );
        }

        // a private list or hidden item answers like an id that does not exist
        if (($item instanceof playlist_object && !$item->isVisible($user)) || ($item instanceof ShownItemInterface && !$item->isShownTo($user))) {
            throw new ResultEmptyException(
                (string) $objectId,
                'id'
            );
        }

        $userflag = new Userflag($objectId, $type);
        if (!$userflag->set_flag($flag, $user->getId(), $date)) {
            $response->getBody()->write(
                $output->error(
                    $apiVersion,
                    ErrorCodeEnum::BAD_REQUEST,
                    'flag failed ' . $objectId,
                    static::ACTION,
                    'system'
                )
            );

            return $response;
        }

        $message = ($flag) ? 'flag ADDED to ' : 'flag REMOVED from ';

        $response->getBody()->write(
            $output->success($apiVersion, $message . $objectId)
        );

        return $response;
    }

    private function writeTypeError(
        ResponseInterface $response,
        ApiOutputInterface $output,
        int $apiVersion,
        string $type,
    ): ResponseInterface {
        $response->getBody()->write(
            $output->error(
                $apiVersion,
                ErrorCodeEnum::BAD_REQUEST,
                sprintf('Bad Request: %s', $type),
                static::ACTION,
                'type'
            )
        );

        return $response;
    }
}
