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

namespace Ampache\Module\Podcast;

use Ampache\Module\Catalog\Catalog;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\Podcast_Episode;
use DateTimeInterface;
use SimpleXMLElement;

interface PodcastSyncerInterface
{
    /**
     * Add podcast episodes
     */
    public function addEpisodes(
        Podcast $podcast,
        SimpleXMLElement $episodes,
        ?DateTimeInterface $lastSync = null,
        bool $gather = false,
    ): void;

    /**
     * Update the feed and sync all new episodes
     */
    public function sync(Podcast $podcast, bool $gather = false): bool;

    /**
     * Syncs a single episode
     *
     * @return bool true when the episode file is available locally
     */
    public function syncEpisode(Podcast_Episode $episode): bool;

    /**
     * Sync all podcast-items within the given catalogs
     *
     * @param iterable<Catalog> $catalogs
     * @return int Amount of new episodes
     */
    public function syncForCatalogs(
        iterable $catalogs,
    ): int;

    /**
     * Downloads every pending episode of the podcast, ignoring the new-download limit
     *
     * @return int Amount of episodes downloaded
     */
    public function syncPending(Podcast $podcast): int;
}
