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

namespace Ampache\Gui\Playlist;

use Ampache\Config\AmpConfig;
use Ampache\Gui\View\AbstractView;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Playlist\PlaylistLoaderInterface;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Repository\CollectionRepositoryInterface;
use Ampache\Repository\Model\Collection;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\User;
use Override;

final class NewPlaylistDialogAdapter extends AbstractView implements NewPlaylistDialogAdapterInterface
{
    /**
     * Types a playlist can actually take.
     *
     * A container contributes the media it expands to rather than itself, which is how a folder belongs here at
     * all: the playlist gets the songs below it, the same way an album contributes its own.
     *
     * @var list<string>
     */
    private const array PLAYLIST_TYPES = [
        'album',
        'album_disk',
        'artist',
        'collection',
        'folder',
        'genre',
        'label',
        'live_stream',
        'playlist',
        'podcast',
        'podcast_episode',
        'song',
        'video',
    ];

    public function __construct(
        private readonly PlaylistLoaderInterface $playlistLoader,
        private readonly AjaxUriRetrieverInterface $ajaxUriRetriever,
        private readonly CollectionRepositoryInterface $collectionRepository,
        private readonly GuiGatekeeperInterface $gatekeeper,
        private readonly string $object_type,
        private readonly string $object_ids,
        private readonly string $object_groups = '',
    ) {}

    /**
     * Returns the ajax api base uri
     */
    public function getAjaxUri(): string
    {
        return $this->ajaxUriRetriever->getAjaxUri();
    }

    public function getCollectionHeading(): string
    {
        return T_('Collections');
    }

    /**
     * @return list<Collection>
     */
    public function getCollections(): array
    {
        if (!$this->getCollectionsEnabled()) {
            return [];
        }

        $user = $this->gatekeeper->getUser();
        if (!$user instanceof User) {
            return [];
        }

        return $this->collectionsAccepting($user, $this->acceptedTypes());
    }

    /**
     * A collection can hold more types than a playlist can, but not every type: what cannot be curated is not
     * offered, so the dialog never shows a destination that would refuse the item.
     */
    public function getCollectionsEnabled(): bool
    {
        return AmpConfig::get('show_collection')
            && $this->gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER)
            && $this->acceptedTypes() !== [];
    }

    /**
     * Collections that can take the media inside the containers being added, offered beside the containers themselves
     *
     * @return list<Collection>
     */
    public function getContentsCollections(): array
    {
        $user = $this->gatekeeper->getUser();
        if (!$this->getContentsEnabled() || !$user instanceof User) {
            return [];
        }

        // what each container hands over; a collection is offered when it takes at least one of those for every container
        $held = array_map(
            static fn(string $objectType): array => match ($objectType) {
                'artist' => [(AmpConfig::get_bool('album_group')) ? 'album' : 'album_disk'],
                'folder' => ['folder', 'song', 'podcast_episode', 'video'],
                'label' => ['artist'],
                'podcast' => ['podcast_episode'],
                default => ['song'],
            },
            $this->requestedTypes()
        );

        $collections = [];
        foreach ($this->collectionsAccepting($user, []) as $collection) {
            if (array_all($held, static fn(array $types): bool => array_any($types, $collection->acceptsType(...)))) {
                $collections[] = $collection;
            }
        }

        return $collections;
    }

    /**
     * Only a container has media to take apart, so anything else being added drops this group.
     */
    public function getContentsEnabled(): bool
    {
        $types = $this->requestedTypes();

        return $this->getCollectionsEnabled()
            && $types !== []
            && array_all($types, static fn(string $objectType): bool => in_array($objectType, Collection::CONTAINER_TYPES, true));
    }

    public function getContentsHeading(): string
    {
        return T_('Collection Items');
    }

    public function getNewCollectionTitle(): string
    {
        return T_('Collection Name');
    }

    public function getNewPlaylistTitle(): string
    {
        return T_('Playlist Name');
    }

    /**
     * A multi-select spanning types, as `type:id,id;type:id,id`. Empty for a single object.
     */
    public function getObjectGroups(): string
    {
        return $this->object_groups;
    }

    public function getObjectIds(): string
    {
        return $this->object_ids;
    }

    public function getObjectType(): string
    {
        return $this->object_type;
    }

    public function getPlaylistHeading(): string
    {
        return T_('Playlists');
    }

    /**
     * Returns a list containing all playlists of the current user
     *
     * @return Playlist[]
     */
    public function getPlaylists(): array
    {
        return $this->playlistLoader->loadByUserId(
            $this->gatekeeper->getUserId(),
            $this->gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN)
        );
    }

    /**
     * Whether a playlist could hold what is being added
     *
     * A type that expands to no media at all drops the playlist half rather than offering a destination
     * that would silently add nothing.
     */
    public function getPlaylistsEnabled(): bool
    {
        return array_all($this->requestedTypes(), fn($objectType) => in_array($objectType, self::PLAYLIST_TYPES, true));
    }

    #[Override]
    protected function templateFile(): string
    {
        return $this->findTemplate('playlist/new_dialog.phtml');
    }

    /**
     * The requested types, or nothing at all when even one of them cannot be curated
     *
     * @return list<string>
     */
    private function acceptedTypes(): array
    {
        $types = $this->requestedTypes();
        foreach ($types as $objectType) {
            if (!Collection::isValidType($objectType)) {
                return [];
            }
        }

        return $types;
    }

    /**
     * @param list<string> $accepted
     * @return list<Collection>
     */
    private function collectionsAccepting(User $user, array $accepted): array
    {
        $collections = [];
        foreach ($this->collectionRepository->getByUser($user) as $collectionId) {
            $collection = $this->collectionRepository->findById($collectionId);
            // A pinned collection only appears when it accepts every type being added, so picking it cannot
            // half-work; a mixed one accepts anything valid.
            if (!$collection instanceof Collection || !$collection->has_collaborate($user)) {
                continue;
            }

            foreach ($accepted as $objectType) {
                if (!$collection->acceptsType($objectType)) {
                    continue 2;
                }
            }

            $collections[] = $collection;
        }

        return $collections;
    }

    /**
     * The types this dialog is being asked to add
     *
     * @return list<string>
     */
    private function requestedTypes(): array
    {
        $types = [];
        if ($this->object_groups !== '') {
            // `type:id,id;type:id,id` from a multi-select spanning types
            foreach (explode(';', $this->object_groups) as $group) {
                if ($group !== '') {
                    $types[] = explode(':', $group)[0];
                }
            }
        } else {
            $types[] = $this->object_type;
        }

        // The interface names a genre after its table, so it arrives as `tag` and has to be spelled the way a collection stores it before anything is checked against `VALID_TYPES`
        $types = array_map(Collection::denormalizeType(...), $types);

        return array_values(array_unique($types));
    }
}
