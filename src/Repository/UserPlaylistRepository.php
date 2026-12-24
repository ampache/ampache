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
use PDO;

final readonly class UserPlaylistRepository implements UserPlaylistRepositoryInterface
{
    public function __construct(private DatabaseConnectionInterface $connection) {}

    /**
     * @param list<array{object_type: string, object_id: int|string, track: int|string, random_type?: ?string}> $items
     */
    public function addItems(int $userId, string $client, int $time, array $items): void
    {
        $placeholders = [];
        $values       = [];
        foreach ($items as $item) {
            if (!in_array($item['object_type'], [...self::VALID_TYPES, ...self::STREAM_TYPES], true)) {
                continue;
            }

            $placeholders[] = '(?, ?, ?, ?, ?, ?, ?)';
            $values[]       = $time;
            $values[]       = $client;
            $values[]       = $userId;
            $values[]       = $item['object_type'];
            $values[]       = $item['object_id'];
            $values[]       = $item['track'];
            $values[]       = ($item['object_type'] === 'random') ? ($item['random_type'] ?? null) : null;
        }

        if ($placeholders === []) {
            return;
        }

        $this->connection->query(
            'INSERT INTO `user_playlist` (`playqueue_time`, `playqueue_client`, `user`, `object_type`, `object_id`, `track`, `random_type`) VALUES ' . implode(',', $placeholders) . ' ON DUPLICATE KEY UPDATE `object_type` = VALUES(`object_type`), `object_id` = VALUES(`object_id`), `random_type` = VALUES(`random_type`);',
            $values
        );
    }

    public function clear(int $userId, string $client): void
    {
        $this->connection->query(
            'DELETE FROM `user_playlist` WHERE `user` = ? AND `playqueue_client` = ?',
            [$userId, $client]
        );
    }

    public function clearCurrent(int $userId, string $client): void
    {
        $this->connection->query(
            'UPDATE `user_playlist` SET `current_track` = 0, `current_time` = 0 WHERE `user` = ? AND `playqueue_client` = ?',
            [$userId, $client]
        );
    }

    public function collectGarbage(): void
    {
        foreach (self::VALID_TYPES as $type) {
            $this->connection->query(
                sprintf('DELETE FROM `user_playlist` WHERE `object_type` = ? AND `object_id` NOT IN (SELECT `%s`.`id` FROM `%s`)', $type, $type),
                [$type]
            );
        }
    }

    public function getClientById(int $userId, int $queueId): ?string
    {
        $client = $this->connection->fetchOne(
            'SELECT `client` FROM `user_playlist_queue` WHERE `user` = ? AND `id` = ?',
            [$userId, $queueId]
        );

        return ($client === false || $client === null) ? null : (string) $client;
    }

    public function getCount(int $userId, string $client): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT MAX(`track`) AS `count` FROM `user_playlist` WHERE `user` = ? AND `playqueue_client` = ?',
            [$userId, $client]
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getCurrentRow(int $userId, string $client): array
    {
        $row = $this->connection->fetchRow(
            "SELECT `object_type`, `object_id`, `track`, `current_track`, `current_time` FROM `user_playlist` WHERE `user` = ? AND `playqueue_client` = ? AND `current_track` = 1 AND `object_type` IN ('song', 'live_stream', 'video', 'podcast_episode') LIMIT 1",
            [$userId, $client]
        );

        return ($row === false)
            ? []
            : $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getItems(int $userId, string $client): array
    {
        $result = $this->connection->query(
            "SELECT `object_type`, `object_id`, `track`, `current_track`, `current_time` FROM `user_playlist` WHERE `user` = ? AND `playqueue_client` = ? AND `object_type` IN ('song', 'live_stream', 'video', 'podcast_episode') ORDER BY `track`",
            [$userId, $client]
        );

        $items = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $items[] = $row;
        }

        return $items;
    }

    public function getLatestClient(int $userId, bool $withStreams = false): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT `playqueue_client` FROM `user_playlist` WHERE `user` = ?' . ($withStreams ? '' : " AND `object_type` IN ('song', 'live_stream', 'video', 'podcast_episode')") . ' ORDER BY `playqueue_time` DESC, `playqueue_client` LIMIT 1',
            [$userId]
        );
    }

    public function getName(int $userId, string $client): ?string
    {
        $name = $this->connection->fetchOne(
            'SELECT MAX(`name`) FROM `user_playlist` WHERE `user` = ? AND `playqueue_client` = ?',
            [$userId, $client]
        );

        return (in_array($name, [false, null, ''], true)) ? null : (string) $name;
    }

    public function getQueueId(int $userId, string $client): int
    {
        $sql     = 'SELECT `id` FROM `user_playlist_queue` WHERE `user` = ? AND `client` = ?';
        $queueId = $this->connection->fetchOne($sql, [$userId, $client]);
        if ($queueId === false) {
            $this->connection->query(
                'INSERT IGNORE INTO `user_playlist_queue` (`user`, `client`) VALUES (?, ?)',
                [$userId, $client]
            );
            $queueId = $this->connection->fetchOne($sql, [$userId, $client]);
        }

        return (int) $queueId;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getQueueItems(int $userId, string $client): array
    {
        $result = $this->connection->query(
            'SELECT `object_type`, `object_id`, `random_type`, `track`, `current_track`, `current_time` FROM `user_playlist` WHERE `user` = ? AND `playqueue_client` = ? ORDER BY `track`',
            [$userId, $client]
        );

        $items = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $items[] = $row;
        }

        return $items;
    }

    /**
     * @return list<array{id: int, client: string, name: ?string, time: int, count: int}>
     */
    public function getQueues(int $userId, bool $withStreams = false): array
    {
        $result = $this->connection->query(
            'SELECT `playqueue_client` AS `client`, MAX(`name`) AS `name`, MAX(`playqueue_time`) AS `time`, COUNT(*) AS `count` FROM `user_playlist` WHERE `user` = ?' . ($withStreams ? '' : " AND `object_type` IN ('song', 'live_stream', 'video', 'podcast_episode')") . ' GROUP BY `playqueue_client` ORDER BY `time` DESC, `client`',
            [$userId]
        );

        $rows = $result->fetchAll(PDO::FETCH_ASSOC);

        $queues = [];
        foreach ($rows as $row) {
            $queues[] = [
                'id' => $this->getQueueId($userId, (string) $row['client']),
                'client' => (string) $row['client'],
                'name' => ($row['name'] === null || $row['name'] === '') ? null : (string) $row['name'],
                'time' => (int) $row['time'],
                'count' => (int) $row['count'],
            ];
        }

        return $queues;
    }

    public function getTime(int $userId, string $client): ?int
    {
        $time = $this->connection->fetchOne(
            'SELECT DISTINCT(`playqueue_time`) AS `time` FROM `user_playlist` WHERE `user` = ? AND `playqueue_client` = ?',
            [$userId, $client]
        );

        return ($time === false)
            ? null
            : (int) $time;
    }

    public function removeItem(int $userId, string $client, int $track): bool
    {
        $deleted = $this->connection->query(
            'DELETE FROM `user_playlist` WHERE `user` = ? AND `playqueue_client` = ? AND `track` = ?',
            [$userId, $client, $track]
        )->rowCount();
        if ($deleted === 0) {
            return false;
        }

        // close the gap, in track order so the key is never taken
        $this->connection->query(
            'UPDATE `user_playlist` SET `track` = `track` - 1 WHERE `user` = ? AND `playqueue_client` = ? AND `track` > ? ORDER BY `track`',
            [$userId, $client, $track]
        );

        return true;
    }

    public function setCurrentByObject(int $userId, string $client, string $objectType, int $objectId, int $position): void
    {
        $this->clearCurrent($userId, $client);

        $this->connection->query(
            'UPDATE `user_playlist` SET `current_track` = 1, `current_time` = ? WHERE `object_type` = ? AND `object_id` = ? AND `user` = ? AND `playqueue_client` = ? LIMIT 1',
            [$position, $objectType, $objectId, $userId, $client]
        );
    }

    public function setCurrentByTrack(int $userId, string $client, string $objectType, int $track, int $position): void
    {
        $this->clearCurrent($userId, $client);

        $this->connection->query(
            'UPDATE `user_playlist` SET `current_track` = 1, `current_time` = ? WHERE `object_type` = ? AND `track` = ? AND `user` = ? AND `playqueue_client` = ? LIMIT 1',
            [$position, $objectType, $track, $userId, $client]
        );
    }

    public function setName(int $userId, string $client, ?string $name): void
    {
        $this->connection->query(
            'UPDATE `user_playlist` SET `name` = ? WHERE `user` = ? AND `playqueue_client` = ?',
            [($name === null || $name === '') ? null : $name, $userId, $client]
        );
    }
}
