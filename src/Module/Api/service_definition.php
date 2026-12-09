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

namespace Ampache\Module\Api;

use Ampache\Module\Api\Jellyfin\JellyfinApiApplication;
use Ampache\Module\Api\Jellyfin\JellyfinItemMapper;
use Ampache\Module\Api\Jellyfin\JellyfinRequestAuthenticator;
use Ampache\Module\Api\Jellyfin\JellyfinRequestAuthenticatorInterface;
use Ampache\Module\Api\Jellyfin\JellyfinServerId;
use Ampache\Module\Api\Jellyfin\JellyfinSessionMinter;
use Ampache\Module\Api\Jellyfin\Method\Artist\ArtistsMethod;
use Ampache\Module\Api\Jellyfin\Method\Auth\AuthenticateByNameMethod;
use Ampache\Module\Api\Jellyfin\Method\Auth\AuthenticateWithQuickConnectMethod;
use Ampache\Module\Api\Jellyfin\Method\Auth\QuickConnectAuthorizeMethod;
use Ampache\Module\Api\Jellyfin\Method\Auth\QuickConnectConnectMethod;
use Ampache\Module\Api\Jellyfin\Method\Auth\QuickConnectEnabledMethod;
use Ampache\Module\Api\Jellyfin\Method\Auth\QuickConnectInitiateMethod;
use Ampache\Module\Api\Jellyfin\Method\Genre\MusicGenresMethod;
use Ampache\Module\Api\Jellyfin\Method\Image\ImageMethod;
use Ampache\Module\Api\Jellyfin\Method\Items\InstantMixMethod;
use Ampache\Module\Api\Jellyfin\Method\Items\ItemDeleteMethod;
use Ampache\Module\Api\Jellyfin\Method\Items\ItemMethod;
use Ampache\Module\Api\Jellyfin\Method\Items\ItemRefreshMethod;
use Ampache\Module\Api\Jellyfin\Method\Items\ItemsMethod;
use Ampache\Module\Api\Jellyfin\Method\Library\LibraryRefreshMethod;
use Ampache\Module\Api\Jellyfin\Method\Library\VirtualFoldersMethod;
use Ampache\Module\Api\Jellyfin\Method\Playback\AudioStreamMethod;
use Ampache\Module\Api\Jellyfin\Method\Playback\PlaybackInfoMethod;
use Ampache\Module\Api\Jellyfin\Method\Playlist\CreatePlaylistMethod;
use Ampache\Module\Api\Jellyfin\Method\Playlist\PlaylistItemMoveMethod;
use Ampache\Module\Api\Jellyfin\Method\Playlist\PlaylistItemsMethod;
use Ampache\Module\Api\Jellyfin\Method\Playlist\PlaylistMethod;
use Ampache\Module\Api\Jellyfin\Method\Session\LogoutMethod;
use Ampache\Module\Api\Jellyfin\Method\Session\PlayingMethod;
use Ampache\Module\Api\Jellyfin\Method\Session\PlayingPingMethod;
use Ampache\Module\Api\Jellyfin\Method\Session\PlayingProgressMethod;
use Ampache\Module\Api\Jellyfin\Method\Session\PlayingStoppedMethod;
use Ampache\Module\Api\Jellyfin\Method\Session\SessionCapabilitiesMethod;
use Ampache\Module\Api\Jellyfin\Method\Similar\SimilarMethod;
use Ampache\Module\Api\Jellyfin\Method\Song\LyricsMethod;
use Ampache\Module\Api\Jellyfin\Method\System\SystemInfoMethod;
use Ampache\Module\Api\Jellyfin\Method\System\SystemInfoPublicMethod;
use Ampache\Module\Api\Jellyfin\Method\System\SystemPingMethod;
use Ampache\Module\Api\Jellyfin\Method\User\UserMethod;
use Ampache\Module\Api\Jellyfin\Method\UserData\FavoriteMethod;
use Ampache\Module\Api\Jellyfin\Method\UserData\PlayedMethod;
use Ampache\Module\Api\Jellyfin\Method\UserData\RatingMethod;
use Ampache\Module\Api\Jellyfin\Method\UserView\UserViewsMethod;
use Ampache\Module\Api\Jellyfin\Method\Web\WebRedirectMethod;
use Ampache\Module\Api\Jellyfin\QuickConnect\QuickConnectResultMapper;
use Ampache\Module\Api\Method\ApiSessionMinter;
use Ampache\Module\Api\OpenSubsonic\Handler\BookmarkHandler as OpenSubsonicBookmarkHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\BookmarkHandlerInterface as OpenSubsonicBookmarkHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\BrowsingHandler as OpenSubsonicBrowsingHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\BrowsingHandlerInterface as OpenSubsonicBrowsingHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\ChatHandler as OpenSubsonicChatHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\ChatHandlerInterface as OpenSubsonicChatHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\InternetRadioHandler as OpenSubsonicInternetRadioHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\InternetRadioHandlerInterface as OpenSubsonicInternetRadioHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\PlaybackStateHandler as OpenSubsonicPlaybackStateHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\PlaybackStateHandlerInterface as OpenSubsonicPlaybackStateHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\PlaylistHandler as OpenSubsonicPlaylistHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\PlaylistHandlerInterface as OpenSubsonicPlaylistHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\PodcastHandler as OpenSubsonicPodcastHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\PodcastHandlerInterface as OpenSubsonicPodcastHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\RatingHandler as OpenSubsonicRatingHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\RatingHandlerInterface as OpenSubsonicRatingHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\SearchHandler as OpenSubsonicSearchHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\SearchHandlerInterface as OpenSubsonicSearchHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\ShareHandler as OpenSubsonicShareHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\ShareHandlerInterface as OpenSubsonicShareHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\StreamingHandler as OpenSubsonicStreamingHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\StreamingHandlerInterface as OpenSubsonicStreamingHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\SystemHandler as OpenSubsonicSystemHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\SystemHandlerInterface as OpenSubsonicSystemHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\UserHandler as OpenSubsonicUserHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\UserHandlerInterface as OpenSubsonicUserHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\MusicFolderResolver as OpenSubsonicMusicFolderResolver;
use Ampache\Module\Api\OpenSubsonic\MusicFolderResolverInterface as OpenSubsonicMusicFolderResolverInterface;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandler;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\SonicAnalysisPluginResolver;
use Ampache\Module\Api\OpenSubsonic\SonicAnalysisPluginResolverInterface;
use Ampache\Module\Api\Output\ApiOutputFactory;
use Ampache\Module\Api\Output\ApiOutputFactoryInterface;
use Ampache\Module\Api\Subsonic\Handler\BookmarkHandler as SubsonicBookmarkHandler;
use Ampache\Module\Api\Subsonic\Handler\BookmarkHandlerInterface as SubsonicBookmarkHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\BrowsingHandler as SubsonicBrowsingHandler;
use Ampache\Module\Api\Subsonic\Handler\BrowsingHandlerInterface as SubsonicBrowsingHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\ChatHandler as SubsonicChatHandler;
use Ampache\Module\Api\Subsonic\Handler\ChatHandlerInterface as SubsonicChatHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\InternetRadioHandler as SubsonicInternetRadioHandler;
use Ampache\Module\Api\Subsonic\Handler\InternetRadioHandlerInterface as SubsonicInternetRadioHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\PlaybackStateHandler as SubsonicPlaybackStateHandler;
use Ampache\Module\Api\Subsonic\Handler\PlaybackStateHandlerInterface as SubsonicPlaybackStateHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\PlaylistHandler as SubsonicPlaylistHandler;
use Ampache\Module\Api\Subsonic\Handler\PlaylistHandlerInterface as SubsonicPlaylistHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\PodcastHandler as SubsonicPodcastHandler;
use Ampache\Module\Api\Subsonic\Handler\PodcastHandlerInterface as SubsonicPodcastHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\RatingHandler as SubsonicRatingHandler;
use Ampache\Module\Api\Subsonic\Handler\RatingHandlerInterface as SubsonicRatingHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\SearchHandler as SubsonicSearchHandler;
use Ampache\Module\Api\Subsonic\Handler\SearchHandlerInterface as SubsonicSearchHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\ShareHandler as SubsonicShareHandler;
use Ampache\Module\Api\Subsonic\Handler\ShareHandlerInterface as SubsonicShareHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\StreamingHandler as SubsonicStreamingHandler;
use Ampache\Module\Api\Subsonic\Handler\StreamingHandlerInterface as SubsonicStreamingHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\SystemHandler as SubsonicSystemHandler;
use Ampache\Module\Api\Subsonic\Handler\SystemHandlerInterface as SubsonicSystemHandlerInterface;
use Ampache\Module\Api\Subsonic\Handler\UserHandler as SubsonicUserHandler;
use Ampache\Module\Api\Subsonic\Handler\UserHandlerInterface as SubsonicUserHandlerInterface;
use Ampache\Module\Api\Subsonic\MusicFolderResolver as SubsonicMusicFolderResolver;
use Ampache\Module\Api\Subsonic\MusicFolderResolverInterface as SubsonicMusicFolderResolverInterface;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;

use function DI\autowire;

return [
    XmlApiApplication::class => autowire(),
    XmlRestApiApplication::class => autowire(),
    JsonApiApplication::class => autowire(),
    JsonRestApiApplication::class => autowire(),
    SubsonicApiApplication::class => autowire(),
    Subsonic_Api::class => autowire(),
    OpenSubsonic_Api::class => autowire(),
    SubsonicResponseHandlerInterface::class => autowire(SubsonicResponseHandler::class),
    OpenSubsonicResponseHandlerInterface::class => autowire(OpenSubsonicResponseHandler::class),
    SubsonicChatHandlerInterface::class => autowire(SubsonicChatHandler::class),
    OpenSubsonicChatHandlerInterface::class => autowire(OpenSubsonicChatHandler::class),
    SubsonicBookmarkHandlerInterface::class => autowire(SubsonicBookmarkHandler::class),
    OpenSubsonicBookmarkHandlerInterface::class => autowire(OpenSubsonicBookmarkHandler::class),
    SubsonicInternetRadioHandlerInterface::class => autowire(SubsonicInternetRadioHandler::class),
    OpenSubsonicInternetRadioHandlerInterface::class => autowire(OpenSubsonicInternetRadioHandler::class),
    SonicAnalysisPluginResolverInterface::class => autowire(SonicAnalysisPluginResolver::class),
    SubsonicSystemHandlerInterface::class => autowire(SubsonicSystemHandler::class),
    OpenSubsonicSystemHandlerInterface::class => autowire(OpenSubsonicSystemHandler::class),
    SubsonicShareHandlerInterface::class => autowire(SubsonicShareHandler::class),
    OpenSubsonicShareHandlerInterface::class => autowire(OpenSubsonicShareHandler::class),
    SubsonicMusicFolderResolverInterface::class => autowire(SubsonicMusicFolderResolver::class),
    OpenSubsonicMusicFolderResolverInterface::class => autowire(OpenSubsonicMusicFolderResolver::class),
    SubsonicRatingHandlerInterface::class => autowire(SubsonicRatingHandler::class),
    OpenSubsonicRatingHandlerInterface::class => autowire(OpenSubsonicRatingHandler::class),
    SubsonicUserHandlerInterface::class => autowire(SubsonicUserHandler::class),
    OpenSubsonicUserHandlerInterface::class => autowire(OpenSubsonicUserHandler::class),
    SubsonicPodcastHandlerInterface::class => autowire(SubsonicPodcastHandler::class),
    OpenSubsonicPodcastHandlerInterface::class => autowire(OpenSubsonicPodcastHandler::class),
    SubsonicPlaylistHandlerInterface::class => autowire(SubsonicPlaylistHandler::class),
    OpenSubsonicPlaylistHandlerInterface::class => autowire(OpenSubsonicPlaylistHandler::class),
    SubsonicSearchHandlerInterface::class => autowire(SubsonicSearchHandler::class),
    OpenSubsonicSearchHandlerInterface::class => autowire(OpenSubsonicSearchHandler::class),
    SubsonicStreamingHandlerInterface::class => autowire(SubsonicStreamingHandler::class),
    OpenSubsonicStreamingHandlerInterface::class => autowire(OpenSubsonicStreamingHandler::class),
    SubsonicPlaybackStateHandlerInterface::class => autowire(SubsonicPlaybackStateHandler::class),
    OpenSubsonicPlaybackStateHandlerInterface::class => autowire(OpenSubsonicPlaybackStateHandler::class),
    SubsonicBrowsingHandlerInterface::class => autowire(SubsonicBrowsingHandler::class),
    OpenSubsonicBrowsingHandlerInterface::class => autowire(OpenSubsonicBrowsingHandler::class),
    Subsonic_Xml_Data::class => autowire(),
    Subsonic_Json_Data::class => autowire(),
    OpenSubsonic_Xml_Data::class => autowire(),
    OpenSubsonic_Json_Data::class => autowire(),
    OpenSubsonic_Fields::class => autowire(),
    DaapApiApplication::class => autowire(),
    SseApiApplication::class => autowire(),
    JellyfinApiApplication::class => autowire(),
    JellyfinServerId::class => autowire(),
    JellyfinRequestAuthenticatorInterface::class => autowire(JellyfinRequestAuthenticator::class),
    SystemPingMethod::class => autowire(),
    SystemInfoPublicMethod::class => autowire(),
    SystemInfoMethod::class => autowire(),
    AuthenticateByNameMethod::class => autowire(),
    ApiSessionMinter::class => autowire(),
    JellyfinSessionMinter::class => autowire(),
    QuickConnectEnabledMethod::class => autowire(),
    QuickConnectInitiateMethod::class => autowire(),
    QuickConnectConnectMethod::class => autowire(),
    QuickConnectAuthorizeMethod::class => autowire(),
    AuthenticateWithQuickConnectMethod::class => autowire(),
    QuickConnectResultMapper::class => autowire(),
    UserViewsMethod::class => autowire(),
    WebRedirectMethod::class => autowire(),
    JellyfinItemMapper::class => autowire(),
    ItemsMethod::class => autowire(),
    ItemMethod::class => autowire(),
    ItemDeleteMethod::class => autowire(),
    ItemRefreshMethod::class => autowire(),
    InstantMixMethod::class => autowire(),
    ImageMethod::class => autowire(),
    PlaybackInfoMethod::class => autowire(),
    AudioStreamMethod::class => autowire(),
    UserMethod::class => autowire(),
    SessionCapabilitiesMethod::class => autowire(),
    LogoutMethod::class => autowire(),
    PlayingMethod::class => autowire(),
    PlayingPingMethod::class => autowire(),
    PlayingProgressMethod::class => autowire(),
    PlayingStoppedMethod::class => autowire(),
    MusicGenresMethod::class => autowire(),
    FavoriteMethod::class => autowire(),
    PlayedMethod::class => autowire(),
    RatingMethod::class => autowire(),
    CreatePlaylistMethod::class => autowire(),
    PlaylistMethod::class => autowire(),
    PlaylistItemsMethod::class => autowire(),
    PlaylistItemMoveMethod::class => autowire(),
    ArtistsMethod::class => autowire(),
    VirtualFoldersMethod::class => autowire(),
    LibraryRefreshMethod::class => autowire(),
    LyricsMethod::class => autowire(),
    SimilarMethod::class => autowire(),
    ApiOutputFactoryInterface::class => autowire(ApiOutputFactory::class),
    Json5_Data::class => autowire(),
    Json6_Data::class => autowire(),
    Json8_Data::class => autowire(),
    Xml3_Data::class => autowire(),
    Xml4_Data::class => autowire(),
    Json4_Data::class => autowire(),
    Xml5_Data::class => autowire(),
    Xml6_Data::class => autowire(),
    Xml8_Data::class => autowire(),
    ApiHandlerInterface::class => autowire(ApiHandler::class),
    Upnp_Api::class => autowire(),
    Upnp\UpnpApplication::class => autowire(),
    Upnp\PlayStatusApplication::class => autowire(),
    Upnp\CmControlReplyApplication::class => autowire(),
    Upnp\ControlReplyApplication::class => autowire(),
    Upnp\EventReplyApplication::class => autowire(),
    Upnp\MediaServiceDescriptionApplication::class => autowire(),
    Ajax\AjaxApplication::class => autowire(),
    Ajax\Handler\BrowseAjaxHandler::class => autowire(),
    Ajax\Handler\DefaultAjaxHandler::class => autowire(),
    Ajax\Handler\AlbumAjaxHandler::class => autowire(),
    Ajax\Handler\ArtistAjaxHandler::class => autowire(),
    Ajax\Handler\CatalogAjaxHandler::class => autowire(),
    Ajax\Handler\CollectionAjaxHandler::class => autowire(),
    Ajax\Handler\DemocraticPlaybackAjaxHandler::class => autowire(),
    Ajax\Handler\IndexAjaxHandler::class => autowire(),
    Ajax\Handler\LocalPlayAjaxHandler::class => autowire(),
    Ajax\Handler\PlayerAjaxHandler::class => autowire(),
    Ajax\Handler\PlayQueueAjaxHandler::class => autowire(),
    Ajax\Handler\PlaylistAjaxHandler::class => autowire(),
    Ajax\Handler\PodcastAjaxHandler::class => autowire(),
    Ajax\Handler\RandomAjaxHandler::class => autowire(),
    Ajax\Handler\SearchAjaxHandler::class => autowire(),
    Ajax\Handler\SongAjaxHandler::class => autowire(),
    Ajax\Handler\StatsAjaxHandler::class => autowire(),
    Ajax\Handler\StreamAjaxHandler::class => autowire(),
    Ajax\Handler\TagAjaxHandler::class => autowire(),
    Ajax\Handler\UserAjaxHandler::class => autowire(),
    Edit\EditObjectAction::class => autowire(),
    Edit\RefreshUpdatedAction::class => autowire(),
    Edit\ShowEditObjectAction::class => autowire(),
    Edit\ShowEditPlaylistAction::class => autowire(),
    Method\GenresMethod::class => autowire(),
    Method\AlbumMethod::class => autowire(),
    Method\AlbumsMethod::class => autowire(),
    Method\PodcastDeleteMethod::class => autowire(),
    Method\PodcastEpisodesMethod::class => autowire(),
    Method\BookmarksMethod::class => autowire(),
    PlaylistTrackBudget::class => autowire(),
    Method\PlaylistsMethod::class => autowire(),
    Method\SmartlistsMethod::class => autowire(),
    Method\UserPlaylistsMethod::class => autowire(),
    Method\UserSmartlistsMethod::class => autowire(),
    Method\ArtistsMethod::class => autowire(),
    Method\CatalogsMethod::class => autowire(),
    Method\DeletedSongsMethod::class => autowire(),
    Method\NowPlayingMethod::class => autowire(),
    Method\SongsMethod::class => autowire(),
    Method\UsersMethod::class => autowire(),
    Method\Api8\Random8Method::class => autowire(),
    Method\LabelsMethod::class => autowire(),
    Method\LicensesMethod::class => autowire(),
    Method\LiveStreamsMethod::class => autowire(),
    Method\SharesMethod::class => autowire(),
    Method\PodcastsMethod::class => autowire(),
    Method\VideosMethod::class => autowire(),
    Method\FollowersMethod::class => autowire(),
    Method\FollowingMethod::class => autowire(),
    Method\DeletedVideosMethod::class => autowire(),
    Method\DeletedPodcastEpisodesMethod::class => autowire(),
    Method\ArtistMethod::class => autowire(),
    Method\CatalogMethod::class => autowire(),
    Method\GenreMethod::class => autowire(),
    Method\LabelMethod::class => autowire(),
    Method\LicenseMethod::class => autowire(),
    Method\LiveStreamMethod::class => autowire(),
    Method\PlaylistMethod::class => autowire(),
    Method\PodcastMethod::class => autowire(),
    Method\PodcastEpisodeMethod::class => autowire(),
    Method\ShareMethod::class => autowire(),
    Method\SmartlistMethod::class => autowire(),
    Method\SongMethod::class => autowire(),
    Method\VideoMethod::class => autowire(),
    Method\BookmarkMethod::class => autowire(),
    Method\GetBookmarkMethod::class => autowire(),
    Method\UserMethod::class => autowire(),
    Method\AlbumSongsMethod::class => autowire(),
    Method\ArtistAlbumsMethod::class => autowire(),
    Method\ArtistSongsMethod::class => autowire(),
    Method\GenreAlbumsMethod::class => autowire(),
    Method\GenreArtistsMethod::class => autowire(),
    Method\GenreSongsMethod::class => autowire(),
    Method\LabelArtistsMethod::class => autowire(),
    Method\LicenseSongsMethod::class => autowire(),
    Method\PlaylistSongsMethod::class => autowire(),
    Method\SmartlistSongsMethod::class => autowire(),
    Method\IndexMethod::class => autowire(),
    Method\ListMethod::class => autowire(),
    Method\FriendsTimelineMethod::class => autowire(),
    Method\SongTagsMethod::class => autowire(),
    Method\PlayerMethod::class => autowire(),
    Method\BookmarkDeleteMethod::class => autowire(),
    Method\CatalogDeleteMethod::class => autowire(),
    Method\LiveStreamDeleteMethod::class => autowire(),
    Method\PlaylistDeleteMethod::class => autowire(),
    Method\PodcastEpisodeDeleteMethod::class => autowire(),
    Method\ShareDeleteMethod::class => autowire(),
    Method\SmartlistDeleteMethod::class => autowire(),
    Method\SongDeleteMethod::class => autowire(),
    Method\BookmarkCreateMethod::class => autowire(),
    Method\BookmarkEditMethod::class => autowire(),
    Method\LiveStreamCreateMethod::class => autowire(),
    Method\LiveStreamEditMethod::class => autowire(),
    Method\PlaylistCreateMethod::class => autowire(),
    Method\PlaylistEditMethod::class => autowire(),
    Method\PodcastCreateMethod::class => autowire(),
    Method\PodcastEditMethod::class => autowire(),
    Method\ShareEditMethod::class => autowire(),
    Method\UserCreateMethod::class => autowire(),
    Method\CatalogAddMethod::class => autowire(),
    Method\GetSimilarMethod::class => autowire(),
    Method\LostPasswordMethod::class => autowire(),
    Method\PreferenceDeleteMethod::class => autowire(),
    Method\RegisterMethod::class => autowire(),
    Method\ScrobbleMethod::class => autowire(),
    Method\StatsMethod::class => autowire(),
    Method\SystemUpdateMethod::class => autowire(),
    Method\Api8\PodcastEpisodeUpdate8Method::class => autowire(),
    Method\UpdatePodcastMethod::class => autowire(),
    Method\UrlToSongMethod::class => autowire(),
    Method\CatalogCreateMethod::class => autowire(),
    Method\PodcastUpdateMethod::class => autowire(),
    Method\Api6\Flag6Method::class => autowire(),
    Method\Api8\Flag8Method::class => autowire(),
    Method\Api6\Rate6Method::class => autowire(),
    Method\Api8\Rate8Method::class => autowire(),
    Method\Api6\UpdateFromTags6Method::class => autowire(),
    Method\Api8\UpdateFromTags8Method::class => autowire(),
    Method\Api6\UpdateArtistInfo6Method::class => autowire(),
    Method\Api8\UpdateArtistInfo8Method::class => autowire(),
    Method\Api6\RecordPlay6Method::class => autowire(),
    Method\Api8\RecordPlay8Method::class => autowire(),
    Method\Api6\ToggleFollow6Method::class => autowire(),
    Method\Api8\ToggleFollow8Method::class => autowire(),
    Method\Api6\UserDelete6Method::class => autowire(),
    Method\Api8\UserDelete8Method::class => autowire(),
    Method\Api6\CatalogAction6Method::class => autowire(),
    Method\Api8\CatalogAction8Method::class => autowire(),
    Method\Api6\CatalogFile6Method::class => autowire(),
    Method\Api8\CatalogFile8Method::class => autowire(),
    Method\Api6\CatalogFolder6Method::class => autowire(),
    Method\Api8\CatalogFolder8Method::class => autowire(),
    Method\Api6\UserEdit6Method::class => autowire(),
    Method\Api8\UserEdit8Method::class => autowire(),
    Method\Api6\UserUpdate6Method::class => autowire(),
    Method\PlaylistRemoveSongMethod::class => autowire(),
    Method\Api6\PlaylistAdd6Method::class => autowire(),
    Method\Api8\PlaylistAdd8Method::class => autowire(),
    Method\Api6\PlaylistAddSong6Method::class => autowire(),
    Method\Api8\PlaylistRemove8Method::class => autowire(),
    Method\Api6\UpdateArt6Method::class => autowire(),
    Method\Api8\UpdateArt8Method::class => autowire(),
    Method\AdvancedSearchMethod::class => autowire(),
    Method\SearchMethod::class => autowire(),
    Method\SearchGroupMethod::class => autowire(),
    Method\BrowseMethod::class => autowire(),
    Method\Api6\LastShouts6Method::class => autowire(),
    Method\Api8\LastShouts8Method::class => autowire(),
    Method\Api6\Timeline6Method::class => autowire(),
    Method\Api8\Timeline8Method::class => autowire(),
    Method\Api6\SearchSongs6Method::class => autowire(),
    Method\Api8\SearchSongs8Method::class => autowire(),
    Method\GetLyricsMethod::class => autowire(),
    Method\GetExternalMetadataMethod::class => autowire(),
    Method\PreferenceItemBuilder::class => autowire(),
    Method\UserPreferenceMethod::class => autowire(),
    Method\UserPreferencesMethod::class => autowire(),
    Method\SystemPreferenceMethod::class => autowire(),
    Method\SystemPreferencesMethod::class => autowire(),
    Method\PreferenceCreateMethod::class => autowire(),
    Method\PreferenceEditMethod::class => autowire(),
    Method\SearchRulesMethod::class => autowire(),
    Method\DemocraticMethod::class => autowire(),
    Method\LocalplayMethod::class => autowire(),
    Method\LocalplaySongsMethod::class => autowire(),
    Method\PlaylistGenerateMethod::class => autowire(),
    Method\PlaylistHashMethod::class => autowire(),
    Method\PingMethod::class => autowire(),
    Method\Api6\Handshake6Method::class => autowire(),
    Method\Api8\Handshake8Method::class => autowire(),
    Method\Api6\ShareCreate6Method::class => autowire(),
    Method\Api8\ShareCreate8Method::class => autowire(),
    Method\Api6\Download6Method::class => autowire(),
    Method\Api6\GetIndexes6Method::class => autowire(),
    Method\Api8\Folders8Method::class => autowire(),
    Method\Api8\PlaylistFolders8Method::class => autowire(),
    Method\Api8\PlaylistFolder8Method::class => autowire(),
    Method\Api8\PlaylistFolderCreate8Method::class => autowire(),
    Method\Api8\SmartlistCreate8Method::class => autowire(),
    Method\Api8\SmartlistEdit8Method::class => autowire(),
    Method\Api8\PlaylistFolderEdit8Method::class => autowire(),
    Method\Api8\PlaylistFolderDelete8Method::class => autowire(),
    Method\Api8\PlaylistFolderItems8Method::class => autowire(),
    Method\Api8\PlaylistFolderAdd8Method::class => autowire(),
    Method\Api8\PlaylistFolderRemove8Method::class => autowire(),
    Method\Api6\Stream6Method::class => autowire(),
    Method\Api8\Stream8Method::class => autowire(),
    Method\Api6\GetArt6Method::class => autowire(),
    Method\Api8\GetArt8Method::class => autowire(),
    Method\Api3\Album3Method::class => autowire(),
    Method\Api3\Albums3Method::class => autowire(),
    Method\Api4\Album4Method::class => autowire(),
    Method\Api4\AlbumSongs4Method::class => autowire(),
    Method\Api3\AdvancedSearch3Method::class => autowire(),
    Method\Api3\AlbumSongs3Method::class => autowire(),
    Method\Api3\Artist3Method::class => autowire(),
    Method\Api3\ArtistAlbums3Method::class => autowire(),
    Method\Api3\ArtistSongs3Method::class => autowire(),
    Method\Api3\Artists3Method::class => autowire(),
    Method\Api3\Democratic3Method::class => autowire(),
    Method\Api3\Followers3Method::class => autowire(),
    Method\Api3\Following3Method::class => autowire(),
    Method\Api3\FriendsTimeline3Method::class => autowire(),
    Method\Api3\Handshake3Method::class => autowire(),
    Method\Api3\LastShouts3Method::class => autowire(),
    Method\Api3\Localplay3Method::class => autowire(),
    Method\Api3\Ping3Method::class => autowire(),
    Method\Api3\Playlist3Method::class => autowire(),
    Method\Api3\PlaylistAddSong3Method::class => autowire(),
    Method\Api3\PlaylistCreate3Method::class => autowire(),
    Method\Api3\PlaylistDelete3Method::class => autowire(),
    Method\Api3\PlaylistRemoveSong3Method::class => autowire(),
    Method\Api3\PlaylistSongs3Method::class => autowire(),
    Method\Api3\Playlists3Method::class => autowire(),
    Method\Api3\Rate3Method::class => autowire(),
    Method\Api3\Search3Method::class => autowire(),
    Method\Api3\SearchSongs3Method::class => autowire(),
    Method\Api3\Song3Method::class => autowire(),
    Method\Api3\Songs3Method::class => autowire(),
    Method\Api3\Stats3Method::class => autowire(),
    Method\Api3\Tag3Method::class => autowire(),
    Method\Api3\TagAlbums3Method::class => autowire(),
    Method\Api3\TagArtists3Method::class => autowire(),
    Method\Api3\TagSongs3Method::class => autowire(),
    Method\Api3\Tags3Method::class => autowire(),
    Method\Api3\Timeline3Method::class => autowire(),
    Method\Api3\ToggleFollow3Method::class => autowire(),
    Method\Api3\UrlToSong3Method::class => autowire(),
    Method\Api3\User3Method::class => autowire(),
    Method\Api3\Video3Method::class => autowire(),
    Method\Api3\Videos3Method::class => autowire(),
    Method\Api4\Handshake4Method::class => autowire(),
    Method\Api4\Ping4Method::class => autowire(),
    Method\Api4\Goodbye4Method::class => autowire(),
    Method\Api4\Stream4Method::class => autowire(),
    Method\Api4\Download4Method::class => autowire(),
    Method\Api4\GetArt4Method::class => autowire(),
    Method\Api4\Localplay4Method::class => autowire(),
    Method\Api4\AdvancedSearch4Method::class => autowire(),
    Method\Api4\Search4Method::class => autowire(),
    Method\Api4\Stats4Method::class => autowire(),
    Method\Api4\GetIndexes4Method::class => autowire(),
    Method\Api4\Democratic4Method::class => autowire(),
    Method\Api4\PlaylistGenerate4Method::class => autowire(),
    Method\Api4\GetSimilar4Method::class => autowire(),
    Method\Api4\Timeline4Method::class => autowire(),
    Method\Api4\FriendsTimeline4Method::class => autowire(),
    Method\Api4\LastShouts4Method::class => autowire(),
    Method\Api4\ShareCreate4Method::class => autowire(),
    Method\Api4\PodcastCreate4Method::class => autowire(),
    Method\Api4\CatalogAction4Method::class => autowire(),
    Method\Api4\CatalogFile4Method::class => autowire(),
    Method\Api4\Flag4Method::class => autowire(),
    Method\Api4\PlaylistAddSong4Method::class => autowire(),
    Method\Api4\PlaylistDelete4Method::class => autowire(),
    Method\Api4\PlaylistEdit4Method::class => autowire(),
    Method\Api4\PlaylistRemoveSong4Method::class => autowire(),
    Method\Api4\PodcastEdit4Method::class => autowire(),
    Method\Api4\PodcastEpisodeDelete4Method::class => autowire(),
    Method\Api4\Rate4Method::class => autowire(),
    Method\Api4\RecordPlay4Method::class => autowire(),
    Method\Api4\Scrobble4Method::class => autowire(),
    Method\Api4\ShareDelete4Method::class => autowire(),
    Method\Api4\ShareEdit4Method::class => autowire(),
    Method\Api4\ToggleFollow4Method::class => autowire(),
    Method\Api4\UpdateArt4Method::class => autowire(),
    Method\Api4\UpdateArtistInfo4Method::class => autowire(),
    Method\Api4\UpdateFromTags4Method::class => autowire(),
    Method\Api4\UpdatePodcast4Method::class => autowire(),
    Method\Api4\UserCreate4Method::class => autowire(),
    Method\Api4\UserDelete4Method::class => autowire(),
    Method\Api4\UserUpdate4Method::class => autowire(),
    Method\Api4\Tag4Method::class => autowire(),
    Method\Api4\Tags4Method::class => autowire(),
    Method\Api4\Catalog4Method::class => autowire(),
    Method\Api4\Catalogs4Method::class => autowire(),
    Method\Api4\License4Method::class => autowire(),
    Method\Api4\Licenses4Method::class => autowire(),
    Method\Api4\Genre4Method::class => autowire(),
    Method\Api4\Genres4Method::class => autowire(),
    Method\Api4\Video4Method::class => autowire(),
    Method\Api4\Videos4Method::class => autowire(),
    Method\Api4\Share4Method::class => autowire(),
    Method\Api4\Shares4Method::class => autowire(),
    Method\Api4\Podcast4Method::class => autowire(),
    Method\Api4\Podcasts4Method::class => autowire(),
    Method\Api4\PodcastEpisode4Method::class => autowire(),
    Method\Api4\Playlist4Method::class => autowire(),
    Method\Api4\Playlists4Method::class => autowire(),
    Method\Api4\PlaylistCreate4Method::class => autowire(),
    Method\Api4\Followers4Method::class => autowire(),
    Method\Api4\Following4Method::class => autowire(),
    Method\Api4\Users4Method::class => autowire(),
    Method\Api4\User4Method::class => autowire(),
    Method\Api4\Artist4Method::class => autowire(),
    Method\Api4\ArtistAlbums4Method::class => autowire(),
    Method\Api4\Artists4Method::class => autowire(),
    Method\Api4\GenreAlbums4Method::class => autowire(),
    Method\Api4\GenreArtists4Method::class => autowire(),
    Method\Api4\TagAlbums4Method::class => autowire(),
    Method\Api4\TagArtists4Method::class => autowire(),
    Method\Api4\ArtistSongs4Method::class => autowire(),
    Method\Api4\GenreSongs4Method::class => autowire(),
    Method\Api4\LicenseSongs4Method::class => autowire(),
    Method\Api4\PlaylistSongs4Method::class => autowire(),
    Method\Api4\SearchSongs4Method::class => autowire(),
    Method\Api4\Song4Method::class => autowire(),
    Method\Api4\Songs4Method::class => autowire(),
    Method\Api4\TagSongs4Method::class => autowire(),
    Method\Api4\UrlToSong4Method::class => autowire(),
    Method\Api4\Albums4Method::class => autowire(),
    Method\Api4\PodcastDelete4Method::class => autowire(),
    Method\Api4\PodcastEpisodes4Method::class => autowire(),
    Method\Api5\AdvancedSearch5Method::class => autowire(),
    Method\Api5\Album5Method::class => autowire(),
    Method\Api5\Albums5Method::class => autowire(),
    Method\Api5\AlbumSongs5Method::class => autowire(),
    Method\Api5\ArtistAlbums5Method::class => autowire(),
    Method\Api5\Artists5Method::class => autowire(),
    Method\Api5\ArtistSongs5Method::class => autowire(),
    Method\Api5\BookmarkCreate5Method::class => autowire(),
    Method\Api5\BookmarkDelete5Method::class => autowire(),
    Method\Api5\BookmarkEdit5Method::class => autowire(),
    Method\Api5\Bookmarks5Method::class => autowire(),
    Method\Api5\CatalogAction5Method::class => autowire(),
    Method\Api5\CatalogFile5Method::class => autowire(),
    Method\Api5\Catalogs5Method::class => autowire(),
    Method\Api5\Download5Method::class => autowire(),
    Method\Api5\Flag5Method::class => autowire(),
    Method\Api5\Followers5Method::class => autowire(),
    Method\Api5\Following5Method::class => autowire(),
    Method\Api5\GenreAlbums5Method::class => autowire(),
    Method\Api5\GenreArtists5Method::class => autowire(),
    Method\Api5\Genres5Method::class => autowire(),
    Method\Api5\GenreSongs5Method::class => autowire(),
    Method\Api5\GetArt5Method::class => autowire(),
    Method\Api5\GetBookmark5Method::class => autowire(),
    Method\Api5\GetIndexes5Method::class => autowire(),
    Method\Api5\GetSimilar5Method::class => autowire(),
    Method\Api5\Handshake5Method::class => autowire(),
    Method\Api5\LabelArtists5Method::class => autowire(),
    Method\Api5\Labels5Method::class => autowire(),
    Method\Api5\LastShouts5Method::class => autowire(),
    Method\Api5\Licenses5Method::class => autowire(),
    Method\Api5\LicenseSongs5Method::class => autowire(),
    Method\Api5\LiveStreams5Method::class => autowire(),
    Method\Api5\Localplay5Method::class => autowire(),
    Method\Api5\PlaylistAddSong5Method::class => autowire(),
    Method\Api5\PlaylistCreate5Method::class => autowire(),
    Method\Api5\PlaylistEdit5Method::class => autowire(),
    Method\Api5\Playlists5Method::class => autowire(),
    Method\Api5\PodcastEpisodes5Method::class => autowire(),
    Method\Api5\Podcasts5Method::class => autowire(),
    Method\Api5\PreferenceCreate5Method::class => autowire(),
    Method\Api5\PreferenceEdit5Method::class => autowire(),
    Method\Api5\Rate5Method::class => autowire(),
    Method\Api5\RecordPlay5Method::class => autowire(),
    Method\Api5\Search5Method::class => autowire(),
    Method\Api5\SearchSongs5Method::class => autowire(),
    Method\Api5\ShareCreate5Method::class => autowire(),
    Method\Api5\Shares5Method::class => autowire(),
    Method\Api5\Songs5Method::class => autowire(),
    Method\Api5\Stats5Method::class => autowire(),
    Method\Api5\Stream5Method::class => autowire(),
    Method\Api5\SystemPreference5Method::class => autowire(),
    Method\Api5\SystemPreferences5Method::class => autowire(),
    Method\Api5\Timeline5Method::class => autowire(),
    Method\Api5\ToggleFollow5Method::class => autowire(),
    Method\Api5\UpdateArt5Method::class => autowire(),
    Method\Api5\UpdateArtistInfo5Method::class => autowire(),
    Method\Api5\UpdateFromTags5Method::class => autowire(),
    Method\Api5\UrlToSong5Method::class => autowire(),
    Method\Api5\User5Method::class => autowire(),
    Method\Api5\UserCreate5Method::class => autowire(),
    Method\Api5\UserDelete5Method::class => autowire(),
    Method\Api5\UserEdit5Method::class => autowire(),
    Method\Api5\UserPreference5Method::class => autowire(),
    Method\Api5\UserPreferences5Method::class => autowire(),
    Method\Api5\Users5Method::class => autowire(),
    Method\Api5\UserUpdate5Method::class => autowire(),
    Method\Api5\Videos5Method::class => autowire(),
];
