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

use Ampache\Repository\Model\WantedDownloadStateEnum;

/**
 * @phpstan-type TransferFile array{filename: string, size: int, id: string}
 * @phpstan-type DownloadRow array{
 *     id: int,
 *     user: int,
 *     wanted: ?int,
 *     artist: ?int,
 *     artist_name: string,
 *     mbid: string,
 *     name: string,
 *     state: WantedDownloadStateEnum,
 *     peer: ?string,
 *     directory: ?string,
 *     files: list<TransferFile>,
 *     expected: int,
 *     format: ?string,
 *     detail: ?string,
 *     created: int,
 *     updated: int
 * }
 */
interface WantedDownloadRepositoryInterface
{
    /**
     * Starts a new attempt in the pending state and returns its id
     */
    public function create(
        int $userId,
        ?int $wantedId,
        ?int $artistId,
        string $artistName,
        string $mbid,
        string $name,
    ): int;

    /**
     * Every attempt that is still pending or downloading, oldest first
     *
     * @return list<DownloadRow>
     */
    public function findActive(): array;

    /**
     * The artist name an attempt for one of this artist's wanted albums recorded.
     */
    public function findArtistName(string $artistMbid): ?string;

    /**
     * The newest download attempts, newest first
     *
     * @return list<DownloadRow>
     */
    public function findRecent(int $limit): array;

    /**
     * Accepted wanted releases that have never had a download attempt
     *
     * @return list<array{id: int, user: int, artist: ?int, artist_name: string, mbid: string, name: string}>
     */
    public function findUnrequested(): array;

    /**
     * Whether this user has an attempt for the release that has not finished
     */
    public function hasActive(string $mbid, int $userId): bool;

    /**
     * Whether any earlier attempt for the release by this user ended with its files downloaded
     */
    public function hasCompleted(string $mbid, int $userId): bool;

    /**
     * Records the folder chosen from a search and the transfers queued for it
     *
     * @param list<TransferFile> $files
     */
    public function markDownloading(
        int $id,
        string $peer,
        string $directory,
        array $files,
    ): void;

    /**
     * Stores the artist name an attempt was missing
     */
    public function setArtistName(int $id, string $artistName): void;

    /**
     * Ends or moves an attempt on; the format is only known once the files are down
     */
    public function setState(
        int $id,
        WantedDownloadStateEnum $state,
        ?string $detail = null,
        ?string $format = null,
    ): void;
}
