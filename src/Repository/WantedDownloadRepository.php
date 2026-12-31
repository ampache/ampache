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

use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Repository\Model\WantedDownloadStateEnum;
use JsonException;
use PDO;

/**
 * Manages database access related to the downloads started for wanted releases
 *
 * Tables: `wanted_download`
 *
 * @phpstan-import-type DownloadRow from WantedDownloadRepositoryInterface
 * @phpstan-import-type TransferFile from WantedDownloadRepositoryInterface
 */
final readonly class WantedDownloadRepository implements WantedDownloadRepositoryInterface
{
    public function __construct(
        private DatabaseConnectionInterface $connection,
    ) {}

    public function create(
        int $userId,
        ?int $wantedId,
        ?int $artistId,
        string $artistName,
        string $mbid,
        string $name,
    ): int {
        $now = time();

        $this->connection->query(
            'INSERT INTO `wanted_download` (`user`, `wanted`, `artist`, `artist_name`, `mbid`, `name`, `state`, `created`, `updated`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$userId, $wantedId, $artistId, $artistName, $mbid, $name, WantedDownloadStateEnum::PENDING->value, $now, $now]
        );

        return $this->connection->getLastInsertedId();
    }

    public function findActive(): array
    {
        $result = $this->connection->query(
            sprintf(
                "SELECT * FROM `wanted_download` WHERE `state` IN ('%s') ORDER BY `id`",
                implode("', '", WantedDownloadStateEnum::activeValues())
            )
        );

        $rows = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = $this->hydrate($row);
        }

        return $rows;
    }

    public function findArtistName(string $artistMbid): ?string
    {
        $name = $this->connection->fetchOne(
            "SELECT `wanted_download`.`artist_name` FROM `wanted_download` INNER JOIN `wanted` ON `wanted`.`id` = `wanted_download`.`wanted` WHERE `wanted`.`artist_mbid` = ? AND `wanted_download`.`artist_name` != '' ORDER BY `wanted_download`.`id` DESC LIMIT 1",
            [$artistMbid]
        );

        return ($name === false || $name === null) ? null : (string) $name;
    }

    public function findRecent(int $limit): array
    {
        $result = $this->connection->query(sprintf('SELECT * FROM `wanted_download` ORDER BY `id` DESC LIMIT %d', max(1, $limit)));

        $rows = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = $this->hydrate($row);
        }

        return $rows;
    }

    public function findUnrequested(): array
    {
        $result = $this->connection->query(
            'SELECT `wanted`.`id`, `wanted`.`user`, `wanted`.`artist`, `wanted`.`mbid`, `wanted`.`name`, `artist`.`name` AS `artist_name` FROM `wanted` LEFT JOIN `artist` ON `artist`.`id` = `wanted`.`artist` WHERE `wanted`.`accepted` = 1 AND `wanted`.`mbid` IS NOT NULL AND `wanted`.`user` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `wanted_download` WHERE `wanted_download`.`mbid` = `wanted`.`mbid` AND `wanted_download`.`user` = `wanted`.`user`) ORDER BY `wanted`.`id`'
        );

        $rows = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = [
                'id' => (int) $row['id'],
                'user' => (int) $row['user'],
                'artist' => ($row['artist'] !== null) ? (int) $row['artist'] : null,
                'artist_name' => (string) ($row['artist_name'] ?? ''),
                'mbid' => (string) $row['mbid'],
                'name' => (string) $row['name'],
            ];
        }

        return $rows;
    }

    public function hasActive(string $mbid, int $userId): bool
    {
        return $this->connection->fetchOne(
            sprintf(
                "SELECT 1 FROM `wanted_download` WHERE `mbid` = ? AND `user` = ? AND `state` IN ('%s') LIMIT 1",
                implode("', '", WantedDownloadStateEnum::activeValues())
            ),
            [$mbid, $userId]
        ) !== false;
    }

    public function hasCompleted(string $mbid, int $userId): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM `wanted_download` WHERE `mbid` = ? AND `user` = ? AND `state` = ? LIMIT 1',
            [$mbid, $userId, WantedDownloadStateEnum::COMPLETED->value]
        ) !== false;
    }

    public function markDownloading(
        int $id,
        string $peer,
        string $directory,
        array $files,
    ): void {
        $this->connection->query(
            'UPDATE `wanted_download` SET `state` = ?, `peer` = ?, `directory` = ?, `files` = ?, `expected` = ?, `updated` = ? WHERE `id` = ?',
            [
                WantedDownloadStateEnum::DOWNLOADING->value,
                $peer,
                $directory,
                json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                count($files),
                time(),
                $id,
            ]
        );
    }

    public function setArtistName(int $id, string $artistName): void
    {
        $this->connection->query(
            'UPDATE `wanted_download` SET `artist_name` = ?, `updated` = ? WHERE `id` = ?',
            [mb_substr($artistName, 0, 255), time(), $id]
        );
    }

    public function setState(
        int $id,
        WantedDownloadStateEnum $state,
        ?string $detail = null,
        ?string $format = null,
    ): void {
        $this->connection->query(
            'UPDATE `wanted_download` SET `state` = ?, `detail` = ?, `format` = COALESCE(?, `format`), `updated` = ? WHERE `id` = ?',
            [$state->value, ($detail !== null) ? mb_substr($detail, 0, 255) : null, $format, time(), $id]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return DownloadRow
     */
    private function hydrate(array $row): array
    {
        try {
            /** @var list<TransferFile> $files */
            $files = ($row['files'] !== null && $row['files'] !== '')
                ? json_decode((string) $row['files'], true, 512, JSON_THROW_ON_ERROR)
                : [];
        } catch (JsonException) {
            $files = [];
        }

        return [
            'id' => (int) $row['id'],
            'user' => (int) $row['user'],
            'wanted' => ($row['wanted'] !== null) ? (int) $row['wanted'] : null,
            'artist' => ($row['artist'] !== null) ? (int) $row['artist'] : null,
            'artist_name' => (string) $row['artist_name'],
            'mbid' => (string) $row['mbid'],
            'name' => (string) $row['name'],
            'state' => WantedDownloadStateEnum::tryFrom((string) $row['state']) ?? WantedDownloadStateEnum::FAILED,
            'peer' => ($row['peer'] !== null) ? (string) $row['peer'] : null,
            'directory' => ($row['directory'] !== null) ? (string) $row['directory'] : null,
            'files' => $files,
            'expected' => (int) $row['expected'],
            'format' => ($row['format'] !== null) ? (string) $row['format'] : null,
            'detail' => ($row['detail'] !== null) ? (string) $row['detail'] : null,
            'created' => (int) $row['created'],
            'updated' => (int) $row['updated'],
        ];
    }
}
