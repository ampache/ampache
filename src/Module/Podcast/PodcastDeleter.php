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
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Catalog\CountableTableEnum;
use Ampache\Module\System\Core;
use Ampache\Module\System\LegacyLogger;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\User;
use Ampache\Repository\PodcastEpisodeRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use Generator;
use Psr\Log\LoggerInterface;

/**
 * Provides functionality to delete podcasts and -episodes
 */
final readonly class PodcastDeleter implements PodcastDeleterInterface
{
    public function __construct(
        private PodcastRepositoryInterface $podcastRepository,
        private ModelFactoryInterface $modelFactory,
        private ConfigContainerInterface $config,
        private PodcastEpisodeRepositoryInterface $podcastEpisodeRepository,
        private LoggerInterface $logger,
    ) {}

    /**
     * Deletes a podcast including its episodes
     */
    public function delete(
        Podcast $podcast,
    ): void {
        $this->logger->notice(
            sprintf('Removing podcast %s', $podcast->getId()),
            [LegacyLogger::CONTEXT_TYPE => self::class]
        );

        $episodeIterable = function (Podcast $podcast): Generator {
            $episodes = $this->podcastEpisodeRepository->getEpisodes($podcast);

            foreach ($episodes as $episodeId) {
                yield $this->modelFactory->createPodcastEpisode($episodeId);
            }
        };

        $this->removeEpisodes($episodeIterable($podcast));

        $this->podcastRepository->delete($podcast);

        Catalog::count_table(CountableTableEnum::PODCAST);
        Catalog::count_table(CountableTableEnum::PODCAST_EPISODE);
        User::update_counts();
    }

    /**
     * Delete the provided podcast-episodes
     *
     * @param iterable<Podcast_Episode> $episodes
     */
    public function deleteEpisode(iterable $episodes): void
    {
        $this->removeEpisodes($episodes);

        Catalog::count_table(CountableTableEnum::PODCAST_EPISODE);
        User::update_counts();
    }

    /**
     * @param iterable<Podcast_Episode> $episodes
     */
    private function removeEpisodes(iterable $episodes): void
    {
        foreach ($episodes as $episode) {
            $this->logger->notice(
                sprintf('Removing podcast episode %s', $episode->getId()),
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            $filePath = (string) $episode->file;
            $deleted  = true;

            if ($this->config->get(ConfigurationKeyEnum::DELETE_FROM_DISK) && Core::is_readable($filePath)) {
                $deleted = unlink($filePath);
                if (!$deleted) {
                    $this->logger->critical(
                        sprintf('Cannot delete podcast episode file %s. Please check permissions.', $filePath),
                        [LegacyLogger::CONTEXT_TYPE => self::class]
                    );
                }
            }

            if ($deleted) {
                $this->podcastEpisodeRepository->deleteEpisode($episode);
            }
        }
    }
}
