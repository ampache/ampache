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

use Ampache\Config\AmpConfig;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\Database\Exception\DatabaseException;
use Ampache\Module\Database\Search\WithdrawnFilter;
use Ampache\Module\System\LegacyLogger;
use Ampache\Repository\Model\Folder;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Video;
use PDO;
use PDOStatement;
use Psr\Log\LoggerInterface;

final readonly class FolderRepository implements FolderRepositoryInterface
{
    /** Minimum time since a directory's own mtime changed before `catalog_clean_empty_dirs` may remove it */
    private const int EMPTY_DIR_MIN_AGE = 3600;

    /** Catalog types whose stored file is not a path on this server, so their folders are built by their own scan */
    private const array VIRTUAL_PATH_CATALOG_TYPES = ['seafile', 'dropbox'];

    public function __construct(
        private DatabaseConnectionInterface $connection,
        private LoggerInterface $logger,
    ) {}

    /**
     * This cleans out unused folders
     */
    public function collectGarbage(): void
    {
        try {
            $this->connection->query('UPDATE `folder` SET `parent` = NULL WHERE `parent` = -1;');
            $this->connection->query("DELETE FROM `folder_map` WHERE `folder_id` IN (SELECT `id` FROM `folder` WHERE `path_name` LIKE 'http:%' OR `path_name` LIKE 'https:%');");
            $this->connection->query("DELETE FROM `folder_map` WHERE `object_type` = 'folder' AND `object_id` IN (SELECT `id` FROM `folder` WHERE `path_name` LIKE 'http:%' OR `path_name` LIKE 'https:%');");
            $this->connection->query("DELETE FROM `folder` WHERE `path_name` LIKE 'http:%' OR `path_name` LIKE 'https:%';");
            $this->connection->query('DELETE FROM `folder_map` WHERE `folder_map`.`folder_id` NOT IN (SELECT `folder`.`id` FROM `folder`);');
            $this->connection->query("DELETE FROM `folder_map` WHERE `folder_map`.`object_type` = 'podcast_episode' AND `folder_map`.`object_id` NOT IN (SELECT `podcast_episode`.`id` FROM `podcast_episode`);");
            $this->connection->query("DELETE FROM `folder_map` WHERE `folder_map`.`object_type` = 'song' AND `folder_map`.`object_id` NOT IN (SELECT `song`.`id` FROM `song`);");
            $this->connection->query("DELETE FROM `folder_map` WHERE `folder_map`.`object_type` = 'video' AND `folder_map`.`object_id` NOT IN (SELECT `video`.`id` FROM `video`);");
            $this->connection->query("DELETE FROM `folder_map` WHERE `folder_map`.`object_type` = 'folder' AND `folder_map`.`object_id` NOT IN (SELECT `folder`.`id` FROM `folder`);");
            $this->connection->query('DELETE FROM `folder` WHERE `folder`.`catalog` NOT IN (SELECT `catalog`.`id` FROM `catalog`);');
            $this->pruneEmptyFolders();
            $this->update_folder_counts();
        } catch (DatabaseException) {
            $this->logger->error(
                'collectGarbage error',
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );
        }
    }

    /**
     * Removes the folder_map rows for a known, already-deleted batch of objects and decrements the affected
     * folders' own stats by exactly what those objects held, instead of the full catalog-wide recompute
     * collectGarbage()/update_folder_counts() does
     *
     * @param array<int, array{total_count: int, total_skip: int, time: int}> $objectStats keyed by object id
     */
    public function collectGarbageForObjects(string $objectType, array $objectStats): void
    {
        if ($objectStats === []) {
            return;
        }

        $idList = implode(',', array_map(intval(...), array_keys($objectStats)));

        try {
            // read the mapping before it is deleted, to know which folders lose which objects
            $result            = $this->connection->query(
                "SELECT `object_id`, `folder_id` FROM `folder_map` WHERE `object_type` = ? AND `object_id` IN ($idList);",
                [$objectType]
            );
            $folderIdByObject = [];
            while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
                $folderIdByObject[(int) $row['object_id']] = (int) $row['folder_id'];
            }

            $this->connection->query("DELETE FROM `folder_map` WHERE `object_type` = ? AND `object_id` IN ($idList);", [$objectType]);

            if ($folderIdByObject === []) {
                return;
            }

            $folderIds         = array_values(array_unique($folderIdByObject));
            $ancestorsByFolder = [];
            $foldersResult     = $this->connection->query(
                'SELECT `id`, `path` FROM `folder` WHERE `id` IN (' . implode(',', array_map(intval(...), $folderIds)) . ');'
            );
            while ($row = $foldersResult->fetch(PDO::FETCH_ASSOC)) {
                $ancestorsByFolder[(int) $row['id']] = array_map(intval(...), array_filter(explode(',', (string) $row['path'])));
            }

            // object_count is a direct per-folder tally, so only the immediate folder loses one per removed mapping
            $objectCountDelta = [];
            // total_count/total_skip/time roll up to every ancestor too, same as rollUpFolderCounts()
            $statsDelta = [];

            foreach ($folderIdByObject as $objectId => $folderId) {
                $objectCountDelta[$folderId] = ($objectCountDelta[$folderId] ?? 0) + 1;

                $stats = $objectStats[$objectId];
                foreach ([$folderId, ...($ancestorsByFolder[$folderId] ?? [])] as $id) {
                    $statsDelta[$id] ??= [0, 0, 0];
                    $statsDelta[$id][0] += $stats['total_count'];
                    $statsDelta[$id][1] += $stats['total_skip'];
                    $statsDelta[$id][2] += $stats['time'];
                }
            }

            foreach ($objectCountDelta as $folderId => $delta) {
                $this->connection->query(
                    'UPDATE `folder` SET `object_count` = GREATEST(`object_count` - ?, 0) WHERE `id` = ?;',
                    [$delta, $folderId]
                );
                $this->connection->query(
                    "UPDATE `folder` SET `playable` = EXISTS (SELECT 1 FROM `folder_map` WHERE `folder_id` = ? AND `object_type` != 'folder') WHERE `id` = ?;",
                    [$folderId, $folderId]
                );
            }

            foreach ($statsDelta as $folderId => [$count, $skip, $time]) {
                $this->connection->query(
                    'UPDATE `folder` SET `total_count` = GREATEST(`total_count` - ?, 0), `total_skip` = GREATEST(`total_skip` - ?, 0), `time` = GREATEST(`time` - ?, 0) WHERE `id` = ?;',
                    [$count, $skip, $time, $folderId]
                );
            }
        } catch (DatabaseException) {
            $this->logger->error(
                'collectGarbageForObjects error',
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );
        }
    }

    public function create(string $folderName, int $catalogId, string $folderPath = '', ?int $parent_id = null): ?Folder
    {
        //$this->logger->debug('CREATE ' . $folderName . ' ' . $folderPath . ' ' . $parent_id, [LegacyLogger::CONTEXT_TYPE => self::class]);
        $folderId = Folder::create([
            'name' => $folderName,
            'catalog' => $catalogId,
            'path_name' => $folderPath,
            'parent' => $parent_id,
        ]);

        if (!$folderId) {
            return null;
        }

        // the map is told here rather than waiting for the next full rebuild, which is what left it disagreeing
        // with `folder` for everything a scan created in between
        $this->connection->query(
            "INSERT INTO `folder_map` (`folder_id`, `object_id`, `object_type`, `name`, `catalog`, `path_name`) SELECT ?, ?, 'folder', ?, ?, ? FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `folder_map` WHERE `object_id` = ? AND `object_type` = 'folder');",
            [$parent_id, $folderId, $folderName, $catalogId, $folderPath, $folderId]
        );

        return new Folder($folderId);
    }

    public function delete(int $folderId): void
    {
        $folder = new Folder($folderId);
        if ($folder->isNew() || $folder->object_count > 0) {
            return;
        }

        if (!$folder->path_name || !file_exists($folder->path_name) || rmdir($folder->path_name)) {
            $this->connection->query(
                'DELETE FROM `folder` WHERE `id` = ?;',
                [$folderId]
            );
            $this->connection->query(
                "DELETE FROM `folder_map` WHERE `folder_id` = ? OR (`object_id` = ? AND `object_type` = 'folder');",
                [$folderId, $folderId]
            );
            $this->connection->query('UPDATE `folder` SET `object_count` = (SELECT COUNT(*) FROM `folder_map` AS `map_count` WHERE `map_count`.`folder_id` = `folder`.`id`);');
        }
    }

    public function findById(?int $folderId = null): ?Folder
    {
        if (!$folderId) {
            return null;
        }

        $folder = new Folder($folderId);
        if ($folder->isNew()) {
            return null;
        }

        return $folder;
    }

    /**
     * Return the list of all available folders
     *
     * @return string[]
     */
    public function getAll(): array
    {
        $result = $this->connection->query('SELECT `id`, `name` FROM `folder`');

        $folders = [];

        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $folders[(int) $row['id']] = $row['name'];
        }

        return $folders;
    }

    /**
     * Reads the folders of one catalog keyed by lowercased path, for the scanner's in-process cache
     *
     * @return array<string, int>
     */
    public function getByCatalogKeyedByPathName(int $catalogId): array
    {
        $result = $this->connection->query(
            'SELECT `id`, `path_name` FROM `folder` WHERE `catalog` = ? AND `path_name` IS NOT NULL;',
            [$catalogId]
        );

        $folders = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $folders[strtolower((string) $row['path_name'])] = (int) $row['id'];
        }

        return $folders;
    }

    public function getByName(string $folderName, ?int $catalogId = null, ?int $parent = null): Folder|Podcast_Episode|Song|Video|null
    {
        $sql    = 'SELECT `folder_map`.`object_id`, `folder_map`.`object_type` FROM `folder_map` WHERE `folder_map`.`name` = ? ';
        $params = [$folderName];
        if (($catalogId)) {
            $sql .= 'AND `folder_map`.`catalog` = ? ';
            $params[] = $catalogId;
        }

        if ($parent) {
            $sql .= 'AND `folder_map`.`folder_id` = ? ';
            $params[] = $parent;
        }

        if ($parent === null) {
            $sql .= 'AND `folder_map`.`folder_id` IS NULL ';
        }

        //$this->logger->debug('getByName ' . sprintf('SQL %s', $sql) . print_r([$folderName, $catalogId, $parent], true), [LegacyLogger::CONTEXT_TYPE => self::class]);

        $result = $this->connection->query($sql . 'LIMIT 1;', $params);

        if ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            switch ($row['object_type']) {
                case 'folder':
                    return new Folder($row['object_id']);
                case 'song':
                    return new Song($row['object_id']);
                case 'video':
                    return new Video($row['object_id']);
                case 'podcast_episode':
                    return new Podcast_Episode($row['object_id']);
            }
        }

        return null;
    }

    public function getByPathName(string $folderPath, int $catalogId = 0, ?string $parentPath = null): ?Folder
    {
        $sql    = 'SELECT `folder`.`id` FROM `folder` WHERE `folder`.`path_name` = ? ';
        $params = [$folderPath];
        if (($catalogId !== 0)) {
            $sql .= 'AND `folder`.`catalog` = ? ';
            $params[] = $catalogId;
        }

        if ($parentPath) {
            $sql .= 'AND `folder`.`parent` = (SELECT `id` FROM `folder` WHERE `path_name` = ?);';
            $params[] = $parentPath;
        }

        //$this->logger->debug('getByPathName ' . sprintf('SQL %s', $sql) . print_r($params, true), [LegacyLogger::CONTEXT_TYPE => self::class]);

        $rowId = $this->connection->fetchOne($sql, $params);
        if ($rowId === false) {
            return null;
        }

        return new Folder((int) $rowId);
    }

    public function getCatalogIdsWithFolderMap(array $catalogIds): array
    {
        if ($catalogIds === []) {
            return [];
        }

        $ids          = array_values(array_map(intval(...), $catalogIds));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        // a catalog scanned for folders once but added to since (a plain catalog "Add" never touches
        // folder_map) still has folder rows, so completeness - not mere presence - decides the fallback
        $clauses = [];
        $params  = [];
        foreach (['song', 'video', 'podcast_episode'] as $objectType) {
            $clauses[] = "SELECT `{$objectType}`.`catalog` FROM `{$objectType}` LEFT JOIN `folder_map` ON `folder_map`.`object_id` = `{$objectType}`.`id` AND `folder_map`.`object_type` = '{$objectType}' WHERE `{$objectType}`.`catalog` IN ({$placeholders}) AND `folder_map`.`object_id` IS NULL AND `{$objectType}`.`file` NOT LIKE 'http://%' AND `{$objectType}`.`file` NOT LIKE 'https://%'";
            array_push($params, ...$ids);
        }

        $result = $this->connection->query(
            'SELECT DISTINCT `catalog` FROM (' . implode(' UNION ALL ', $clauses) . ') AS `incomplete`;',
            $params
        );

        $incompleteCatalogIds = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $incompleteCatalogIds[] = (int) $row['catalog'];
        }

        return array_values(array_diff($ids, $incompleteCatalogIds));
    }

    /**
     * Returns the direct children of the given catalogs' own top-level folders, merged into one list
     *
     * @param int[] $catalogIds
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    public function getCatalogRootChildren(array $catalogIds, int $userId = -1): array
    {
        if ($catalogIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($catalogIds), '?'));
        $filterSql    = $this->catalogFilterSql('folder_map', $userId) . $this->withdrawnMapSql($userId);

        $result = $this->connection->query(
            "SELECT `folder_map`.`object_id`, `folder_map`.`object_type` FROM `folder_map` INNER JOIN `folder` ON `folder`.`id` = `folder_map`.`folder_id` WHERE `folder`.`parent` IS NULL AND `folder`.`catalog` IN ({$placeholders}){$filterSql} ORDER BY `folder_map`.`name`;",
            array_values(array_map(intval(...), $catalogIds))
        );

        return $this->mapObjectRows($result);
    }

    /**
     * Returns the direct children of a folder. Pass null for the virtual root, whose children are
     * the unparented folder_map rows.
     *
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    public function getChildren(?int $folderId, int $userId = -1): array
    {
        // WebDAV lists these rows, a disabled file there would still show to someone who may not download it
        $filterSql = $this->catalogFilterSql('folder_map', $userId) . $this->withdrawnMapSql($userId);

        $result = ($folderId === null)
            ? $this->connection->query("SELECT `object_id`, `object_type` FROM `folder_map` WHERE `folder_id` IS NULL{$filterSql} ORDER BY `name`;")
            : $this->connection->query("SELECT `object_id`, `object_type` FROM `folder_map` WHERE `folder_id` = ?{$filterSql} ORDER BY `name`;", [$folderId]);

        return $this->mapObjectRows($result);
    }

    /**
     * Return the number of entries in the database...
     */
    public function getItemCount(): int
    {
        $db_results = $this->connection->query('SELECT COUNT(*) AS `count` FROM `folder`;');
        if (($results = $db_results->fetch(PDO::FETCH_ASSOC)) && array_key_exists('count', $results)) {
            return (int) $results['count'];
        }

        return 0;
    }

    /**
     * Counts everything playable below a folder, without hydrating the rows
     */
    public function getMediaCount(Folder $folder, int $userId = -1): int
    {
        $filterSql = $this->catalogFilterSql('folder_map', $userId);

        $count = $this->connection->fetchOne(
            "SELECT COUNT(*) FROM `folder_map` WHERE `folder_map`.`object_type` != 'folder' AND (`folder_map`.`folder_id` = ? OR `folder_map`.`path_name` LIKE ?){$filterSql};",
            [$folder->getId(), $folder->path_name . '/%']
        );

        return ($count === false)
            ? 0
            : (int) $count;
    }

    /**
     * Returns everything below a folder, optionally narrowed to a single type
     *
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    public function getMedias(Folder $folder, ?string $filterType = null, int $userId = -1): array
    {
        $filterSql = $this->catalogFilterSql('folder_map', $userId) . $this->withdrawnMapSql($userId);

        $result = ($filterType === null)
            ? $this->connection->query(
                "SELECT `folder_map`.`object_id`, `folder_map`.`object_type` FROM `folder_map` WHERE `folder_map`.`object_type` != 'folder' AND (`folder_map`.`folder_id` = ? OR `folder_map`.`path_name` LIKE ?){$filterSql} ORDER BY `folder_map`.`name`;",
                [$folder->getId(), $folder->path_name . '/%']
            )
            : $this->connection->query(
                "SELECT `folder_map`.`object_id`, `folder_map`.`object_type` FROM `folder_map` WHERE `folder_map`.`object_type` = ? AND (`folder_map`.`folder_id` = ? OR `folder_map`.`path_name` LIKE ?){$filterSql} ORDER BY `folder_map`.`name`;",
                [$filterType, $folder->getId(), $folder->path_name . '/%']
            );

        return $this->mapObjectRows($result);
    }

    /**
     * Returns a folder's own name, null when there is no such folder
     */
    public function getNameById(int $folderId): ?string
    {
        $name = $this->connection->fetchOne(
            'SELECT `folder`.`name` AS `f_name` FROM `folder` WHERE `id` = ?;',
            [$folderId]
        );

        return ($name === false)
            ? null
            : (string) $name;
    }

    /**
     * Returns the contents of a folder. Pass null for the virtual root, which lists the top-level
     * folders themselves rather than folder_map rows.
     *
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    public function getObjects(?int $folderId, int $userId = -1): array
    {
        if ($folderId === null) {
            return $this->mapObjectRows(
                $this->connection->query("SELECT `id` AS `object_id`, 'folder' AS `object_type`, `name` FROM `folder` WHERE `parent` IS NULL{$this->catalogFilterSql('folder', $userId)} ORDER BY `name`;")
            );
        }

        // sub-folders are read from `folder` itself, the way the root above already is: `folder_map` only learns
        // about a folder when the whole map is rebuilt, so a listing that trusted it stopped at the first level
        // holding anything scanned since
        return $this->mapObjectRows(
            $this->connection->query(
                "(SELECT `id` AS `object_id`, 'folder' AS `object_type`, `name`, 0 AS `sort_group` FROM `folder` WHERE `parent` = ?{$this->catalogFilterSql('folder', $userId)}) "
                . "UNION ALL "
                . "(SELECT `object_id`, `object_type`, `name`, 1 AS `sort_group` FROM `folder_map` WHERE `folder_id` = ? AND `object_type` != 'folder'{$this->catalogFilterSql('folder_map', $userId)}{$this->withdrawnMapSql($userId)}) "
                . "ORDER BY `sort_group`, `name`;",
                [$folderId, $folderId]
            )
        );
    }

    public function getRootDisplayName(int $folderId): ?string
    {
        $row = $this->connection->query(
            'SELECT `f`.`name`, `c`.`catalog_type`, `c`.`name` AS `catalog_name`, '
            . '(SELECT COUNT(*) FROM `folder` AS `r` WHERE `r`.`parent` IS NULL AND `r`.`name` = `f`.`name`) AS `same_name`, '
            . '(SELECT COUNT(*) FROM `folder` AS `r` INNER JOIN `catalog` AS `rc` ON `rc`.`id` = `r`.`catalog` WHERE `r`.`parent` IS NULL AND `r`.`name` = `f`.`name` AND `rc`.`catalog_type` = `c`.`catalog_type`) AS `same_type` '
            . 'FROM `folder` AS `f` INNER JOIN `catalog` AS `c` ON `c`.`id` = `f`.`catalog` WHERE `f`.`id` = ? AND `f`.`parent` IS NULL;',
            [$folderId]
        )->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row) || (int) $row['same_name'] < 2) {
            return null;
        }

        // two roots of one type still need telling apart, so the catalog name joins the type
        return ((int) $row['same_type'] < 2)
            ? sprintf('%s (%s)', $row['name'], $row['catalog_type'])
            : sprintf('%s (%s, %s)', $row['name'], $row['catalog_type'], $row['catalog_name']);
    }

    /**
     * Reads whole folder rows for the in-process cache, in one statement instead of one per object
     *
     * @param array<int|string> $folderIds
     * @return list<array<string, mixed>>
     */
    public function getRowsByIds(array $folderIds): array
    {
        if ($folderIds === []) {
            return [];
        }

        $idList = implode(',', array_map(intval(...), $folderIds));

        $result = $this->connection->query('SELECT * FROM `folder` WHERE `id` IN (' . $idList . ')');

        $rows = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Whether the folder has any mapped children
     */
    public function hasChildren(int $folderId, int $userId = -1): bool
    {
        $result = $this->connection->query(
            "SELECT `object_id`, `object_type` FROM `folder_map` WHERE `folder_id` = ?{$this->catalogFilterSql('folder_map', $userId)};",
            [$folderId]
        );

        return $result->rowCount() > 0;
    }

    public function lookup(string $folderName = '', int $catalogId = 0, ?int $parent_id = null): int
    {
        $ret  = -1;
        $name = trim($folderName);

        if ($name !== '') {
            $ret    = 0;
            $sql    = 'SELECT `id` FROM `folder` WHERE `name` = ? AND `catalog` = ?';
            $params = [$name, $catalogId];
            if ($parent_id) {
                $sql .= ' AND `parent` = ?';
                $params[] = $parent_id;
            }

            //$this->logger->debug('lookup' . sprintf('SQL %s', $sql) . print_r($params, true), [LegacyLogger::CONTEXT_TYPE => self::class]);

            $result = $this->connection->fetchOne($sql, $params);

            if ($result !== false) {
                $ret = (int) $result;
            }
        }

        return $ret;
    }

    public function lookupByPathName(string $folderPath = '', int $catalogId = 0): int
    {
        $ret  = -1;
        $name = trim($folderPath);

        if ($name !== '') {
            $ret    = 0;
            $sql    = 'SELECT `id` FROM `folder` WHERE `path_name` = ? AND `catalog` = ?';
            $params = [$name, $catalogId];
            //$this->logger->debug('lookupByPathName ' . sprintf('SQL %s', $sql) . print_r($params, true), [LegacyLogger::CONTEXT_TYPE => self::class]);

            $result = $this->connection->fetchOne($sql, $params);

            if ($result !== false) {
                $ret = (int) $result;
            }
        }

        return $ret;
    }

    /**
     * Maps a media file into the folder its path names, so the file shows up in a folder browse straight away
     *
     * The folder chain is created when it is missing, because a podcast writes its episodes into directories that no
     * catalog scan has walked.
     *
     * Returns whether a new folder_map row was actually inserted, so a caller counting "updated" items
     * doesn't count files it skipped or that were already mapped
     */
    public function mapObject(string $objectType, int $objectId, string $filePath, int $catalogId): bool
    {
        // a virtual-path catalog is mapped by its own scan under the catalog root, never from the stored string
        if ($this->storesVirtualPaths($catalogId)) {
            return false;
        }

        return $this->mapPath($objectType, $objectId, $filePath, $catalogId);
    }

    /**
     * Maps a whole catalog's worth of objects under a folder named after the catalog itself, using each file's directory only from where the catalog's own files actually diverge
     *
     * @param array<int, string> $filesByObjectId
     * Returns the number of objects (re)mapped
     */
    public function mapObjectsUnderCatalogRoot(string $objectType, array $filesByObjectId, string $catalogName, int $catalogId): int
    {
        $realFiles = array_filter($filesByObjectId, fn(string $file): bool => !filter_var($file, FILTER_VALIDATE_URL));
        if ($realFiles === []) {
            return 0;
        }

        $commonDir = $this->findCommonDirectory(array_map(dirname(...), $realFiles));

        $expected = [];
        foreach ($realFiles as $objectId => $file) {
            $relative = ($commonDir !== '')
                ? ltrim(substr($file, strlen($commonDir)), '/')
                : ltrim($file, '/');

            $expected[$objectId] = $catalogName . '/' . $relative;
        }

        $ids          = array_keys($expected);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $result = $this->connection->query(
            "SELECT `object_id`, `path_name`, `name` FROM `folder_map` WHERE `object_type` = ? AND `object_id` IN ($placeholders);",
            [$objectType, ...$ids]
        );

        $current = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $current[(int) $row['object_id']] = $row['path_name'] . '/' . $row['name'];
        }

        $count = 0;
        foreach ($expected as $objectId => $virtualPath) {
            if (($current[$objectId] ?? null) === $virtualPath) {
                continue;
            }

            if (isset($current[$objectId])) {
                $this->connection->query(
                    'DELETE FROM `folder_map` WHERE `object_id` = ? AND `object_type` = ?;',
                    [$objectId, $objectType]
                );
            }

            if ($this->mapPath($objectType, $objectId, $virtualPath, $catalogId)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Moves every folder_map row of the given type from one object onto another
     */
    public function migrateObject(string $objectType, int $oldObjectId, int $newObjectId): void
    {
        $this->connection->query(
            'UPDATE `folder_map` SET `object_id` = ? WHERE `object_id` = ? AND `object_type` = ?;',
            [$newObjectId, $oldObjectId, $objectType]
        );
    }

    /**
     * Saves the folder, inserting it when it is new
     *
     * An insert writes the whole row; an update touches only the fields the edit form owns, so the
     * recorded path and creation time survive a rename.
     *
     * Returns the id of a newly created folder, null when an existing one was updated
     */
    public function persist(Folder $folder): ?int
    {
        if (!$folder->isNew()) {
            $this->connection->query(
                'UPDATE `folder` SET `name` = ?, `catalog` = ?, `parent` = ?, `update_time` = ? WHERE `id` = ?',
                [
                    $folder->name,
                    $folder->catalog,
                    $folder->parent,
                    $folder->update_time,
                    $folder->getId(),
                ]
            );

            return null;
        }

        $this->connection->query(
            'INSERT INTO `folder` (`name`, `catalog`, `parent`, `user`, `addition_time`, `update_time`, `path`, `path_name`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $folder->name,
                $folder->catalog,
                $folder->parent,
                $folder->user,
                $folder->addition_time,
                $folder->update_time,
                $folder->path,
                $folder->path_name,
            ]
        );

        return $this->connection->getLastInsertedId() ?: null;
    }

    /**
     * Repeatedly removes folders with nothing left inside them, so browsing never shows a dead end
     *
     * One pass only catches a leaf with no children; a folder whose only content was subfolders that
     * just got pruned is caught by the next pass, hence the loop. Root folders are included: a remote
     * or subsonic catalog re-anchored under its own name (see mapObjectsUnderCatalogRoot()) leaves its
     * old root folder (e.g. a bare `/mnt`) with nothing under it, and that has to go too. User folders
     * are left alone regardless.
     */
    public function pruneEmptyFolders(): void
    {
        $removeFromDisk = AmpConfig::get_bool('catalog_clean_empty_dirs');

        for ($i = 0; $i < 10; $i++) {
            // a folder holding only folders holds something; the second clause stops the sweep eating a whole tree
            $result = $this->connection->query(
                'SELECT `id`, `path_name` FROM `folder` WHERE `user` IS NULL AND `id` NOT IN (SELECT `folder_id` FROM `folder_map` WHERE `folder_id` IS NOT NULL) AND `id` NOT IN (SELECT `parent` FROM `folder` WHERE `parent` IS NOT NULL);'
            );

            $emptyIds = [];
            while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
                $pathName     = $row['path_name'];
                $existsOnDisk = is_string($pathName) && $pathName !== '' && is_dir($pathName);

                if ($existsOnDisk && $removeFromDisk) {
                    // mtime updates on every add/remove, so a recently-touched dir may just be mid-upload
                    $recentlyTouched = (time() - (@filemtime($pathName) ?: 0)) < self::EMPTY_DIR_MIN_AGE;
                    if ($recentlyTouched || !@rmdir($pathName)) {
                        continue;
                    }
                } elseif ($existsOnDisk) {
                    // a folder still on disk is deliberately empty (e.g. an upload target), not garbage
                    continue;
                }

                $emptyIds[] = (int) $row['id'];
            }

            if ($emptyIds === []) {
                return;
            }

            $placeholders = implode(',', array_fill(0, count($emptyIds), '?'));
            $this->connection->query("DELETE FROM `folder_map` WHERE `object_type` = 'folder' AND `object_id` IN ($placeholders);", $emptyIds);
            $this->connection->query("DELETE FROM `folder` WHERE `id` IN ($placeholders);", $emptyIds);
        }
    }

    /**
     * Removes folder_map rows for one object type whose underlying rows were deleted elsewhere (e.g. by
     * Clean), so a folder they emptied is recognized as empty right away rather than at the next full sweep
     */
    public function removeDeletedObjectMappings(LibraryItemEnum $objectType): void
    {
        $this->connection->query(
            sprintf(
                'DELETE FROM `folder_map` WHERE `object_type` = ? AND `object_id` NOT IN (SELECT `id` FROM `%s`);',
                $objectType->value
            ),
            [$objectType->value]
        );
    }

    public function resolveSingleArtistId(Folder $folder, int $userId = -1): ?int
    {
        $filterSql = $this->catalogFilterSql('folder_map', $userId);

        $result = $this->connection->query(
            "SELECT DISTINCT `song`.`artist` FROM `song` INNER JOIN `folder_map` ON `folder_map`.`object_id` = `song`.`id` AND `folder_map`.`object_type` = 'song' WHERE (`folder_map`.`folder_id` = ? OR `folder_map`.`path_name` LIKE ?){$filterSql} LIMIT 2;",
            [$folder->getId(), $folder->path_name . '/%']
        );

        $artistIds = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $artistIds[] = (int) $row['artist'];
        }

        if (count($artistIds) === 1) {
            return $artistIds[0];
        }

        if ($artistIds === []) {
            return null;
        }

        // a guest on one track must not hide the directory's own artist, so fall back to the shared album artist
        $result = $this->connection->query(
            "SELECT DISTINCT `album`.`album_artist` FROM `album` INNER JOIN `song` ON `song`.`album` = `album`.`id` INNER JOIN `folder_map` ON `folder_map`.`object_id` = `song`.`id` AND `folder_map`.`object_type` = 'song' WHERE `album`.`album_artist` IS NOT NULL AND (`folder_map`.`folder_id` = ? OR `folder_map`.`path_name` LIKE ?){$filterSql} LIMIT 2;",
            [$folder->getId(), $folder->path_name . '/%']
        );

        $albumArtistIds = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $albumArtistIds[] = (int) $row['album_artist'];
        }

        return (count($albumArtistIds) === 1)
            ? $albumArtistIds[0]
            : null;
    }

    /**
     * Update folder counts columns after large actions
     */
    public function update_folder_counts(): void
    {
        $this->connection->query('UPDATE `folder` SET `object_count` = (SELECT COUNT(*) FROM `folder_map` AS `map_count` WHERE `map_count`.`folder_id` = `folder`.`id`);');

        $this->rollUpFolderCounts();

        $this->connection->query("UPDATE `folder` SET `playable` = 1 WHERE `playable` = 0 AND `id` IN (SELECT `folder_id` FROM `folder_map` WHERE `object_type` != 'folder');");
        $this->connection->query("UPDATE `folder` SET `playable` = 0 WHERE `playable` = 1 AND `id` NOT IN (SELECT `folder_id` FROM `folder_map` WHERE `object_type` != 'folder' AND `folder_id` IS NOT NULL);");
    }

    /**
     * Update mapping table after large actions
     */
    public function update_folder_map(): void
    {
        $this->connection->query('UPDATE `folder` SET `parent` = NULL WHERE `parent` = -1;');

        // folder
        $this->connection->query("INSERT IGNORE INTO `folder_map` (`object_id`, `folder_id`, `object_type`, `name`, `catalog`, `path_name`) SELECT `id`, `parent`, 'folder', `name`, `catalog`, `path_name` FROM `folder` WHERE `id` NOT IN (SELECT `object_id` FROM `folder_map` WHERE `object_type` = 'folder');");
        // song, podcast_episode, video: a media table maps the same way, keyed on the directory its file sits in
        // the old pre-path streaming URL format (e.g. https://host/rest/stream.view?...) isn't a real path to map
        // Split in PHP, not SQL's REGEXP_REPLACE()/SUBSTRING_INDEX() — MySQL 5.x predates REGEXP_REPLACE entirely.
        $virtualTypes = "'" . implode("','", self::VIRTUAL_PATH_CATALOG_TYPES) . "'";
        foreach (['song', 'podcast_episode', 'video'] as $objectType) {
            $result = $this->connection->query(
                sprintf(
                    "SELECT `s`.`id`, `s`.`catalog`, `s`.`file` FROM `%s` AS `s` LEFT JOIN `folder_map` AS `fm` ON `fm`.`object_id` = `s`.`id` AND `fm`.`object_type` = '%s' WHERE `fm`.`object_id` IS NULL AND `s`.`file` NOT LIKE 'http://%%' AND `s`.`file` NOT LIKE 'https://%%' AND `s`.`catalog` NOT IN (SELECT `id` FROM `catalog` WHERE `catalog_type` IN (%s));",
                    $objectType,
                    $objectType,
                    $virtualTypes
                )
            );

            while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
                $file      = (string) $row['file'];
                $lastSlash = strrpos($file, '/');
                $pathName  = ($lastSlash === false) ? $file : substr($file, 0, $lastSlash);
                $name      = ($lastSlash === false) ? $file : substr($file, $lastSlash + 1);

                // a song older than `mapObject()` itself has no folder chain yet, so this has to create it too
                $folderId = $this->findOrCreateByPathName($pathName, (int) $row['catalog']);
                if ($folderId <= 0) {
                    continue;
                }

                // IGNORE: a concurrent mapObject()/scan for the same object can win the race between the
                // IS NULL check above and this insert, since nothing here locks the row in between
                $this->connection->query(
                    'INSERT IGNORE INTO `folder_map` (`folder_id`, `object_id`, `object_type`, `name`, `catalog`, `path_name`) VALUES (?, ?, ?, ?, ?, ?);',
                    [$folderId, $row['id'], $objectType, $name, $row['catalog'], $pathName]
                );
            }
        }
    }

    /**
     * update_utime
     * sets a new update time
     */
    public function update_utime(int $folder_id, int $time = 0): void
    {
        if ($time === 0) {
            $time = time();
        }

        $sql = "UPDATE `folder` SET `update_time` = ? WHERE `id` = ?;";
        $this->connection->query($sql, [$time, $folder_id]);
    }

    /**
     * The `catalog_filter` feature is opt-in; when it's off, every catalog is visible as before
     */
    private function catalogFilterSql(string $type, int $userId): string
    {
        if (!AmpConfig::get('catalog_filter')) {
            return '';
        }

        return ' AND ' . trim(Catalog::get_user_filter($type, $userId));
    }

    /**
     * The longest directory prefix every given directory starts under, empty when there is none
     *
     * @param string[] $dirs
     */
    private function findCommonDirectory(array $dirs): string
    {
        $prefix = array_shift($dirs) ?? '';
        foreach ($dirs as $dir) {
            while ($prefix !== '' && !str_starts_with($dir . '/', rtrim($prefix, '/') . '/')) {
                $parent = dirname($prefix);
                $prefix = ($parent === $prefix) ? '' : $parent;
            }
        }

        return in_array($prefix, ['.', '/', ''], true) ? '' : $prefix;
    }

    /**
     * The id of the folder holding this path, created along with any missing parent when it does not exist yet
     *
     * Local catalogs stop at their own directory; other catalog types have no such boundary, so the tree is built from the path as given.
     */
    private function findOrCreateByPathName(string $pathName, int $catalogId): int
    {
        $folderId = $this->lookupByPathName($pathName, $catalogId);
        if ($folderId > 0) {
            return $folderId;
        }

        $catalogPath = (string) $this->connection->fetchOne(
            'SELECT `path` FROM `catalog_local` WHERE `catalog_id` = ?;',
            [$catalogId]
        );

        if ($catalogPath !== '' && !str_starts_with($pathName . DIRECTORY_SEPARATOR, rtrim($catalogPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return 0;
        }

        $parentPath = dirname($pathName);
        // without a catalog directory to stop at, avoid creating a spurious root folder for '.' or '/'
        $isTopLevel = ($catalogPath !== '')
            ? $pathName === rtrim($catalogPath, DIRECTORY_SEPARATOR)
            : ($parentPath === $pathName || in_array($parentPath, ['', '.', DIRECTORY_SEPARATOR], true));

        $parentId = ($isTopLevel)
            ? null
            : ($this->findOrCreateByPathName($parentPath, $catalogId) ?: null);

        $folder = $this->create(basename($pathName), $catalogId, $pathName, $parentId);

        return ($folder instanceof Folder)
            ? $folder->getId()
            : 0;
    }

    /**
     * Rows whose object_type is not a known library item are dropped rather than surfaced as null
     *
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    private function mapObjectRows(PDOStatement $result): array
    {
        $results = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $objectType = LibraryItemEnum::tryFrom((string) $row['object_type']);
            if ($objectType !== null) {
                $results[] = [
                    'object_type' => $objectType,
                    'object_id' => (int) $row['object_id'],
                ];
            }
        }

        return $results;
    }

    private function mapPath(string $objectType, int $objectId, string $filePath, int $catalogId): bool
    {
        // the old pre-path streaming URL format (e.g. stream.view?id=...&filename=...) isn't a real path to map
        if (filter_var($filePath, FILTER_VALIDATE_URL)) {
            return false;
        }

        $pathName = dirname($filePath);
        if (in_array($pathName, ['', '.', DIRECTORY_SEPARATOR], true)) {
            return false;
        }

        $folderId = $this->findOrCreateByPathName($pathName, $catalogId);
        if ($folderId <= 0) {
            return false;
        }

        $statement = $this->connection->query(
            "INSERT INTO `folder_map` (`folder_id`, `object_id`, `object_type`, `name`, `catalog`, `path_name`) SELECT ?, ?, ?, ?, ?, ? FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `folder_map` WHERE `object_id` = ? AND `object_type` = ?);",
            [$folderId, $objectId, $objectType, basename($filePath), $catalogId, $pathName, $objectId, $objectType]
        );

        return $statement->rowCount() > 0;
    }

    /**
     * Sets each folder's play totals and summed duration to the total of every media item in its whole subtree
     *
     * `Stats::count()` walks the ancestry and increments every parent as a track plays, so a folder's
     * total covers what is under it, not only what is mapped directly to it; `time` is rolled up the
     * same way, so a folder's duration always includes its subfolders'. The accumulation is done in
     * PHP because the ancestry lives in a comma-separated `path`, and matching it in SQL means
     * `FIND_IN_SET` over a folder-by-folder join that no index can help.
     */
    private function rollUpFolderCounts(): void
    {
        $result = $this->connection->query(
            "SELECT `counting`.`folder_id`, SUM(`counting`.`total_count`) AS `total_count`, SUM(`counting`.`total_skip`) AS `total_skip`, SUM(`counting`.`time`) AS `time` FROM (SELECT `smap`.`folder_id`, COALESCE(`song`.`total_count`, 0) AS `total_count`, COALESCE(`song`.`total_skip`, 0) AS `total_skip`, COALESCE(`song`.`time`, 0) AS `time` FROM `folder_map` AS `smap` JOIN `song` ON `smap`.`object_type` = 'song' AND `smap`.`object_id` = `song`.`id` UNION ALL SELECT `vmap`.`folder_id`, COALESCE(`video`.`total_count`, 0), COALESCE(`video`.`total_skip`, 0), COALESCE(`video`.`time`, 0) FROM `folder_map` AS `vmap` JOIN `video` ON `vmap`.`object_type` = 'video' AND `vmap`.`object_id` = `video`.`id` UNION ALL SELECT `pmap`.`folder_id`, COALESCE(`podcast_episode`.`total_count`, 0), COALESCE(`podcast_episode`.`total_skip`, 0), COALESCE(`podcast_episode`.`time`, 0) FROM `folder_map` AS `pmap` JOIN `podcast_episode` ON `pmap`.`object_type` = 'podcast_episode' AND `pmap`.`object_id` = `podcast_episode`.`id`) AS `counting` GROUP BY `counting`.`folder_id`;"
        );

        $direct = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $direct[(int) $row['folder_id']] = [(int) $row['total_count'], (int) $row['total_skip'], (int) $row['time']];
        }

        $result = $this->connection->query('SELECT `id`, `path` FROM `folder`;');

        $totals = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $folderId              = (int) $row['id'];
            [$count, $skip, $time] = $direct[$folderId] ?? [0, 0, 0];
            if ($count === 0 && $skip === 0 && $time === 0) {
                continue;
            }

            // the folder itself, then every ancestor its path names
            foreach ([$folderId, ...array_map(intval(...), array_filter(explode(',', (string) $row['path'])))] as $id) {
                $totals[$id] ??= [0, 0, 0];
                $totals[$id][0] += $count;
                $totals[$id][1] += $skip;
                $totals[$id][2] += $time;
            }
        }

        $this->connection->query('UPDATE `folder` SET `total_count` = 0, `total_skip` = 0, `time` = 0 WHERE `total_count` > 0 OR `total_skip` > 0 OR `time` > 0;');

        foreach (array_chunk($totals, 1000, true) as $chunk) {
            $countCases = [];
            $skipCases  = [];
            $timeCases  = [];
            $params     = [];
            foreach ($chunk as $folderId => [$count, $skip, $time]) {
                $countCases[] = 'WHEN ? THEN ?';
                $params[]     = $folderId;
                $params[]     = $count;
            }

            foreach ($chunk as $folderId => [$count, $skip, $time]) {
                $skipCases[] = 'WHEN ? THEN ?';
                $params[]    = $folderId;
                $params[]    = $skip;
            }

            foreach ($chunk as $folderId => [$count, $skip, $time]) {
                $timeCases[] = 'WHEN ? THEN ?';
                $params[]    = $folderId;
                $params[]    = $time;
            }

            $ids = array_keys($chunk);
            array_push($params, ...$ids);

            $this->connection->query(
                sprintf(
                    'UPDATE `folder` SET `total_count` = CASE `id` %s ELSE `total_count` END, `total_skip` = CASE `id` %s ELSE `total_skip` END, `time` = CASE `id` %s ELSE `time` END WHERE `id` IN (%s);',
                    implode(' ', $countCases),
                    implode(' ', $skipCases),
                    implode(' ', $timeCases),
                    implode(',', array_fill(0, count($ids), '?'))
                ),
                $params
            );
        }
    }

    private function storesVirtualPaths(int $catalogId): bool
    {
        $type = $this->connection->fetchOne('SELECT `catalog_type` FROM `catalog` WHERE `id` = ?;', [$catalogId]);

        return in_array($type, self::VIRTUAL_PATH_CATALOG_TYPES, true);
    }

    /**
     * The `folder_map` rows of withdrawn media, left out for anyone who cannot see them
     */
    private function withdrawnMapSql(int $userId): string
    {
        $sql = '';
        foreach (['song', 'video', 'podcast_episode'] as $type) {
            $condition = WithdrawnFilter::conditionFor($type, '`folder_map`.`object_id`', $userId);
            if ($condition !== '') {
                $sql .= " AND (NOT `folder_map`.`object_type` <=> '" . $type . "' OR " . $condition . ')';
            }
        }

        return $sql;
    }
}
