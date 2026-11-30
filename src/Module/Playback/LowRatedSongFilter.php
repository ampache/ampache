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

use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Repository\Model\LibraryItemEnum;
use Override;

final readonly class LowRatedSongFilter implements LowRatedSongFilterInterface
{
    private const int MAX_STARS = 5;

    public function __construct(
        private DatabaseConnectionInterface $connection,
    ) {}

    #[Override]
    public function filter(array $medias, int $userId, int $maxStars): array
    {
        if ($userId < 1) {
            return $medias;
        }

        $songIds = [];
        foreach ($medias as $media) {
            if ($media['object_type'] === LibraryItemEnum::SONG) {
                $songIds[] = $media['object_id'];
            }
        }

        if ($songIds === []) {
            return $medias;
        }

        $placeholders = implode(',', array_fill(0, count($songIds), '?'));
        $result       = $this->connection->query(
            "SELECT `object_id`, `rating` FROM `rating` WHERE `object_type` = 'song' AND `user` = ? AND `object_id` IN (" . $placeholders . ")",
            [$userId, ...$songIds]
        );

        $ratings = [];
        while ($row = $result->fetch()) {
            $ratings[(int) $row['object_id']] = (int) $row['rating'];
        }

        $kept = array_values(array_filter(
            $medias,
            static fn(array $media): bool => $media['object_type'] !== LibraryItemEnum::SONG
                || !isset($ratings[$media['object_id']])
                || $ratings[$media['object_id']] > $maxStars
        ));

        return $kept === [] ? $medias : $kept;
    }

    #[Override]
    public function thresholdFrom(mixed $setting): ?int
    {
        if (!is_string($setting) && !is_int($setting)) {
            return null;
        }

        $stars = (int) $setting;

        return $stars > 0 ? min($stars, self::MAX_STARS) : null;
    }
}
