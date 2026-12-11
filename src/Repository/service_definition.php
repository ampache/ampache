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

namespace Ampache\Repository;

use Ampache\Repository\Model\LibraryItemLoader;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactory;
use Ampache\Repository\Model\ModelFactoryInterface;

use function DI\autowire;

return [
    AccessRepositoryInterface::class => autowire(AccessRepository::class),
    AlbumRepositoryInterface::class => autowire(AlbumRepository::class),
    BroadcastRepositoryInterface::class => autowire(BroadcastRepository::class),
    PlaylistRepositoryInterface::class => autowire(PlaylistRepository::class),
    PlaylistFolderRepositoryInterface::class => autowire(PlaylistFolderRepository::class),
    SearchRepositoryInterface::class => autowire(SearchRepository::class),
    SongRepositoryInterface::class => autowire(SongRepository::class),
    LabelRepositoryInterface::class => autowire(LabelRepository::class),
    ArtistRepositoryInterface::class => autowire(ArtistRepository::class),
    LicenseRepositoryInterface::class => autowire(LicenseRepository::class),
    LiveStreamRepositoryInterface::class => autowire(LiveStreamRepository::class),
    ShoutRepositoryInterface::class => autowire(ShoutRepository::class),
    CollectionRepositoryInterface::class => autowire(CollectionRepository::class),
    CatalogFilterRepositoryInterface::class => autowire(CatalogFilterRepository::class),
    CatalogRepositoryInterface::class => autowire(CatalogRepository::class),
    ApiChildRepositoryInterface::class => autowire(ApiChildRepository::class),
    ObjectNameRepositoryInterface::class => autowire(ObjectNameRepository::class),
    CatalogMapRepositoryInterface::class => autowire(CatalogMapRepository::class),
    FolderRepositoryInterface::class => autowire(FolderRepository::class),
    UserRepositoryInterface::class => autowire(UserRepository::class),
    UserActivityRepositoryInterface::class => autowire(UserActivityRepository::class),
    RatingRepositoryInterface::class => autowire(RatingRepository::class),
    UserflagRepositoryInterface::class => autowire(UserflagRepository::class),
    SongPreviewRepositoryInterface::class => autowire(SongPreviewRepository::class),
    TmpPlaylistRepositoryInterface::class => autowire(TmpPlaylistRepository::class),
    UserPlaylistRepositoryInterface::class => autowire(UserPlaylistRepository::class),
    DemocraticRepositoryInterface::class => autowire(DemocraticRepository::class),
    TmpBrowseRepositoryInterface::class => autowire(TmpBrowseRepository::class),
    MusicBrainzCacheRepositoryInterface::class => autowire(MusicBrainzCacheRepository::class),
    WantedDownloadRepositoryInterface::class => autowire(WantedDownloadRepository::class),
    WantedRepositoryInterface::class => autowire(WantedRepository::class),
    IpHistoryRepositoryInterface::class => autowire(IpHistoryRepository::class),
    UserFollowerRepositoryInterface::class => autowire(UserFollowerRepository::class),
    BookmarkRepositoryInterface::class => autowire(BookmarkRepository::class),
    PrivateMessageRepositoryInterface::class => autowire(PrivateMessageRepository::class),
    VideoRepositoryInterface::class => autowire(VideoRepository::class),
    ModelFactoryInterface::class => autowire(ModelFactory::class),
    PreferenceRepositoryInterface::class => autowire(PreferenceRepository::class),
    PodcastRepositoryInterface::class => autowire(PodcastRepository::class),
    UpdateInfoRepositoryInterface::class => autowire(UpdateInfoRepository::class),
    MetadataRepositoryInterface::class => autowire(MetadataRepository::class),
    MetadataFieldRepositoryInterface::class => autowire(MetadataFieldRepository::class),
    ShareRepositoryInterface::class => autowire(ShareRepository::class),
    DeletedPodcastEpisodeRepositoryInterface::class => autowire(DeletedPodcastEpisodeRepository::class),
    PodcastEpisodeRepositoryInterface::class => autowire(PodcastEpisodeRepository::class),
    ImageRepositoryInterface::class => autowire(ImageRepository::class),
    AlbumDiskRepositoryInterface::class => autowire(AlbumDiskRepository::class),
    MoodRepositoryInterface::class => autowire(MoodRepository::class),
    TagRepositoryInterface::class => autowire(TagRepository::class),
    LibraryItemLoaderInterface::class => autowire(LibraryItemLoader::class),
    QuickConnectRepositoryInterface::class => autowire(QuickConnectRepository::class),
    StreamControlIpActivityRepositoryInterface::class => autowire(StreamControlIpActivityRepository::class),
];
