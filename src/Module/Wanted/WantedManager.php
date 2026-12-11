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

use Ampache\Config\AmpConfig;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Database\database_object;
use Ampache\Module\System\Dba;
use Ampache\Module\System\Plugin\PluginRetrieverInterface;
use Ampache\Module\System\Plugin\PluginTypeEnum;
use Ampache\Plugin\PluginProcessWantedInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Wanted;
use Ampache\Repository\WantedRepositoryInterface;

final readonly class WantedManager implements WantedManagerInterface
{
    public function __construct(
        private WantedRepositoryInterface $wantedRepository,
        private PluginRetrieverInterface $pluginRetriever,
    ) {}

    /**
     * Accept a wanted request.
     */
    public function accept(
        Wanted $wanted,
        User $user,
    ): void {
        if ($user->has_access(AccessLevelEnum::MANAGER)) {
            $sql = "UPDATE `wanted` SET `accepted` = '1' WHERE `mbid` = ?";
            Dba::write($sql, [$wanted->getMusicBrainzId()]);
            $wanted->accepted = 1;

            foreach ($this->pluginRetriever->retrieveByType(PluginTypeEnum::WANTED_LOOKUP, $user) as $plugin) {
                debug_event(self::class, 'Using Wanted Process plugin: ' . $plugin::class, 5);

                if ($plugin->_plugin instanceof PluginProcessWantedInterface) {
                    $plugin->_plugin->process_wanted($wanted);
                }
            }
        }
    }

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
    ): void {
        Dba::write(
            "INSERT INTO `wanted` (`user`, `artist`, `artist_mbid`, `artist_name`, `mbid`, `name`, `year`, `release_type`, `date`, `accepted`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$user->getId(), $artist, $artist_mbid, (($artistName ?? '') !== '' ? $artistName : null), $mbid, $name, $year, (($releaseType ?? '') !== '' ? $releaseType : null), time(), '0']
        );

        if (AmpConfig::get('wanted_auto_accept', false)) {
            $wanted_id = (int) Dba::insert_id();
            $wanted    = new Wanted($wanted_id);

            $this->accept($wanted, $user);

            database_object::remove_from_cache('wanted', $wanted_id);
        }
    }

    /**
     * Delete a wanted release by its release group mbid.
     */
    public function delete(
        string $releaseGroupMbid,
        ?User $user = null,
    ): void {
        if ($this->wantedRepository->getAcceptedCount() > 0) {
            $this->wantedRepository->deleteByMusicbrainzId($releaseGroupMbid, $user);
        }
    }

    /**
     * Mark a wanted release as skipped: it stays on the list but is no longer fetched.
     */
    public function ignore(
        Wanted $wanted,
        User $user,
    ): void {
        if ($user->has_access(AccessLevelEnum::MANAGER)) {
            $this->wantedRepository->ignore((string) $wanted->getMusicBrainzId());
            $wanted->accepted = Wanted::IGNORED;
        }
    }

    /**
     * Put a skipped wanted release back to pending.
     */
    public function restore(
        Wanted $wanted,
        User $user,
    ): void {
        if ($user->has_access(AccessLevelEnum::MANAGER)) {
            $this->wantedRepository->restore((string) $wanted->getMusicBrainzId());
            if ($wanted->accepted === Wanted::IGNORED) {
                $wanted->accepted = 0;
            }
        }
    }
}
