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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\System\LegacyLogger;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Wanted;
use Ampache\Repository\WantedRepositoryInterface;
use Exception;
use Override;
use Psr\Log\LoggerInterface;

final readonly class MissingAlbumFinder implements MissingAlbumFinderInterface
{
    public function __construct(
        private MusicBrainzLookupInterface $musicBrainz,
        private AlbumRepositoryInterface $albumRepository,
        private WantedRepositoryInterface $wantedRepository,
        private WantedManagerInterface $wantedManager,
        private ConfigContainerInterface $configContainer,
        private LoggerInterface $logger,
    ) {}

    #[Override]
    public function find(?Artist $artist, string $artistMbid, bool $allTypes, ?User $user): array
    {
        $lookupMbid = $artist->mbid ?? $artistMbid;
        $types      = $this->configContainer->getArray('wanted_types');

        try {
            $martist = (array) $this->musicBrainz->lookup('artist', $lookupMbid, ['release-groups']);
        } catch (Exception $exception) {
            $this->logger->warning(
                'get_missing_albums ERROR: ' . $exception->getMessage(),
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            return $this->stored($lookupMbid);
        }

        $groups = $martist['release-groups'] ?? null;
        if (!is_iterable($groups)) {
            $this->logger->warning(
                'get_missing_albums no release groups for ' . $lookupMbid,
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            return $this->stored($lookupMbid);
        }

        $results = [];
        foreach ($groups as $group) {
            if (!$allTypes && !in_array(strtolower((string) $group->{'primary-type'}), $types, true)) {
                continue;
            }

            foreach ($group->{'secondary-types'} ?? [] as $secondary) {
                if (!$allTypes && !in_array(strtolower((string) $secondary), $types, true)) {
                    continue 2;
                }
            }

            $inLibrary = $this->albumRepository->getByMbidGroup($group->id) !== []
                && (!$artist instanceof Artist || !$artist->id || $this->albumRepository->getByName($group->title, $artist->id) !== []);
            if ($inLibrary) {
                continue;
            }

            $type   = trim(implode(' + ', array_filter([(string) ($group->{'primary-type'} ?? ''), ...array_map(strval(...), (array) ($group->{'secondary-types'} ?? []))])));
            $stored = $this->wantedRepository->findByMusicBrainzId($group->id);
            if ($stored instanceof Wanted && $stored->release_type === null && $type !== '') {
                $this->wantedRepository->setReleaseType($group->id, $type);
                $stored->release_type = $type;
            }

            $results[] = $stored ?? $this->file($group, $artist, $lookupMbid, (string) ($martist['name'] ?? ''), $user, $type);
        }

        return $results;
    }

    /**
     * A release nobody has asked for yet, filed under the user when it has everything a wanted row needs
     *
     * @param object{id: string, title: string, first-release-date?: ?string} $group
     */
    private function file(object $group, ?Artist $artist, string $artistMbid, string $artistName, ?User $user, string $type): Wanted
    {
        $wanted       = $this->wantedRepository->prototype();
        $wanted->mbid = $group->id;
        if ($artist instanceof Artist) {
            $wanted->artist = $artist->id;
        } else {
            $wanted->artist_mbid = $artistMbid;
        }

        $wanted->user         = $user?->getId();
        $wanted->artist_name  = ($artist instanceof Artist) ? (string) $artist->get_fullname() : $artistName;
        $wanted->name         = $group->title;
        $wanted->release_type = ($type !== '') ? $type : null;

        $date = (string) ($group->{'first-release-date'} ?? '');
        if ($date !== '') {
            $time         = strtotime($date);
            $wanted->year = (strlen($date) === 4) ? (int) $date : (($time !== false) ? (int) date('Y', $time) : null);
        }

        $wanted->accepted = 0;
        $wanted->link     = $this->configContainer->getWebPath('/client') . '/albums.php?action=show_missing&mbid=' . $group->id
            . (($artist instanceof Artist) ? '&artist=' . $wanted->artist : '&artist_mbid=' . $artistMbid);

        if (
            $user instanceof User
            && $wanted->mbid
            && ($wanted->artist || $wanted->artist_mbid)
            && $wanted->name
            && $wanted->year
        ) {
            $this->wantedManager->add($user, $wanted->mbid, $wanted->artist, $wanted->artist_mbid, $wanted->name, $wanted->year, $wanted->artist_name, $wanted->release_type);
        }

        return $wanted;
    }

    /**
     * @return list<Wanted>
     */
    private function stored(string $artistMbid): array
    {
        return ($artistMbid !== '') ? $this->wantedRepository->findByArtistMusicBrainzId($artistMbid) : [];
    }
}
