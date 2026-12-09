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

namespace Ampache\Module\Wanted;

use Ampache\Repository\MusicBrainzCacheRepositoryInterface;
use Exception;
use MusicBrainz\MusicBrainz;
use Override;

/**
 * A stored answer is used while it is fresh, and after a failed request for a while, even when it is stale
 */
final readonly class MusicBrainzLookup implements MusicBrainzLookupInterface
{
    /** How long a stored answer is used without asking MusicBrainz again */
    private const int FRESH_FOR = 7 * 86400;

    /** How long to leave MusicBrainz alone after a request failed */
    private const int RETRY_AFTER = 900;

    public function __construct(
        private MusicBrainz $musicBrainz,
        private MusicBrainzCacheRepositoryInterface $cacheRepository,
    ) {}

    #[Override]
    public function lookup(string $entity, string $mbid, array $includes = []): array|object
    {
        $key    = $entity . ':' . $mbid . ':' . implode('+', $includes);
        $stored = $this->cacheRepository->find($key);
        $now    = time();

        if ($stored !== null && $stored['data'] !== null && $now - $stored['fetched'] < self::FRESH_FOR) {
            return $this->decode($stored['data']);
        }

        if ($stored !== null && $now - $stored['attempted'] < self::RETRY_AFTER) {
            return $this->fallback($stored, 'MusicBrainz did not answer a moment ago for ' . $key);
        }

        try {
            $result = $this->musicBrainz->lookup($entity, $mbid, $includes);
        } catch (Exception $exception) {
            $this->cacheRepository->touch($key);

            return $this->fallback($stored, $exception->getMessage(), $exception);
        }

        // an error answer is passed on but never kept, as the next request may well succeed
        if (is_object($result) && property_exists($result, 'error')) {
            $this->cacheRepository->touch($key);

            return $result;
        }

        $this->cacheRepository->store($key, (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $result;
    }

    /**
     * @return array<mixed>|object
     */
    private function decode(string $data): array|object
    {
        $decoded = json_decode($data);

        return (is_array($decoded) || is_object($decoded)) ? $decoded : [];
    }

    /**
     * @param null|array{data: ?string, fetched: int, attempted: int} $stored
     * @return array<mixed>|object
     */
    private function fallback(?array $stored, string $reason, ?Exception $previous = null): array|object
    {
        if ($stored !== null && $stored['data'] !== null) {
            return $this->decode($stored['data']);
        }

        throw new Exception($reason, 0, $previous);
    }
}
