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

use Ampache\Module\System\Plugin\Plugin;
use Ampache\Module\System\Plugin\PluginRetrieverInterface;
use Ampache\Module\System\Plugin\PluginTypeEnum;
use Ampache\Plugin\PluginProcessWantedInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Wanted;
use Ampache\Repository\UserflagRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use Ampache\Repository\WantedRepositoryInterface;
use Closure;
use Override;

final readonly class WantedScanner implements WantedScannerInterface
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private UserflagRepositoryInterface $userflagRepository,
        private ArtistRepositoryInterface $artistRepository,
        private MissingAlbumFinderInterface $missingAlbumFinder,
        private WantedRepositoryInterface $wantedRepository,
        private PluginRetrieverInterface $pluginRetriever,
        private WantedScanNotifierInterface $notifier,
    ) {}

    #[Override]
    public function scan(?User $only = null, ?Closure $onArtist = null): array
    {
        $summary = ['artists' => 0, 'added' => 0];
        $users   = ($only instanceof User)
            ? [$only]
            : array_filter(array_map($this->userRepository->findById(...), $this->userRepository->getAllIds()));

        foreach ($users as $user) {
            // the plugins that load for this user are the ones that take the accepted albums on
            $plugins   = iterator_to_array($this->pluginRetriever->retrieveByType(PluginTypeEnum::WANTED_LOOKUP, $user), false);
            $titles    = [];
            $artistIds = $this->userflagRepository->findLatestIds('artist', $user, 0, 0, 0, 0, true, 0);
            // a random order spreads a run that stops early across all the favorites
            shuffle($artistIds);
            foreach ($artistIds as $artistId) {
                $artist = $this->artistRepository->findById($artistId);
                if (!$artist instanceof Artist || $artist->mbid === null || $artist->mbid === '') {
                    continue;
                }

                ++$summary['artists'];
                if ($onArtist instanceof Closure) {
                    $onArtist((string) $artist->get_fullname());
                }

                $titles = array_merge($titles, $this->accept($user, $artist, $plugins));
            }

            $summary['added'] += count($titles);
            if ($titles !== []) {
                $this->notifier->scanned($user, $titles);
            }
        }

        return $summary;
    }

    /**
     * The lookup files what it finds under the user; each new album is accepted and handed to the plugins
     *
     * @param list<Plugin> $plugins
     * @return list<string>
     */
    private function accept(User $user, Artist $artist, array $plugins): array
    {
        $albums = $this->missingAlbumFinder->find($artist, '', false, $user);

        $titles = [];
        foreach ($albums as $album) {
            if ($album->id !== 0 || !$album->year) {
                continue;
            }

            $stored = $this->wantedRepository->findByMusicBrainzId((string) $album->mbid);
            if (!$stored instanceof Wanted || $stored->user !== $user->getId()) {
                continue;
            }

            $this->wantedRepository->accept((string) $album->mbid);
            $stored->accepted = Wanted::ACCEPTED;
            foreach ($plugins as $plugin) {
                if ($plugin->_plugin instanceof PluginProcessWantedInterface) {
                    $plugin->_plugin->process_wanted($stored);
                }
            }

            $titles[] = $artist->get_fullname() . ' - ' . $album->name;
        }

        return $titles;
    }
}
