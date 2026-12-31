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

use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Wanted;

interface WantedManagerInterface
{
    /**
     * Accept a wanted request.
     */
    public function accept(
        Wanted $wanted,
        User $user,
    ): void;

    /**
     * Add a new wanted release.
     */
    public function add(
        User $user,
        string $mbid,
        ?int $artist,
        ?string $artist_mbid,
        string $name,
        int $year,
        ?string $artistName = null,
        ?string $releaseType = null,
    ): void;

    /**
     * Delete a wanted release by its release group mbid.
     */
    public function delete(string $releaseGroupMbid, ?User $user = null): void;

    /**
     * Mark a wanted release as ignored: it stays on the list but is no longer fetched.
     */
    public function ignore(
        Wanted $wanted,
        User $user,
    ): void;

    /**
     * Put an ignored wanted release back to pending.
     */
    public function restore(
        Wanted $wanted,
        User $user,
    ): void;
}
