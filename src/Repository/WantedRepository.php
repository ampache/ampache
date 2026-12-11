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

use Ampache\Module\Database\database_object;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\Database\Exception\DatabaseException;
use Ampache\Module\System\LegacyLogger;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Wanted;
use Ampache\Repository\Model\WantedDownloadStateEnum;
use PDO;
use Psr\Log\LoggerInterface;

/**
 * Manages database access related to Wanted-items/recommendations
 *
 * Tables: `wanted`
 *
 * @phpstan-import-type DatabaseRow from WantedRepositoryInterface
 */
final readonly class WantedRepository implements WantedRepositoryInterface
{
    public function __construct(
        private DatabaseConnectionInterface $connection,
        private LoggerInterface $logger,
    ) {}

    /**
     * Marks a wanted item as accepted
     */
    public function accept(string $musicbrainzId): void
    {
        $this->connection->query(
            'UPDATE `wanted` SET `accepted` = 1 WHERE `mbid` = ?',
            [$musicbrainzId]
        );
    }

    /**
     * This cleans out unused wanted items
     *
     * The two album tests match what Wanted::get_missing_albums() treats as present, so a row is dropped exactly
     * when the album would no longer be offered as missing, unless a download for it is still in flight.
     */
    public function collectGarbage(): void
    {
        // an ignored release is a record to keep, so a scan does not offer it again
        $idle = sprintf(
            " AND `wanted`.`accepted` != %d AND NOT EXISTS (SELECT 1 FROM `wanted_download` WHERE `wanted_download`.`mbid` = `wanted`.`mbid` AND `wanted_download`.`user` = `wanted`.`user` AND `wanted_download`.`state` IN ('%s'))",
            Wanted::IGNORED,
            implode("', '", WantedDownloadStateEnum::activeValues())
        );

        $queries = [
            'DELETE FROM `wanted` WHERE `wanted`.`artist` NOT IN (SELECT `artist`.`id` FROM `artist`)',
            'DELETE FROM `wanted` WHERE `wanted`.`mbid` IS NOT NULL AND EXISTS (SELECT 1 FROM `album` WHERE `album`.`mbid_group` = `wanted`.`mbid`)' . $idle,
            "DELETE FROM `wanted` WHERE `wanted`.`artist` IS NOT NULL AND `wanted`.`name` IS NOT NULL AND EXISTS (SELECT 1 FROM `album` WHERE `album`.`album_artist` = `wanted`.`artist` AND (`album`.`name` = `wanted`.`name` OR LTRIM(CONCAT(COALESCE(`album`.`prefix`, ''), ' ', `album`.`name`)) = `wanted`.`name`))" . $idle,
        ];

        foreach ($queries as $query) {
            try {
                $this->connection->query($query);
            } catch (DatabaseException) {
                $this->logger->error(
                    'collectGarbage error',
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );
            }
        }
    }

    /**
     * Delete wanted release.
     */
    public function deleteByMusicbrainzId(
        string $musicbrainzId,
        ?User $user = null,
    ): void {
        $sql    = 'DELETE FROM `wanted` WHERE `mbid` = ?';
        $params = [$musicbrainzId];

        if ($user instanceof User) {
            $sql .= ' AND `user` = ?';
            $params[] = $user->getId();
        }

        $this->connection->query(
            $sql,
            $params
        );
    }

    /**
     * Check if a release mbid is already marked as wanted
     */
    public function find(string $musicbrainzId, User $user): ?int
    {
        $wantedId = $this->connection->fetchOne(
            'SELECT `id` FROM `wanted` WHERE `mbid` = ? AND `user` = ? LIMIT 1',
            [$musicbrainzId, $user->getId()]
        );

        if ($wantedId === false) {
            return null;
        }

        return (int) $wantedId;
    }

    /**
     * Get wanted list.
     *
     * @return int[]
     */
    public function findAll(?User $user = null): array
    {
        $sql       = 'SELECT `id` FROM `wanted`';
        $params    = [];
        $wantedIds = [];

        if ($user instanceof User) {
            $sql .= ' WHERE `user` = ?';
            $params[] = $user->getId();
        }

        $result = $this->connection->query(
            $sql,
            $params
        );

        while ($rowId = $result->fetchColumn()) {
            $wantedIds[] = (int) $rowId;
        }

        return $wantedIds;
    }

    public function findArtistName(string $artistMbid): ?string
    {
        $name = $this->connection->fetchOne(
            "SELECT `artist_name` FROM `wanted` WHERE `artist_mbid` = ? AND `artist_name` IS NOT NULL AND `artist_name` != '' LIMIT 1",
            [$artistMbid]
        );

        return ($name === false || $name === null) ? null : (string) $name;
    }

    public function findByArtistMusicBrainzId(string $artistMbid): array
    {
        $result = $this->connection->query(
            'SELECT `id` FROM `wanted` WHERE `artist_mbid` = ? ORDER BY `year` DESC, `name`',
            [$artistMbid]
        );

        $items = [];
        while ($rowId = $result->fetchColumn()) {
            $items[] = new Wanted((int) $rowId);
        }

        return $items;
    }

    /**
     * Find a single item by its id
     */
    public function findById(int $itemId): ?Wanted
    {
        $item = new Wanted($itemId);
        if ($item->isNew()) {
            return null;
        }

        return $item;
    }

    /**
     * Find wanted release by mbid.
     */
    public function findByMusicBrainzId(string $mbid): ?Wanted
    {
        $rowId = $this->connection->fetchOne(
            'SELECT `id` FROM `wanted` WHERE `mbid` = ?',
            [$mbid]
        );

        if ($rowId === false) {
            return null;
        }

        return new Wanted($rowId);
    }

    /**
     * Find wanted release by name.
     */
    public function findByName(string $name): ?Wanted
    {
        $rowId = $this->connection->fetchOne(
            'SELECT `id` FROM `wanted` WHERE `name` = ? LIMIT 1',
            [$name]
        );

        if ($rowId === false) {
            return null;
        }

        return new Wanted($rowId);
    }

    /**
     * Get accepted wanted release count.
     */
    public function getAcceptedCount(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(`id`) AS `wanted_cnt` FROM `wanted` WHERE `accepted` = 1'
        );
    }

    /**
     * retrieves the info from the database and puts it in the cache
     *
     * @return null|DatabaseRow
     */
    public function getById(int $wantedId): ?array
    {
        if (database_object::is_cached('wanted', $wantedId)) {
            $row = database_object::get_from_cache('wanted', $wantedId);
        } else {
            $row = $this->connection->fetchRow(
                'SELECT * FROM `wanted` WHERE `id` = ?',
                [$wantedId]
            );

            if ($row === false) {
                return null;
            }

            database_object::add_to_cache('wanted', $wantedId, $row);
        }

        /** @var DatabaseRow $row */
        return $row;
    }

    /**
     * Returns the full rows for a set of ids, for the object cache
     *
     * @param array<int|string> $wantedIds
     * @return list<DatabaseRow>
     */
    public function getRowsByIds(array $wantedIds): array
    {
        if ($wantedIds === []) {
            return [];
        }

        $result = $this->connection->query(
            'SELECT * FROM `wanted` WHERE `id` IN (' . implode(',', array_map(intval(...), $wantedIds)) . ')'
        );

        $results = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            /** @var DatabaseRow $row */
            $results[] = $row;
        }

        return $results;
    }

    public function getTrackCounts(string $musicbrainzId): ?array
    {
        $row = $this->connection->fetchRow(
            'SELECT `track_min`, `track_max` FROM `wanted` WHERE `mbid` = ? AND `track_min` IS NOT NULL AND `track_max` IS NOT NULL LIMIT 1',
            [$musicbrainzId]
        );

        return (is_array($row)) ? ['min' => (int) $row['track_min'], 'max' => (int) $row['track_max']] : null;
    }

    public function ignore(string $musicbrainzId): void
    {
        $this->connection->query(
            'UPDATE `wanted` SET `accepted` = ? WHERE `mbid` = ?',
            [Wanted::IGNORED, $musicbrainzId]
        );
    }

    /**
     * Whether the release is already in the library, by release group or by artist and name; `since` counts only albums added from then on
     */
    public function isInLibrary(
        ?string $musicbrainzId,
        ?int $artistId,
        ?string $name,
        ?int $since = null,
    ): bool {
        $recent = ($since !== null) ? ' AND `addition_time` >= ' . $since : '';

        if ($musicbrainzId !== null && $musicbrainzId !== '') {
            $byGroup = $this->connection->fetchOne(
                'SELECT 1 FROM `album` WHERE `mbid_group` = ?' . $recent . ' LIMIT 1',
                [$musicbrainzId]
            );
            if ($byGroup !== false) {
                return true;
            }
        }

        if ($artistId === null || $name === null || $name === '') {
            return false;
        }

        $exact = $this->connection->fetchOne(
            "SELECT 1 FROM `album` WHERE `album_artist` = ? AND (`name` = ? OR LTRIM(CONCAT(COALESCE(`prefix`, ''), ' ', `name`)) = ?)" . $recent . ' LIMIT 1',
            [$artistId, $name, $name]
        );
        if ($exact !== false) {
            return true;
        }

        // the same title spelled with other punctuation or case
        $wanted = $this->plain($name);
        $result = $this->connection->query(
            "SELECT LTRIM(CONCAT(COALESCE(`prefix`, ''), ' ', `name`)) AS `title` FROM `album` WHERE `album_artist` = ?" . $recent,
            [$artistId]
        );
        while ($title = $result->fetchColumn()) {
            if ($wanted !== '' && $this->plain((string) $title) === $wanted) {
                return true;
            }
        }

        return false;
    }

    /**
     * Migrate an object associate stats to a new object
     */
    public function migrateArtist(int $oldObjectId, int $newObjectId): void
    {
        $this->connection->query(
            'UPDATE `wanted` SET `artist` = ? WHERE `artist` = ?',
            [
                $newObjectId,
                $oldObjectId
            ]
        );
    }

    public function prototype(): Wanted
    {
        return new Wanted();
    }

    public function resolveArtists(): int
    {
        return $this->connection->query(
            'UPDATE `wanted` INNER JOIN `artist` ON `artist`.`mbid` = `wanted`.`artist_mbid` SET `wanted`.`artist` = `artist`.`id` WHERE (`wanted`.`artist` IS NULL OR `wanted`.`artist` = 0) AND `wanted`.`artist_mbid` IS NOT NULL'
        )->rowCount();
    }

    public function restore(string $musicbrainzId): void
    {
        $this->connection->query(
            'UPDATE `wanted` SET `accepted` = 0 WHERE `mbid` = ? AND `accepted` = ?',
            [$musicbrainzId, Wanted::IGNORED]
        );
    }

    public function setArtistName(string $artistMbid, string $name): void
    {
        $this->connection->query(
            "UPDATE `wanted` SET `artist_name` = ? WHERE `artist_mbid` = ? AND (`artist_name` IS NULL OR `artist_name` = '')",
            [$name, $artistMbid]
        );
    }

    public function setReleaseType(string $musicbrainzId, string $releaseType): void
    {
        $this->connection->query(
            'UPDATE `wanted` SET `release_type` = ? WHERE `mbid` = ? AND `release_type` IS NULL',
            [$releaseType, $musicbrainzId]
        );
    }

    public function setTrackCounts(string $musicbrainzId, int $min, int $max): void
    {
        $this->connection->query(
            'UPDATE `wanted` SET `track_min` = ?, `track_max` = ? WHERE `mbid` = ?',
            [$min, $max, $musicbrainzId]
        );
    }

    private function plain(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', str_replace(["'", '’'], '', mb_strtolower($text))));
    }
}
