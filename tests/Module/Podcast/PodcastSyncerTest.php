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
 */

namespace Ampache\Module\Podcast;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Podcast\PodcastEpisodeStateEnum;
use Ampache\Repository\Model\Catalog;
use Ampache\Repository\Model\Podcast;
use Ampache\Module\Util\WebFetcher\WebFetcherInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\PodcastEpisodeRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PodcastSyncerTest extends TestCase
{
    private PodcastRepositoryInterface&MockObject $podcastRepository;

    private ModelFactoryInterface&MockObject $modelFactory;

    private PodcastEpisodeDownloaderInterface&MockObject $podcastEpisodeDownloader;

    private PodcastDeleterInterface&MockObject $podcastDeleter;

    private PodcastEpisodeRepositoryInterface&MockObject $podcastEpisodeRepository;

    private ConfigContainerInterface&MockObject $configContainer;

    private MockObject $webFetcher;

    private PodcastSyncer $subject;

    protected function setUp(): void
    {
        $this->podcastRepository        = $this->createMock(PodcastRepositoryInterface::class);
        $this->modelFactory             = $this->createMock(ModelFactoryInterface::class);
        $this->podcastEpisodeDownloader = $this->createMock(PodcastEpisodeDownloaderInterface::class);
        $this->podcastDeleter           = $this->createMock(PodcastDeleterInterface::class);
        $this->podcastEpisodeRepository = $this->createMock(PodcastEpisodeRepositoryInterface::class);
        $this->configContainer          = $this->createMock(ConfigContainerInterface::class);

        $this->webFetcher = $this->createMock(WebFetcherInterface::class);

        $this->subject = new PodcastSyncer(
            $this->podcastRepository,
            $this->modelFactory,
            $this->podcastEpisodeDownloader,
            $this->podcastDeleter,
            $this->podcastEpisodeRepository,
            $this->configContainer,
            $this->webFetcher
        );
    }

    public function testSyncEpisodeFetches(): void
    {
        $episode = $this->createMock(Podcast_Episode::class);

        $this->podcastEpisodeDownloader->expects(static::once())
            ->method('fetch')
            ->with($episode);

        $this->subject->syncEpisode($episode);
    }

    /**
     * @return array<string, array{0: int|string|null, 1: int}>
     */
    public static function downloadLimitProvider(): array
    {
        // setting => episodes that should be fetched out of 5 pending
        return [
            'zero downloads all'        => [0, 5],
            'string zero downloads all' => ['0', 5],
            'unset downloads all'       => [null, 5],
            'three newest'              => [3, 3],
            'string three newest'       => ['3', 3],
            'one newest'                => [1, 1],
            'more than pending'         => [10, 5],
            'minus one downloads none'  => [-1, 0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('downloadLimitProvider')]
    public function testSyncForCatalogsHonoursDownloadLimit(int|string|null $setting, int $expected): void
    {
        $this->configContainer->method('get')->willReturn($setting);

        $catalog = $this->createMock(Catalog::class);
        $catalog->method('get_podcast_ids')->willReturn([1]);

        $podcast = $this->createMock(Podcast::class);
        $podcast->method('getFeedUrl')->willReturn(''); // sync() bails out without touching the DB
        $podcast->method('getEpisodeIds')
            ->with(PodcastEpisodeStateEnum::PENDING)
            ->willReturn([50, 40, 30, 20, 10]); // newest first

        $this->podcastRepository->method('findById')->willReturn($podcast);
        $this->modelFactory->method('createPodcastEpisode')->willReturnCallback(
            function (int $id): Podcast_Episode {
                $episode = $this->createMock(Podcast_Episode::class);
                $episode->method('getId')->willReturn($id);

                return $episode;
            }
        );

        $fetched = [];
        $this->podcastEpisodeDownloader->method('fetch')->willReturnCallback(
            function (Podcast_Episode $episode) use (&$fetched): bool {
                $fetched[] = $episode->getId();

                return true;
            }
        );

        static::assertSame(5, $this->subject->syncForCatalogs([$catalog]));
        static::assertSame(array_slice([50, 40, 30, 20, 10], 0, $expected), $fetched);
    }
}
