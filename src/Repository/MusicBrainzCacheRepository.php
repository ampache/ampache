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
use Override;

/**
 * Manages database access related to the stored MusicBrainz lookups
 *
 * Tables: `musicbrainz_cache`
 */
final readonly class MusicBrainzCacheRepository implements MusicBrainzCacheRepositoryInterface
{
    public function __construct(
        private DatabaseConnectionInterface $connection,
    ) {}

    #[Override]
    public function find(string $key): ?array
    {
        $row = $this->connection->fetchRow(
            'SELECT `data`, `fetched`, `attempted` FROM `musicbrainz_cache` WHERE `cache_key` = ?',
            [$key]
        );

        if (!is_array($row)) {
            return null;
        }

        return [
            'data' => ($row['data'] !== null) ? (string) $row['data'] : null,
            'fetched' => (int) $row['fetched'],
            'attempted' => (int) $row['attempted'],
        ];
    }

    #[Override]
    public function store(string $key, string $data): void
    {
        $now = time();

        $this->connection->query(
            'INSERT INTO `musicbrainz_cache` (`cache_key`, `data`, `fetched`, `attempted`) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE `data` = VALUES(`data`), `fetched` = VALUES(`fetched`), `attempted` = VALUES(`attempted`)',
            [$key, $data, $now, $now]
        );
    }

    #[Override]
    public function touch(string $key): void
    {
        $this->connection->query(
            'INSERT INTO `musicbrainz_cache` (`cache_key`, `data`, `fetched`, `attempted`) VALUES (?, NULL, 0, ?) ON DUPLICATE KEY UPDATE `attempted` = VALUES(`attempted`)',
            [$key, time()]
        );
    }
}
