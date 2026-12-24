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

use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\WantedDownloadRepositoryInterface;
use Ampache\Repository\WantedRepositoryInterface;
use Override;
use Throwable;

/**
 * @phpstan-import-type DownloadRow from WantedDownloadRepositoryInterface
 */
final readonly class WantedArtistNameResolver implements WantedArtistNameResolverInterface
{
    public function __construct(
        private WantedRepositoryInterface $wantedRepository,
        private ArtistRepositoryInterface $artistRepository,
        private MissingArtistRetrieverInterface $missingArtistRetriever,
        private MusicBrainzLookupInterface $musicBrainz,
    ) {}

    #[Override]
    public function resolve(array $download): ?string
    {
        $row        = ($download['wanted'] !== null) ? $this->wantedRepository->getById($download['wanted']) : null;
        $artistId   = $download['artist'] ?? (isset($row['artist']) ? (int) $row['artist'] : null);
        $artistMbid = (string) ($row['artist_mbid'] ?? '');

        if ($artistId === null && $artistMbid !== '') {
            $artistId = $this->artistRepository->findIdByMbid($artistMbid);
        }

        if ($artistId !== null && $artistId > 0) {
            $name = (string) new Artist($artistId)->get_fullname();
            if ($name !== '') {
                return $name;
            }
        }

        if ($artistMbid !== '') {
            $missing = $this->missingArtistRetriever->retrieve($artistMbid);
            if ($missing !== null && $missing['link'] !== '') {
                return $missing['name'];
            }
        }

        return $this->fromReleaseGroup($download['mbid']);
    }

    private function fromReleaseGroup(string $releaseGroupId): ?string
    {
        try {
            $group = $this->musicBrainz->lookup('release-group', $releaseGroupId, ['artists']);
        } catch (Throwable) {
            return null;
        }

        $credit = ((array) $group)['artist-credit'] ?? null;
        $first  = is_array($credit) ? ($credit[0] ?? null) : null;
        $name   = is_object($first) ? (string) ($first->name ?? '') : '';

        return ($name !== '') ? $name : null;
    }
}
