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

namespace Ampache\Module\Playback;

use Ampache\Repository\Model\LibraryItemEnum;

interface LowRatedSongFilterInterface
{
    /**
     * Drops the songs the user rated `$maxStars` stars or fewer, unrated songs stay, unless nothing would be left
     *
     * @param array<int, array{object_type: LibraryItemEnum, object_id: int}> $medias
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    public function filter(array $medias, int $userId, int $maxStars): array;

    /**
     * Reads the preference value: 0 or anything unusable is off, otherwise the highest star rating to skip
     */
    public function thresholdFrom(mixed $setting): ?int;
}
