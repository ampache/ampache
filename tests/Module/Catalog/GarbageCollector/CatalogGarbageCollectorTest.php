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

namespace Ampache\Module\Catalog\GarbageCollector;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Art\ArtCleanupInterface;
use Ampache\Module\Catalog\CatalogCounterInterface;
use Ampache\Module\Catalog\CatalogMapTableEnum;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\Label\LabelGarbageCollectorInterface;
use Ampache\Module\Metadata\MetadataManagerInterface;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\BroadcastRepositoryInterface;
use Ampache\Repository\CatalogMapRepositoryInterface;
use Ampache\Repository\CollectionRepositoryInterface;
use Ampache\Repository\DeletedPodcastEpisodeRepositoryInterface;
use Ampache\Repository\FolderRepositoryInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\MoodRepositoryInterface;
use Ampache\Repository\PlaylistFolderRepositoryInterface;
use Ampache\Repository\PlaylistRepositoryInterface;
use Ampache\Repository\PodcastEpisodeRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use Ampache\Repository\RatingRepositoryInterface;
use Ampache\Repository\SearchRepositoryInterface;
use Ampache\Repository\ShoutRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;
use Ampache\Repository\TagRepositoryInterface;
use Ampache\Repository\UpdateInfoRepositoryInterface;
use Ampache\Repository\UserActivityRepositoryInterface;
use Ampache\Repository\UserflagRepositoryInterface;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use Ampache\Repository\VideoRepositoryInterface;
use Ampache\Repository\WantedRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class CatalogGarbageCollectorTest extends TestCase
{
    private AlbumRepositoryInterface&MockObject $albumRepository;
    private ArtCleanupInterface&MockObject $artCleanup;
    private ArtistRepositoryInterface&MockObject $artistRepository;
    private BookmarkRepositoryInterface&MockObject $bookmarkRepository;
    private BroadcastRepositoryInterface&MockObject $broadcastRepository;
    private CatalogCounterInterface&MockObject $catalogCounter;
    private CatalogMapRepositoryInterface&MockObject $catalogMapRepository;
    private CollectionRepositoryInterface&MockObject $collectionRepository;
    private ConfigContainerInterface&MockObject $configContainer;
    private DeletedPodcastEpisodeRepositoryInterface&MockObject $deletedPodcastEpisodeRepository;
    private ContainerInterface&MockObject $dic;
    private FolderRepositoryInterface&MockObject $folderRepository;
    private LabelGarbageCollectorInterface&MockObject $labelGarbageCollector;
    private LabelRepositoryInterface&MockObject $labelRepository;
    private MetadataManagerInterface&MockObject $metadataManager;
    private MoodRepositoryInterface&MockObject $moodRepository;
    private PlaylistFolderRepositoryInterface&MockObject $playlistFolderRepository;
    private PlaylistRepositoryInterface&MockObject $playlistRepository;
    private PodcastEpisodeRepositoryInterface&MockObject $podcastEpisodeRepository;
    private PodcastRepositoryInterface&MockObject $podcastRepository;
    private SearchRepositoryInterface&MockObject $searchRepository;
    private ShoutRepositoryInterface&MockObject $shoutRepository;
    private SongRepositoryInterface&MockObject $songRepository;
    private CatalogGarbageCollector $subject;
    private TagRepositoryInterface&MockObject $tagRepository;
    private UpdateInfoRepositoryInterface&MockObject $updateInfoRepository;
    private UserActivityRepositoryInterface&MockObject $userActivityRepository;
    private UserPlaylistRepositoryInterface&MockObject $userPlaylistRepository;
    private UserRepositoryInterface&MockObject $userRepository;
    private VideoRepositoryInterface&MockObject $videoRepository;
    private WantedRepositoryInterface&MockObject $wantedRepository;

    public function testCollectKeepsOnlyTheVersionRowsOfPluginsThatStillExist(): void
    {
        $this->updateInfoRepository->expects(static::once())
            ->method('removeUnknownPluginVersions')
            ->with(static::callback(
                static fn(array $names): bool => in_array('slskd', $names, true)
                    && in_array('Last.FM', $names, true)
                    && !in_array('soulseek', $names, true)
                    && array_is_list($names)
            ));

        $this->subject->collect();
    }

    public function testCollectPrunesDeletedHistoryWhenRetentionIsPositive(): void
    {
        $this->configContainer->method('getInt')
            ->with(ConfigurationKeyEnum::DELETED_HISTORY_DAYS)
            ->willReturn(30);

        $this->songRepository->expects(static::once())->method('pruneDeletedHistory')->with(30);
        $this->videoRepository->expects(static::once())->method('pruneDeletedHistory')->with(30);
        $this->deletedPodcastEpisodeRepository->expects(static::once())->method('pruneDeletedHistory')->with(30);

        $this->subject->collect();
    }

    public function testCollectRebuildsAndSweepsCatalogMapForEveryTable(): void
    {
        $cases    = CatalogMapTableEnum::cases();
        $rebuilt  = [];

        $this->catalogMapRepository->expects(static::exactly(count($cases)))
            ->method('rebuild')
            ->willReturnCallback(function (CatalogMapTableEnum $table) use (&$rebuilt): void {
                $rebuilt[] = $table;
            });

        $this->catalogMapRepository->expects(static::once())
            ->method('collectGarbage')
            ->with($cases);

        $this->subject->collect();

        self::assertSame($cases, $rebuilt);
    }

    public function testCollectRunsGarbageCollectionOnEveryInjectedRepository(): void
    {
        $this->albumRepository->expects(static::once())->method('collectGarbage');
        $this->bookmarkRepository->expects(static::once())->method('collectGarbage');
        $this->broadcastRepository->expects(static::once())->method('collectGarbage');
        $this->shoutRepository->expects(static::once())->method('collectGarbage');
        $this->collectionRepository->expects(static::once())->method('collectGarbage');
        $this->userPlaylistRepository->expects(static::once())->method('collectGarbage');
        $this->userActivityRepository->expects(static::once())->method('collectGarbage');
        $this->userRepository->expects(static::once())->method('collectGarbage');
        $this->metadataManager->expects(static::once())->method('collectGarbage');
        $this->podcastEpisodeRepository->expects(static::once())->method('collectGarbage');
        $this->wantedRepository->expects(static::once())->method('collectGarbage');
        $this->labelRepository->expects(static::once())->method('collectGarbage');
        $this->artCleanup->expects(static::once())->method('collectGarbage');
        $this->artistRepository->expects(static::once())->method('collectGarbage');
        $this->folderRepository->expects(static::once())->method('collectGarbage');
        $this->videoRepository->expects(static::once())->method('collectGarbage');
        $this->playlistRepository->expects(static::once())->method('collectGarbage');
        $this->playlistFolderRepository->expects(static::once())->method('collectGarbage');
        $this->searchRepository->expects(static::once())->method('collectGarbage');
        $this->labelGarbageCollector->expects(static::once())->method('collect');
        $this->moodRepository->expects(static::once())->method('collectGarbage');
        $this->tagRepository->expects(static::once())->method('collectGarbage');

        $this->subject->collect();
    }

    public function testCollectSkipsPruningDeletedHistoryWhenRetentionIsDisabled(): void
    {
        $this->configContainer->method('getInt')
            ->with(ConfigurationKeyEnum::DELETED_HISTORY_DAYS)
            ->willReturn(0);

        $this->songRepository->expects(static::never())->method('pruneDeletedHistory');
        $this->videoRepository->expects(static::never())->method('pruneDeletedHistory');
        $this->deletedPodcastEpisodeRepository->expects(static::never())->method('pruneDeletedHistory');

        $this->subject->collect();
    }

    /**
     * recount() is the cheap half of collect() an "add"/"clean" run can afford every time, even when
     * nothing changed — it must refresh the counts without touching any of collect()'s heavier sweeps.
     */
    public function testRecountRefreshesCountsWithoutTheRestOfCollect(): void
    {
        $this->configContainer->method('isFeatureEnabled')
            ->with(ConfigurationKeyEnum::CATALOG_DISABLE)
            ->willReturn(false);
        $this->userRepository->method('getAllIds')->willReturn([]);
        $this->catalogCounter->method('getStoredCounts')->willReturn([]);

        $this->songRepository->expects(static::once())->method('resetCountsWithoutHistory');
        $this->songRepository->expects(static::once())->method('updateAllCounts');
        $this->videoRepository->expects(static::once())->method('updateAllCounts');
        $this->podcastEpisodeRepository->expects(static::once())->method('updateAllCounts');
        $this->podcastRepository->expects(static::once())->method('updateAllCounts');
        $this->albumRepository->expects(static::once())->method('updateAllCounts');
        $this->albumRepository->expects(static::once())->method('updateAllSkipCounts');
        $this->artistRepository->expects(static::once())->method('updateAllCounts');
        $this->artistRepository->expects(static::once())->method('updateAllSkipCounts');
        $this->folderRepository->expects(static::once())->method('update_folder_counts');
        $this->catalogCounter->expects(static::once())->method('refreshServerCounts')->with(false);

        $this->albumRepository->expects(static::never())->method('collectGarbage');
        $this->playlistRepository->expects(static::never())->method('collectGarbage');
        $this->catalogMapRepository->expects(static::never())->method('rebuild');

        $this->subject->recount();
    }

    protected function setUp(): void
    {
        $this->albumRepository                 = $this->createMock(AlbumRepositoryInterface::class);
        $this->bookmarkRepository              = $this->createMock(BookmarkRepositoryInterface::class);
        $this->updateInfoRepository            = $this->createMock(UpdateInfoRepositoryInterface::class);
        $this->broadcastRepository             = $this->createMock(BroadcastRepositoryInterface::class);
        $this->shoutRepository                 = $this->createMock(ShoutRepositoryInterface::class);
        $this->collectionRepository            = $this->createMock(CollectionRepositoryInterface::class);
        $this->userPlaylistRepository          = $this->createMock(UserPlaylistRepositoryInterface::class);
        $this->userActivityRepository          = $this->createMock(UserActivityRepositoryInterface::class);
        $this->userRepository                  = $this->createMock(UserRepositoryInterface::class);
        $this->metadataManager                 = $this->createMock(MetadataManagerInterface::class);
        $this->podcastEpisodeRepository        = $this->createMock(PodcastEpisodeRepositoryInterface::class);
        $this->wantedRepository                = $this->createMock(WantedRepositoryInterface::class);
        $this->labelRepository                 = $this->createMock(LabelRepositoryInterface::class);
        $this->artCleanup                      = $this->createMock(ArtCleanupInterface::class);
        $this->artistRepository                = $this->createMock(ArtistRepositoryInterface::class);
        $this->folderRepository                = $this->createMock(FolderRepositoryInterface::class);
        $this->videoRepository                 = $this->createMock(VideoRepositoryInterface::class);
        $this->playlistRepository              = $this->createMock(PlaylistRepositoryInterface::class);
        $this->playlistFolderRepository        = $this->createMock(PlaylistFolderRepositoryInterface::class);
        $this->searchRepository                = $this->createMock(SearchRepositoryInterface::class);
        $this->labelGarbageCollector           = $this->createMock(LabelGarbageCollectorInterface::class);
        $this->songRepository                  = $this->createMock(SongRepositoryInterface::class);
        $this->podcastRepository               = $this->createMock(PodcastRepositoryInterface::class);
        $this->catalogCounter                  = $this->createMock(CatalogCounterInterface::class);
        $this->configContainer                 = $this->createMock(ConfigContainerInterface::class);
        $this->moodRepository                  = $this->createMock(MoodRepositoryInterface::class);
        $this->tagRepository                   = $this->createMock(TagRepositoryInterface::class);
        $this->dic                             = $this->createMock(ContainerInterface::class);
        $this->deletedPodcastEpisodeRepository = $this->createMock(DeletedPodcastEpisodeRepositoryInterface::class);
        $this->catalogMapRepository            = $this->createMock(CatalogMapRepositoryInterface::class);

        // debug_event() pulls the logger off the same container, so this cannot be a single-service stub
        $this->dic->method('get')->willReturnCallback(fn(string $id): object => match ($id) {
            MoodRepositoryInterface::class => $this->moodRepository,
            TagRepositoryInterface::class => $this->tagRepository,
            UserRepositoryInterface::class => $this->userRepository,
            RatingRepositoryInterface::class => $this->createMock(RatingRepositoryInterface::class),
            SongRepositoryInterface::class => $this->songRepository,
            UserflagRepositoryInterface::class => $this->createMock(UserflagRepositoryInterface::class),
            CatalogCounterInterface::class => $this->catalogCounter,
            DatabaseConnectionInterface::class => $this->createMock(DatabaseConnectionInterface::class),
            default => $this->createMock(LoggerInterface::class),
        });

        // `Tag` reaches its repository through the `global $dic` bridge; phpunit.xml sets backupGlobals
        // so the real container is restored after every test
        $GLOBALS['dic'] = $this->dic;

        $this->subject = new CatalogGarbageCollector(
            $this->albumRepository,
            $this->bookmarkRepository,
            $this->broadcastRepository,
            $this->shoutRepository,
            $this->userActivityRepository,
            $this->userRepository,
            $this->metadataManager,
            $this->podcastEpisodeRepository,
            $this->wantedRepository,
            $this->labelRepository,
            $this->artCleanup,
            $this->artistRepository,
            $this->folderRepository,
            $this->videoRepository,
            $this->playlistRepository,
            $this->playlistFolderRepository,
            $this->searchRepository,
            $this->labelGarbageCollector,
            $this->songRepository,
            $this->podcastRepository,
            $this->catalogCounter,
            $this->configContainer,
            $this->deletedPodcastEpisodeRepository,
            $this->catalogMapRepository,
            $this->collectionRepository,
            $this->userPlaylistRepository,
            $this->updateInfoRepository,
        );
    }
}
