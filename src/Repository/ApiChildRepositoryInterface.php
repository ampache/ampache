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

namespace Ampache\Repository;

/**
 * Child object ids an API list returns beside its parents, the legacy forms kept apart from the filtered ones
 */
interface ApiChildRepositoryInterface
{
    /**
     * @param string|null $mapType 'album' or 'song' to keep one credit kind, null for either
     * @param bool $enabledCatalogsOnly drop albums whose catalog is disabled
     * @return list<int>
     */
    public function getAlbumIdsOfArtist(int $artistId, ?string $mapType, bool $enabledCatalogsOnly): array;

    /**
     * @return list<int>
     */
    public function getEpisodeIdsOfPodcast(int $podcastId): array;

    /**
     * @param bool $songsOnly drop the items that are not songs
     * @return list<array{object_id: int, object_type: string}>
     */
    public function getPlaylistItems(int $playlistId, bool $songsOnly): array;

    /**
     * @param bool $playableOnly enabled songs of enabled catalogs, in disk and track order
     * @return list<int>
     */
    public function getSongIdsOfAlbum(int $albumId, bool $playableOnly): array;

    /**
     * Enabled songs of enabled catalogs on one disk, in track order
     *
     * @return list<int>
     */
    public function getSongIdsOfAlbumDisk(int $albumDiskId): array;
}
