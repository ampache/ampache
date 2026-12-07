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

use Ampache\Repository\Model\Folder;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Video;

interface FolderRepositoryInterface
{
    /**
     * This cleans out unused folders
     */
    public function collectGarbage(): void;

    /**
     * Removes the folder_map rows for a known, already-deleted batch of objects and decrements the affected
     * folders' own stats by exactly what those objects held, instead of the full catalog-wide recompute
     * collectGarbage() does
     *
     * @param array<int, array{total_count: int, total_skip: int, time: int}> $objectStats keyed by object id
     */
    public function collectGarbageForObjects(string $objectType, array $objectStats): void;

    public function create(string $folderName, int $catalogId, string $folderPath = '', ?int $parent_id = null): ?Folder;

    public function delete(int $folderId): void;

    public function findById(?int $folderId = null): ?Folder;

    /**
     * Return the list of all available folders
     *
     * @return string[]
     */
    public function getAll(): array;

    /**
     * Reads the folders of one catalog keyed by lowercased path, for the scanner's in-process cache
     *
     * @return array<string, int>
     */
    public function getByCatalogKeyedByPathName(int $catalogId): array;

    public function getByName(string $folderName, ?int $catalogId = null, ?int $parent = null): Folder|Podcast_Episode|Song|Video|null;

    public function getByPathName(string $folderPath, int $catalogId = 0, ?string $parentPath = null): ?Folder;

    /**
     * Returns the subset of the given catalogs whose song/video/podcast_episode rows are all mapped
     * into `folder_map`. A catalog never scanned for folders, one scanned but added to since (a plain
     * "Add" never touches `folder_map`), or one that cannot be mapped at all, is absent from the result
     * rather than contributing a folder tree with gaps in it.
     *
     * @param int[] $catalogIds
     * @return int[]
     */
    public function getCatalogIdsWithFolderMap(array $catalogIds): array;

    /**
     * Returns the direct children of the given catalogs' own top-level folders, merged into one list
     *
     * @param int[] $catalogIds
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    public function getCatalogRootChildren(array $catalogIds, int $userId = -1): array;

    /**
     * Returns the direct children of a folder. Pass null for the virtual root.
     *
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    public function getChildren(?int $folderId, int $userId = -1): array;

    /**
     * Return the number of entries in the database...
     */
    public function getItemCount(): int;

    /**
     * Counts everything playable below a folder, without hydrating the rows
     */
    public function getMediaCount(Folder $folder, int $userId = -1): int;

    /**
     * Returns everything below a folder, optionally narrowed to a single type
     *
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    public function getMedias(Folder $folder, ?string $filterType = null, int $userId = -1): array;

    /**
     * Returns a folder's own name, null when there is no such folder
     */
    public function getNameById(int $folderId): ?string;

    /**
     * Returns the contents of a folder. Pass null for the virtual root.
     *
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    public function getObjects(?int $folderId, int $userId = -1): array;

    /**
     * The label of a root folder whose name another root shares, null when it is not a root or its name is unique
     */
    public function getRootDisplayName(int $folderId): ?string;

    /**
     * Reads whole folder rows for the in-process cache, in one statement instead of one per object
     *
     * @param array<int|string> $folderIds
     * @return list<array<string, mixed>>
     */
    public function getRowsByIds(array $folderIds): array;

    /**
     * Whether the folder has any mapped children
     */
    public function hasChildren(int $folderId, int $userId = -1): bool;

    public function lookup(string $folderName, int $catalogId = 0, ?int $parent_id = null): int;

    public function lookupByPathName(string $folderPath, int $catalogId = 0): int;

    /**
     * Maps a media file into the folder its path names, creating the folder chain when it is missing
     *
     * Returns whether a new folder_map row was actually inserted
     */
    public function mapObject(string $objectType, int $objectId, string $filePath, int $catalogId): bool;

    /**
     * Maps a whole catalog's worth of objects under a folder named after the catalog itself, using each file's directory only from where the catalog's own files actually diverge
     *
     * @param array<int, string> $filesByObjectId
     * Returns the number of objects (re)mapped
     */
    public function mapObjectsUnderCatalogRoot(string $objectType, array $filesByObjectId, string $catalogName, int $catalogId): int;

    /**
     * Moves every folder_map row of the given type from one object onto another
     */
    public function migrateObject(string $objectType, int $oldObjectId, int $newObjectId): void;

    /**
     * Saves the folder, inserting it when it is new
     *
     * Returns the id of a newly created folder, null when an existing one was updated
     */
    public function persist(Folder $folder): ?int;

    /**
     * Repeatedly removes folders with nothing left inside them, so browsing never shows a dead end
     */
    public function pruneEmptyFolders(): void;

    /**
     * Removes folder_map rows for one object type whose underlying rows were deleted elsewhere (e.g. by
     * Clean), so a folder they emptied is recognized as empty right away rather than at the next full sweep
     */
    public function removeDeletedObjectMappings(LibraryItemEnum $objectType): void;

    /**
     * Returns the one artist every song below a folder belongs to, or failing that the one album artist its
     * albums share; null when there is none or more than one
     *
     * A client that treats every `getIndexes` entry as artist-openable (calling `getArtist` instead of
     * `getMusicDirectory`) needs this to resolve a folder back to the artist it represents.
     */
    public function resolveSingleArtistId(Folder $folder, int $userId = -1): ?int;

    /**
     * Update folder counts columns after large actions
     */
    public function update_folder_counts(): void;

    /**
     * Update mapping table after large actions
     */
    public function update_folder_map(): void;

    public function update_utime(int $folder_id, int $time = 0): void;
}
