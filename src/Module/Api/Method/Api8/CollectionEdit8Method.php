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
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\AccessDeniedException;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Repository\CollectionRepositoryInterface;
use Ampache\Repository\Model\Collection;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

/**
 * Renames, retypes or re-pins a collection
 */
final class CollectionEdit8Method implements MethodInterface
{
    use CollectionLoaderTrait;

    public const string ACTION = 'collection_edit';

    private CollectionRepositoryInterface $collectionRepository;

    public function __construct(
        CollectionRepositoryInterface $collectionRepository,
    ) {
        $this->collectionRepository = $collectionRepository;
    }

    /**
     * collection_edit
     * MINIMUM_API_VERSION=800000
     *
     * Change a collection's name, visibility, pinned type, collaborators or member order. Only the fields
     * supplied change.
     *
     * `items` and `tracks` reorder the collection the way `playlist_edit` does: the two lists are paired in
     * order, and each pair puts one member at one position, replacing whatever held it. Send only the pairs
     * you want to change for a partial reorder, or every pair for a whole one. Because a collection is
     * heterogeneous each entry in `items` carries its type, as `object_type:object_id`.
     *
     * filter      = (string) UID of Collection
     * name        = (string) //optional
     * type        = (string) 'public'|'private' //optional
     * object_type = (string) pinned type, or empty string to un-pin back to mixed //optional
     * collaborate = (string) comma separated user ids //optional
     * items       = (string) comma separated `object_type:object_id` pairs //optional
     * tracks      = (string) comma separated track numbers matched to items in order //optional
     *
     * @param array{
     *     filter?: string,
     *     name?: string,
     *     type?: string,
     *     object_type?: string,
     *     collaborate?: string,
     *     items?: string,
     *     tracks?: string,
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
        $hasAccess  = $collection->has_access($user);
        $changeMade = false;

        // has_collaborate allows reordering, but only an owner or admin may edit the metadata below; refused
        // up front, before any reorder is applied, so a request either applies whole or not at all
        $hasMetadataFields = isset($input['name']) || isset($input['type']) || isset($input['object_type']) || isset($input['collaborate']);
        if (!$hasAccess && $hasMetadataFields) {
            throw new AccessFailedException(
                sprintf('Require: %s', AccessLevelEnum::ADMIN->value)
            );
        }

        $objectType = (isset($input['object_type'])) ? (string) $input['object_type'] : null;
        if ($objectType !== null && $objectType !== '' && !Collection::isValidType($objectType)) {
            throw new RequestParamMissingException(
                sprintf('Bad Request: %s', 'object_type')
            );
        }

        // `conflictingType()` is the shared authority so this and the web edit dialog cannot drift apart
        if ($objectType !== null && $objectType !== '') {
            $conflict = $collection->conflictingType($objectType);
            if ($conflict !== null) {
                $response->getBody()->write(
                    $output->error(
                        $apiVersion,
                        ErrorCodeEnum::BAD_REQUEST,
                        sprintf('Bad Request: collection already holds %s items', $conflict),
                        self::ACTION,
                        'object_type'
                    )
                );

                return $response;
            }
        }

        // Before the pin is written, because `set_by_track_number()` checks each member against the type the
        // collection is pinned to now
        if (isset($input['items']) || isset($input['tracks'])) {
            $items  = explode(',', html_entity_decode((string) ($input['items'] ?? '')));
            $tracks = explode(',', html_entity_decode((string) ($input['tracks'] ?? '')));

            if (count($items) !== count($tracks)) {
                $response->getBody()->write(
                    $output->error(
                        $apiVersion,
                        ErrorCodeEnum::BAD_REQUEST,
                        'Bad Request: items and tracks must name the same number of entries',
                        self::ACTION,
                        'items'
                    )
                );

                return $response;
            }

            $pairs = [];
            foreach ($items as $index => $item) {
                $parts = explode(':', trim($item));
                if (count($parts) !== 2) {
                    continue;
                }

                $memberType = $parts[0];
                $memberId   = (int) $parts[1];
                $track      = (int) $tracks[$index];
                // One unusable pair is skipped rather than failing the whole reorder
                if ($memberId < 1 || $track < 1 || !Collection::isValidType($memberType)) {
                    continue;
                }

                // a member that does not exist fails the request before any track is replaced
                if (!$this->collectionRepository->objectExists($memberType, $memberId)) {
                    throw new ResultEmptyException((string) $memberId, 'items');
                }

                $pairs[] = [$memberId, $memberType, $track];
            }

            foreach ($pairs as [$memberId, $memberType, $track]) {
                $collection->set_by_track_number($memberId, $memberType, $track);
                $changeMade = true;
            }

            $collection->regenerate_track_numbers();
        }

        // No metadata field reached this point, per the guard above, so a collaborator with no reorder
        // either has nothing to do or sent a malformed request
        if (!$hasAccess) {
            if ($changeMade) {
                $response->getBody()->write(
                    $output->success($apiVersion, 'collection track changes saved')
                );

                return $response;
            }

            throw new AccessFailedException(
                sprintf('Require: %s', AccessLevelEnum::ADMIN->value)
            );
        }

        $type = (isset($input['type']))
            ? (($input['type'] === 'public') ? 'public' : 'private')
            : null;

        $this->collectionRepository->update(
            $collection->getId(),
            (isset($input['name'])) ? (string) $input['name'] : null,
            $type,
            $objectType,
            (isset($input['collaborate'])) ? (string) $input['collaborate'] : null
        );

        $response->getBody()->write(
            $output->collections($apiVersion, [$collection->getId()], $user, $input['auth'], false)
        );

        return $response;
    }
}
