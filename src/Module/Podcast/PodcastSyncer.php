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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\System\Dba;
use Ampache\Module\Util\WebFetcher\Exception\FetchFailedException;
use Ampache\Module\Util\WebFetcher\WebFetcherInterface;
use Ampache\Repository\Model\Catalog;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\User;
use Ampache\Repository\PodcastEpisodeRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use DateTime;
use DateTimeInterface;
use SimpleXMLElement;

/**
 * Provides functions for podcast-syncing
 */
final readonly class PodcastSyncer implements PodcastSyncerInterface
{
    public function __construct(
        private PodcastRepositoryInterface $podcastRepository,
        private ModelFactoryInterface $modelFactory,
        private PodcastEpisodeDownloaderInterface $podcastEpisodeDownloader,
        private PodcastDeleterInterface $podcastDeleter,
        private PodcastEpisodeRepositoryInterface $podcastEpisodeRepository,
        private ConfigContainerInterface $configContainer,
        private WebFetcherInterface $webFetcher
    ) {
    }

    /**
     * Update the feed and sync all new episodes
     */
    public function sync(
        Podcast $podcast,
        bool $gather = false
    ): bool {
        $feed = $podcast->getFeedUrl();
        if ($feed === '') {
            return false;
        }

        debug_event(self::class, 'Syncing feed ' . $feed . ' ...', 4);

        try {
            $xmlstr = $this->webFetcher->fetch($feed);
        } catch (FetchFailedException $error) {
            debug_event(self::class, 'Cannot access feed ' . $feed . ': ' . $error->getMessage(), 1);

            return false;
        }
        $xml = simplexml_load_string($xmlstr);
        if ($xml === false) {
            // I've seems some &'s in feeds that screw up
            $xml = simplexml_load_string(str_replace('&', '&amp;', $xmlstr));
        }
        if ($xml === false) {
            debug_event(self::class, 'Cannot read feed ' . $feed, 1);

            return false;
        }

        $this->addEpisodes($podcast, $xml->channel->item, $podcast->getLastSyncDate(), $gather);

        // a full sync touches every user's cached totals, not just the server-wide ones addEpisodes() refreshed
        User::update_counts();

        return true;
    }

    /**
     * Syncs a single episode
     */
    public function syncEpisode(Podcast_Episode $episode): void
    {
        $this->podcastEpisodeDownloader->fetch($episode);
    }

    /**
     * Sync all podcast-items within the given catalogs
     *
     * @param iterable<Catalog> $catalogs
     *
     * @return int Amount of new episodes
     */
    public function syncForCatalogs(
        iterable $catalogs
    ): int {
        $newEpisodeCount = 0;
        $downloadLimit   = (int)$this->configContainer->get(ConfigurationKeyEnum::PODCAST_NEW_DOWNLOAD);

        foreach ($catalogs as $catalog) {
            $podcastIds = $catalog->get_podcast_ids();

            foreach ($podcastIds as $podcastId) {
                $podcast = $this->podcastRepository->findById($podcastId);
                if ($podcast === null) {
                    continue;
                }

                $this->sync($podcast);

                $episodes        = $podcast->getEpisodeIds(PodcastEpisodeStateEnum::PENDING);
                $newEpisodeCount = $newEpisodeCount + count($episodes);

                // -1 means no downloads
                if ($downloadLimit < 0) {
                    continue;
                }

                $downloadCount = 0;
                foreach ($episodes as $episodeId) {
                    if ($downloadLimit === 0 || $downloadCount < $downloadLimit) {
                        $this->podcastEpisodeDownloader->fetch(
                            $this->modelFactory->createPodcastEpisode($episodeId)
                        );
                    }

                    $downloadCount++;
                }
            }
        }

        return $newEpisodeCount;
    }

    /**
     * Add podcast episodes
     */
    public function addEpisodes(
        Podcast $podcast,
        SimpleXMLElement $episodes,
        ?DateTimeInterface $lastSync = null,
        bool $gather = false
    ): void {
        foreach ($episodes as $episode) {
            if ($episode) {
                $this->add_episode($podcast, $episode, $lastSync);
            }
        }

        // the server-wide podcast_episode total needs the same refresh the per-podcast count gets below
        Catalog::count_table('podcast_episode');

        $change   = 0;
        $syncDate = new DateTime();

        $downloadLimit = (int)$this->configContainer->get(ConfigurationKeyEnum::PODCAST_NEW_DOWNLOAD);
        // -1 means no downloads
        if ($downloadLimit < 0) {
            $downloadLimit = false;
        }
        // 0 means no limit
        if ($downloadLimit === 0) {
            $downloadLimit = null;
        }

        // Select episodes to download
        $downloadEpisodes = ($downloadLimit === false)
            ? []
            : $this->podcastEpisodeRepository->getEpisodesEligibleForDownload($podcast, $downloadLimit);

        /** @var Podcast_Episode $episode */
        foreach ($downloadEpisodes as $episode) {
            $episode->change_state(PodcastEpisodeStateEnum::PENDING);
            if ($gather) {
                if ($this->podcastEpisodeDownloader->fetch($episode)) {
                    $change++;
                } else {
                    debug_event(self::class, 'Failed to download episode ' . $episode->getId() . ' of podcast ' . $podcast->getId(), 2);
                }
            }
        }

        if ($change > 0) {
            // cleanup old episodes (if available)
            $this->podcastDeleter->deleteEpisode(
                $this->podcastEpisodeRepository->getEpisodesEligibleForDeletion($podcast)
            );

            Catalog::update_mapping('podcast');
            Catalog::update_mapping('podcast_episode');
        }

        // the rows are inserted whether or not anything downloaded, so the count is refreshed either way
        $podcast->setEpisodeCount(
            $this->podcastEpisodeRepository->getEpisodeCount($podcast)
        );
        $podcast->setLastSyncDate($syncDate);
        $podcast->save();
    }

    /**
     * Adds the provided xml element as new podcast-episode
     */
    private function add_episode(
        Podcast $podcast,
        SimpleXMLElement $episode,
        ?DateTimeInterface $lastSync
    ): void {
        $title       = html_entity_decode((string)$episode->title);
        $website     = (string)$episode->link;
        $guid        = (string)$episode->guid;
        $description = html_entity_decode(Dba::check_length((string)$episode->description, 4096));
        $author      = html_entity_decode(Dba::check_length((string)$episode->author, 64));
        $category    = html_entity_decode((string)$episode->category);
        $source      = '';
        if ($episode->enclosure) {
            $source = (string)$episode->enclosure['url'];
        }
        $itunes   = $episode->children('itunes', true);
        $duration = (string) $itunes->duration;
        // time is missing hour e.g. "15:23"
        if (preg_grep("/^[0-9][0-9]\:[0-9][0-9]$/", [$duration])) {
            $duration = '00:' . $duration;
        }
        // process a time string "03:23:01"
        $ptime = (preg_grep("/[0-9]?[0-9]\:[0-9][0-9]\:[0-9][0-9]/", [$duration]))
            ? date_parse((string)$duration)
            : $duration;
        // process "HH:MM:SS" time OR fall back to a seconds duration string e.g "24325"
        $time = (is_array($ptime))
            ? (int) $ptime['hour'] * 3600 + (int) $ptime['minute'] * 60 + (int) $ptime['second']
            : (int) $ptime;

        $pubdate    = 0;
        $pubdatestr = (string)$episode->pubDate;
        if ($pubdatestr) {
            $pubdate = strtotime($pubdatestr);
        }
        if ($pubdate < 1) {
            debug_event(self::class, 'Invalid episode publication date, skipped', 3);

            return;
        }
        if (empty($source)) {
            debug_event(self::class, 'Episode source URL not found, skipped', 3);

            return;
        }
        // don't keep adding the same episodes
        if (self::get_id_from_guid($guid) > 0) {
            debug_event(self::class, 'Episode guid already exists, skipped', 3);

            return;
        }
        // don't keep adding urls
        if (self::get_id_from_source($source) > 0) {
            debug_event(self::class, 'Episode source URL already exists, skipped', 3);

            return;
        }
        // podcast urls can change over time so check these
        if (self::get_id_from_title($podcast->getId(), $title, $time) > 0) {
            debug_event(self::class, 'Episode title already exists, skipped', 3);

            return;
        }
        // podcast pubdate can be used to skip duplicate/fixed episodes when you already have them
        if (self::get_id_from_pubdate($podcast->getId(), $pubdate) > 0) {
            debug_event(self::class, 'Episode with the same publication date already exists, skipped', 3);

            return;
        }

        // by default you want to download all the episodes
        $state = PodcastEpisodeStateEnum::PENDING;
        // if you're syncing an old podcast, check the pubdate and skip it if published to the feed before your last sync
        if ($lastSync !== null && $pubdate < $lastSync->getTimestamp()) {
            $state = PodcastEpisodeStateEnum::SKIPPED;
        }

        debug_event(self::class, 'Adding new episode to podcast ' . $podcast->getId() . '... ' . $pubdate, 4);
        $sql = "INSERT INTO `podcast_episode` (`title`, `guid`, `podcast`, `state`, `source`, `website`, `description`, `author`, `category`, `time`, `pubdate`, `addition_time`, `catalog`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        Dba::write($sql, [
            $title,
            $guid,
            $podcast->getId(),
            $state->value,
            $source,
            $website,
            $description,
            $author,
            $category,
            $time,
            $pubdate,
            time(),
            $podcast->getCatalogId(),
        ]);
    }

    /**
     * get_id_from_source
     *
     * Get episode id from the source url.
     */
    private static function get_id_from_source(string $url): int
    {
        $sql        = "SELECT `id` FROM `podcast_episode` WHERE `source` = ?";
        $db_results = Dba::read($sql, [$url]);

        if ($results = Dba::fetch_assoc($db_results)) {
            return (int)$results['id'];
        }

        return 0;
    }

    /**
     * get_id_from_guid
     *
     * Get episode id from the guid.
     */
    private static function get_id_from_guid(string $url): int
    {
        $sql        = "SELECT `id` FROM `podcast_episode` WHERE `guid` = ?";
        $db_results = Dba::read($sql, [$url]);

        if ($results = Dba::fetch_assoc($db_results)) {
            return (int)$results['id'];
        }

        return 0;
    }

    /**
     * get_id_from_title
     *
     * Get episode id from the source url.
     */
    private static function get_id_from_title(int $podcast_id, string $title, int $time): int
    {
        $sql        = "SELECT `id` FROM `podcast_episode` WHERE `podcast` = ? AND `title` = ? AND `time` = ?";
        $db_results = Dba::read($sql, [$podcast_id, $title, $time]);

        if ($results = Dba::fetch_assoc($db_results)) {
            return (int)$results['id'];
        }

        return 0;
    }

    /**
     * get_id_from_pubdate
     *
     * Get episode id from the source url.
     */
    private static function get_id_from_pubdate(int $podcast_id, int $pubdate): int
    {
        $sql        = "SELECT `id` FROM `podcast_episode` WHERE `podcast` = ? AND `pubdate` = ?";
        $db_results = Dba::read($sql, [$podcast_id, $pubdate]);

        if ($results = Dba::fetch_assoc($db_results)) {
            return (int)$results['id'];
        }

        return 0;
    }
}
