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
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\Database\Exception\DatabaseException;
use Ampache\Module\Database\RandomIdSamplerInterface;
use Ampache\Module\Database\Search\WithdrawnFilter;
use Ampache\Module\System\Core;
use Ampache\Module\System\LegacyLogger;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumFieldEnum;
use PDO;
use Psr\Log\LoggerInterface;

final readonly class AlbumRepository implements AlbumRepositoryInterface
{
    /**
     * The full set of album-identity columns an admin can select via the `album_grouping_fields` config setting
     * (see `getIdentityColumns()`); this is also the default when it's unset. Order decides the bound-parameter
     * order. `name` and `year` get their own clause in `findByProperties()` (both are NOT NULL columns, always
     * matched by equality when included; `name` also carries the prefix-concatenation dupe check). Every other column is
     * nullable and matched exactly when set, NULL when not, so a partially tagged release isn't mistaken for a
     * fully tagged one - unless the admin drops it from the list, which is allowed even when it merges albums
     * that a stricter set would have kept apart. A column dropped this way is also never stored: `create()`
     * writes NULL for it rather than fixing the new album to whichever song happened to create it. `catalog`
     * is not on this list: albums are always scoped to their catalog, since the row itself is unique per
     * catalog rather than shared.
     */
    private const array IDENTITY_COLUMNS = [
        'name',
        'year',
        'prefix',
        'mbid',
        'mbid_group',
        'album_artist',
        'release_type',
        'release_status',
        'original_year',
        'barcode',
        'catalog_number',
        'version',
    ];

    public function __construct(
        private DatabaseConnectionInterface $connection,
        private LoggerInterface $logger,
        private RandomIdSamplerInterface $randomIdSampler,
    ) {}

    /**
     * Maps an artist onto an album, as either its album-artist (`album`) or one of its track artists (`song`)
     */
    public function addAlbumMap(int $albumId, string $objectType, int $objectId): void
    {
        $this->logger->debug(
            'addAlbumMap album_id {' . $albumId . '} ' . $objectType . '_artist {' . $objectId . '}',
            [LegacyLogger::CONTEXT_TYPE => self::class]
        );

        $this->connection->query(
            'INSERT IGNORE INTO `album_map` (`album_id`, `object_type`, `object_id`) VALUES (?, ?, ?);',
            [$albumId, $objectType, $objectId]
        );

        $this->forgetCachedArtists([$albumId]);
    }

    /**
     * Cleans out unused albums
     */
    public function collectGarbage(): void
    {
        $this->collectOrphanedAlbumMaps();

        $queries = [
            'DELETE FROM `album` WHERE `album`.`id` NOT IN (SELECT DISTINCT `song`.`album` FROM `song`) AND `album`.`id` NOT IN (SELECT DISTINCT `album_id` FROM `album_map`)',
            'DELETE FROM `album_disk` WHERE `album_id` NOT IN (SELECT `id` FROM `album`)'
        ];

        foreach ($queries as $sql) {
            try {
                $this->connection->query($sql);
            } catch (DatabaseException) {
                $this->logger->debug(
                    'collectGarbage error',
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );
            }
        }

        try {
            // left over garbage, keyed on catalog like `unique_album_disk` so a disk left behind by a move goes too
            $result = $this->connection->query("SELECT `album_disk`.`id` FROM `album_disk` LEFT JOIN `album` ON `album`.`id` = `album_disk`.`album_id` WHERE NOT (`album`.`catalog` = 0 AND `album_disk`.`catalog` = 0) AND NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album` = `album_disk`.`album_id` AND `song`.`disk` = `album_disk`.`disk` AND `song`.`catalog` = `album_disk`.`catalog`);");
            while ($albumDiskId = $result->fetchColumn()) {
                $this->connection->query('DELETE FROM `album_disk` WHERE `id` = ?;', [$albumDiskId], true);
            }
        } catch (DatabaseException) {
            $this->logger->debug(
                'collectGarbage error',
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );
        }
    }

    public function collectGarbageForAlbums(array $albumIds): void
    {
        if ($albumIds === []) {
            return;
        }

        $idList = implode(',', array_map(intval(...), $albumIds));

        $this->connection->query("DELETE FROM `artist_map` WHERE `artist_map`.`object_type` = 'album' AND `artist_map`.`object_id` IN ($idList);");
        $this->connection->query("DELETE FROM `album_map` WHERE `album_map`.`album_id` IN ($idList);");

        $this->forgetCachedArtists(array_values(array_map(intval(...), $albumIds)));
    }

    /**
     * Removes the album_map rows whose album, artist or song has gone, leaving the albums themselves alone
     *
     * @param list<int>|null $albumIds only sweep these albums, or every album when null
     */
    public function collectOrphanedAlbumMaps(?array $albumIds = null): void
    {
        // the scanner sweeps only the albums a song touched, garbage collection sweeps them all
        $scope   = ($albumIds === null) ? '' : ' AND `album_map`.`album_id` IN (' . implode(',', array_map(intval(...), $albumIds)) . ')';
        $queries = [
            "DELETE FROM `album_map` WHERE `object_type` = 'album' AND `album_id` IN (SELECT `id` FROM `album` WHERE `album_artist` IS NULL)" . $scope,
            'DELETE FROM `album_map` WHERE `object_id` NOT IN (SELECT `id` FROM `artist`)' . $scope,
            'DELETE FROM `album_map` WHERE `album_map`.`album_id` NOT IN (SELECT DISTINCT `song`.`album` FROM `song`)' . $scope,
            "DELETE FROM `album_map` WHERE `album_map`.`album_id` IN (SELECT `album_id` FROM (SELECT DISTINCT `album_map`.`album_id` FROM `album_map` LEFT JOIN `artist_map` ON `artist_map`.`object_type` = `album_map`.`object_type` AND `artist_map`.`artist_id` = `album_map`.`object_id` AND `artist_map`.`object_id` = `album_map`.`album_id` WHERE `artist_map`.`artist_id` IS NULL AND `album_map`.`object_type` = 'album'" . $scope . ") AS `null_album`)",
        ];

        foreach ($queries as $sql) {
            try {
                $this->connection->query($sql);
            } catch (DatabaseException) {
                $this->logger->debug(
                    'collectOrphanedAlbumMaps error',
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );
            }
        }

        $this->forgetCachedArtists($albumIds);
    }

    /**
     * Inserts a new album row and returns its id, or 0 when the write failed
     *
     * @param array{name: string, prefix: ?string, year: int, mbid: ?string, mbid_group: ?string, release_type: ?string, release_status: ?string, album_artist: ?int, original_year: ?string, barcode: ?string, catalog_number: ?string, version: ?string, catalog: int} $properties
     */
    public function create(array $properties, int $additionTime): int
    {
        // a field dropped from `album_grouping_fields` isn't stored at all, rather than fixing the new album to
        // whichever song happened to create it - `name`/`year` are excluded from this since neither column is
        // nullable, and the scanned value they'd still get is a better default than a placeholder like 0
        foreach (array_diff(self::IDENTITY_COLUMNS, ['name', 'year'], $this->getIdentityColumns()) as $droppedColumn) {
            $properties[$droppedColumn] = null;
        }

        try {
            $this->connection->query(
                'INSERT INTO `album` (`name`, `prefix`, `year`, `mbid`, `mbid_group`, `release_type`, `release_status`, `album_artist`, `original_year`, `barcode`, `catalog_number`, `version`, `catalog`, `addition_time`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $properties['name'],
                    $properties['prefix'],
                    $properties['year'],
                    $properties['mbid'],
                    $properties['mbid_group'],
                    $properties['release_type'],
                    $properties['release_status'],
                    $properties['album_artist'],
                    $properties['original_year'],
                    $properties['barcode'],
                    $properties['catalog_number'],
                    $properties['version'],
                    $properties['catalog'],
                    $additionTime,
                ]
            );
        } catch (DatabaseException) {
            // the caller reads 0 as "no album" and carries on
            return 0;
        }

        return $this->connection->getLastInsertedId();
    }

    /**
     * Deletes the album entry, together with the album_disk rows it has no foreign key to
     */
    public function delete(
        Album $album,
    ): void {
        $albumId = $album->getId();

        $this->connection->query(
            'DELETE FROM `album` WHERE `id` = ?',
            [$albumId]
        );
        $this->connection->query(
            'DELETE FROM `album_disk` WHERE `album_id` = ?',
            [$albumId]
        );
    }

    /**
     * Removes an album that has no songs left, together with the maps that only existed for it
     */
    public function deleteEmpty(int $albumId): void
    {
        $statements = [
            ['DELETE FROM `album` WHERE `id` = ?', [$albumId]],
            ['DELETE FROM `album_map` WHERE `album_id` = ?', [$albumId]],
            ["DELETE FROM `artist_map` WHERE `object_id` = ? AND `object_type` = 'album'", [$albumId]],
        ];

        $this->forgetCachedArtists([$albumId]);

        // a map that cannot be cleaned is not worth abandoning the rest of the sweep over
        foreach ($statements as $statement) {
            try {
                $this->connection->query($statement[0], $statement[1]);
            } catch (DatabaseException) {
                $this->logger->warning(
                    'deleteEmpty error: ' . $statement[0],
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );
            }
        }
    }

    public function deleteIfEmpty(int $albumId): bool
    {
        if ($this->connection->fetchOne('SELECT 1 FROM `song` WHERE `album` = ? LIMIT 1', [$albumId]) !== false) {
            return false;
        }

        $this->deleteEmpty($albumId);

        return true;
    }

    /**
     * Finds the album that already carries exactly these properties, matching what create() would write
     *
     * @param array{name: string, prefix: ?string, year: int, mbid: ?string, mbid_group: ?string, release_type: ?string, release_status: ?string, album_artist: ?int, original_year: ?string, barcode: ?string, catalog_number: ?string, version: ?string, catalog: int} $properties
     */
    public function findByProperties(array $properties): ?int
    {
        $clauses = [];
        $params  = [];

        foreach ($this->getIdentityColumns() as $column) {
            if ($column === 'name') {
                $clauses[] = "(`album`.`name` = ? OR LTRIM(CONCAT(COALESCE(`album`.`prefix`, ''), ' ', `album`.`name`)) = ?)";
                $params[]  = $properties['name'];
                $params[]  = $properties['name'];

                continue;
            }

            if ($column === 'year') {
                $clauses[] = '`album`.`year` = ?';
                $params[]  = $properties['year'];

                continue;
            }

            if ($properties[$column]) {
                $clauses[] = sprintf('`album`.`%s` = ?', $column);
                $params[]  = $properties[$column];
            } else {
                $clauses[] = sprintf('`album`.`%s` IS NULL', $column);
            }
        }

        $clauses[] = '`album`.`catalog` = ?';
        $params[]  = $properties['catalog'];

        $sql = 'SELECT DISTINCT(`album`.`id`) AS `id` FROM `album` WHERE ' . implode(' AND ', $clauses) . ';';

        $albumId = $this->connection->fetchOne($sql, $params);
        if ($albumId === false) {
            return null;
        }

        $albumId = (int) $albumId;

        $this->logDroppedFieldDrift($albumId);

        return $albumId;
    }

    /**
     * Reads the albums that hold no songs at all, with the artist each was credited to
     *
     * @return list<array{id: int, album_artist: ?int}>
     */
    public function findEmpty(): array
    {
        $result = $this->connection->query(
            'SELECT `id`, `album_artist` FROM `album` WHERE NOT EXISTS (SELECT `id` FROM `song` WHERE `song`.`album` = `album`.`id`);'
        );

        $rows = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = [
                'id' => (int) $row['id'],
                'album_artist' => ($row['album_artist'] === null) ? null : (int) $row['album_artist'],
            ];
        }

        return $rows;
    }

    /**
     * Reads the artist an album should be credited to when it has no album_artist but only one distinct song artist
     *
     * @return array{artist_name: string, artist_prefix: ?string, album_artist: int}|null
     */
    public function findSoleSongArtist(int $albumId): ?array
    {
        $row = $this->connection->fetchRow(
            'SELECT `artist`.`name` AS `artist_name`, `artist`.`prefix` AS `artist_prefix`, `song`.`artist` AS `album_artist` FROM `song` INNER JOIN `artist` ON `artist`.`id`=`song`.`artist` WHERE `song`.`album` = ? GROUP BY `song`.`album`, `artist`.`prefix`, `artist`.`name`, `song`.`artist`;',
            [$albumId]
        );

        if (!is_array($row) || $row === []) {
            return null;
        }

        return [
            'artist_name' => (string) $row['artist_name'],
            'artist_prefix' => $row['artist_prefix'],
            'album_artist' => (int) $row['album_artist'],
        ];
    }

    /**
     * Get the primary album_artist
     */
    public function getAlbumArtistId(int $albumId): ?int
    {
        $albumArtistId = $this->connection->fetchOne(
            'SELECT DISTINCT `album_artist` FROM `album` WHERE `id` = ?;',
            [$albumId]
        );

        if ($albumArtistId !== false) {
            return (int) $albumArtistId;
        }

        return null;
    }

    /**
     * gets the album ids that the artist is a part of
     * Return Album only
     *
     * @return int[]
     */
    public function getAlbumByArtist(
        int $artistId,
        bool $enabledOnly = true,
    ): array {
        $userId        = Core::get_global('user')?->getId();
        $catalog_where = "AND `album`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $userId, true)) . ")";
        if ($enabledOnly) {
            $catalog_where = WithdrawnFilter::appendCondition($catalog_where, 'album', null, $userId);
        }

        $original_year = (AmpConfig::get('use_original_year'))
            ? "IFNULL(`album`.`original_year`, `album`.`year`)"
            : "`album`.`year`";
        $sort_type = AmpConfig::get('album_sort');
        $sql_sort  = match ($sort_type) {
            'name_asc' => "`album`.`name` ASC",
            'name_desc' => "`album`.`name` DESC",
            'year_asc' => $original_year . ' ASC',
            'year_desc' => $original_year . ' DESC',
            default => '`album`.`name`, ' . $original_year,
        };

        $sql        = sprintf('SELECT DISTINCT `album`.`id`, `album`.`release_type`, `album`.`mbid` FROM `album` LEFT JOIN `album_map` ON `album_map`.`album_id` = `album`.`id` WHERE `album_map`.`object_id` = ? %s GROUP BY `album`.`id`, `album`.`release_type`, `album`.`mbid` ORDER BY %s', $catalog_where, $sql_sort);
        $dbResults  = $this->connection->query($sql, [$artistId]);
        $results    = [];
        while ($row = $dbResults->fetch(PDO::FETCH_ASSOC)) {
            $results[] = (int) $row['id'];
        }

        return $results;
    }

    /**
     * Counts the distinct artists mapped onto an album, across both the album and song mappings
     */
    public function getArtistCount(int $albumId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(DISTINCT(`object_id`)) AS `artist_count` FROM `album_map` WHERE `album_id` = ?;',
            [$albumId]
        );
    }

    /**
     * This returns the ids of artists that have songs/albums mapped
     *
     * @return int[]
     */
    public function getArtistMap(Album $album, string $objectType): array
    {
        return $this->getMappedObjectIds($album->getId(), $objectType);
    }

    /**
     * gets the album ids that the artist is a part of
     * Return Album or AlbumDisk based on album_group preference
     *
     * @return int[]|array<string, int[]>
     */
    public function getByArtist(
        int $artistId,
        ?int $catalogId = null,
        bool $group_release_type = false,
    ): array {
        $userId        = Core::get_global('user')?->getId();
        $params        = [$artistId];
        $catalog_where = "AND `album`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $userId, true)) . ")";
        if ($catalogId !== null) {
            $catalog_where = 'AND `album`.`catalog` = ?';
            $params[]      = $catalogId;
        }

        $catalog_where = WithdrawnFilter::appendCondition($catalog_where, 'album', null, $userId);

        $original_year = (AmpConfig::get('use_original_year'))
            ? "IFNULL(`album`.`original_year`, `album`.`year`)"
            : "`album`.`year`";
        $sort_type = AmpConfig::get('album_sort');
        $showAlbum = AmpConfig::get('album_group');
        $sql_sort  = match ($sort_type) {
            'name_asc' => "`album`.`name` ASC",
            'name_desc' => "`album`.`name` DESC",
            'year_asc' => $original_year . ' ASC',
            'year_desc' => $original_year . ' DESC',
            default => '`album`.`name`, ' . $original_year,
        };

        $sql = ($showAlbum)
            ? sprintf('SELECT DISTINCT `album`.`id`, `album`.`release_type`, `album`.`mbid` FROM `album` LEFT JOIN `album_map` ON `album_map`.`album_id` = `album`.`id` WHERE `album_map`.`object_id` = ? %s GROUP BY `album`.`id`, `album`.`release_type`, `album`.`mbid` ORDER BY %s', $catalog_where, $sql_sort)
            : sprintf('SELECT DISTINCT `album_disk`.`id`, `album_disk`.`disk`, `album`.`name`, `album`.`release_type`, `album`.`mbid`, %s FROM `album_disk` LEFT JOIN `album` ON `album`.`id` = `album_disk`.`album_id` LEFT JOIN `album_map` ON `album_map`.`album_id` = `album`.`id` WHERE `album_map`.`object_id` = ? %s GROUP BY `album_disk`.`id`, `album_disk`.`disk`, `album`.`name`, `album`.`release_type`, `album`.`mbid`, %s ORDER BY %s, `album_disk`.`disk`', $original_year, $catalog_where, $original_year, $sql_sort);
        $dbResults = $this->connection->query($sql, $params);
        $results   = [];
        if ($group_release_type) {
            while ($row = $dbResults->fetch(PDO::FETCH_ASSOC)) {
                // We assume undefined release type is album
                $rtype = (string) ($row['release_type'] ?? 'album');
                $results[$rtype] ??= [];

                $results[$rtype][] = (int) $row['id'];

                $sort = (string) AmpConfig::get('album_release_type_sort');
                if ($sort !== '' && $sort !== '0') {
                    $results_sort = [];
                    $asort        = explode(',', $sort);

                    foreach ($asort as $rtype) {
                        if (array_key_exists($rtype, $results)) {
                            $results_sort[$rtype] = $results[$rtype];
                            unset($results[$rtype]);
                        }
                    }

                    $results = array_merge($results_sort, $results);
                }
            }
        } else {
            while ($row = $dbResults->fetch(PDO::FETCH_ASSOC)) {
                $results[] = (int) $row['id'];
            }
        }

        return $results;
    }

    /**
     * gets the album id that is part of this mbid_group
     *
     * @return int[]
     */
    public function getByMbidGroup(
        string $musicBrainzId,
    ): array {
        $result = $this->connection->query(
            'SELECT `album`.`id` FROM `album` WHERE `album`.`mbid_group` = ?',
            [$musicBrainzId]
        );

        $albumIds = [];
        while ($albumId = $result->fetchColumn()) {
            $albumIds[] = (int) $albumId;
        }

        return $albumIds;
    }

    /**
     * gets the album id has the same artist and title
     *
     * @return int[]
     */
    public function getByName(
        string $name,
        int $artistId,
    ): array {
        $result = $this->connection->query(
            "SELECT `album`.`id` FROM `album` WHERE (`album`.`name` = ? OR LTRIM(CONCAT(COALESCE(`album`.`prefix`, ''), ' ', `album`.`name`)) = ?) AND `album`.`album_artist` = ?",
            [$name, $name, $artistId]
        );

        $albumIds = [];
        while ($albumId = $result->fetchColumn()) {
            $albumIds[] = (int) $albumId;
        }

        return $albumIds;
    }

    /**
     * The identity columns actually matched, narrowed by `album_grouping_fields` (`config/ampache.cfg.php`).
     * A column left out is not matched at all (not even as NULL), so albums differing only there merge into one.
     * Unset/empty config keeps the default behavior and matches all columns
     *
     * `catalog` is deliberately not in this list: it is not configurable, and `findByProperties()` always
     * matches it separately regardless of what's returned here
     *
     * @return list<string>
     */
    public function getIdentityColumns(): array
    {
        $configured = AmpConfig::get(ConfigurationKeyEnum::ALBUM_GROUPING_FIELDS);
        if (!is_string($configured) || trim($configured) === '') {
            return self::IDENTITY_COLUMNS;
        }

        $requested = array_map(trim(...), explode(',', $configured));
        $matched   = array_values(array_intersect(self::IDENTITY_COLUMNS, $requested));

        if ($matched === []) {
            return self::IDENTITY_COLUMNS;
        }

        return $matched;
    }

    /**
     * The album ids of a set of artists, for warming a page that lists them
     *
     * @param array<int|string> $artistIds
     * @return list<int>
     */
    public function getIdsByArtists(array $artistIds): array
    {
        if ($artistIds === []) {
            return [];
        }

        $userId = Core::get_global('user')?->getId();
        $sql    = sprintf(
            'SELECT DISTINCT `album`.`id` FROM `album` LEFT JOIN `album_map` ON `album_map`.`album_id` = `album`.`id` WHERE `album_map`.`object_id` IN (%s) AND `album`.`catalog` IN (%s)',
            implode(',', array_map(intval(...), $artistIds)),
            implode(',', Catalog::get_catalogs('', $userId, true))
        );

        return array_values(array_map(intval(...), $this->connection->query($sql)->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Reads the albums of one catalog, optionally only the ones with no original-size art
     *
     * @return list<int>
     */
    public function getIdsByCatalog(int $catalogId, bool $missingArtOnly = false): array
    {
        $sql = ($missingArtOnly)
            ? "SELECT `album`.`id` FROM `album` LEFT JOIN `image` ON `album`.`id` = `image`.`object_id` AND `object_type` = 'album' AND `image`.`size` = 'original' WHERE `album`.`catalog` = ? AND `image`.`object_id` IS NULL"
            : 'SELECT `album`.`id` FROM `album` WHERE `album`.`catalog` = ?';

        $result = $this->connection->query($sql, [$catalogId]);

        $albumIds = [];
        while ($albumId = $result->fetchColumn()) {
            $albumIds[] = (int) $albumId;
        }

        return $albumIds;
    }

    /**
     * Reads a page of the albums holding songs in the given catalogs, by name
     *
     * @param array<int|string>|null $catalogIds every catalog when null or empty
     * @return list<int>
     */
    public function getIdsByCatalogs(?array $catalogIds, int $size = 0, int $offset = 0): array
    {
        $sql = ($catalogIds !== null && $catalogIds !== [])
            ? sprintf(
                'SELECT `album`.`id` FROM `song` INNER JOIN `album` ON `album`.`id` = `song`.`album` WHERE `song`.`catalog` IN (%s) AND `album`.`enabled` = 1 ',
                implode(',', array_map(intval(...), $catalogIds))
            )
            : 'SELECT `album`.`id` FROM `album` WHERE `album`.`enabled` = 1 ';

        $result = $this->connection->query(
            $sql . 'GROUP BY `album`.`id` ORDER BY `album`.`name` ' . $this->limitClause($size, $offset)
        );

        $albumIds = [];
        while ($albumId = $result->fetchColumn()) {
            $albumIds[] = (int) $albumId;
        }

        return $albumIds;
    }

    /**
     * Reads a page of the albums holding songs in the given catalogs, grouped by their album artist
     *
     * @param array<int|string>|null $catalogIds every catalog when null or empty
     * @return list<int>
     */
    public function getIdsByCatalogsOrderedByArtist(?array $catalogIds, int $size = 0, int $offset = 0): array
    {
        if ($catalogIds !== null && $catalogIds !== []) {
            $sql = sprintf(
                'SELECT `song`.`album` AS `id` FROM `song` INNER JOIN `album` ON `album`.`id` = `song`.`album` LEFT JOIN `artist` ON `artist`.`id` = `album`.`album_artist` WHERE `song`.`catalog` IN (%s) AND `album`.`enabled` = 1 GROUP BY `song`.`album`, `artist`.`name`, `artist`.`id`, `album`.`name`, `album`.`mbid` ',
                implode(',', array_map(intval(...), $catalogIds))
            );
        } else {
            $sql = 'SELECT `album`.`id` FROM `album` LEFT JOIN `artist` ON `artist`.`id` = `album`.`album_artist` WHERE `album`.`enabled` = 1 GROUP BY `album`.`id`, `artist`.`name`, `artist`.`id`, `album`.`name`, `album`.`mbid` ';
        }

        $result = $this->connection->query(
            $sql . 'ORDER BY `artist`.`name`, `artist`.`id`, `album`.`name` ' . $this->limitClause($size, $offset)
        );

        $albumIds = [];
        while ($albumId = $result->fetchColumn()) {
            $albumIds[] = (int) $albumId;
        }

        return $albumIds;
    }

    /**
     * Reads the albums that carry no album_artist, which the scanner then tries to fill in
     *
     * @return list<int>
     */
    public function getIdsMissingAlbumArtist(): array
    {
        $result = $this->connection->query(
            'SELECT `id` FROM `album` WHERE `album_artist` IS NULL AND `name` != ?;',
            [T_('Unknown (Orphaned)')]
        );

        $albumIds = [];
        while ($albumId = $result->fetchColumn()) {
            $albumIds[] = (int) $albumId;
        }

        return $albumIds;
    }

    /**
     * This returns the ids of artists mapped onto an album, by album id rather than by object
     *
     * @return list<int>
     */
    public function getMappedObjectIds(int $albumId, string $objectType): array
    {
        $result = $this->connection->query(
            'SELECT `object_id` FROM `album_map` WHERE `object_type` = ? AND `album_id` = ?',
            [$objectType, $albumId]
        );

        $artistIds = [];
        while ($artistId = $result->fetchColumn()) {
            $artistIds[] = (int) $artistId;
        }

        return $artistIds;
    }

    /**
     * The objects mapped onto a set of albums, read in one go
     *
     * @param list<int> $albumIds
     * @return array<int, list<int>>
     */
    public function getMappedObjectIdsBulk(array $albumIds, string $objectType): array
    {
        if ($albumIds === []) {
            return [];
        }

        $result = $this->connection->query(
            sprintf(
                'SELECT `album_id`, `object_id` FROM `album_map` WHERE `object_type` = ? AND `album_id` IN (%s)',
                implode(',', array_fill(0, count($albumIds), '?'))
            ),
            array_merge([$objectType], $albumIds)
        );

        $mapped = array_fill_keys($albumIds, []);
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $mapped[(int) $row['album_id']][] = (int) $row['object_id'];
        }

        return $mapped;
    }

    /**
     * Get item prefix, basename and name by the album id
     *
     * @return array{prefix: string, basename: string, name: string}
     */
    public function getNames(int $albumId): array
    {
        if (database_object::is_cached('album', $albumId)) {
            $row      = database_object::get_from_cache('album', $albumId);
            $basename = (string) ($row['name'] ?? '');

            return [
                'prefix' => $row['prefix'] ?? null,
                'basename' => $basename,
                'name' => ltrim((($row['prefix'] ?? '')) . ' ' . $basename),
            ];
        }

        /** @var false|array{prefix: string, basename: string, name: string} $result */
        $result = $this->connection->fetchRow(
            "SELECT `album`.`prefix`, `album`.`name` AS `basename`, LTRIM(CONCAT(COALESCE(`album`.`prefix`, ''), ' ', `album`.`name`)) AS `name` FROM `album` WHERE `id` = ?",
            [$albumId]
        );

        if ($result !== false) {
            return $result;
        }

        return [
            'prefix' => '',
            'basename' => '',
            'name' => '',
        ];
    }

    /**
     * This returns a number of random albums
     *
     * @return int[] Album ids
     */
    public function getRandom(
        int $userId,
        ?int $count = 1,
        int $catalogId = 0,
    ): array {
        $catalogs = Catalog::get_catalogs('', $userId, true);
        if ($catalogId !== 0) {
            // never let a requested catalog widen what the user is allowed to see
            $catalogs = array_intersect($catalogs, [$catalogId]);
        }

        if ($catalogs === []) {
            return [];
        }

        $where = "WHERE `album`.`catalog` IN (" . implode(',', $catalogs) . ") ";

        $rating_filter = AmpConfig::get_rating_filter();
        if ($rating_filter > 0 && $rating_filter <= 5 && $userId > 0) {
            $where .= "AND" . sprintf(
                " `album`.`id` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'album' AND `rating`.`rating` <=%d AND `rating`.`user` = %d) ",
                $rating_filter,
                $userId
            );
        }

        $where = WithdrawnFilter::appendCondition(rtrim($where), 'album', null, $userId);

        return $this->randomIdSampler->sample('album', 'id', $where, [], (int) $count);
    }

    /**
     * This returns a number of random album_disks
     *
     * @return int[] AlbumDisk ids
     */
    public function getRandomAlbumDisk(
        int $userId,
        ?int $count = 1,
    ): array {
        $results = [];

        if (!$count) {
            $count = 1;
        }

        $sql = "SELECT DISTINCT `album_disk`.`id` FROM `album_disk` LEFT JOIN `album` ON `album`.`id` = `album_disk`.`album_id` WHERE `album_disk`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $userId, true)) . ") ";

        $rating_filter = AmpConfig::get_rating_filter();
        if ($rating_filter > 0 && $rating_filter <= 5 && $userId > 0) {
            $sql .= sprintf(
                "AND `album`.`id` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'album' AND `rating`.`rating` <=%d AND `rating`.`user` = %d) ",
                $rating_filter,
                $userId
            );
        }

        $sql = WithdrawnFilter::appendCondition(rtrim($sql), 'album_disk', null, $userId);

        $sql .= sprintf(
            ' ORDER BY RAND() LIMIT %d',
            $count
        );
        $dbResults = $this->connection->query($sql);

        while ($albumId = $dbResults->fetchColumn()) {
            $results[] = (int) $albumId;
        }

        return $results;
    }

    /**
     * gets a random order of songs from this album
     *
     * @return int[] Album ids
     */
    public function getRandomSongs(
        int $albumId,
    ): array {
        $userId = Core::get_global('user')->id ?? -1;
        $sql    = (AmpConfig::get('catalog_disable') || AmpConfig::get('catalog_filter'))
            ? "SELECT `song`.`id` FROM `song` WHERE `song`.`album` = ? AND `song`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $userId, true)) . ") "
            : "SELECT `song`.`id` FROM `song` WHERE `song`.`album` = ? ";

        $sql = WithdrawnFilter::appendCondition(rtrim($sql), 'song', null, $userId);

        $sql .= ' ORDER BY RAND()';
        $dbResults = $this->connection->query($sql, [$albumId]);

        $results = [];
        while ($songId = $dbResults->fetchColumn()) {
            $results[] = (int) $songId;
        }

        return $results;
    }

    /**
     * gets a random order of songs from this album group
     *
     * @return int[] Album ids
     */
    public function getRandomSongsByAlbumDisk(
        int $albumDiskId,
    ): array {
        $userId = Core::get_global('user')->id ?? -1;
        $sql    = (AmpConfig::get('catalog_disable') || AmpConfig::get('catalog_filter'))
            ? "SELECT `song`.`id` FROM `song` LEFT JOIN `album_disk` ON `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk` WHERE `album_disk`.`id` = ? AND `song`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $userId, true)) . ") "
            : "SELECT `song`.`id` FROM `song` LEFT JOIN `album_disk` ON `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk` WHERE `album_disk`.`id` = ? ";

        $sql = WithdrawnFilter::appendCondition(rtrim($sql), 'song', null, $userId);

        $sql .= ' ORDER BY RAND()';
        $dbResults = $this->connection->query($sql, [$albumDiskId]);

        $results = [];
        while ($songId = $dbResults->fetchColumn()) {
            $results[] = (int) $songId;
        }

        return $results;
    }

    /**
     * Reads whole album rows for the in-process cache, in one statement instead of one per object
     *
     * @param array<int|string> $albumIds
     * @return list<array<string, mixed>>
     */
    public function getRowsByIds(array $albumIds): array
    {
        if ($albumIds === []) {
            return [];
        }

        $idList = implode(',', array_map(intval(...), $albumIds));

        $result = $this->connection->query('SELECT * FROM `album` WHERE `id` IN (' . $idList . ')');

        $rows = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Reads the sole artist shared by every song on an album, or null when the album has more than one
     */
    public function getSoleSongArtistId(int $albumId): ?int
    {
        $artistId = $this->connection->fetchOne(
            'SELECT MIN(`artist`) AS `artist` FROM `song` WHERE `album` = ? GROUP BY `album` HAVING COUNT(DISTINCT `artist`) = 1 LIMIT 1',
            [$albumId]
        );

        return ($artistId === false)
            ? null
            : (int) $artistId;
    }

    /**
     * Reads every song row on an album, unordered and not scoped to the user's catalogs unlike getSongs()
     *
     * @return list<int>
     */
    public function getSongIds(int $albumId): array
    {
        $sql = (AmpConfig::get('catalog_disable'))
            ? "SELECT DISTINCT `song`.`id` FROM `song` LEFT JOIN `catalog` ON `catalog`.`id` = `song`.`catalog` WHERE `song`.`album` = ? AND `catalog`.`enabled` = '1'"
            : 'SELECT DISTINCT `song`.`id` FROM `song` WHERE `song`.`album` = ?';

        $result = $this->connection->query($sql, [$albumId]);

        $songIds = [];
        while ($songId = $result->fetchColumn()) {
            $songIds[] = (int) $songId;
        }

        return $songIds;
    }

    /**
     * gets songs from this album
     *
     * @return int[] Album ids
     */
    public function getSongs(
        int $albumId,
    ): array {
        $userId     = Core::get_global('user')?->getId();
        // every caller is an output layer for a device protocol, which has no level to exempt anyone with
        $sql        = "SELECT `song`.`id` FROM `song` WHERE `song`.`album` = ? AND `song`.`enabled` = 1 AND `song`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $userId, true)) . ") ORDER BY `song`.`disk`, `song`.`track`, `song`.`title`";
        $dbResults  = $this->connection->query($sql, [$albumId]);

        $results = [];
        while ($songId = $dbResults->fetchColumn()) {
            $results[] = (int) $songId;
        }

        return $results;
    }

    /**
     * gets songs from this album_disk id
     *
     * @return int[] Song ids
     */
    public function getSongsByAlbumDisk(
        int $albumDiskId,
    ): array {
        $user   = Core::get_global('user');
        $userId = $user?->getId() ?? -1;
        $sql    = (AmpConfig::get('catalog_disable') || AmpConfig::get('catalog_filter'))
            ? "SELECT `song`.`id` FROM `song` LEFT JOIN `album_disk` ON `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk` WHERE `album_disk`.`id` = ? AND `album_disk`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $userId, true)) . ") "
            : "SELECT `song`.`id` FROM `song` LEFT JOIN `album_disk` ON `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk` WHERE `album_disk`.`id` = ? ";

        $sql .= "ORDER BY `song`.`disk`, `song`.`track`, `song`.`title`";
        $dbResults = $this->connection->query($sql, [$albumDiskId]);

        $results = [];
        while ($songId = $dbResults->fetchColumn()) {
            $results[] = (int) $songId;
        }

        return $results;
    }

    /**
     * Reads a page of the albums a verify pass walks, taking the file and update time from their songs
     *
     * @return list<array{id: int, file: string, min_update_time: int}>
     */
    public function getVerifyRowsByCatalog(int $catalogId, int $limit, bool $onlyStale, int $lastUpdate, int $offset = 0): array
    {
        $params = [$catalogId];
        $sql    = 'SELECT `album`.`id`, MIN(`song`.`file`) AS `file`, MIN(`song`.`update_time`) AS `min_update_time` FROM `album` LEFT JOIN `song` ON `song`.`album` = `album`.`id` WHERE `album`.`catalog` = ? ';
        if ($onlyStale) {
            $sql .= 'AND `song`.`update_time` < ? ';
            $params[] = $lastUpdate;
        }

        $result = $this->connection->query(
            $sql . 'GROUP BY `album`.`id` ORDER BY MIN(`song`.`file`) DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        );

        $rows = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = [
                'id' => (int) $row['id'],
                'file' => (string) $row['file'],
                'min_update_time' => (int) $row['min_update_time'],
            ];
        }

        return $rows;
    }

    public function isMissingAlbumArtist(int $albumId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM `album` WHERE `id` = ? AND `album_artist` IS NULL AND `name` != ?;',
            [$albumId, T_('Unknown (Orphaned)')]
        );
    }

    /**
     * Whether the album is one of the placeholders the scanner parks songs on when their real album is unknown
     */
    public function isOrphan(int $albumId): bool
    {
        // the untranslated literal is matched too, because the placeholder was written under whatever locale ran the scan
        return $this->connection->fetchOne(
            "SELECT `id` FROM `album` WHERE `id` = ? AND (`name` = 'Unknown (Orphaned)' OR `name` = ?);",
            [$albumId, T_('Unknown (Orphaned)')]
        ) !== false;
    }

    /**
     * Drops the album_map row, undoing addAlbumMap()
     */
    public function removeAlbumMap(int $albumId, string $objectType, int $objectId): void
    {
        $this->logger->debug(
            'removeAlbumMap album_id {' . $albumId . '} ' . $objectType . '_artist {' . $objectId . '}',
            [LegacyLogger::CONTEXT_TYPE => self::class]
        );

        $this->connection->query(
            'DELETE FROM `album_map` WHERE `album_id` = ? AND `object_type` = ? AND `object_id` = ?;',
            [$albumId, $objectType, $objectId]
        );

        $this->forgetCachedArtists([$albumId]);
    }

    /**
     * Drops the album_map row only once the artist_map no longer backs it, and reports whether it did
     */
    public function removeUnusedAlbumMap(int $albumId, string $objectType, int $objectId): bool
    {
        // an `album` mapping is backed by the album's own artist_map row, a `song` one by any track on the album
        $sql = ($objectType === 'album')
            ? 'SELECT `artist_id` FROM `artist_map` WHERE `artist_id` = ? AND `object_id` = ? AND `object_type` = ?;'
            : 'SELECT `artist_id` FROM `artist_map` WHERE `artist_id` = ? AND `object_id` IN (SELECT `id` FROM `song` WHERE `album` = ?) AND `object_type` = ?;';

        if ($this->connection->fetchOne($sql, [$objectId, $albumId, $objectType]) !== false) {
            return false;
        }

        $this->removeAlbumMap($albumId, $objectType, $objectId);

        return true;
    }

    /**
     * Writes a single album column, bounded by the enum because the column name goes into the statement
     */
    public function setField(int $albumId, AlbumFieldEnum $field, int|string|null $value): bool
    {
        try {
            $this->connection->query(
                sprintf('UPDATE `album` SET `%s` = ? WHERE `id` = ?', $field->value),
                [$value, $albumId]
            );
        } catch (DatabaseException) {
            return false;
        }

        return true;
    }

    public function setSongsEnabled(int $albumId, bool $enabled): void
    {
        $this->connection->query(
            'UPDATE `song` SET `enabled` = ? WHERE `album` = ?',
            [($enabled) ? 1 : 0, $albumId]
        );

        // the stored count is what every page reads, so it is brought back in the same breath rather than
        // left announcing tracks nobody can play until the next maintenance sweep
        $this->connection->query(
            "UPDATE `album` SET `song_count` = (SELECT COUNT(`song`.`id`) FROM `song` LEFT JOIN `catalog` ON `catalog`.`id` = `song`.`catalog` WHERE `song`.`album` = `album`.`id` AND `catalog`.`enabled` = '1' AND `song`.`enabled` = 1) WHERE `album`.`id` = ?",
            [$albumId]
        );
    }

    /**
     * Recomputes the cached totals on every album and disk, and backfills any album_disk the scanner missed
     */
    public function updateAllCounts(): void
    {
        // the whole-table twin of updateCounts(), plus the INSERT IGNORE that back-fills an album_disk row for
        // any (album, disk) pair the songs imply but the scanner never created
        $statements = [
            "UPDATE `album`, (SELECT SUM(`song`.`time`) AS `time`, `song`.`album` FROM `song` GROUP BY `song`.`album`) AS `song` SET `album`.`time` = `song`.`time` WHERE `album`.`id` = `song`.`album` AND ((`album`.`time` != `song`.`time`) OR (`album`.`time` IS NULL AND `song`.`time` > 0));",
            "UPDATE `album`, (SELECT MIN(`song`.`addition_time`) AS `addition_time`, `song`.`album` FROM `song` GROUP BY `song`.`album`) AS `song` SET `album`.`addition_time` = `song`.`addition_time` WHERE `album`.`addition_time` != `song`.`addition_time` AND `song`.`album` = `album`.`id`;",
            "UPDATE `album`, (SELECT SUM(`total`) AS `total_count`, `object_id` FROM (SELECT COUNT(`object_count`.`object_id`) AS `total`, `object_id` FROM `object_count` WHERE `object_count`.`object_type` = 'album' AND `object_count`.`count_type` = 'stream' GROUP BY `object_count`.`object_id` UNION ALL SELECT `count` AS `total`, `object_id` FROM `object_count_summary` WHERE `object_type` = 'album' AND `count_type` = 'stream') AS `combined_count` GROUP BY `object_id`) AS `object_count` SET `album`.`total_count` = `object_count`.`total_count` WHERE `album`.`total_count` != `object_count`.`total_count` AND `album`.`id` = `object_count`.`object_id`;",
            "UPDATE `album`, (SELECT 0 AS `total_count`, `album`.`id` FROM `album` WHERE `id` NOT IN (SELECT `object_id` FROM `object_count` WHERE `object_count`.`object_type` = 'album' AND `object_count`.`count_type` = 'stream' GROUP BY `object_count`.`object_id` UNION SELECT `object_id` FROM `object_count_summary` WHERE `object_type` = 'album' AND `count_type` = 'stream')) AS `object_count` SET `album`.`total_count` = `object_count`.`total_count` WHERE `album`.`total_count` != `object_count`.`total_count` AND `object_count`.`id` = `album`.`id`;",
            "UPDATE `album`, (SELECT COUNT(`song`.`id`) AS `song_count`, `album` FROM `song` LEFT JOIN `catalog` ON `catalog`.`id` = `song`.`catalog` WHERE `catalog`.`enabled` = '1' AND `song`.`enabled` = 1 GROUP BY `album`) AS `song` SET `album`.`song_count` = `song`.`song_count` WHERE `album`.`song_count` != `song`.`song_count` AND `album`.`id` = `song`.`album`;",
            "UPDATE `album` SET `album`.`artist_count` = 0 WHERE `album_artist` IS NULL;",
            "UPDATE `album`, (SELECT COUNT(DISTINCT(`album_map`.`object_id`)) AS `artist_count`, `album_id` FROM `album_map` LEFT JOIN `album` ON `album`.`id` = `album_map`.`album_id` LEFT JOIN `catalog` ON `catalog`.`id` = `album`.`catalog` WHERE `album_map`.`object_type` = 'album' AND `catalog`.`enabled` = '1' GROUP BY `album_id`) AS `album_map` SET `album`.`artist_count` = `album_map`.`artist_count` WHERE `album`.`artist_count` != `album_map`.`artist_count` AND `album`.`id` = `album_map`.`album_id` AND `album`.`album_artist` IS NOT NULL;",
            "UPDATE `album`, (SELECT COUNT(DISTINCT(`album_map`.`object_id`)) AS `artist_count`, `album_id` FROM `album_map` LEFT JOIN `album` ON `album`.`id` = `album_map`.`album_id` LEFT JOIN `catalog` ON `catalog`.`id` = `album`.`catalog` WHERE `album_map`.`object_type` = 'song' AND `catalog`.`enabled` = '1' GROUP BY `album_id`) AS `album_map` SET `album`.`song_artist_count` = `album_map`.`artist_count` WHERE `album`.`song_artist_count` != `album_map`.`artist_count` AND `album`.`id` = `album_map`.`album_id`;",
            "INSERT IGNORE INTO `album_disk` (`album_id`, `disk`, `catalog`, `disksubtitle`) SELECT `pairs`.`album`, `pairs`.`disk`, `pairs`.`catalog`, NULLIF(`song_data`.`disksubtitle`, '') FROM (SELECT `album`, `disk`, `catalog`, MIN(`id`) AS `song_id` FROM `song` GROUP BY `album`, `disk`, `catalog`) AS `pairs` LEFT JOIN `album_disk` ON `album_disk`.`album_id` = `pairs`.`album` AND `album_disk`.`disk` = `pairs`.`disk` AND `album_disk`.`catalog` = `pairs`.`catalog` LEFT JOIN `song_data` ON `song_data`.`song_id` = `pairs`.`song_id` WHERE `album_disk`.`id` IS NULL;",
            "UPDATE `album`, (SELECT COUNT(DISTINCT `album_disk`.`disk`) AS `disk_count`, `album_id` FROM `album_disk` GROUP BY `album_disk`.`album_id`) AS `album_disk` SET `album`.`disk_count` = `album_disk`.`disk_count` WHERE `album`.`disk_count` != `album_disk`.`disk_count` AND `album`.`id` = `album_disk`.`album_id`;",
            "UPDATE `album_disk`, (SELECT `disk_count`, `id` FROM `album`) AS `album` SET `album_disk`.`disk_count` = `album`.`disk_count` WHERE `album`.`disk_count` != `album_disk`.`disk_count` AND `album`.`id` = `album_disk`.`album_id`;",
            "UPDATE `album_disk`, (SELECT SUM(`time`) AS `time`, `album`, `disk` FROM `song` GROUP BY `album`, `disk`) AS `song` SET `album_disk`.`time` = `song`.`time` WHERE (`album_disk`.`time` != `song`.`time` OR `album_disk`.`time` IS NULL) AND `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk`;",
            "UPDATE `album_disk`, (SELECT COUNT(DISTINCT `id`) AS `song_count`, `album`, `disk` FROM `song` WHERE `song`.`enabled` = 1 GROUP BY `album`, `disk`) AS `song` SET `album_disk`.`song_count` = `song`.`song_count` WHERE `album_disk`.`song_count` != `song`.`song_count` AND `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk`;",
            // an album whose last playable song was disabled drops out of the join above, so the stale count
            // it kept would go on advertising songs nobody can reach
            "UPDATE `album` SET `song_count` = 0 WHERE `song_count` > 0 AND NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album` = `album`.`id` AND `song`.`enabled` = 1);",
            "UPDATE `album_disk` SET `song_count` = 0 WHERE `song_count` > 0 AND NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album` = `album_disk`.`album_id` AND `song`.`disk` = `album_disk`.`disk` AND `song`.`enabled` = 1);",
            "UPDATE `album_disk`, (SELECT SUM(`song`.`total_count`) AS `total_count`, `album_disk`.`id` AS `object_id` FROM `song` LEFT JOIN `album_disk` ON `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk` GROUP BY `album_disk`.`id`) AS `object_count` SET `album_disk`.`total_count` = `object_count`.`total_count` WHERE `album_disk`.`total_count` != `object_count`.`total_count` AND `album_disk`.`id` = `object_count`.`object_id`;",
        ];

        foreach ($statements as $sql) {
            $this->runMaintenance($sql);
        }
    }

    /**
     * Rolls the skip totals of every album and album disk up from their songs
     *
     * The album sums across every disk it holds; only the per-disk total is grouped by disk.
     */
    public function updateAllSkipCounts(): void
    {
        $statements = [
            "UPDATE `album`, (SELECT SUM(`song`.`total_skip`) AS `total_skip`, `album` FROM `song` GROUP BY `song`.`album`) AS `object_count` SET `album`.`total_skip` = `object_count`.`total_skip` WHERE `album`.`total_skip` != `object_count`.`total_skip` AND `album`.`id` = `object_count`.`album`;",
            "UPDATE `album_disk`, (SELECT SUM(`song`.`total_skip`) AS `total_skip`, `album`, `disk` FROM `song` GROUP BY `song`.`album`, `song`.`disk`) AS `object_count` SET `album_disk`.`total_skip` = `object_count`.`total_skip` WHERE `album_disk`.`total_skip` != `object_count`.`total_skip` AND `album_disk`.`album_id` = `object_count`.`album` AND `album_disk`.`disk` = `object_count`.`disk`;",
        ];

        foreach ($statements as $sql) {
            $this->runMaintenance($sql);
        }
    }

    /**
     * Recomputes the cached totals on one album and its disks, after a song on it changed
     */
    public function updateCounts(int $albumId): void
    {
        // each statement names the column it maintains in its own SET clause; they run in order because the
        // album_disk ones read `album`.`disk_count` back out after the album ones have written it
        $statements = [
            ["UPDATE `album`, (SELECT SUM(`song`.`time`) AS `time`, `song`.`album` FROM `song` WHERE `album` = ? GROUP BY `song`.`album`) AS `song` SET `album`.`time` = `song`.`time` WHERE `album`.`id` = `song`.`album` AND ((`album`.`time` != `song`.`time`) OR (`album`.`time` IS NULL AND `song`.`time` > 0));", [$albumId]],
            ["UPDATE `album`, (SELECT MIN(`song`.`addition_time`) AS `addition_time`, `song`.`album` FROM `song` WHERE `song`.`album` = ? GROUP BY `song`.`album`) AS `song` SET `album`.`addition_time` = `song`.`addition_time` WHERE `album`.`addition_time` != `song`.`addition_time` AND `song`.`album` = `album`.`id`;", [$albumId]],
            ["UPDATE `album`, (SELECT SUM(`total`) AS `total_count`, `object_id` FROM (SELECT COUNT(`object_count`.`object_id`) AS `total`, `object_id` FROM `object_count` WHERE `object_count`.`object_id` = ? AND `object_count`.`object_type` = 'album' AND `object_count`.`count_type` = 'stream' GROUP BY `object_count`.`object_id` UNION ALL SELECT `count` AS `total`, `object_id` FROM `object_count_summary` WHERE `object_id` = ? AND `object_type` = 'album' AND `count_type` = 'stream') AS `combined_count` GROUP BY `object_id`) AS `object_count` SET `album`.`total_count` = `object_count`.`total_count` WHERE `album`.`total_count` != `object_count`.`total_count` AND `album`.`id` = `object_count`.`object_id`;", [$albumId, $albumId]],
            ["UPDATE `album`, (SELECT 0 AS `total_count`, `album`.`id` FROM `album` WHERE `id` = ? AND `id` NOT IN (SELECT `object_id` FROM `object_count` WHERE `object_count`.`object_id` = ? AND `object_count`.`object_type` = 'album' AND `object_count`.`count_type` = 'stream' GROUP BY `object_count`.`object_id` UNION SELECT `object_id` FROM `object_count_summary` WHERE `object_id` = ? AND `object_type` = 'album' AND `count_type` = 'stream')) AS `object_count` SET `album`.`total_count` = `object_count`.`total_count` WHERE `album`.`total_count` != `object_count`.`total_count` AND `object_count`.`id` = `album`.`id`;", [$albumId, $albumId, $albumId]],
            ["UPDATE `album`, (SELECT COUNT(`song`.`id`) AS `song_count`, `album` FROM `song` LEFT JOIN `catalog` ON `catalog`.`id` = `song`.`catalog` WHERE `catalog`.`enabled` = '1' AND `song`.`enabled` = 1 AND `album` = ? GROUP BY `album`) AS `song` SET `album`.`song_count` = `song`.`song_count` WHERE `album`.`song_count` != `song`.`song_count` AND `album`.`id` = `song`.`album`;", [$albumId]],
            ["UPDATE `album` SET `album`.`artist_count` = 0 WHERE `album`.`id` = ? AND `album_artist` IS NULL;", [$albumId]],
            ["UPDATE `album`, (SELECT COUNT(DISTINCT(`album_map`.`object_id`)) AS `artist_count`, `album_id` FROM `album_map` LEFT JOIN `album` ON `album`.`id` = `album_map`.`album_id` LEFT JOIN `catalog` ON `catalog`.`id` = `album`.`catalog` WHERE `album_map`.`object_type` = 'album' AND `catalog`.`enabled` = '1' AND `album`.`id` = ? GROUP BY `album_id`) AS `album_map` SET `album`.`artist_count` = `album_map`.`artist_count` WHERE `album`.`artist_count` != `album_map`.`artist_count` AND `album`.`id` = `album_map`.`album_id` AND `album`.`album_artist` IS NOT NULL;", [$albumId]],
            ["UPDATE `album`, (SELECT COUNT(DISTINCT(`album_map`.`object_id`)) AS `artist_count`, `album_id` FROM `album_map` LEFT JOIN `album` ON `album`.`id` = `album_map`.`album_id` LEFT JOIN `catalog` ON `catalog`.`id` = `album`.`catalog` WHERE `album_map`.`object_type` = 'song' AND `catalog`.`enabled` = '1' AND `album`.`id` = ? GROUP BY `album_id`) AS `album_map` SET `album`.`song_artist_count` = `album_map`.`artist_count` WHERE `album`.`song_artist_count` != `album_map`.`artist_count` AND `album`.`id` = `album_map`.`album_id`;", [$albumId]],
            ["UPDATE `album`, (SELECT COUNT(DISTINCT `album_disk`.`disk`) AS `disk_count`, `album_id` FROM `album_disk` WHERE `album_disk`.`album_id` = ? GROUP BY `album_disk`.`album_id`) AS `album_disk` SET `album`.`disk_count` = `album_disk`.`disk_count` WHERE `album`.`disk_count` != `album_disk`.`disk_count` AND `album`.`id` = `album_disk`.`album_id`;", [$albumId]],
            ["UPDATE `album_disk`, (SELECT `album`.`disk_count`, `id` FROM `album` WHERE `album`.`id` = ?) AS `album` SET `album_disk`.`disk_count` = `album`.`disk_count` WHERE `album`.`disk_count` != `album_disk`.`disk_count` AND `album`.`id` = `album_disk`.`album_id`;", [$albumId]],
            ["UPDATE `album_disk`, (SELECT SUM(`time`) AS `time`, `album`, `disk` FROM `song` WHERE `song`.`album` = ? GROUP BY `album`, `disk`) AS `song` SET `album_disk`.`time` = `song`.`time` WHERE (`album_disk`.`time` != `song`.`time` OR `album_disk`.`time` IS NULL) AND `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk`;", [$albumId]],
            ["UPDATE `album_disk`, (SELECT COUNT(DISTINCT `id`) AS `song_count`, `album`, `disk` FROM `song` WHERE `song`.`enabled` = 1 AND `song`.`album` = ? GROUP BY `album`, `disk`) AS `song` SET `album_disk`.`song_count` = `song`.`song_count` WHERE `album_disk`.`song_count` != `song`.`song_count` AND `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk`;", [$albumId]],
            // an album whose last playable song was disabled drops out of the join above, so the stale count
            // it kept would go on advertising songs nobody can reach
            ["UPDATE `album` SET `song_count` = 0 WHERE `id` = ? AND `song_count` > 0 AND NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album` = `album`.`id` AND `song`.`enabled` = 1);", [$albumId]],
            ["UPDATE `album_disk` SET `song_count` = 0 WHERE `album_id` = ? AND `song_count` > 0 AND NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album` = `album_disk`.`album_id` AND `song`.`disk` = `album_disk`.`disk` AND `song`.`enabled` = 1);", [$albumId]],
            ["UPDATE `album_disk`, (SELECT SUM(`song`.`total_count`) AS `total_count`, `album_disk`.`id` AS `object_id` FROM `song` LEFT JOIN `album_disk` ON `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk` WHERE `song`.`album` = ? GROUP BY `album_disk`.`id`) AS `object_count` SET `album_disk`.`total_count` = `object_count`.`total_count` WHERE `album_disk`.`total_count` != `object_count`.`total_count` AND `album_disk`.`id` = `object_count`.`object_id`;", [$albumId]],
        ];

        foreach ($statements as [$sql, $params]) {
            $this->runMaintenance($sql, $params);
        }
    }

    /**
     * Drops an album's cached artist list after its maps changed.
     *
     * `Album::build_cache()` fills this for a whole page and `get_parent_ids()` prefers it over a read, so a write
     * that leaves it in place has every later read in the same request answering with the artists from before it.
     *
     * @param list<int>|null $albumIds Null forgets every album, for the sweeps that cannot name the rows they touched
     */
    private function forgetCachedArtists(?array $albumIds = null): void
    {
        if ($albumIds === null) {
            Album::remove_from_cache('album_artists');

            return;
        }

        foreach ($albumIds as $albumId) {
            Album::remove_from_cache('album_artists', $albumId);
        }
    }

    /**
     * Builds the LIMIT clause for a paged read, where an offset with no size runs to the end of the result
     */
    private function limitClause(int $size, int $offset): string
    {
        if ($offset > 0 && $size > 0) {
            return sprintf('LIMIT %d, %d', $offset, $size);
        }

        if ($size > 0) {
            return 'LIMIT ' . $size;
        }

        // MySQL has no notation for the last row, so an open-ended offset takes the largest possible BIGINT
        return ($offset > 0)
            ? sprintf('LIMIT %d, 18446744073709551615', $offset)
            : '';
    }

    /**
     * Warns once per match that `album_grouping_fields` dropped some columns.
     * We will never store a value for a dropped column and this log line is the only notification that grouping is narrowed.
     */
    private function logDroppedFieldDrift(int $albumId): void
    {
        $dropped = array_diff(self::IDENTITY_COLUMNS, $this->getIdentityColumns());
        if ($dropped === []) {
            return;
        }

        $this->logger->warning(
            sprintf(
                'album %d: matched with `album_grouping_fields` narrowed (dropped: %s) - not recommended, dropped fields are never stored on the album',
                $albumId,
                implode(', ', $dropped)
            ),
            [LegacyLogger::CONTEXT_TYPE => self::class]
        );
    }

    /**
     * Runs one count-maintenance statement, where a failure must not take the rest of the sweep down with it
     *
     * @param list<mixed> $params
     */
    private function runMaintenance(string $sql, array $params = []): void
    {
        try {
            $this->connection->query($sql, $params);
        } catch (DatabaseException) {
            $this->logger->warning(
                'count maintenance failed: ' . $sql,
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );
        }
    }
}
