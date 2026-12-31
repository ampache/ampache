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

namespace Ampache\Module\Api\Method\Api8;

use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;

/**
 * Loading the saved play queue named by `filter`, shared by every play queue method.
 */
trait PlayQueueTrait
{
    /**
     * Mark a track as the current one, at a position in whole seconds.
     *
     * @param list<array{track: int, object_type: string, id: int}> $contents
     *
     * @throws RequestParamMissingException
     */
    private function applyCurrent(int $userId, string $client, array $contents, int $track, int $position): void
    {
        foreach ($contents as $item) {
            if ($item['track'] === $track) {
                $this->playQueueRepository->setCurrentByTrack($userId, $client, $item['object_type'], $track, max(0, min($position, 65535)));

                return;
            }
        }

        throw new RequestParamMissingException(
            sprintf('Bad Request: %s', 'current')
        );
    }

    /**
     * One saved queue with its contents.
     *
     * @return array{
     *     id: int,
     *     client: string,
     *     name: null|string,
     *     time: int,
     *     count: int,
     *     current_track: int,
     *     current_time: int,
     *     contents: list<array{track: int, object_type: string, id: int}>
     * }
     *
     * @throws ResultEmptyException
     */
    private function loadQueue(int $userId, string $client): array
    {
        $rows = $this->playQueueRepository->getItems($userId, $client);
        if ($rows === []) {
            throw new ResultEmptyException($client, 'play_queue');
        }

        $contents = [];
        $current  = 0;
        $seconds  = 0;
        foreach ($rows as $row) {
            $track      = (int) $row['track'];
            $contents[] = ['track' => $track, 'object_type' => (string) $row['object_type'], 'id' => (int) $row['object_id']];
            if ((int) $row['current_track'] === 1) {
                $current = $track;
                $seconds = (int) $row['current_time'];
            }
        }

        return [
            'id' => $this->playQueueRepository->getQueueId($userId, $client),
            'client' => $client,
            'name' => $this->playQueueRepository->getName($userId, $client),
            'time' => $this->playQueueRepository->getTime($userId, $client) ?? time(),
            'count' => count($contents),
            'current_track' => $current,
            'current_time' => $seconds,
            'contents' => $contents,
        ];
    }

    /**
     * The queue key named by `filter`; the newest queue when `filter` is optional and absent.
     *
     * @param array<string, mixed> $input
     *
     * @throws RequestParamMissingException
     * @throws ResultEmptyException
     */
    private function queueKey(array $input, int $userId, bool $required = true): string
    {
        if (isset($input['filter']) && (string) $input['filter'] !== '') {
            $filter = substr(scrub_in((string) $input['filter']), 0, 254);

            // a number names a queue by its id; a client with a numeric name is still found by passing the id of its queue
            return (ctype_digit($filter))
                ? ($this->playQueueRepository->getClientById($userId, (int) $filter) ?? $filter)
                : $filter;
        }

        if ($required) {
            throw new RequestParamMissingException(
                sprintf('Bad Request: %s', 'filter')
            );
        }

        $client = $this->playQueueRepository->getLatestClient($userId);
        if ($client === '') {
            throw new ResultEmptyException('play_queue');
        }

        return $client;
    }
}
