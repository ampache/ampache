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

use Ampache\Repository\Model\Wanted;
use Ampache\Repository\WantedDownloadRepositoryInterface;
use Ampache\Repository\WantedRepositoryInterface;
use Override;

final readonly class WantedCleaner implements WantedCleanerInterface
{
    public function __construct(
        private WantedRepositoryInterface $wantedRepository,
        private WantedDownloadRepositoryInterface $downloadRepository,
    ) {}

    #[Override]
    public function clean(): int
    {
        $skipped = 0;

        $this->wantedRepository->resolveArtists();

        foreach ($this->wantedRepository->getRowsByIds($this->wantedRepository->findAll()) as $row) {
            $mbid   = (string) ($row['mbid'] ?? '');
            $userId = $row['user'];
            if ($mbid === '' || (int) $row['accepted'] === Wanted::IGNORED) {
                continue;
            }

            // a download in flight decides for itself whether the release stays
            if ($this->downloadRepository->hasActive($mbid, $userId)) {
                continue;
            }

            if ($this->wantedRepository->isInLibrary($mbid, $row['artist'], (string) ($row['name'] ?? ''))) {
                $this->wantedRepository->ignore($mbid);
                ++$skipped;
            }
        }

        $this->wantedRepository->collectGarbage();

        return $skipped;
    }
}
