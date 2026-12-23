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

use Ampache\Module\Catalog\Catalog;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\User;

/**
 * The visibility rule every api version applies before serving an object's art
 */
trait ArtVisibilityTrait
{
    /**
     * A withdrawn, private or catalog-filtered object is not visible; a missing one passes and gets no art
     */
    private function isArtVisible(ModelFactoryInterface $modelFactory, string $type, int $objectId, User $user): bool
    {
        if ($type === 'song') {
            $song = $modelFactory->createSong($objectId);

            return $song->isNew() || ($song->isVisible($user) && Catalog::has_access($song->getCatalogId(), $user->getId()));
        }

        if ($type === 'album') {
            $album = $modelFactory->createAlbum($objectId);

            return $album->isNew() || ($album->isVisible($user) && Catalog::has_access($album->getCatalogId(), $user->getId()));
        }

        if ($type === 'playlist' || $type === 'search' || $type === 'smartlist') {
            return $this->isListVisible($modelFactory, $type, $objectId, $user);
        }

        $item = match ($type) {
            'artist' => $modelFactory->createArtist($objectId),
            'video' => $modelFactory->createVideo($objectId),
            'podcast' => new Podcast($objectId),
            'podcast_episode' => $modelFactory->createPodcastEpisode($objectId),
            'live_stream' => $modelFactory->createLiveStream($objectId),
            default => null,
        };

        return $item === null || $item->isNew() || $item->isShownTo($user);
    }

    /**
     * A private playlist or smartlist is only shown to who may open it, never to a caller without a user;
     * a missing one passes and gets no art
     */
    private function isListVisible(
        ModelFactoryInterface $modelFactory,
        string $type,
        int $objectId,
        ?User $user,
    ): bool {
        if ($type === 'playlist') {
            $list = $modelFactory->createPlaylist($objectId);
        } else {
            $list = $modelFactory->createSmartlist($objectId, $user);
        }

        if ($list->isNew()) {
            return true;
        }

        // without an account only a public list shows, not one the session's user could open
        if (!$user instanceof User) {
            return !$list->isPrivate();
        }

        return $list->isVisible($user);
    }
}
