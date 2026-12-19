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

namespace Ampache\Module\Slskd;

use Ampache\Repository\Model\User;
use Closure;

interface SlskdDownloaderInterface
{
    /**
     * Moves every download in flight on: searches and queues the pending ones, and finishes the ones slskd has completed
     *
     * @param null|Closure(string): void $progress called with a line for each step as it happens
     * @param null|int $searchLimit stops starting new albums once this many slskd searches were made
     * @return array{checked: int, completed: int, failed: int, not_found: int, deferred: int}
     */
    public function process(?Closure $progress = null, ?int $searchLimit = null): array;

    /**
     * Records a wanted release for the background job; a release already in the library is dropped from the list instead
     */
    public function request(
        User $user,
        ?int $wantedId,
        string $musicbrainzId,
        ?int $artistId,
        string $artistName,
        string $name,
    ): bool;
}
