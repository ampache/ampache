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

use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Wanted;

/**
 * @phpstan-type DatabaseRow array{
 *     id: int,
 *     user: int,
 *     artist: ?int,
 *     artist_mbid: ?string,
 *     artist_name?: ?string,
 *     release_type?: ?string,
 *     mbid: ?string,
 *     name: ?string,
 *     year: ?int,
 *     date: int,
 *     accepted: int
 * }
 */
interface WantedRepositoryInterface
{
    /**
     * Marks a wanted item as accepted
     */
    public function accept(string $musicbrainzId): void;

    /**
     * This cleans out unused wanted items
     */
    public function collectGarbage(): void;

    /**
     * Delete wanted release.
     */
    public function deleteByMusicbrainzId(
        string $musicbrainzId,
        ?User $user = null,
    ): void;

    /**
     * Check if a release mbid is already marked as wanted
     */
    public function find(string $musicbrainzId, User $user): ?int;

    /**
     * Get wanted list.
     *
     * @return int[]
     */
    public function findAll(?User $user = null): array;

    /**
     * The artist name stored for any release of this artist MusicBrainz id.
     */
    public function findArtistName(string $artistMbid): ?string;

    /**
     * Find the wanted releases stored for an artist MusicBrainz id.
     *
     * @return list<Wanted>
     */
    public function findByArtistMusicBrainzId(string $artistMbid): array;

    /**
     * Find a single item by its id
     */
    public function findById(int $itemId): ?Wanted;

    /**
     * Find wanted release by mbid.
     */
    public function findByMusicBrainzId(string $mbid): ?Wanted;

    /**
     * Find wanted release by name.
     */
    public function findByName(string $name): ?Wanted;

    /**
     * Get accepted wanted release count.
     */
    public function getAcceptedCount(): int;

    /**
     * retrieves the info from the database and puts it in the cache
     *
     * @return null|DatabaseRow
     */
    public function getById(int $wantedId): ?array;

    /**
     * Returns the full rows for a set of ids, for the object cache
     *
     * @param array<int|string> $wantedIds
     * @return list<DatabaseRow>
     */
    public function getRowsByIds(array $wantedIds): array;

    /**
     * The fewest and most tracks MusicBrainz lists for the release group, once they have been looked up
     *
     * @return null|array{min: int, max: int}
     */
    public function getTrackCounts(string $musicbrainzId): ?array;

    public function ignore(string $musicbrainzId): void;

    /**
     * Whether the release is already in the library, by release group or by artist and name; `since` counts only albums added from then on
     */
    public function isInLibrary(
        ?string $musicbrainzId,
        ?int $artistId,
        ?string $name,
        ?int $since = null,
    ): bool;

    /**
     * Migrate an object associate stats to a new object
     */
    public function migrateArtist(int $oldObjectId, int $newObjectId): void;

    public function prototype(): Wanted;

    /**
     * Stores the library artist on the wanted releases that only carry its MusicBrainz id, and returns how many were updated
     */
    public function resolveArtists(): int;

    /**
     * Put an ignored release back to pending.
     */
    public function restore(string $musicbrainzId): void;

    /**
     * Store the artist name on every release of this artist MusicBrainz id that has none.
     */
    public function setArtistName(string $artistMbid, string $name): void;

    /**
     * Marks a wanted item as ignored, so it stays on the list without being fetched or offered again
     */
    /**
     * Records the release type of a wanted release that was stored without one
     */
    public function setReleaseType(string $musicbrainzId, string $releaseType): void;

    public function setTrackCounts(string $musicbrainzId, int $min, int $max): void;
}
