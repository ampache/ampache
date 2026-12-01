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
 */

namespace Ampache\Module\Podcast;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Catalog\CatalogCounterInterface;
use Ampache\Module\Catalog\CountableTableEnum;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\PodcastEpisodeRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class PodcastDeleterTest extends TestCase
{
    private CatalogCounterInterface&MockObject $catalogCounter;
    private ConfigContainerInterface&MockObject $config;
    private LoggerInterface&MockObject $logger;
    private ModelFactoryInterface&MockObject $modelFactory;
    private PodcastEpisodeRepositoryInterface&MockObject $podcastEpisodeRepository;
    private PodcastRepositoryInterface&MockObject $podcastRepository;
    private PodcastDeleter $subject;
    private UserRepositoryInterface&MockObject $userRepository;

    public function testDeleteEpisodeDoesNotTouchDiskWhenFeatureDisabled(): void
    {
        $episode = $this->createMock(Podcast_Episode::class);

        $episode->method('getId')
            ->willReturn(42);
        $episode->file = '/some/path.mp3';

        $this->config->expects(static::once())
            ->method('get')
            ->with(ConfigurationKeyEnum::DELETE_FROM_DISK)
            ->willReturn(false);

        $this->podcastEpisodeRepository->expects(static::once())
            ->method('deleteEpisode')
            ->with($episode);

        $this->subject->deleteEpisode([$episode]);
    }

    public function testDeleteEpisodeRefreshesTheEpisodeAndUserCounts(): void
    {
        $episode = $this->createMock(Podcast_Episode::class);
        $episode->method('getId')->willReturn(42);
        $episode->file = null;

        $this->catalogCounter->expects(static::once())
            ->method('count')
            ->with(CountableTableEnum::PODCAST_EPISODE);
        $this->userRepository->expects(static::once())->method('getAllIds')->willReturn([]);

        $this->subject->deleteEpisode([$episode]);
    }

    public function testDeleteRefreshesBothCountsAndUserCountsOnce(): void
    {
        $podcast = $this->createMock(Podcast::class);
        $podcast->method('getId')->willReturn(21);

        $this->podcastEpisodeRepository->method('getEpisodes')->willReturn([]);

        $counted = [];
        $this->catalogCounter->expects(static::exactly(2))
            ->method('count')
            ->willReturnCallback(function (CountableTableEnum $table) use (&$counted): int {
                $counted[] = $table;

                return 0;
            });
        $this->userRepository->expects(static::once())->method('getAllIds')->willReturn([]);

        $this->subject->delete($podcast);

        static::assertEqualsCanonicalizing(
            [CountableTableEnum::PODCAST, CountableTableEnum::PODCAST_EPISODE],
            $counted
        );
    }

    public function testDeleteRemovesPodcastAndItsEpisodes(): void
    {
        $podcast   = $this->createMock(Podcast::class);
        $episode   = $this->createMock(Podcast_Episode::class);
        $episodeId = 42;

        $podcast->method('getId')
            ->willReturn(21);

        $this->podcastEpisodeRepository->expects(static::once())
            ->method('getEpisodes')
            ->with($podcast)
            ->willReturn([$episodeId]);

        $this->modelFactory->expects(static::once())
            ->method('createPodcastEpisode')
            ->with($episodeId)
            ->willReturn($episode);

        $episode->method('getId')
            ->willReturn($episodeId);
        $episode->file = null;

        $this->config->expects(static::once())
            ->method('get')
            ->with(ConfigurationKeyEnum::DELETE_FROM_DISK)
            ->willReturn(false);

        $this->podcastEpisodeRepository->expects(static::once())
            ->method('deleteEpisode')
            ->with($episode);

        $this->podcastRepository->expects(static::once())
            ->method('delete')
            ->with($podcast);

        $this->subject->delete($podcast);
    }

    protected function setUp(): void
    {
        $this->podcastRepository         = $this->createMock(PodcastRepositoryInterface::class);
        $this->modelFactory              = $this->createMock(ModelFactoryInterface::class);
        $this->config                    = $this->createMock(ConfigContainerInterface::class);
        $this->podcastEpisodeRepository  = $this->createMock(PodcastEpisodeRepositoryInterface::class);
        $this->logger                    = $this->createMock(LoggerInterface::class);

        // Catalog::count_table() reaches the counter through the `global $dic` bridge
        $this->catalogCounter = $this->createMock(CatalogCounterInterface::class);
        $this->userRepository = $this->createMock(UserRepositoryInterface::class);
        $catalogCounter       = $this->catalogCounter;
        $userRepository       = $this->userRepository;

        $globalDic = $this->createMock(ContainerInterface::class);
        $globalDic->method('get')->willReturnCallback(fn(string $id): object => match ($id) {
            CatalogCounterInterface::class => $catalogCounter,
            UserRepositoryInterface::class => $userRepository,
            default => $this->createMock(LoggerInterface::class),
        });
        $GLOBALS['dic'] = $globalDic;

        $this->subject = new PodcastDeleter(
            $this->podcastRepository,
            $this->modelFactory,
            $this->config,
            $this->podcastEpisodeRepository,
            $this->logger,
        );
    }
}
