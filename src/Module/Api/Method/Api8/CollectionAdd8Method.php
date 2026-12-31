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

use Ampache\Config\AmpConfig;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\AccessDeniedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Catalog\Catalog;
use Ampache\Repository\CollectionRepositoryInterface;
use Ampache\Repository\Model\Collection;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

/**
 * Adds an object to a collection
 */
final class CollectionAdd8Method implements MethodInterface
{
    use CollectionLoaderTrait;

    public const string ACTION = 'collection_add';

    public const string REST_ACTION = 'collection_items_create';

    public function __construct(
        private readonly CollectionRepositoryInterface $collectionRepository,
        private readonly ModelFactoryInterface $modelFactory,
    ) {}

    /**
     * collection_add
     * MINIMUM_API_VERSION=800000
     *
     * Add one object to the end of a collection.
     *
     * A collection may hold the same object more than once unless the user's `unique_playlist` preference is on,
     * the same preference that governs duplicates in their playlists.
     *
     * A container is added as itself; `contents` adds the media inside it instead.
     *
     * filter      = (string) UID of Collection
     * id          = (string) UID of the object to add, a smartlist may be `smart_` prefixed
     * object_type = (string) type of the object to add
     * contents    = (integer) 0,1 //optional, add the items inside a container instead of the container
     *
     * @param array{
     *     filter?: string,
     *     id?: string,
     *     object_type?: string,
     *     contents?: string|int,
     *     api_format: string,
     *     auth: string,
     * } $input
     *
     * @throws AccessDeniedException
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
        $collection = $this->loadEditableCollection($input, $user);

        foreach (['id', 'object_type'] as $param) {
            if (!array_key_exists($param, $input)) {
                throw new RequestParamMissingException(
                    sprintf('Bad Request: %s', $param)
                );
            }
        }

        $objectType = (string) $input['object_type'];
        $objectId   = (int) str_replace('smart_', '', (string) $input['id']);
        $contents   = (bool) ($input['contents'] ?? false);

        // `contents` takes a container apart, so each medium is checked against the collection as it is added
        if ($contents && !in_array($objectType, Collection::CONTAINER_TYPES, true)) {
            throw new RequestParamMissingException('Bad Request: contents');
        }

        // A pinned collection rejects anything but its own type; a mixed one takes anything in VALID_TYPES.
        if (!($contents || $collection->acceptsType($objectType))) {
            $response->getBody()->write(
                $output->error(
                    $apiVersion,
                    ErrorCodeEnum::BAD_REQUEST,
                    sprintf('Bad Request: collection does not accept %s items', $objectType),
                    self::ACTION,
                    'object_type'
                )
            );

            return $response;
        }

        // The object has to exist before it is curated, or the collection collects dangling ids.
        if (!$this->collectionRepository->objectExists($objectType, $objectId)) {
            throw new ResultEmptyException((string) $objectId);
        }

        // a private playlist you cannot see answers like an id that does not exist
        if ($objectType === 'playlist' && !$this->modelFactory->createPlaylist($objectId)->isVisible($user)) {
            throw new ResultEmptyException((string) $objectId);
        }

        if (!$contents && !$this->inUserCatalogs($objectType, $objectId, $user)) {
            throw new ResultEmptyException((string) $objectId);
        }

        $smartlist = null;
        if ($objectType === 'smartlist') {
            $smartlist = $this->modelFactory->createSmartlist($objectId);
            if (!$smartlist->isVisible($user)) {
                throw new ResultEmptyException((string) $objectId);
            }
        }

        if ($contents) {
            if (!$this->inUserCatalogs($objectType, $objectId, $user)) {
                throw new ResultEmptyException((string) $objectId);
            }

            $added = 0;
            foreach ($collection->expandContents($objectType, $objectId, $user) as $media) {
                if (
                    $collection->acceptsType($media['object_type'])
                    && $this->inUserCatalogs($media['object_type'], $media['object_id'], $user)
                    && $collection->add_item($media['object_id'], $media['object_type'])
                ) {
                    ++$added;
                }
            }

            if ($added === 0) {
                throw new ResultEmptyException((string) $objectId);
            }

            $response->getBody()->write($output->success($apiVersion, 'added to collection'));

            return $response;
        }

        if (!$collection->add_item($objectId, $objectType)) {
            $response->getBody()->write(
                $output->error(
                    $apiVersion,
                    ErrorCodeEnum::BAD_REQUEST,
                    'Bad Request: collection already holds this object and unique_playlist is enabled',
                    self::ACTION,
                    'id'
                )
            );

            return $response;
        }

        $response->getBody()->write(
            $output->success($apiVersion, 'added to collection')
        );

        return $response;
    }

    /**
     * Whether the catalog filter lets this user reach the object; types no catalog owns always pass.
     */
    private function inUserCatalogs(string $objectType, int $objectId, User $user): bool
    {
        if (!AmpConfig::get('catalog_filter')) {
            return true;
        }

        if ($objectType === 'artist') {
            return Catalog::has_access_to_artist($objectId, $user->getId());
        }

        $item = match ($objectType) {
            'album' => $this->modelFactory->createAlbum($objectId),
            'album_disk' => $this->modelFactory->createAlbumDisk($objectId),
            'live_stream' => $this->modelFactory->createLiveStream($objectId),
            'podcast' => $this->modelFactory->createPodcast($objectId),
            'podcast_episode' => $this->modelFactory->createPodcastEpisode($objectId),
            'song' => $this->modelFactory->createSong($objectId),
            'video' => $this->modelFactory->createVideo($objectId),
            default => null,
        };

        return $item === null || Catalog::has_access($item->getCatalogId(), $user->getId());
    }
}
