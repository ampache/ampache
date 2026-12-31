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

use Ampache\Repository\WantedRepositoryInterface;
use Override;
use Throwable;

final readonly class WantedTrackCountResolver implements WantedTrackCountResolverInterface
{
    /** Releases looked at, since each is a request of its own */
    private const int RELEASES = 4;

    public function __construct(
        private WantedRepositoryInterface $wantedRepository,
        private MusicBrainzLookupInterface $musicBrainz,
    ) {}

    #[Override]
    public function forRelease(string $releaseGroupId): ?array
    {
        $stored = $this->wantedRepository->getTrackCounts($releaseGroupId);
        if ($stored !== null) {
            return $stored;
        }

        $counts = [];

        try {
            $group    = (array) $this->musicBrainz->lookup('release-group', $releaseGroupId, ['releases']);
            $releases = is_array($group['releases'] ?? null) ? $group['releases'] : [];

            foreach (array_slice($releases, 0, self::RELEASES) as $release) {
                $count = $this->tracks((string) ($release->id ?? ''));
                if ($count > 0) {
                    $counts[] = $count;
                }
            }
        } catch (Throwable) {
            return null;
        }

        if ($counts === []) {
            return null;
        }

        $this->wantedRepository->setTrackCounts($releaseGroupId, min($counts), max($counts));

        return ['min' => min($counts), 'max' => max($counts)];
    }

    private function tracks(string $releaseId): int
    {
        if ($releaseId === '') {
            return 0;
        }

        $release = (array) $this->musicBrainz->lookup('release', $releaseId, ['recordings']);
        $total   = 0;
        foreach ((array) ($release['media'] ?? []) as $medium) {
            $total += (int) ($medium->{'track-count'} ?? 0);
        }

        return $total;
    }
}
