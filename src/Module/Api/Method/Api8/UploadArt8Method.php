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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\AccessDeniedException;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Art\Art;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

/**
 * Sets the art of an object from an uploaded image
 */
final class UploadArt8Method implements MethodInterface
{
    public const string ACTION = 'upload_art';

    /** @var list<string> */
    private const array TYPES = [
        'song',
        'artist',
        'album',
        'album_disk',
        'label',
        'live_stream',
        'playlist',
        'podcast',
        'search',
        'smartlist',
        'video',
    ];

    public function __construct(
        private readonly PrivilegeCheckerInterface $privilegeChecker,
        private readonly ModelFactoryInterface $modelFactory,
        private readonly ConfigContainerInterface $configContainer,
    ) {}

    /**
     * upload_art
     * MINIMUM_API_VERSION=800000
     *
     * Replace the art of an object with an image you send.
     *
     * The image is sent either as a multipart form field named `upl`, or as the raw request body.
     * Content managers may change any object, other users only the objects they own.
     *
     * type   = (string) 'song', 'artist', 'album', 'album_disk', 'label', 'live_stream', 'playlist', 'podcast', 'smartlist', 'video'
     * filter = (string) object id, smartlists may carry the `smart_` prefix
     *
     * @param array{
     *     type?: string,
     *     filter?: string,
     *     id?: string,
     *     api_format: string,
     *     auth: string,
     * } $input
     *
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
        if (!$this->privilegeChecker->check(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER, $user->getId())) {
            throw new AccessFailedException(
                sprintf('Require: %s', AccessLevelEnum::USER->value)
            );
        }

        if (!array_key_exists('type', $input)) {
            throw new RequestParamMissingException('Bad Request: type');
        }

        $filter = $input['filter'] ?? $input['id'] ?? null;
        if ($filter === null) {
            throw new RequestParamMissingException('Bad Request: filter');
        }

        $type = strtolower((string) $input['type']);
        if (!in_array($type, self::TYPES, true)) {
            $response->getBody()->write(
                $output->error($apiVersion, ErrorCodeEnum::BAD_REQUEST, sprintf('Bad Request: %s', $type), self::ACTION, 'type')
            );

            return $response;
        }

        $enabled = match ($type) {
            'video' => $this->configContainer->get(ConfigurationKeyEnum::ALLOW_VIDEO),
            'label' => $this->configContainer->get(ConfigurationKeyEnum::LABEL),
            'podcast' => $this->configContainer->get(ConfigurationKeyEnum::PODCAST),
            default => true,
        };
        if (!$enabled) {
            throw new AccessDeniedException(sprintf('Enable: %s', $type));
        }

        // a smartlist is stored as a `search`, and its id may carry a smart_ prefix a playlist request also uses
        $isSmartlist = in_array($type, ['search', 'smartlist'], true)
            || ($type === 'playlist' && str_starts_with((string) $filter, 'smart_'));
        $objectId    = (int) str_replace('smart_', '', (string) $filter);
        if ($isSmartlist) {
            $type = 'search';
            $item = $this->modelFactory->createSmartlist($objectId, $user);
        } else {
            $className = ObjectTypeToClassNameMapper::map($type);
            /** @var library_item $item */
            $item = new $className($objectId);
        }

        if ($item->isNew()) {
            throw new ResultEmptyException((string) $filter, 'filter');
        }

        // ownership depends on the object, so it can only be judged once it is loaded
        $isManager = $this->privilegeChecker->check(AccessTypeEnum::INTERFACE, AccessLevelEnum::CONTENT_MANAGER, $user->getId());
        if (!$isManager && $item->get_user_owner() !== $user->getId()) {
            throw new AccessFailedException(
                sprintf('Require: %s', AccessLevelEnum::CONTENT_MANAGER->value)
            );
        }

        $uploaded = $_FILES['upl'] ?? null;
        $source   = (is_array($uploaded) && !empty($uploaded['tmp_name']))
            ? (string) $uploaded['tmp_name']
            : 'php://input';
        $image = file_get_contents($source);
        if ($image === false || $image === '') {
            $response->getBody()->write(
                $output->error($apiVersion, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: file', self::ACTION, 'file')
            );

            return $response;
        }

        $art    = $this->modelFactory->createArt($objectId, $type);
        $insert = $art->insert($image, is_array($uploaded) ? (string) ($uploaded['type'] ?? '') : '');
        if ($insert !== true) {
            $message = match ($insert) {
                'check_dimensions' => 'Bad Request: dimensions',
                'max_upload_size' => 'Bad Request: size',
                default => 'Bad Request: file',
            };
            $response->getBody()->write(
                $output->error($apiVersion, ErrorCodeEnum::BAD_REQUEST, $message, self::ACTION, 'file')
            );

            return $response;
        }

        $response->getBody()->write(
            $output->success(
                $apiVersion,
                'Art uploaded for: ' . $objectId . ' (' . $type . ')',
                ['art' => (string) Art::url($objectId, $type, $input['auth'])]
            )
        );

        return $response;
    }
}
