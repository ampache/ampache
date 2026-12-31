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

use Ampache\Module\Database\Exception\QueryFailedException;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use Override;

final readonly class PlayQueueRestorer implements PlayQueueRestorerInterface
{
    public function __construct(private UserPlaylistRepositoryInterface $userPlaylistRepository) {}

    #[Override]
    public function restore(User $user): bool
    {
        if ($user->getId() < 1) {
            return false;
        }

        try {
            $client = $this->userPlaylistRepository->getLatestClient($user->getId(), true);
        } catch (QueryFailedException) {
            // a database awaiting its update has no saved queues to restore, and must not stop the login
            return false;
        }

        if ($client === '') {
            return false;
        }

        $playlist = $user->getPlaylist();
        if ($playlist->has_items()) {
            return false;
        }

        $rows = $this->userPlaylistRepository->getQueueItems($user->getId(), $client);
        foreach ($rows as $row) {
            $id = (int) $row['object_id'];
            if ($row['object_type'] === 'random') {
                $playlist->add_random((string) $row['random_type'], $id);
                continue;
            }

            $type = LibraryItemEnum::tryFrom((string) $row['object_type']);
            if ($type !== null) {
                $playlist->add_object($id, $type);
            }
        }

        return array_any($rows, fn($row) => (int) $row['current_track'] === 1);
    }
}
