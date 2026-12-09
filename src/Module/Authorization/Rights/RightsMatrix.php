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

namespace Ampache\Module\Authorization\Rights;

use Ampache\Gui\Album\AlbumViewAdapter;
use Ampache\Gui\AlbumDisk\AlbumDiskViewAdapter;
use Ampache\Gui\Artist\ArtistRowView;
use Ampache\Gui\Artist\RecommendedArtistsView;
use Ampache\Gui\Broadcast\BroadcastRowView;
use Ampache\Gui\Browse\ListRenderer\AlbumListRenderer;
use Ampache\Gui\Browse\ListRenderer\ArtistListRenderer;
use Ampache\Gui\Browse\ListRenderer\CollectionItemsListRenderer;
use Ampache\Gui\Browse\ListRenderer\CollectionListRenderer;
use Ampache\Gui\Browse\ListRenderer\DemocraticListRenderer;
use Ampache\Gui\Browse\ListRenderer\FolderListRenderer;
use Ampache\Gui\Browse\ListRenderer\GenreListRenderer;
use Ampache\Gui\Browse\ListRenderer\LabelListRenderer;
use Ampache\Gui\Browse\ListRenderer\LiveStreamListRenderer;
use Ampache\Gui\Browse\ListRenderer\PlaylistFolderListRenderer;
use Ampache\Gui\Browse\ListRenderer\PlaylistListRenderer;
use Ampache\Gui\Browse\ListRenderer\PlaylistMediaListRenderer;
use Ampache\Gui\Browse\ListRenderer\PodcastEpisodeListRenderer;
use Ampache\Gui\Browse\ListRenderer\PodcastListRenderer;
use Ampache\Gui\Browse\ListRenderer\SmartPlaylistListRenderer;
use Ampache\Gui\Browse\ListRenderer\SongListRenderer;
use Ampache\Gui\Browse\ListRenderer\UserListRenderer;
use Ampache\Gui\Browse\ListRenderer\VideoListRenderer;
use Ampache\Gui\Edit\AbstractEditFormRenderer;
use Ampache\Gui\Edit\Renderer\AlbumEditFormRenderer;
use Ampache\Gui\Edit\Renderer\ArtistEditFormRenderer;
use Ampache\Gui\Edit\Renderer\LabelEditFormRenderer;
use Ampache\Gui\Edit\Renderer\ShareEditFormRenderer;
use Ampache\Gui\Edit\Renderer\SongEditFormRenderer;
use Ampache\Gui\Folder\FolderViewAdapter;
use Ampache\Gui\NowPlaying\NowPlayingSongRowView;
use Ampache\Gui\NowPlaying\NowPlayingVideoRowView;
use Ampache\Gui\Partial\RightbarView;
use Ampache\Gui\Partial\ShareLineView;
use Ampache\Gui\Playback\DemocraticPageView;
use Ampache\Gui\Playlist\NewPlaylistDialogAdapter;
use Ampache\Gui\Playlist\PlaylistPageView;
use Ampache\Gui\Playlist\PlaylistViewAdapter;
use Ampache\Gui\Preferences\AccountView;
use Ampache\Gui\Preferences\PreferencePrerequisite;
use Ampache\Gui\Preferences\PreferencesViewFactory;
use Ampache\Gui\Share\AddShareView;
use Ampache\Gui\Sidebar\LocalplaySidebarView;
use Ampache\Gui\Sidebar\SidebarViewFactory;
use Ampache\Gui\Song\SongViewAdapter;
use Ampache\Gui\Stats\RecentlyPlayedView;
use Ampache\Module\Api\Ajax\Handler\AlbumAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\ArtistAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\BrowseAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\CatalogAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\CollectionAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\DefaultAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\DemocraticPlaybackAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\IndexAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\LocalPlayAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\PlayerAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\PlaylistAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\PodcastAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\SearchAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\SongAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\StatsAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\TagAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\UserAjaxHandler;
use Ampache\Module\Api\Daap_Api;
use Ampache\Module\Api\DaapApiApplication;
use Ampache\Module\Api\Edit\AbstractEditAction;
use Ampache\Module\Api\Edit\EditObjectAction;
use Ampache\Module\Api\Edit\RefreshUpdatedAction;
use Ampache\Module\Api\Jellyfin\JellyfinUserPolicy;
use Ampache\Module\Api\Jellyfin\Method\Auth\QuickConnectAuthorizeMethod;
use Ampache\Module\Api\Jellyfin\Method\Items\ItemDeleteMethod;
use Ampache\Module\Api\Jellyfin\Method\Items\ItemRefreshMethod;
use Ampache\Module\Api\Jellyfin\Method\Items\ItemsMethod;
use Ampache\Module\Api\Jellyfin\Method\Library\LibraryRefreshMethod;
use Ampache\Module\Api\Jellyfin\Method\Playback\AudioStreamMethod;
use Ampache\Module\Api\Jellyfin\Method\Playlist\CreatePlaylistMethod;
use Ampache\Module\Api\Jellyfin\Method\Playlist\PlaylistItemsMethod;
use Ampache\Module\Api\Jellyfin\Method\Playlist\PlaylistMethod as JellyfinPlaylistMethod;
use Ampache\Module\Api\Jellyfin\Method\UserData\FavoriteMethod;
use Ampache\Module\Api\Jellyfin\Method\UserData\RatingMethod;
use Ampache\Module\Api\Method\AbstractCatalogActionMethod;
use Ampache\Module\Api\Method\AbstractCatalogFileMethod;
use Ampache\Module\Api\Method\AbstractCatalogFolderMethod;
use Ampache\Module\Api\Method\AbstractFlagMethod;
use Ampache\Module\Api\Method\AbstractPlaylistAddMethod;
use Ampache\Module\Api\Method\AbstractRateMethod;
use Ampache\Module\Api\Method\AbstractRecordPlayMethod;
use Ampache\Module\Api\Method\AbstractShareCreateMethod;
use Ampache\Module\Api\Method\AbstractStreamMethod;
use Ampache\Module\Api\Method\AbstractToggleFollowMethod;
use Ampache\Module\Api\Method\AbstractUpdateArtistInfoMethod;
use Ampache\Module\Api\Method\AbstractUpdateArtMethod;
use Ampache\Module\Api\Method\AbstractUpdateFromTagsMethod;
use Ampache\Module\Api\Method\AbstractUserDeleteMethod;
use Ampache\Module\Api\Method\AbstractUserEditMethod;
use Ampache\Module\Api\Method\Api3\Democratic3Method;
use Ampache\Module\Api\Method\Api3\Localplay3Method;
use Ampache\Module\Api\Method\Api3\PlaylistCreate3Method;
use Ampache\Module\Api\Method\Api3\Rate3Method;
use Ampache\Module\Api\Method\Api3\ToggleFollow3Method;
use Ampache\Module\Api\Method\Api4\CatalogAction4Method;
use Ampache\Module\Api\Method\Api4\CatalogFile4Method;
use Ampache\Module\Api\Method\Api4\Democratic4Method;
use Ampache\Module\Api\Method\Api4\Flag4Method;
use Ampache\Module\Api\Method\Api4\Localplay4Method;
use Ampache\Module\Api\Method\Api4\PlaylistCreate4Method;
use Ampache\Module\Api\Method\Api4\PlaylistEdit4Method;
use Ampache\Module\Api\Method\Api4\PodcastCreate4Method;
use Ampache\Module\Api\Method\Api4\PodcastDelete4Method;
use Ampache\Module\Api\Method\Api4\PodcastEdit4Method;
use Ampache\Module\Api\Method\Api4\PodcastEpisodeDelete4Method;
use Ampache\Module\Api\Method\Api4\Rate4Method;
use Ampache\Module\Api\Method\Api4\RecordPlay4Method;
use Ampache\Module\Api\Method\Api4\ShareCreate4Method;
use Ampache\Module\Api\Method\Api4\ShareDelete4Method;
use Ampache\Module\Api\Method\Api4\ShareEdit4Method;
use Ampache\Module\Api\Method\Api4\ToggleFollow4Method;
use Ampache\Module\Api\Method\Api4\UpdateArt4Method;
use Ampache\Module\Api\Method\Api4\UpdateArtistInfo4Method;
use Ampache\Module\Api\Method\Api4\UpdateFromTags4Method;
use Ampache\Module\Api\Method\Api4\UpdatePodcast4Method;
use Ampache\Module\Api\Method\Api4\User4Method;
use Ampache\Module\Api\Method\Api4\UserCreate4Method;
use Ampache\Module\Api\Method\Api4\UserDelete4Method;
use Ampache\Module\Api\Method\Api4\UserUpdate4Method;
use Ampache\Module\Api\Method\Api5\CatalogAction5Method;
use Ampache\Module\Api\Method\Api5\CatalogFile5Method;
use Ampache\Module\Api\Method\Api5\Flag5Method;
use Ampache\Module\Api\Method\Api5\Localplay5Method;
use Ampache\Module\Api\Method\Api5\PlaylistCreate5Method;
use Ampache\Module\Api\Method\Api5\PlaylistEdit5Method;
use Ampache\Module\Api\Method\Api5\PreferenceCreate5Method;
use Ampache\Module\Api\Method\Api5\PreferenceEdit5Method;
use Ampache\Module\Api\Method\Api5\Rate5Method;
use Ampache\Module\Api\Method\Api5\RecordPlay5Method;
use Ampache\Module\Api\Method\Api5\ShareCreate5Method;
use Ampache\Module\Api\Method\Api5\SystemPreference5Method;
use Ampache\Module\Api\Method\Api5\SystemPreferences5Method;
use Ampache\Module\Api\Method\Api5\ToggleFollow5Method;
use Ampache\Module\Api\Method\Api5\UpdateArt5Method;
use Ampache\Module\Api\Method\Api5\UpdateArtistInfo5Method;
use Ampache\Module\Api\Method\Api5\UpdateFromTags5Method;
use Ampache\Module\Api\Method\Api5\User5Method;
use Ampache\Module\Api\Method\Api5\UserCreate5Method;
use Ampache\Module\Api\Method\Api5\UserDelete5Method;
use Ampache\Module\Api\Method\Api5\UserUpdate5Method;
use Ampache\Module\Api\Method\Api5\Videos5Method;
use Ampache\Module\Api\Method\Api8\CollectionAdd8Method;
use Ampache\Module\Api\Method\Api8\CollectionCreate8Method;
use Ampache\Module\Api\Method\Api8\CollectionDelete8Method;
use Ampache\Module\Api\Method\Api8\CollectionEdit8Method;
use Ampache\Module\Api\Method\Api8\CollectionRemove8Method;
use Ampache\Module\Api\Method\Api8\Download8Method;
use Ampache\Module\Api\Method\Api8\PlaylistFolderCreate8Method;
use Ampache\Module\Api\Method\Api8\PlaylistFolderEdit8Method;
use Ampache\Module\Api\Method\Api8\PodcastEpisodeUpdate8Method;
use Ampache\Module\Api\Method\Api8\SmartlistCreate8Method;
use Ampache\Module\Api\Method\Api8\Upload8Method;
use Ampache\Module\Api\Method\CatalogAddMethod;
use Ampache\Module\Api\Method\CatalogDeleteMethod;
use Ampache\Module\Api\Method\DeletedVideosMethod;
use Ampache\Module\Api\Method\DemocraticMethod;
use Ampache\Module\Api\Method\LiveStreamCreateMethod;
use Ampache\Module\Api\Method\LiveStreamDeleteMethod;
use Ampache\Module\Api\Method\LiveStreamEditMethod;
use Ampache\Module\Api\Method\LocalplayMethod;
use Ampache\Module\Api\Method\LocalplaySongsMethod;
use Ampache\Module\Api\Method\LostPasswordMethod;
use Ampache\Module\Api\Method\PlaylistCreateMethod;
use Ampache\Module\Api\Method\PlaylistDeleteMethod;
use Ampache\Module\Api\Method\PlaylistEditMethod;
use Ampache\Module\Api\Method\PlaylistMethod;
use Ampache\Module\Api\Method\PodcastCreateMethod;
use Ampache\Module\Api\Method\PodcastDeleteMethod;
use Ampache\Module\Api\Method\PodcastEditMethod;
use Ampache\Module\Api\Method\PodcastEpisodeDeleteMethod;
use Ampache\Module\Api\Method\PreferenceCreateMethod;
use Ampache\Module\Api\Method\PreferenceDeleteMethod;
use Ampache\Module\Api\Method\PreferenceEditMethod;
use Ampache\Module\Api\Method\ShareDeleteMethod;
use Ampache\Module\Api\Method\ShareEditMethod;
use Ampache\Module\Api\Method\SmartlistDeleteMethod;
use Ampache\Module\Api\Method\SmartlistMethod;
use Ampache\Module\Api\Method\SongDeleteMethod;
use Ampache\Module\Api\Method\SystemPreferenceMethod;
use Ampache\Module\Api\Method\SystemPreferencesMethod;
use Ampache\Module\Api\Method\SystemUpdateMethod;
use Ampache\Module\Api\Method\UpdatePodcastMethod;
use Ampache\Module\Api\Method\UserCreateMethod;
use Ampache\Module\Api\Method\UserMethod;
use Ampache\Module\Api\Method\UsersMethod;
use Ampache\Module\Api\Method\VideoMethod;
use Ampache\Module\Api\Method\VideosMethod;
use Ampache\Module\Api\OpenSubsonic\Handler\BrowsingHandler as OpenSubsonicBrowsingHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\ChatHandler as OpenSubsonicChatHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\InternetRadioHandler as OpenSubsonicInternetRadioHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\PlaybackStateHandler as OpenSubsonicPlaybackStateHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\PlaylistHandler as OpenSubsonicPlaylistHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\PodcastHandler as OpenSubsonicPodcastHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\RatingHandler as OpenSubsonicRatingHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\ShareHandler as OpenSubsonicShareHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\StreamingHandler as OpenSubsonicStreamingHandler;
use Ampache\Module\Api\OpenSubsonic\Handler\UserHandler as OpenSubsonicUserHandler;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Api\SseApiApplication;
use Ampache\Module\Api\Subsonic\Handler\BrowsingHandler;
use Ampache\Module\Api\Subsonic\Handler\ChatHandler;
use Ampache\Module\Api\Subsonic\Handler\InternetRadioHandler;
use Ampache\Module\Api\Subsonic\Handler\PlaybackStateHandler;
use Ampache\Module\Api\Subsonic\Handler\PlaylistHandler;
use Ampache\Module\Api\Subsonic\Handler\PodcastHandler;
use Ampache\Module\Api\Subsonic\Handler\RatingHandler;
use Ampache\Module\Api\Subsonic\Handler\ShareHandler;
use Ampache\Module\Api\Subsonic\Handler\StreamingHandler;
use Ampache\Module\Api\Subsonic\Handler\UserHandler;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Api\Upnp\ControlReplyApplication;
use Ampache\Module\Api\Upnp_Api;
use Ampache\Module\Application\Admin\Access\AddHostAction;
use Ampache\Module\Application\Admin\Access\DeleteRecordAction;
use Ampache\Module\Application\Admin\Access\ShowAction as AccessShowAction;
use Ampache\Module\Application\Admin\Access\ShowAddAction;
use Ampache\Module\Application\Admin\Access\ShowAddAdvancedAction;
use Ampache\Module\Application\Admin\Access\ShowDeleteRecordAction;
use Ampache\Module\Application\Admin\Access\ShowEditRecordAction;
use Ampache\Module\Application\Admin\Access\UpdateRecordAction;
use Ampache\Module\Application\Admin\Catalog\AbstractCatalogAction;
use Ampache\Module\Application\Admin\Catalog\ClearNowPlayingAction;
use Ampache\Module\Application\Admin\Catalog\ClearStatsAction;
use Ampache\Module\Application\Admin\Catalog\DeleteCatalogAction;
use Ampache\Module\Application\Admin\Catalog\EnableDisabledAction;
use Ampache\Module\Application\Admin\Catalog\ShowAddCatalogAction;
use Ampache\Module\Application\Admin\Catalog\ShowCatalogsAction;
use Ampache\Module\Application\Admin\Catalog\ShowClearNowPlayingAction;
use Ampache\Module\Application\Admin\Catalog\ShowClearStatsAction;
use Ampache\Module\Application\Admin\Catalog\ShowCustomizeCatalogAction;
use Ampache\Module\Application\Admin\Catalog\ShowDeleteCatalogAction;
use Ampache\Module\Application\Admin\Catalog\ShowDisabledAction;
use Ampache\Module\Application\Admin\Export\ExportAction;
use Ampache\Module\Application\Admin\Export\ShowAction as ExportShowAction;
use Ampache\Module\Application\Admin\Filter\AbstractFilterAction;
use Ampache\Module\Application\Admin\Filter\ShowAction as CatalogFilterShowAction;
use Ampache\Module\Application\Admin\Index\ShowAction as AdminIndexShowAction;
use Ampache\Module\Application\Admin\License\DeleteAction as LicenseDeleteAction;
use Ampache\Module\Application\Admin\License\EditAction as LicenseEditAction;
use Ampache\Module\Application\Admin\License\ShowAction as LicenseShowAction;
use Ampache\Module\Application\Admin\License\ShowCreateAction as LicenseShowCreateAction;
use Ampache\Module\Application\Admin\License\ShowDeleteAction as LicenseShowDeleteAction;
use Ampache\Module\Application\Admin\License\ShowEditAction as LicenseShowEditAction;
use Ampache\Module\Application\Admin\License\ShowHiddenAction as LicenseShowHiddenAction;
use Ampache\Module\Application\Admin\Mail\SendMailAction;
use Ampache\Module\Application\Admin\Mail\ShowAction as MailShowAction;
use Ampache\Module\Application\Admin\Modules\ConfirmInstallCatalogType;
use Ampache\Module\Application\Admin\Modules\ConfirmInstallLocalplayAction;
use Ampache\Module\Application\Admin\Modules\ConfirmInstallPluginAction;
use Ampache\Module\Application\Admin\Modules\ConfirmUninstallCatalogType;
use Ampache\Module\Application\Admin\Modules\ConfirmUninstallLocalplayAction;
use Ampache\Module\Application\Admin\Modules\ConfirmUninstallPluginAction;
use Ampache\Module\Application\Admin\Modules\InstallCatalogTypeAction;
use Ampache\Module\Application\Admin\Modules\InstallLocalplayAction;
use Ampache\Module\Application\Admin\Modules\InstallPluginAction;
use Ampache\Module\Application\Admin\Modules\ShowAction as ModulesShowAction;
use Ampache\Module\Application\Admin\Modules\ShowCatalogTypesAction;
use Ampache\Module\Application\Admin\Modules\ShowLocalplayAction;
use Ampache\Module\Application\Admin\Modules\ShowPluginsAction;
use Ampache\Module\Application\Admin\Modules\UninstallCatalogTypeAction;
use Ampache\Module\Application\Admin\Modules\UninstallLocalplayAction;
use Ampache\Module\Application\Admin\Modules\UninstallPluginAction;
use Ampache\Module\Application\Admin\Modules\UpgradePluginAction;
use Ampache\Module\Application\Admin\Shout\DeleteAction as ShoutDeleteAction;
use Ampache\Module\Application\Admin\Shout\EditShoutAction;
use Ampache\Module\Application\Admin\Shout\ShowAction as ShoutShowAction;
use Ampache\Module\Application\Admin\Shout\ShowDeleteAction;
use Ampache\Module\Application\Admin\Shout\ShowEditAction;
use Ampache\Module\Application\Admin\System\ClearCacheAction;
use Ampache\Module\Application\Admin\System\GenerateConfigAction;
use Ampache\Module\Application\Admin\System\ResetDbCharsetAction;
use Ampache\Module\Application\Admin\System\ShowClearCacheAction;
use Ampache\Module\Application\Admin\System\ShowDebugAction;
use Ampache\Module\Application\Admin\System\ShowResetDbCharsetAction;
use Ampache\Module\Application\Admin\System\ShowRightsAction;
use Ampache\Module\Application\Admin\System\WriteConfigAction;
use Ampache\Module\Application\Admin\Upload\AbstractUploadAction;
use Ampache\Module\Application\Admin\User\AbstractUserAction;
use Ampache\Module\Application\Admin\User\ShowPreferencesAction;
use Ampache\Module\Application\Admin\User\UpdateUserAction;
use Ampache\Module\Application\Album\ConfirmDeleteAction as AlbumConfirmDeleteAction;
use Ampache\Module\Application\Album\ConfirmDeleteDiskAction;
use Ampache\Module\Application\Album\ShowAction as AlbumShowAction;
use Ampache\Module\Application\Album\ShowDiskAction;
use Ampache\Module\Application\Album\UpdateDiskFromTagsAction;
use Ampache\Module\Application\Album\UpdateFromTagsAction as AlbumUpdateFromTagsAction;
use Ampache\Module\Application\Art\AbstractArtAction;
use Ampache\Module\Application\Artist\ConfirmDeleteAction as ArtistConfirmDeleteAction;
use Ampache\Module\Application\Artist\ShowAction as ArtistShowAction;
use Ampache\Module\Application\Artist\ShowAllSongsAction;
use Ampache\Module\Application\Artist\ShowSongsAction;
use Ampache\Module\Application\Artist\UpdateFromMusicBrainzAction;
use Ampache\Module\Application\Artist\UpdateFromTagsAction as ArtistUpdateFromTagsAction;
use Ampache\Module\Application\Batch\DefaultAction as BatchAction;
use Ampache\Module\Application\Broadcast\DeleteAction as BroadcastDeleteAction;
use Ampache\Module\Application\Browse\PlaylistFolderAction;
use Ampache\Module\Application\Browse\TagAction;
use Ampache\Module\Application\Collection\AddObjectAction;
use Ampache\Module\Application\Collection\CreateAction as CollectionCreateAction;
use Ampache\Module\Application\Collection\DeleteCollectionAction;
use Ampache\Module\Application\Collection\RemoveObjectAction;
use Ampache\Module\Application\Collection\SetTrackNumbersAction as CollectionSetTrackNumbersAction;
use Ampache\Module\Application\Collection\ShowCreateAction;
use Ampache\Module\Application\DemocraticPlayback\CreateAction as DemocraticCreateAction;
use Ampache\Module\Application\DemocraticPlayback\DeleteAction as DemocraticPlaybackDeleteAction;
use Ampache\Module\Application\DemocraticPlayback\ManageAction;
use Ampache\Module\Application\DemocraticPlayback\ManagePlaylistsAction;
use Ampache\Module\Application\DemocraticPlayback\ShowCreateAction as DemocraticShowCreateAction;
use Ampache\Module\Application\DemocraticPlayback\ShowPlaylistAction;
use Ampache\Module\Application\Folder\ConfirmDeleteAction as FolderConfirmDeleteAction;
use Ampache\Module\Application\Folder\DeleteAction as FolderDeleteAction;
use Ampache\Module\Application\Folder\ShowAction as FolderShowAction;
use Ampache\Module\Application\Index\ShowAction as IndexShowAction;
use Ampache\Module\Application\Label\AddLabelAction;
use Ampache\Module\Application\Label\ConfirmDeleteAction as LabelConfirmDeleteAction;
use Ampache\Module\Application\Label\DeleteAction as LabelDeleteAction;
use Ampache\Module\Application\Label\ShowAction as LabelShowAction;
use Ampache\Module\Application\Label\ShowAddLabelAction;
use Ampache\Module\Application\LocalPlay\AbstractLocalPlayAction;
use Ampache\Module\Application\LocalPlay\AddInstanceAction;
use Ampache\Module\Application\LocalPlay\EditInstanceAction;
use Ampache\Module\Application\LocalPlay\ShowAddInstanceAction;
use Ampache\Module\Application\LocalPlay\ShowInstancesAction;
use Ampache\Module\Application\LocalPlay\ShowPlaylistAction as LocalPlayShowPlaylistAction;
use Ampache\Module\Application\LocalPlay\UpdateInstanceAction;
use Ampache\Module\Application\Login\DefaultAction as LoginDefaultAction;
use Ampache\Module\Application\Mashup\ShowAction as MashupShowAction;
use Ampache\Module\Application\PhpInfo\ShowAction as PhpInfoShowAction;
use Ampache\Module\Application\Playback\PlayAction;
use Ampache\Module\Application\Playlist\AddSongAction;
use Ampache\Module\Application\Playlist\CreateAction as PlaylistCreateAction;
use Ampache\Module\Application\Playlist\DeletePlaylistAction;
use Ampache\Module\Application\Playlist\ImportPlaylistAction;
use Ampache\Module\Application\Playlist\ShowCreateAction as PlaylistShowCreateAction;
use Ampache\Module\Application\PlaylistFolder\CreateAction as PlaylistFolderCreateAction;
use Ampache\Module\Application\PlaylistFolder\EditAction as PlaylistFolderEditAction;
use Ampache\Module\Application\PlaylistFolder\SetSortOrderAction;
use Ampache\Module\Application\PlaylistFolder\ShowCreateAction as PlaylistFolderShowCreateAction;
use Ampache\Module\Application\PlaylistFolder\ShowEditAction as PlaylistFolderShowEditAction;
use Ampache\Module\Application\Podcast\ConfirmDeleteAction as PodcastConfirmDeleteAction;
use Ampache\Module\Application\Podcast\CreateAction as PodcastCreateAction;
use Ampache\Module\Application\Podcast\DeleteAction as PodcastDeleteAction;
use Ampache\Module\Application\Podcast\ExportPodcastsAction;
use Ampache\Module\Application\Podcast\ImportPodcastsAction;
use Ampache\Module\Application\Podcast\ShowAction as PodcastShowAction;
use Ampache\Module\Application\Podcast\ShowCreateAction as PodcastShowCreateAction;
use Ampache\Module\Application\Podcast\ShowImportPodcastsAction;
use Ampache\Module\Application\Podcast\UpdateFromFeedAction;
use Ampache\Module\Application\PodcastEpisode\ConfirmDeleteAction as EpisodeConfirmDeleteAction;
use Ampache\Module\Application\PodcastEpisode\ShowAction as PodcastEpisodeShowAction;
use Ampache\Module\Application\Preferences\AdminAction;
use Ampache\Module\Application\Preferences\AdminUpdatePreferencesAction;
use Ampache\Module\Application\Preferences\ExportPreferencesAction;
use Ampache\Module\Application\Preferences\GrantAction;
use Ampache\Module\Application\Preferences\QuickConnectAuthorizeAction;
use Ampache\Module\Application\Preferences\ShowAction as PreferencesShowAction;
use Ampache\Module\Application\Preferences\UpdatePreferencesAction;
use Ampache\Module\Application\Preferences\UpdateUserAction as PreferencesUpdateUserAction;
use Ampache\Module\Application\PrivateMessage\AddMessageAction;
use Ampache\Module\Application\PrivateMessage\ConfirmDeleteAction as MessageConfirmDeleteAction;
use Ampache\Module\Application\PrivateMessage\DeleteAction as MessageDeleteAction;
use Ampache\Module\Application\PrivateMessage\SetIsReadAction;
use Ampache\Module\Application\PrivateMessage\ShowAction as MessageShowAction;
use Ampache\Module\Application\PrivateMessage\ShowAddMessageAction;
use Ampache\Module\Application\Radio\CreateAction as RadioCreateAction;
use Ampache\Module\Application\Radio\ShowAction as RadioShowAction;
use Ampache\Module\Application\Radio\ShowCreateAction as RadioShowCreateAction;
use Ampache\Module\Application\Search\SaveAsPlaylistAction;
use Ampache\Module\Application\Search\SaveAsSmartPlaylistAction;
use Ampache\Module\Application\Search\SearchAction;
use Ampache\Module\Application\Search\ShowAction as SearchShowAction;
use Ampache\Module\Application\Share\CleanAction as ShareCleanAction;
use Ampache\Module\Application\Share\CreateAction as ShareCreateAction;
use Ampache\Module\Application\Share\DeleteAction as ShareDeleteAction;
use Ampache\Module\Application\Share\ExternalShareAction;
use Ampache\Module\Application\Shout\AddShoutAction;
use Ampache\Module\Application\Shout\ShowAddShoutAction;
use Ampache\Module\Application\SmartPlaylist\DeletePlaylistAction as SmartPlaylistDeleteAction;
use Ampache\Module\Application\SmartPlaylist\RefreshPlaylistAction;
use Ampache\Module\Application\SmartPlaylist\ShowAction as SmartPlaylistShowAction;
use Ampache\Module\Application\SmartPlaylist\UpdatePlaylistAction;
use Ampache\Module\Application\Song\ConfirmDeleteAction as SongConfirmDeleteAction;
use Ampache\Module\Application\Song\ShowLyricsAction;
use Ampache\Module\Application\Song\UpdateFromTagsAction as SongUpdateFromTagsAction;
use Ampache\Module\Application\Stats\AbstractGraphRendererAction;
use Ampache\Module\Application\Stats\ShareAction as StatsShareAction;
use Ampache\Module\Application\Stats\ShowAction as StatsShowAction;
use Ampache\Module\Application\Stats\ShowUserAction;
use Ampache\Module\Application\Stats\WantedAction;
use Ampache\Module\Application\Stream\AbstractStreamAction;
use Ampache\Module\Application\Stream\DownloadAction;
use Ampache\Module\Application\Update\ClearAction as UpdateClearAction;
use Ampache\Module\Application\Update\ShowAction as UpdateShowAction;
use Ampache\Module\Application\Update\UpdateAction;
use Ampache\Module\Application\Update\UpdatePluginsAction;
use Ampache\Module\Application\Upload\DefaultAction as UploadAction;
use Ampache\Module\Application\Video\ConfirmDeleteAction as VideoConfirmDeleteAction;
use Ampache\Module\Application\Video\ShowVideoAction;
use Ampache\Module\Application\WebPlayer\ShowEmbeddedAction;
use Ampache\Module\Art\Art;
use Ampache\Module\Authorization\Check\FunctionChecker;
use Ampache\Module\Authorization\GuiGatekeeper;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Query\Query;
use Ampache\Module\Database\Query\Search;
use Ampache\Module\Database\Search\WithdrawnFilter;
use Ampache\Module\Playback\Stream;
use Ampache\Module\Pow\PowService;
use Ampache\Module\QuickConnect\QuickConnectService;
use Ampache\Module\Share\ShareUiLinkRenderer;
use Ampache\Module\Shout\ShoutRenderer;
use Ampache\Module\Song\UploaderRefilingResolver;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\System\Preference;
use Ampache\Module\System\PreferencesFromRequestUpdater;
use Ampache\Module\User\NewPasswordSender;
use Ampache\Module\Util\Ui;
use Ampache\Module\Util\Upload;
use Ampache\Module\Util\ZipHandler;
use Ampache\Module\Wanted\WantedManager;
use Ampache\Plugin\AmpacheCatalogFavorites;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\playlist_object;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Ampache\Repository\Model\Wanted;
use Ampache\Repository\Model\WithdrawableTrait;
use Ampache\Repository\ShareRepository;

/**
 * Who may do what, as Ampache should enforce it: a statement of the rule, never consulted by the guards
 *
 * An action reachable from several entry points has one row per entry point. The tests run every row against its
 * guards, so a guard that does not enforce its row fails them, until the guard or the row is changed. Not all of
 * them, though:
 * - a row marked `untested:` has no probe, its guard being out of reach of a unit test;
 * - a guard of a probed row its probe cannot run is listed, with the reason, in unprobedGuards() of the test;
 * - a view of the interface no unit test can call is listed, with the reason, in interfaceUnprobed() of the test.
 *
 * Changing a right: edit the cells of its row, usually through from(), then run `composer rights:docs`. The probe
 * tests then fail wherever the code does not follow; the guards and views the row names are the places to fix.
 * The tabs that still fail run apart, with `composer tests:rights`; phpunit.xml moves a tab into the unit tests once
 * it passes.
 *
 * Adding a guard, a page or a button that checks a level or a setting:
 * - give it a row in the method of its tab, or name it in the guards of the row it serves; a view that only shows
 *   or hides what leads to the action goes in `interface:`. RightsGuardCoverageTest fails while a guard is cited
 *   nowhere; plumbing that serves no right of its own goes in its notARight() list, with the reason;
 * - add a probe under the row key (`id@entry`) in probes() of the tab's `*RightsTest`, which runs the real guard
 *   for every level and setting value; a view needing more than the generic check goes in interfaceProbes();
 * - a guard no unit test can reach gets `untested:` on its row, saying why, and its key in unprobed();
 * - run `composer rights:docs`: the documentation test fails while docs/RIGHTS.md and docs/rights.html are stale.
 */
final class RightsMatrix
{
    /** The settings that switch an entry point on: it serves nobody while all of its own are off */
    public const array ENTRY_SWITCHES = [
        Right::API => ['api_enable_3', 'api_enable_4', 'api_enable_5', 'api_enable_6', 'api_enable_8'],
        Right::SUBSONIC => ['subsonic_backend'],
        Right::JELLYFIN => ['jellyfin_backend_enable'],
        Right::DAAP => ['daap_backend'],
        Right::UPNP => ['upnp_backend'],
    ];

    /** @var ?list<Right> built once, since every page and test reads the whole matrix several times */
    private ?array $rights = null;

    /**
     * @return list<Right>
     */
    public function all(): array
    {
        if ($this->rights !== null) {
            return $this->rights;
        }

        $this->rights = [
            ...$this->library(),
            ...$this->label(),
            ...$this->upload(),
            ...$this->playback(),
            ...$this->broadcast(),
            ...$this->playlist(),
            ...$this->collection(),
            ...$this->podcast(),
            ...$this->video(),
            ...$this->share(),
            ...$this->social(),
            ...$this->account(),
            ...$this->administration(),
        ];

        return $this->rights;
    }

    /**
     * @return list<Right>
     */
    public function byCategory(RightCategoryEnum $category): array
    {
        return array_values(
            array_filter($this->all(), static fn(Right $right): bool => $right->category === $category)
        );
    }

    /**
     * The categories in the order of the matrix, one tab each
     *
     * @return list<RightCategoryEnum>
     */
    public function categories(): array
    {
        $categories = [];
        foreach ($this->all() as $right) {
            $categories[$right->category->value] = $right->category;
        }

        return array_values($categories);
    }

    /**
     * The settings holding an access level rather than a switch, with the operators that read them
     *
     * @return array<string, list<string>>
     */
    public function levelSettings(): array
    {
        $settings = [];
        foreach ($this->all() as $right) {
            foreach ($right->conditions() as $condition) {
                if (Right::isLevel($condition)) {
                    $settings[$condition[0]][$condition[1]] = $condition[1];
                }
            }
        }

        return array_map(array_values(...), $settings);
    }

    /**
     * Every setting a condition or an entry point switch reads, `config:` ones included, in alphabetical order
     *
     * @return list<string>
     */
    public function settings(): array
    {
        $settings = array_merge(...array_values(self::ENTRY_SWITCHES));
        foreach ($this->all() as $right) {
            $settings = [...$settings, ...array_column($right->conditions(), 0)];
        }

        $settings = array_values(array_unique($settings));
        sort($settings);

        return $settings;
    }

    /**
     * @return list<Right>
     */
    private function account(): array
    {
        $category = RightCategoryEnum::ACCOUNT;
        $user     = $this->from(RightRoleEnum::USER);

        $quickConnect = T_('Let a Jellyfin device sign in with a Quick Connect code');
        $lostPassword = T_('Be sent a new password by email');

        // the role is the account whose password is lost, since nobody is signed in to ask for it
        $reset                              = $this->from(RightRoleEnum::GUEST, [['config:allow_lost_password', PreferencePrerequisite::IS_ON]]);
        $reset[RightRoleEnum::ADMIN->value] = false;

        return [
            new Right(
                'account.preferences',
                $category,
                Right::WEB,
                T_('See, change and export your own preferences and account'),
                $user,
                [
                    PreferencesShowAction::class . '::run',
                    UpdatePreferencesAction::class . '::run',
                    PreferencesUpdateUserAction::class . '::run',
                    ExportPreferencesAction::class . '::run',
                ]
            ),
            new Right(
                'account.grant',
                $category,
                Right::WEB,
                T_('Link your account to an outside service such as Last.fm'),
                $user,
                [GrantAction::class . '::run']
            ),
            new Right(
                'account.quick_connect',
                $category,
                Right::WEB,
                $quickConnect,
                $user,
                [QuickConnectAuthorizeAction::class . '::run'],
                untested: 'QuickConnectAuthorizeAction::run() reads the code through QuickConnectService, a final class'
            ),
            new Right(
                'account.quick_connect',
                $category,
                Right::JELLYFIN,
                $quickConnect,
                $user,
                [
                    QuickConnectAuthorizeMethod::class . '::handle',
                    QuickConnectService::class . '::authorize',
                ],
                T_('Doing it for another user asks for the Admin level.'),
                untested: 'QuickConnectAuthorizeMethod::handle() asks QuickConnectService, a final class, whether Quick Connect is on'
            ),
            new Right(
                'account.lost_password',
                $category,
                Right::WEB,
                $lostPassword,
                $reset,
                [NewPasswordSender::class . '::send'],
                untested: 'NewPasswordSender::send() reads the last reset with User::get_user_data(), straight from the database'
            ),
            new Right(
                'account.lost_password',
                $category,
                Right::API,
                $lostPassword,
                $reset,
                [
                    LostPasswordMethod::class . '::handle',
                    NewPasswordSender::class . '::send',
                ],
                untested: 'LostPasswordMethod::handle() asks Mailer::is_mail_enabled() first, a static the test cannot set'
            ),
        ];
    }

    /**
     * @return list<Right>
     */
    private function administration(): array
    {
        $category = RightCategoryEnum::ADMIN;
        $admin    = $this->from(RightRoleEnum::ADMIN);
        $manager  = $this->from(RightRoleEnum::MANAGER);

        $users    = T_('Create, edit or delete user accounts');
        $userList = T_('See the list of users');
        $settings = T_('Change the preferences of another user, or of every user at once');
        $catalogs = T_('Add, update, clean or delete catalogs');

        return [
            new Right(
                'admin.users',
                $category,
                Right::WEB,
                $users,
                $admin,
                [
                    AbstractUserAction::class . '::run',
                    UpdateUserAction::class . '::handle',
                ],
                interface: [
                    UserListRenderer::class . '::mayAdminister',
                    AccountView::class . '::isAdmin',
                    UserListRenderer::class . '::renderRow',
                ],
            ),
            new Right(
                'admin.users',
                $category,
                Right::API,
                $users,
                $admin,
                [
                    UserCreateMethod::class . '::handle',
                    AbstractUserEditMethod::class . '::handle',
                    AbstractUserDeleteMethod::class . '::handle',
                    UserCreate4Method::class . '::handle',
                    UserDelete4Method::class . '::handle',
                    UserUpdate4Method::class . '::handle',
                    UserCreate5Method::class . '::handle',
                    UserDelete5Method::class . '::handle',
                    UserUpdate5Method::class . '::handle',
                ],
                T_('The API refuses to change the password of an admin, to delete an admin, and to delete yourself.')
            ),
            new Right(
                'admin.users',
                $category,
                Right::SUBSONIC,
                $users,
                $admin,
                [
                    UserHandler::class . '::createuser',
                    UserHandler::class . '::updateuser',
                    UserHandler::class . '::deleteuser',
                    OpenSubsonicUserHandler::class . '::createuser',
                    OpenSubsonicUserHandler::class . '::updateuser',
                    OpenSubsonicUserHandler::class . '::deleteuser',
                    UserHandler::class . '::changepassword',
                    OpenSubsonicUserHandler::class . '::changepassword',
                ],
                T_('Subsonic changes no admin and deletes neither an admin nor yourself; it sets the level only when roles are sent.')
            ),
            new Right(
                'admin.user_list',
                $category,
                Right::WEB,
                $userList,
                $admin,
                [AbstractUserAction::class . '::run']
            ),
            new Right(
                'admin.user_list',
                $category,
                Right::API,
                $userList,
                $this->from(RightRoleEnum::USER),
                [UsersMethod::class . '::handle'],
                T_('The API gives the id and name of each user only.')
            ),
            new Right(
                'admin.user_list',
                $category,
                Right::SUBSONIC,
                $userList,
                $admin,
                [UserHandler::class . '::getusers', OpenSubsonicUserHandler::class . '::getusers']
            ),
            new Right(
                'admin.preferences',
                $category,
                Right::WEB,
                $settings,
                $admin,
                [
                    AdminUpdatePreferencesAction::class . '::run',
                    Preference::class . '::update',
                    PreferencesFromRequestUpdater::class . '::update',
                    ShowPreferencesAction::class . '::run',
                    AdminAction::class . '::run',
                    ExportPreferencesAction::class . '::resolveSubject',
                    UpdatePreferencesAction::class . '::run',
                ],
                interface: [PreferencesViewFactory::class . '::create'],
            ),
            new Right(
                'admin.preferences',
                $category,
                Right::API,
                $settings,
                $admin,
                [
                    PreferenceEditMethod::class . '::handle',
                    PreferenceCreate5Method::class . '::handle',
                    PreferenceEdit5Method::class . '::handle',
                    PreferenceCreateMethod::class . '::handle',
                    PreferenceDeleteMethod::class . '::handle',
                ],
                T_('Every user at once only: the API changes nobody else alone.')
            ),
            new Right(
                'admin.catalogs',
                $category,
                Right::WEB,
                $catalogs,
                $manager,
                [
                    ShowCatalogsAction::class . '::run',
                    AbstractCatalogAction::class . '::run',
                    DeleteCatalogAction::class . '::run',
                    ClearStatsAction::class . '::run',
                    ClearNowPlayingAction::class . '::run',
                    CatalogAjaxHandler::class . '::handle',
                    Catalog::class . '::update_enabled',
                    SseApiApplication::class . '::run',
                    ShowAddCatalogAction::class . '::run',
                    ShowClearNowPlayingAction::class . '::run',
                    ShowClearStatsAction::class . '::run',
                    ShowCustomizeCatalogAction::class . '::run',
                    ShowDeleteCatalogAction::class . '::run',
                ],
                T_('Clearing the play statistics and the now playing list goes with it.'),
                interface: [IndexAjaxHandler::class . '::handle'],
            ),
            new Right(
                'admin.catalogs',
                $category,
                Right::API,
                $catalogs,
                $manager,
                [
                    CatalogAddMethod::class . '::handle',
                    AbstractCatalogActionMethod::class . '::handle',
                    CatalogDeleteMethod::class . '::handle',
                    CatalogAction4Method::class . '::handle',
                    CatalogAction5Method::class . '::handle',
                ]
            ),
            new Right(
                'admin.catalogs',
                $category,
                Right::JELLYFIN,
                $catalogs,
                $manager,
                [
                    LibraryRefreshMethod::class . '::handle',
                    ItemRefreshMethod::class . '::handle',
                ],
                T_('Jellyfin only scans the catalogs again.'),
                untested: 'an account let through has JellyfinCatalogRefresher::refreshAll() scan whatever catalog the database holds',
                interface: [JellyfinUserPolicy::class . '::build'],
            ),
            new Right(
                'admin.access',
                $category,
                Right::WEB,
                T_('Manage the access control lists'),
                $admin,
                [
                    AccessShowAction::class . '::run',
                    AddHostAction::class . '::run',
                    UpdateRecordAction::class . '::run',
                    DeleteRecordAction::class . '::run',
                    ShowAddAction::class . '::run',
                    ShowAddAdvancedAction::class . '::run',
                    ShowDeleteRecordAction::class . '::run',
                    ShowEditRecordAction::class . '::run',
                ]
            ),
            new Right(
                'admin.modules',
                $category,
                Right::WEB,
                T_('Install or remove plugins, Localplay controllers and catalog types'),
                $admin,
                [
                    ModulesShowAction::class . '::run',
                    InstallPluginAction::class . '::run',
                    UninstallPluginAction::class . '::run',
                    UpgradePluginAction::class . '::run',
                    InstallLocalplayAction::class . '::run',
                    UninstallLocalplayAction::class . '::run',
                    InstallCatalogTypeAction::class . '::run',
                    UninstallCatalogTypeAction::class . '::run',
                    ConfirmInstallCatalogType::class . '::run',
                    ConfirmInstallLocalplayAction::class . '::run',
                    ConfirmInstallPluginAction::class . '::run',
                    ConfirmUninstallCatalogType::class . '::run',
                    ConfirmUninstallLocalplayAction::class . '::run',
                    ConfirmUninstallPluginAction::class . '::run',
                    ShowCatalogTypesAction::class . '::run',
                    ShowLocalplayAction::class . '::run',
                    ShowPluginsAction::class . '::run',
                ]
            ),
            new Right(
                'admin.server',
                $category,
                Right::WEB,
                T_('See the server configuration and debug information'),
                $admin,
                [
                    ShowDebugAction::class . '::run',
                    PhpInfoShowAction::class . '::run',
                ],
                T_('Nobody, admins included, while demo mode is on.')
            ),
            new Right(
                'admin.mail',
                $category,
                Right::WEB,
                T_('Send an email to users'),
                $manager,
                [MailShowAction::class . '::run', SendMailAction::class . '::run']
            ),
            new Right(
                'admin.localplay',
                $category,
                Right::WEB,
                T_('Manage the Localplay instances'),
                $this->fromLevelSetting('localplay_level', [['allow_localplay_playback', PreferencePrerequisite::IS_ON]], lowest: RightRoleEnum::MANAGER),
                [
                    AbstractLocalPlayAction::class . '::run',
                    ShowInstancesAction::class . '::handle',
                    AddInstanceAction::class . '::handle',
                    EditInstanceAction::class . '::handle',
                    ShowAddInstanceAction::class . '::handle',
                    UpdateInstanceAction::class . '::handle',
                ],
                interface: [LocalplaySidebarView::class . '::mayManage'],
            ),
            new Right(
                'admin.catalog_filters',
                $category,
                Right::WEB,
                T_('See the list of catalog filters'),
                $this->from(RightRoleEnum::ADMIN, [['config:catalog_filter', PreferencePrerequisite::IS_ON]]),
                [
                    CatalogFilterShowAction::class . '::run',
                    AbstractFilterAction::class . '::run',
                ],
                T_('Adding, editing or deleting a filter asks for the Admin level as well.')
            ),
            new Right(
                'admin.democratic',
                $category,
                Right::WEB,
                T_('Create or manage the democratic playlists'),
                $this->from(RightRoleEnum::MANAGER, [['allow_democratic_playback', PreferencePrerequisite::IS_ON]]),
                [
                    DemocraticShowCreateAction::class . '::run',
                    DemocraticCreateAction::class . '::run',
                    DemocraticPlaybackDeleteAction::class . '::run',
                    ManageAction::class . '::run',
                    ManagePlaylistsAction::class . '::run',
                ],
                interface: [
                    DemocraticListRenderer::class . '::isAdmin',
                    DemocraticPageView::class . '::mayManage',
                ],
            ),
            new Right(
                'admin.index',
                $category,
                Right::WEB,
                T_('Enter the administration'),
                $manager,
                [AdminIndexShowAction::class . '::run']
            ),
            new Right(
                'admin.licenses',
                $category,
                Right::WEB,
                T_('Add, edit, hide or delete licenses'),
                $manager,
                [
                    LicenseShowAction::class . '::run',
                    LicenseShowCreateAction::class . '::run',
                    LicenseEditAction::class . '::run',
                    LicenseShowEditAction::class . '::run',
                    LicenseShowDeleteAction::class . '::run',
                    LicenseDeleteAction::class . '::run',
                    LicenseShowHiddenAction::class . '::run',
                ]
            ),
            new Right(
                'admin.system',
                $category,
                Right::WEB,
                T_('Clear the cache, reset the database charset, generate or write the config file'),
                $admin,
                [
                    ShowClearCacheAction::class . '::run',
                    ClearCacheAction::class . '::run',
                    ShowResetDbCharsetAction::class . '::run',
                    ResetDbCharsetAction::class . '::run',
                    GenerateConfigAction::class . '::run',
                    WriteConfigAction::class . '::run',
                ]
            ),
            new Right(
                'admin.rights',
                $category,
                Right::WEB,
                T_('See the rights of every level, or of another account'),
                $admin,
                [ShowRightsAction::class . '::run']
            ),
            new Right(
                'admin.update',
                $category,
                Right::WEB,
                T_('Update the database and the plugins'),
                $admin,
                [
                    UpdateShowAction::class . '::run',
                    UpdateAction::class . '::run',
                    UpdatePluginsAction::class . '::run',
                    UpdateClearAction::class . '::run',
                ],
                interface: [LoginDefaultAction::class . '::run'],
            ),
            new Right(
                'admin.update',
                $category,
                Right::API,
                T_('Update the database and the plugins'),
                $admin,
                [SystemUpdateMethod::class . '::handle'],
                untested: 'SystemUpdateMethod::handle() goes on to AutoUpdate::get_current_version(), a static reading the database'
            ),
            new Right(
                'admin.system_preferences',
                $category,
                Right::API,
                T_('Read the preferences of the server'),
                $admin,
                [
                    SystemPreferenceMethod::class . '::handle',
                    SystemPreferencesMethod::class . '::handle',
                    SystemPreference5Method::class . '::handle',
                    SystemPreferences5Method::class . '::handle',
                ]
            ),
            new Right(
                'admin.uploads',
                $category,
                Right::WEB,
                T_('Manage the uploads of every user'),
                $admin,
                [AbstractUploadAction::class . '::run']
            ),
            new Right(
                'admin.user_activity',
                $category,
                Right::WEB,
                T_('See when each user was last active, and from which address'),
                $admin,
                [UserListRenderer::class . '::showActivity'],
                T_('The address only while track_user_ip is on.')
            ),
            new Right(
                'admin.user_details',
                $category,
                Right::API,
                T_('See the details of another user'),
                $this->from(RightRoleEnum::ADMIN, [], true),
                [
                    UserMethod::class . '::handle',
                    User4Method::class . '::handle',
                    User5Method::class . '::handle',
                ],
                T_('Anybody else gets the public part of the account.'),
                untested: 'the method answers every account, and builds the part it leaves out from the database'
            ),
            new Right(
                'admin.user_details',
                $category,
                Right::SUBSONIC,
                T_('See the details of another user'),
                $this->from(RightRoleEnum::ADMIN, [], true),
                [
                    UserHandler::class . '::getuser',
                    OpenSubsonicUserHandler::class . '::getuser',
                    StreamingHandler::class . '::getavatar',
                    OpenSubsonicStreamingHandler::class . '::getavatar',
                ],
                untested: 'the handler looks the account up by name in the database before it compares'
            ),
            new Right(
                'admin.history',
                $category,
                Right::WEB,
                T_('Delete a play or a skip from the history of a user'),
                $admin,
                [StatsAjaxHandler::class . '::handle'],
                untested: 'StatsAjaxHandler::handle() deletes the entry with Stats::delete(), straight from the database'
            ),
        ];
    }

    /**
     * Everyone holds the right, nobody signed in included
     *
     * @return array<string, true>
     */
    private function anybody(): array
    {
        return array_fill_keys(array_column(RightRoleEnum::columns(), 'value'), true);
    }

    /**
     * @return list<Right>
     */
    private function broadcast(): array
    {
        $category = RightCategoryEnum::BROADCAST;

        return [
            new Right(
                'broadcast.start',
                $category,
                Right::WEB,
                T_('Broadcast what the web player plays'),
                $this->from(RightRoleEnum::USER, [['config:broadcast', PreferencePrerequisite::IS_ON]]),
                [PlayerAjaxHandler::class . '::handle'],
                T_('Starting or stopping the broadcast of someone else asks for the Content Manager level.'),
                untested: 'PlayerAjaxHandler::handle() creates the broadcast with Broadcast::create(), then loads it with `new Broadcast()`, straight from the database'
            ),
            new Right(
                'broadcast.delete',
                $category,
                Right::WEB,
                T_('Delete a broadcast'),
                $this->from(RightRoleEnum::CONTENT_MANAGER, [['config:broadcast', PreferencePrerequisite::IS_ON]], [['config:broadcast', PreferencePrerequisite::IS_ON]]),
                [BroadcastDeleteAction::class . '::run'],
                interface: [BroadcastRowView::class . '::mayManage'],
            ),
        ];
    }

    /**
     * @return list<Right>
     */
    private function collection(): array
    {
        $category   = RightCategoryEnum::COLLECTION;
        $ownerOnly  = $this->from(RightRoleEnum::ADMIN, [], true);
        $anyAccount = $this->from(RightRoleEnum::GUEST);

        $create = T_('Create a collection');
        $add    = T_('Add items to a collection, remove them or put them in order');
        $delete = T_('Delete a collection');

        $collaborator = T_('Users the owner lets collaborate may too.');

        return [
            new Right(
                'collection.create',
                $category,
                Right::WEB,
                $create,
                $anyAccount,
                [
                    CollectionCreateAction::class . '::run',
                    ShowCreateAction::class . '::run',
                ],
                interface: [CollectionListRenderer::class . '::mayCreate'],
            ),
            new Right(
                'collection.create',
                $category,
                Right::API,
                $create,
                $anyAccount,
                [CollectionCreate8Method::class . '::handle']
            ),
            new Right(
                'collection.create_from_list',
                $category,
                Right::WEB,
                T_('Create a collection by adding items to a new one from a list'),
                $anyAccount,
                [CollectionAjaxHandler::class . '::handle'],
                interface: [NewPlaylistDialogAdapter::class . '::getCollectionsEnabled'],
            ),
            new Right(
                'collection.add',
                $category,
                Right::WEB,
                $add,
                $ownerOnly,
                [
                    AddObjectAction::class . '::run',
                    RemoveObjectAction::class . '::run',
                    CollectionSetTrackNumbersAction::class . '::run',
                    CollectionAjaxHandler::class . '::handle',
                ],
                $collaborator
            ),
            new Right(
                'collection.add',
                $category,
                Right::API,
                $add,
                $ownerOnly,
                [CollectionAdd8Method::class . '::handle', CollectionRemove8Method::class . '::handle', CollectionEdit8Method::class . '::handle'],
                $collaborator
            ),
            new Right(
                'collection.rename',
                $category,
                Right::API,
                T_('Rename a collection or change who may see it'),
                $ownerOnly,
                [CollectionEdit8Method::class . '::handle']
            ),
            new Right(
                'collection.delete',
                $category,
                Right::WEB,
                $delete,
                $ownerOnly,
                [DeleteCollectionAction::class . '::run']
            ),
            new Right(
                'collection.delete',
                $category,
                Right::API,
                $delete,
                $ownerOnly,
                [CollectionDelete8Method::class . '::handle']
            ),
        ];
    }

    /**
     * Roles from `$lowest` up hold the right while `$when` holds; the owner follows the user unless `$owner` is given
     *
     * @param list<array{0: string, 1: string, 2?: string}> $when
     * @param bool|list<array{0: string, 1: string, 2?: string}>|null $owner
     * @return array<string, bool|list<array{0: string, 1: string, 2?: string}>>
     */
    private function from(RightRoleEnum $lowest, array $when = [], bool|array|null $owner = null): array
    {
        $granted = $when;
        if ($when === []) {
            $granted = true;
        }

        $cells = [];
        foreach (RightRoleEnum::columns() as $role) {
            $cells[$role->value] = false;
            if ($role->isAtLeast($lowest)) {
                $cells[$role->value] = $granted;
            }
        }

        if ($owner !== null) {
            $cells[RightRoleEnum::OWNER->value] = $owner;
        }

        return $cells;
    }

    /**
     * Signed-in roles from `$lowest` up hold the right while `$when` holds and `$levelSetting` lets their level through
     *
     * @param list<array{0: string, 1: string, 2?: string}> $when
     * @param string $operator Right::LEVEL_AT_MOST_OR_ZERO for a guard that lets everybody through at level 0
     * @return array<string, bool|list<array{0: string, 1: string, 2?: string}>>
     */
    private function fromLevelSetting(
        string $levelSetting,
        array $when,
        string $operator = Right::LEVEL_AT_MOST,
        RightRoleEnum $lowest = RightRoleEnum::GUEST,
    ): array {
        $cells = [];
        foreach (RightRoleEnum::columns() as $role) {
            $cells[$role->value] = false;
            if ($role->isAtLeast($lowest)) {
                $cells[$role->value] = [...$when, [$levelSetting, $operator, (string) $role->level()->value]];
            }
        }

        return $cells;
    }

    /**
     * @return list<Right>
     */
    private function label(): array
    {
        $category = RightCategoryEnum::LABEL;
        $labels   = [['config:label', PreferencePrerequisite::IS_ON]];

        return [
            new Right(
                'label.create',
                $category,
                Right::WEB,
                T_('Add a label'),
                $this->from(RightRoleEnum::CONTENT_MANAGER, $labels),
                [
                    AddLabelAction::class . '::run',
                    ShowAddLabelAction::class . '::run',
                    LabelShowAction::class . '::run',
                ],
                interface: [LabelListRenderer::class . '::mayCreate'],
            ),
            new Right(
                'label.edit',
                $category,
                Right::WEB,
                T_('Edit the details of a label'),
                $this->from(RightRoleEnum::CONTENT_MANAGER, $labels, $labels),
                [
                    EditObjectAction::class . '::handle',
                    AbstractEditAction::class . '::run',
                ],
                interface: [
                    LabelEditFormRenderer::class . '::mayEditMbid',
                    LabelShowAction::class . '::isEditable',
                ],
            ),
            new Right(
                'label.delete',
                $category,
                Right::WEB,
                T_('Delete a label'),
                $this->from(RightRoleEnum::CONTENT_MANAGER, $labels, $labels),
                [
                    LabelConfirmDeleteAction::class . '::run',
                    Catalog::class . '::can_remove',
                    LabelDeleteAction::class . '::run',
                ],
                T_('A label is no file: deleting one does not wait for files to be deletable from disk.')
            ),
        ];
    }

    /**
     * @return list<Right>
     */
    private function library(): array
    {
        $category   = RightCategoryEnum::LIBRARY;
        $uploadEdit = $this->from(RightRoleEnum::CONTENT_MANAGER, [], [['upload_allow_edit', PreferencePrerequisite::IS_ON]]);
        $deletion   = $this->removal();

        $tags     = T_('Update a song, album or artist from its file tags');
        $art      = T_('Change the art of a song, album or artist');
        $delete   = T_('Delete a song, album or artist from disk');
        $disabled = T_('See disabled songs, albums and artists');
        $manager  = $this->from(RightRoleEnum::MANAGER);

        return [
            new Right(
                'library.edit',
                $category,
                Right::WEB,
                T_('Edit the details of a song, album or artist'),
                $uploadEdit,
                [
                    AbstractEditAction::class . '::run',
                    GuiGatekeeper::class . '::mayEditUpload',
                    RefreshUpdatedAction::class . '::handle',
                    Song::class . '::_update_ext_item',
                    Song::class . '::_update_item',
                ],
                interface: [
                    AlbumEditFormRenderer::class . '::mayManage',
                    ArtistEditFormRenderer::class . '::mayManage',
                    SongEditFormRenderer::class . '::mayManage',
                    AlbumDiskViewAdapter::class . '::isEditable',
                    AlbumViewAdapter::class . '::isEditable',
                    FolderViewAdapter::class . '::isEditable',
                    SongViewAdapter::class . '::isEditable',
                    RecommendedArtistsView::class . '::renderRow',
                ],
            ),
            new Right(
                'library.lyrics',
                $category,
                Right::WEB,
                T_('Edit the lyrics of a song'),
                $uploadEdit,
                [
                    ShowLyricsAction::class . '::run',
                    GuiGatekeeper::class . '::mayEditUpload',
                    Song::class . '::update_lyrics',
                ]
            ),
            new Right(
                'library.update_from_tags',
                $category,
                Right::WEB,
                $tags,
                $uploadEdit,
                [
                    SongUpdateFromTagsAction::class . '::run',
                    AlbumUpdateFromTagsAction::class . '::run',
                    UpdateDiskFromTagsAction::class . '::run',
                    ArtistUpdateFromTagsAction::class . '::run',
                    GuiGatekeeper::class . '::mayEditUpload',
                ]
            ),
            new Right(
                'library.update_from_tags',
                $category,
                Right::API,
                $tags,
                $uploadEdit,
                [
                    AbstractUpdateFromTagsMethod::class . '::handle',
                    UpdateFromTags5Method::class . '::handle',
                    UpdateFromTags4Method::class . '::handle',
                ]
            ),
            new Right(
                'library.art',
                $category,
                Right::WEB,
                $art,
                $uploadEdit,
                [
                    AbstractArtAction::class . '::getItem',
                    Art::class . '::render',
                ],
                untested: 'AbstractArtAction::getItem() reads the item through filter_input(INPUT_GET), which a CLI run never fills, then loads it with `new`'
            ),
            new Right(
                'library.art',
                $category,
                Right::API,
                $art,
                $this->from(RightRoleEnum::MANAGER),
                [
                    AbstractUpdateArtMethod::class . '::handle',
                    UpdateArt5Method::class . '::handle',
                    UpdateArt4Method::class . '::handle',
                ],
                T_('Albums and artists only, fetched again from the art sources rather than sent.')
            ),
            new Right(
                'library.state',
                $category,
                Right::WEB,
                T_('Disable or enable a song, or every song of an album or artist'),
                $manager,
                [
                    SongAjaxHandler::class . '::handle',
                    AlbumAjaxHandler::class . '::handle',
                    ArtistAjaxHandler::class . '::handle',
                    Album::class . '::update_enabled',
                    Artist::class . '::update_enabled',
                ],
                T_('A disabled song stays in the catalog but is hidden and cannot be played.'),
                interface: [
                    AlbumViewAdapter::class . '::canToggleState',
                    ArtistRowView::class . '::canToggleState',
                    SongViewAdapter::class . '::canToggleState',
                    AbstractEditFormRenderer::class . '::mayDisable',
                ],
            ),
            new Right(
                'library.enable_disabled',
                $category,
                Right::WEB,
                T_('Enable disabled songs in bulk'),
                $manager,
                [
                    AbstractCatalogAction::class . '::run',
                    EnableDisabledAction::class . '::handle',
                    ShowDisabledAction::class . '::run',
                ],
                T_('From the list of disabled songs, in catalog administration.')
            ),
            new Right(
                'library.delete',
                $category,
                Right::WEB,
                $delete,
                $deletion,
                [
                    SongConfirmDeleteAction::class . '::run',
                    AlbumConfirmDeleteAction::class . '::run',
                    ConfirmDeleteDiskAction::class . '::run',
                    ArtistConfirmDeleteAction::class . '::run',
                    Catalog::class . '::can_remove',
                ]
            ),
            new Right(
                'library.delete',
                $category,
                Right::API,
                $delete,
                $deletion,
                [SongDeleteMethod::class . '::handle', Catalog::class . '::can_remove'],
                T_('The API deletes songs only.')
            ),
            new Right(
                'library.catalog_remove',
                $category,
                Right::API,
                T_('Remove a file from a catalog and from disk'),
                $this->from(RightRoleEnum::MANAGER, [['config:delete_from_disk', PreferencePrerequisite::IS_ON]]),
                [
                    AbstractCatalogFileMethod::class . '::handle',
                    AbstractCatalogFolderMethod::class . '::handle',
                    CatalogFile5Method::class . '::handle',
                    CatalogFile4Method::class . '::handle',
                ],
                T_('The remove task of catalog_file and catalog_folder, which deletes every song, video or episode it finds.')
            ),
            new Right(
                'library.disabled',
                $category,
                Right::WEB,
                $disabled,
                $manager,
                [
                    WithdrawnFilter::class . '::seesWithdrawn',
                    Query::class . '::_get_filter_sql',
                    WithdrawableTrait::class . '::isVisible',
                ],
                interface: [
                    CollectionItemsListRenderer::class . '::isVisible',
                    PlaylistMediaListRenderer::class . '::isVisible',
                    SongListRenderer::class . '::getSongs',
                    IndexAjaxHandler::class . '::createSongListPanelView',
                ],
            ),
            new Right(
                'library.disabled',
                $category,
                Right::API,
                $disabled,
                $manager,
                [WithdrawnFilter::class . '::seesWithdrawn']
            ),
            new Right(
                'library.disabled',
                $category,
                Right::SUBSONIC,
                $disabled,
                $this->nobody(),
                [BrowsingHandler::class . '::getsong', OpenSubsonicBrowsingHandler::class . '::getsong'],
                untested: 'BrowsingHandler::getsong() loads the song with `new Song()`, straight from the database'
            ),
            new Right(
                'library.tags',
                $category,
                Right::WEB,
                T_('Edit, merge or delete a genre'),
                $this->from(RightRoleEnum::CONTENT_MANAGER),
                [
                    TagAjaxHandler::class . '::handle',
                    TagAction::class . '::run',
                ],
                untested: 'TagAjaxHandler::handle() deletes the genre it loads with `new Tag()`, straight from the database',
                interface: [
                    TagAction::class . '::createGenreFormView',
                    GenreListRenderer::class . '::renderRow',
                ],
            ),
            new Right(
                'library.artist_info',
                $category,
                Right::WEB,
                T_('Update an artist from Last.fm or MusicBrainz'),
                $this->from(RightRoleEnum::CONTENT_MANAGER),
                [UpdateFromMusicBrainzAction::class . '::run']
            ),
            new Right(
                'library.artist_info',
                $category,
                Right::API,
                T_('Update an artist from Last.fm or MusicBrainz'),
                $this->from(RightRoleEnum::CONTENT_MANAGER),
                [
                    AbstractUpdateArtistInfoMethod::class . '::handle',
                    UpdateArtistInfo4Method::class . '::handle',
                    UpdateArtistInfo5Method::class . '::handle',
                ]
            ),
            new Right(
                'library.folder_delete',
                $category,
                Right::WEB,
                T_('Delete a folder'),
                $this->from(RightRoleEnum::MANAGER, [['config:delete_from_disk', PreferencePrerequisite::IS_ON]]),
                [
                    FolderDeleteAction::class . '::run',
                    FolderConfirmDeleteAction::class . '::run',
                ],
                T_('Only the folder leaves the database, and a catalog update brings it back.')
            ),
            new Right(
                'library.song_stats',
                $category,
                Right::WEB,
                T_('See the statistics of a song'),
                $this->from(RightRoleEnum::CONTENT_MANAGER, [], [['config:statistical_graphs', PreferencePrerequisite::IS_ON]]),
                [SongViewAdapter::class . '::canDisplayStats']
            ),
            new Right(
                'library.file_path',
                $category,
                Right::WEB,
                T_('See the path of the file of a song'),
                $manager,
                [SongViewAdapter::class . '::getProperties'],
                untested: 'SongViewAdapter::getProperties() builds every property of the song page, its catalog included'
            ),
            new Right(
                'library.wanted',
                $category,
                Right::WEB,
                T_('Accept, ignore or restore a wanted album, and remove the ones of other users'),
                $this->from(RightRoleEnum::MANAGER, [['config:wanted', PreferencePrerequisite::IS_ON]]),
                [
                    WantedManager::class . '::accept',
                    WantedManager::class . '::ignore',
                    WantedManager::class . '::restore',
                    Wanted::class . '::accept',
                    WantedAction::class . '::run',
                    IndexAjaxHandler::class . '::handle',
                ],
                untested: 'WantedManager writes the change with Dba::write() once the level is checked',
                interface: [Wanted::class . '::show_action_buttons'],
            ),
            new Right(
                'library.export',
                $category,
                Right::WEB,
                T_('Export a catalog'),
                $manager,
                [
                    ExportShowAction::class . '::run',
                    ExportAction::class . '::run',
                ]
            ),
        ];
    }

    /**
     * @return array<string, false>
     */
    private function nobody(): array
    {
        return array_fill_keys(array_column(RightRoleEnum::columns(), 'value'), false);
    }

    /**
     * @return list<Right>
     */
    private function playback(): array
    {
        $category   = RightCategoryEnum::PLAYBACK;
        $streaming  = [['allow_stream_playback', PreferencePrerequisite::IS_ON]];
        $anyAccount = $this->from(RightRoleEnum::GUEST, $streaming);
        $webPlayer  = $this->fromLevelSetting('config:webplayer_level', $streaming, Right::LEVEL_AT_MOST_OR_ZERO);
        $downloads  = [...$streaming, ['download', PreferencePrerequisite::IS_ON]];
        $anyFetch   = $this->from(RightRoleEnum::GUEST, $downloads);
        $localplay  = $this->fromLevelSetting('localplay_level', [['allow_localplay_playback', PreferencePrerequisite::IS_ON]]);
        $voting     = $this->fromLevelSetting('config:webplayer_level', [['allow_democratic_playback', PreferencePrerequisite::IS_ON]], Right::LEVEL_AT_MOST_OR_ZERO);
        $zip        = $this->from(
            RightRoleEnum::GUEST,
            [['config:allow_zip_download', PreferencePrerequisite::IS_ON], ['download', PreferencePrerequisite::IS_ON]]
        );

        $play     = T_('Play songs');
        $download = T_('Download a song file');
        $zipLabel = T_('Download a zip of several songs');
        $disabled = T_('Download a disabled song');
        $inZip    = T_('Get disabled songs inside a zip');
        $control  = T_('Control the Localplay player');
        $vote     = T_('Vote in a democratic playlist');

        $playAction = 'PlayAction::run() serves the file, and it reads filter_input(), $_SESSION and the database before it decides';

        $offline         = T_('With Allow Downloads off, clients that keep songs offline (DSub, Symfonium and the like) cannot save them, while playback is untouched.');
        $managerChecks   = T_('Nobody plays a disabled song: a manager may only download it, to check it.');
        $onTopOfZip      = T_('On top of the right to download a zip; everyone else gets the zip without them.');

        return [
            new Right(
                'playback.stream',
                $category,
                Right::WEB,
                $play,
                $webPlayer,
                [AbstractStreamAction::class . '::preCheck', PlayAction::class . '::run'],
                untested: $playAction
            ),
            new Right(
                'playback.stream',
                $category,
                Right::API,
                $play,
                $anyAccount,
                [AbstractStreamMethod::class . '::handle', PlayAction::class . '::run'],
                untested: $playAction
            ),
            new Right(
                'playback.stream',
                $category,
                Right::SUBSONIC,
                $play,
                $anyAccount,
                [
                    StreamingHandler::class . '::stream',
                    OpenSubsonicStreamingHandler::class . '::stream',
                    PlayAction::class . '::run',
                ],
                untested: $playAction
            ),
            new Right(
                'playback.stream',
                $category,
                Right::JELLYFIN,
                $play,
                $anyAccount,
                [AudioStreamMethod::class . '::handle'],
                interface: [JellyfinUserPolicy::class . '::build'],
            ),
            new Right(
                'playback.stream',
                $category,
                Right::DAAP,
                $play,
                $this->anybody(),
                [DaapApiApplication::class . '::run', Daap_Api::class . '::_check_session', Daap_Api::class . '::databases', PlayAction::class . '::run'],
                T_('DAAP knows no accounts: whoever has the DAAP password plays every song, and anybody does while it is empty.'),
                untested: 'Daap_Api is all static calls, reading the request headers and the database'
            ),
            new Right(
                'playback.stream',
                $category,
                Right::UPNP,
                $play,
                $this->anybody(),
                [ControlReplyApplication::class . '::run', Upnp_Api::class . '::itemSong', PlayAction::class . '::run'],
                T_('UPnP asks for no account: any device on the network browses the library and gets a play link for each song.'),
                untested: 'the UPnP applications are static calls that print their answer'
            ),
            new Right(
                'playback.download',
                $category,
                Right::WEB,
                $download,
                $this->fromLevelSetting('config:webplayer_level', $downloads, Right::LEVEL_AT_MOST_OR_ZERO),
                [
                    DownloadAction::class . '::run',
                    AbstractStreamAction::class . '::preCheck',
                    PlayAction::class . '::run',
                    PodcastEpisodeShowAction::class . '::run',
                ],
                untested: $playAction,
                interface: [
                    PodcastEpisodeListRenderer::class . '::renderRow',
                    VideoListRenderer::class . '::renderRow',
                ],
            ),
            new Right(
                'playback.download',
                $category,
                Right::API,
                $download,
                $anyFetch,
                [Download8Method::class . '::handle', PlayAction::class . '::run'],
                $offline,
                untested: $playAction
            ),
            new Right(
                'playback.download',
                $category,
                Right::SUBSONIC,
                $download,
                $anyFetch,
                [
                    StreamingHandler::class . '::download',
                    OpenSubsonicStreamingHandler::class . '::download',
                    PlayAction::class . '::run',
                ],
                $offline,
                untested: $playAction
            ),
            new Right(
                'playback.download',
                $category,
                Right::JELLYFIN,
                $download,
                $anyAccount,
                [AudioStreamMethod::class . '::handle'],
                T_('Jellyfin downloads through the stream itself, so the Allow Downloads preference is not checked.'),
                interface: [JellyfinUserPolicy::class . '::build'],
            ),
            new Right(
                'playback.zip',
                $category,
                Right::WEB,
                $zipLabel,
                $zip,
                [BatchAction::class . '::run', FunctionChecker::class . '::check'],
                interface: [
                    AlbumShowAction::class . '::run',
                    ShowDiskAction::class . '::run',
                    ArtistShowAction::class . '::run',
                    ShowAllSongsAction::class . '::run',
                    ShowSongsAction::class . '::run',
                    SearchAction::class . '::run',
                    RefreshPlaylistAction::class . '::run',
                    SmartPlaylistShowAction::class . '::run',
                    UpdatePlaylistAction::class . '::run',
                    ShareUiLinkRenderer::class . '::render',
                    RefreshUpdatedAction::class . '::handle',
                    AlbumDiskViewAdapter::class . '::canBatchDownload',
                    AlbumViewAdapter::class . '::canBatchDownload',
                    PlaylistFolderListRenderer::class . '::renderSearchActions',
                    SmartPlaylistListRenderer::class . '::renderRow',
                    SongListRenderer::class . '::mayBatchDownload',
                    FolderViewAdapter::class . '::canBatchDownload',
                    RightbarView::class . '::mayBatchDownload',
                    PlaylistPageView::class . '::mayBatchDownload',
                    PlaylistViewAdapter::class . '::canBatchDownload',
                ],
            ),
            new Right(
                'playback.zip',
                $category,
                Right::API,
                $zipLabel,
                $zip,
                [Download8Method::class . '::downloadZip', FunctionChecker::class . '::check']
            ),
            new Right(
                'playback.disabled_download',
                $category,
                Right::WEB,
                $disabled,
                $this->from(RightRoleEnum::MANAGER, $streaming),
                [PlayAction::class . '::run', WithdrawnFilter::class . '::seesWithdrawn'],
                $managerChecks,
                untested: $playAction
            ),
            new Right(
                'playback.disabled_download',
                $category,
                Right::API,
                $disabled,
                $this->from(RightRoleEnum::MANAGER, $streaming),
                [PlayAction::class . '::run', WithdrawnFilter::class . '::seesWithdrawn'],
                $managerChecks,
                untested: $playAction
            ),
            new Right(
                'playback.disabled_download',
                $category,
                Right::SUBSONIC,
                $disabled,
                $this->nobody(),
                [
                    StreamingHandler::class . '::download',
                    OpenSubsonicStreamingHandler::class . '::download',
                    PlayAction::class . '::run',
                ],
                untested: $playAction
            ),
            new Right(
                'playback.disabled_zip',
                $category,
                Right::WEB,
                $inZip,
                $this->from(RightRoleEnum::MANAGER),
                [ZipHandler::class . '::getMediaFiles', WithdrawnFilter::class . '::seesWithdrawn'],
                $onTopOfZip
            ),
            new Right(
                'playback.disabled_zip',
                $category,
                Right::API,
                $inZip,
                $this->from(RightRoleEnum::MANAGER),
                [ZipHandler::class . '::getMediaFiles', WithdrawnFilter::class . '::seesWithdrawn'],
                $onTopOfZip
            ),
            new Right(
                'playback.localplay',
                $category,
                Right::WEB,
                $control,
                $localplay,
                [
                    LocalPlayAjaxHandler::class . '::handle',
                    LocalPlayShowPlaylistAction::class . '::handle',
                ],
                T_('The Localplay pages follow the same rule.'),
                interface: [
                    LocalplaySidebarView::class . '::isEnabled',
                    LocalplaySidebarView::class . '::mayUse',
                    SidebarViewFactory::class . '::createSidebarView',
                ],
            ),
            new Right(
                'playback.localplay',
                $category,
                Right::API,
                $control,
                $localplay,
                [
                    LocalplayMethod::class . '::handle',
                    LocalplaySongsMethod::class . '::handle',
                    Localplay5Method::class . '::handle',
                    Localplay4Method::class . '::handle',
                    Localplay3Method::class . '::handle',
                ]
            ),
            new Right(
                'playback.localplay',
                $category,
                Right::SUBSONIC,
                $control,
                $localplay,
                [
                    PlaybackStateHandler::class . '::jukeboxcontrol',
                    OpenSubsonicPlaybackStateHandler::class . '::jukeboxcontrol',
                    OpenSubsonic_Json_Data::class . '::_getUser',
                    OpenSubsonic_Xml_Data::class . '::addUser',
                    Subsonic_Json_Data::class . '::_getUser',
                    Subsonic_Xml_Data::class . '::addUser',
                ]
            ),
            new Right(
                'playback.democratic_vote',
                $category,
                Right::WEB,
                $vote,
                $voting,
                [
                    DemocraticPlaybackAjaxHandler::class . '::handle',
                    ShowPlaylistAction::class . '::run',
                ]
            ),
            new Right(
                'playback.democratic_vote',
                $category,
                Right::API,
                $vote,
                $voting,
                [DemocraticMethod::class . '::handle', Democratic4Method::class . '::handle', Democratic3Method::class . '::handle']
            ),
            new Right(
                'playback.now_playing_others',
                $category,
                Right::WEB,
                T_('See what every other user plays and played'),
                $this->from(RightRoleEnum::ADMIN),
                [
                    Stream::class . '::get_now_playing',
                    Stats::class . '::get_recently_played',
                ],
                T_('Anybody else sees the users who allow it in allow_personal_info_now and allow_personal_info_recent.'),
                untested: 'both lists are read from the database',
                interface: [RecentlyPlayedView::class . '::isAdmin'],
            ),
            new Right(
                'playback.random_search',
                $category,
                Right::WEB,
                T_('Play a smart playlist in random order'),
                $this->from(RightRoleEnum::GUEST),
                [SearchAjaxHandler::class . '::handle'],
                T_('Whoever may see the smart playlist.')
            ),
            new Right(
                'playback.mark_played',
                $category,
                Right::WEB,
                T_('Mark a podcast episode or a video as played by playing it'),
                $this->from(RightRoleEnum::USER),
                [
                    Podcast_Episode::class . '::set_played',
                    Video::class . '::update_played',
                ],
                untested: 'both write the play to the database'
            ),
            new Right(
                'playback.pow_exempt',
                $category,
                Right::WEB,
                T_('Download without solving the proof of work'),
                $this->fromLevelSetting('config:pow_exempt_level', []),
                [PowService::class . '::isRequired'],
                T_('Only while pow_mode is all: in guest mode every signed-in user is spared it.')
            ),
        ];
    }

    /**
     * @return list<Right>
     */
    private function playlist(): array
    {
        $category   = RightCategoryEnum::PLAYLIST;
        $ownerOnly  = $this->from(RightRoleEnum::ADMIN, [], true);
        $anyAccount = $this->from(RightRoleEnum::GUEST);

        $create = T_('Create a playlist or a smart playlist');
        $rename = T_('Rename a playlist or change who may see it');
        $add    = T_('Add songs to a playlist or remove them');
        $delete = T_('Delete a playlist or a smart playlist');
        $open   = T_('Open a private playlist');

        $created      = 'Playlist::create() writes to the database straight away, with no check before it';
        $loaded       = 'the playlist is loaded with `new Playlist()`, straight from the database';
        $collaborator = T_('Users the owner lets collaborate may too.');

        return [
            new Right(
                'playlist.create',
                $category,
                Right::WEB,
                $create,
                $anyAccount,
                [
                    PlaylistCreateAction::class . '::run',
                    SaveAsSmartPlaylistAction::class . '::run',
                    SaveAsPlaylistAction::class . '::run',
                    ImportPlaylistAction::class . '::run',
                    PlaylistAjaxHandler::class . '::handle',
                    PlaylistShowCreateAction::class . '::run',
                ],
                T_('A playlist made by adding songs to a new one from a list is public.'),
                interface: [
                    PlaylistListRenderer::class . '::mayAdd',
                    SmartPlaylistListRenderer::class . '::mayCreate',
                    AlbumListRenderer::class . '::renderRow',
                    ArtistListRenderer::class . '::renderRow',
                    CollectionItemsListRenderer::class . '::mayAdd',
                    FolderListRenderer::class . '::mayUse',
                    GenreListRenderer::class . '::renderRow',
                    LabelListRenderer::class . '::renderRow',
                    PlaylistMediaListRenderer::class . '::mayAdd',
                    SongListRenderer::class . '::mayAdd',
                    RightbarView::class . '::mayAdd',
                    IndexShowAction::class . '::run',
                    MashupShowAction::class . '::run',
                    ShowEmbeddedAction::class . '::run',
                    NowPlayingSongRowView::class . '::showLinks',
                    NowPlayingVideoRowView::class . '::showLinks',
                    SearchShowAction::class . '::run',
                    SearchAction::class . '::run',
                    FolderShowAction::class . '::run',
                    RadioShowAction::class . '::run',
                ],
            ),
            new Right(
                'playlist.create',
                $category,
                Right::API,
                $create,
                $anyAccount,
                [
                    PlaylistCreateMethod::class . '::handle',
                    PlaylistCreate5Method::class . '::handle',
                    PlaylistCreate4Method::class . '::handle',
                    PlaylistCreate3Method::class . '::handle',
                    SmartlistCreate8Method::class . '::handle',
                ],
                untested: $created
            ),
            new Right(
                'playlist.create',
                $category,
                Right::SUBSONIC,
                $create,
                $anyAccount,
                [PlaylistHandler::class . '::createplaylist', OpenSubsonicPlaylistHandler::class . '::createplaylist'],
                T_('Subsonic creates playlists only, and makes them public.'),
                untested: $created
            ),
            new Right(
                'playlist.create',
                $category,
                Right::JELLYFIN,
                $create,
                $anyAccount,
                [CreatePlaylistMethod::class . '::handle'],
                T_('Jellyfin creates playlists only.'),
                untested: $created
            ),
            new Right(
                'playlist.rename',
                $category,
                Right::WEB,
                $rename,
                $ownerOnly,
                [
                    playlist_object::class . '::update',
                    playlist_object::class . '::canWrite',
                    playlist_object::class . '::has_access',
                ],
                T_('Giving a playlist to another user asks for the Admin level.')
            ),
            new Right(
                'playlist.rename',
                $category,
                Right::API,
                $rename,
                $ownerOnly,
                [PlaylistEditMethod::class . '::handle', PlaylistEdit5Method::class . '::handle', PlaylistEdit4Method::class . '::handle']
            ),
            new Right(
                'playlist.rename',
                $category,
                Right::SUBSONIC,
                $rename,
                $ownerOnly,
                [PlaylistHandler::class . '::updateplaylist', OpenSubsonicPlaylistHandler::class . '::updateplaylist'],
                untested: $loaded
            ),
            new Right(
                'playlist.rename',
                $category,
                Right::JELLYFIN,
                $rename,
                $ownerOnly,
                [JellyfinPlaylistMethod::class . '::handle'],
                untested: $loaded
            ),
            new Right(
                'playlist.add',
                $category,
                Right::WEB,
                $add,
                $ownerOnly,
                [
                    AddSongAction::class . '::run',
                    PlaylistAjaxHandler::class . '::handle',
                ],
                $collaborator,
                interface: [
                    PlaylistPageView::class . '::mayReorder',
                    SongViewAdapter::class . '::canBeReordered',
                    SongViewAdapter::class . '::canEditPlaylist',
                ],
            ),
            new Right(
                'playlist.add',
                $category,
                Right::API,
                $add,
                $ownerOnly,
                [AbstractPlaylistAddMethod::class . '::handle'],
                $collaborator
            ),
            new Right(
                'playlist.add',
                $category,
                Right::SUBSONIC,
                $add,
                $ownerOnly,
                [PlaylistHandler::class . '::updateplaylist', OpenSubsonicPlaylistHandler::class . '::updateplaylist'],
                $collaborator,
                untested: $loaded
            ),
            new Right(
                'playlist.add',
                $category,
                Right::JELLYFIN,
                $add,
                $ownerOnly,
                [PlaylistItemsMethod::class . '::handle'],
                $collaborator,
                untested: $loaded
            ),
            new Right(
                'playlist.delete',
                $category,
                Right::WEB,
                $delete,
                $ownerOnly,
                [DeletePlaylistAction::class . '::run', SmartPlaylistDeleteAction::class . '::run', BrowseAjaxHandler::class . '::handle']
            ),
            new Right(
                'playlist.delete',
                $category,
                Right::API,
                $delete,
                $ownerOnly,
                [PlaylistDeleteMethod::class . '::handle', SmartlistDeleteMethod::class . '::handle']
            ),
            new Right(
                'playlist.delete',
                $category,
                Right::SUBSONIC,
                $delete,
                $ownerOnly,
                [PlaylistHandler::class . '::deleteplaylist', OpenSubsonicPlaylistHandler::class . '::deleteplaylist'],
                untested: $loaded
            ),
            new Right(
                'playlist.delete',
                $category,
                Right::JELLYFIN,
                $delete,
                $ownerOnly,
                [ItemDeleteMethod::class . '::handle'],
                T_('Jellyfin deletes playlists only.'),
                untested: $loaded,
                interface: [JellyfinUserPolicy::class . '::build'],
            ),
            new Right(
                'playlist.open',
                $category,
                Right::API,
                $open,
                $ownerOnly,
                [PlaylistMethod::class . '::handle', SmartlistMethod::class . '::handle'],
                T_('A public playlist is open to every account; a private one to its collaborators too.')
            ),
            new Right(
                'playlist.folder',
                $category,
                Right::WEB,
                T_('Create, rename and sort your own playlist folders'),
                $anyAccount,
                [
                    PlaylistFolderAction::class . '::run',
                    PlaylistFolderShowCreateAction::class . '::run',
                    PlaylistFolderCreateAction::class . '::run',
                    PlaylistFolderShowEditAction::class . '::run',
                    PlaylistFolderEditAction::class . '::run',
                    SetSortOrderAction::class . '::run',
                ],
                interface: [PlaylistFolderListRenderer::class . '::mayCreate'],
            ),
            new Right(
                'playlist.folder',
                $category,
                Right::API,
                T_('Create, rename and sort your own playlist folders'),
                $anyAccount,
                [
                    PlaylistFolderCreate8Method::class . '::handle',
                    PlaylistFolderEdit8Method::class . '::handle',
                ]
            ),
            new Right(
                'playlist.folder_public',
                $category,
                Right::WEB,
                T_('Make a playlist folder public'),
                $this->from(RightRoleEnum::CONTENT_MANAGER),
                [
                    PlaylistFolderShowCreateAction::class . '::run',
                    PlaylistFolderCreateAction::class . '::run',
                    PlaylistFolderShowEditAction::class . '::run',
                    PlaylistFolderEditAction::class . '::run',
                ],
                untested: 'the actions save the folder through the repository, which writes it to the database'
            ),
            new Right(
                'playlist.folder_public',
                $category,
                Right::API,
                T_('Make a playlist folder public'),
                $this->from(RightRoleEnum::CONTENT_MANAGER),
                [
                    PlaylistFolderCreate8Method::class . '::handle',
                    PlaylistFolderEdit8Method::class . '::handle',
                ]
            ),
            new Right(
                'playlist.open',
                $category,
                Right::WEB,
                $open,
                $ownerOnly,
                [
                    PlaylistListRenderer::class . '::getPlaylists',
                    Playlist::class . '::get_playlist_array',
                    Playlist::class . '::get_playlists',
                    Search::class . '::get_search_array',
                    Search::class . '::get_searches',
                ],
                T_('A public playlist is open to every account; a private one to its collaborators too.'),
                untested: 'the playlists are listed from the database'
            ),
            new Right(
                'playlist.open',
                $category,
                Right::SUBSONIC,
                $open,
                $ownerOnly,
                [
                    PlaylistHandler::class . '::getplaylists',
                    OpenSubsonicPlaylistHandler::class . '::getplaylists',
                ],
                T_('A public playlist is open to every account; a private one to its collaborators too.'),
                untested: 'the playlists are listed from the database'
            ),
            new Right(
                'playlist.open',
                $category,
                Right::JELLYFIN,
                $open,
                $ownerOnly,
                [ItemsMethod::class . '::allPlaylists'],
                T_('A public playlist is open to every account; a private one to its collaborators too.'),
                untested: 'the playlists are listed from the database'
            ),
        ];
    }

    /**
     * @return list<Right>
     */
    private function podcast(): array
    {
        $category       = RightCategoryEnum::PODCAST;
        $podcasts       = [['config:podcast', PreferencePrerequisite::IS_ON]];
        $radio          = [['config:live_stream', PreferencePrerequisite::IS_ON]];
        $manager        = $this->from(RightRoleEnum::MANAGER, $podcasts);
        $contentManager = $this->from(RightRoleEnum::CONTENT_MANAGER, $podcasts);
        $stations       = $this->from(RightRoleEnum::CONTENT_MANAGER, $radio);

        $subscribe     = T_('Subscribe to a podcast');
        $sync          = T_('Fetch the new episodes of a podcast');
        $syncEpisode   = T_('Download a podcast episode to the server');
        $delete        = T_('Delete a podcast and its episodes');
        $deleteEpisode = T_('Delete a podcast episode');
        $createRadio   = T_('Add a radio station');
        $editRadio     = T_('Edit a radio station');
        $deleteRadio   = T_('Delete a radio station');
        $editPodcast   = T_('Edit the details of a podcast');

        $catalogs = 'an account let through is only told apart by the catalogs the handler then reads from the database';
        $dialog   = [EditObjectAction::class . '::handle', AbstractEditAction::class . '::run'];

        return [
            new Right(
                'podcast.subscribe',
                $category,
                Right::WEB,
                $subscribe,
                $manager,
                [
                    PodcastCreateAction::class . '::run',
                    ImportPodcastsAction::class . '::run',
                    PodcastShowCreateAction::class . '::run',
                    ShowImportPodcastsAction::class . '::run',
                ],
                T_('One feed at a time, or many from an OPML file.'),
                interface: [PodcastListRenderer::class . '::mayManage'],
            ),
            new Right(
                'podcast.subscribe',
                $category,
                Right::API,
                $subscribe,
                $manager,
                [PodcastCreateMethod::class . '::handle', PodcastCreate4Method::class . '::handle']
            ),
            new Right(
                'podcast.subscribe',
                $category,
                Right::SUBSONIC,
                $subscribe,
                $manager,
                [PodcastHandler::class . '::createpodcastchannel', OpenSubsonicPodcastHandler::class . '::createpodcastchannel'],
                untested: $catalogs
            ),
            new Right(
                'podcast.edit',
                $category,
                Right::WEB,
                $editPodcast,
                $contentManager,
                $dialog,
                interface: [
                    PodcastListRenderer::class . '::renderRow',
                    PodcastShowAction::class . '::run',
                ],
            ),
            new Right(
                'podcast.edit',
                $category,
                Right::API,
                $editPodcast,
                $contentManager,
                [PodcastEditMethod::class . '::handle', PodcastEdit4Method::class . '::handle'],
            ),
            new Right(
                'podcast.sync',
                $category,
                Right::WEB,
                $sync,
                $contentManager,
                [UpdateFromFeedAction::class . '::run'],
                T_('Through the Update from feed link.')
            ),
            new Right(
                'podcast.sync_button',
                $category,
                Right::WEB,
                T_('Fetch the new episodes of a podcast with its Sync button'),
                $contentManager,
                [PodcastAjaxHandler::class . '::handle']
            ),
            new Right(
                'podcast.sync',
                $category,
                Right::API,
                $sync,
                $contentManager,
                [UpdatePodcastMethod::class . '::handle', UpdatePodcast4Method::class . '::handle']
            ),
            new Right(
                'podcast.sync',
                $category,
                Right::SUBSONIC,
                $sync,
                $contentManager,
                [PodcastHandler::class . '::refreshpodcasts', OpenSubsonicPodcastHandler::class . '::refreshpodcasts'],
                T_('Subsonic fetches every podcast at once.')
            ),
            new Right(
                'podcast.sync_episode',
                $category,
                Right::WEB,
                $syncEpisode,
                $contentManager,
                [PodcastAjaxHandler::class . '::handle']
            ),
            new Right(
                'podcast.sync_episode',
                $category,
                Right::API,
                $syncEpisode,
                $contentManager,
                [PodcastEpisodeUpdate8Method::class . '::handle']
            ),
            new Right(
                'podcast.sync_episode',
                $category,
                Right::SUBSONIC,
                $syncEpisode,
                $contentManager,
                [PodcastHandler::class . '::downloadpodcastepisode', OpenSubsonicPodcastHandler::class . '::downloadpodcastepisode'],
                untested: 'PodcastHandler::downloadpodcastepisode() loads the episode with `new Podcast_Episode()`, straight from the database, right after the check'
            ),
            new Right(
                'podcast.delete',
                $category,
                Right::WEB,
                $delete,
                $manager,
                [
                    PodcastConfirmDeleteAction::class . '::run',
                    PodcastDeleteAction::class . '::run',
                ],
                interface: [
                    PodcastListRenderer::class . '::renderRow',
                    PodcastShowAction::class . '::run',
                ],
            ),
            new Right(
                'podcast.delete',
                $category,
                Right::API,
                $delete,
                $manager,
                [
                    PodcastDeleteMethod::class . '::handle',
                    PodcastDelete4Method::class . '::handle',
                ]
            ),
            new Right(
                'podcast.delete',
                $category,
                Right::SUBSONIC,
                $delete,
                $manager,
                [PodcastHandler::class . '::deletepodcastchannel', OpenSubsonicPodcastHandler::class . '::deletepodcastchannel']
            ),
            new Right(
                'podcast.delete_episode',
                $category,
                Right::WEB,
                $deleteEpisode,
                $manager,
                [EpisodeConfirmDeleteAction::class . '::run', Catalog::class . '::can_remove'],
                T_('An episode is a file the server fetched: deleting one does not wait for files to be deletable from disk.')
            ),
            new Right(
                'podcast.delete_episode',
                $category,
                Right::API,
                $deleteEpisode,
                $manager,
                [PodcastEpisodeDeleteMethod::class . '::handle', PodcastEpisodeDelete4Method::class . '::handle']
            ),
            new Right(
                'podcast.delete_episode',
                $category,
                Right::SUBSONIC,
                $deleteEpisode,
                $manager,
                [PodcastHandler::class . '::deletepodcastepisode', OpenSubsonicPodcastHandler::class . '::deletepodcastepisode']
            ),
            new Right(
                'podcast.radio_create',
                $category,
                Right::WEB,
                $createRadio,
                $stations,
                [
                    RadioCreateAction::class . '::run',
                    RadioShowCreateAction::class . '::run',
                ],
                interface: [LiveStreamListRenderer::class . '::mayManage'],
            ),
            new Right(
                'podcast.radio_create',
                $category,
                Right::API,
                $createRadio,
                $stations,
                [LiveStreamCreateMethod::class . '::handle']
            ),
            new Right(
                'podcast.radio_create',
                $category,
                Right::SUBSONIC,
                $createRadio,
                $stations,
                [InternetRadioHandler::class . '::createinternetradiostation', OpenSubsonicInternetRadioHandler::class . '::createinternetradiostation'],
                untested: $catalogs
            ),
            new Right(
                'podcast.radio_edit',
                $category,
                Right::WEB,
                $editRadio,
                $stations,
                $dialog,
                interface: [LiveStreamListRenderer::class . '::renderRow'],
            ),
            new Right(
                'podcast.radio_edit',
                $category,
                Right::API,
                $editRadio,
                $stations,
                [LiveStreamEditMethod::class . '::handle'],
            ),
            new Right(
                'podcast.radio_edit',
                $category,
                Right::SUBSONIC,
                $editRadio,
                $stations,
                [InternetRadioHandler::class . '::updateinternetradiostation', OpenSubsonicInternetRadioHandler::class . '::updateinternetradiostation']
            ),
            new Right(
                'podcast.radio_delete',
                $category,
                Right::WEB,
                $deleteRadio,
                $stations,
                [BrowseAjaxHandler::class . '::handle'],
                untested: 'BrowseAjaxHandler::handle() reads the item from $_REQUEST and loads it with `new`',
                interface: [LiveStreamListRenderer::class . '::renderRow'],
            ),
            new Right(
                'podcast.radio_delete',
                $category,
                Right::API,
                $deleteRadio,
                $stations,
                [LiveStreamDeleteMethod::class . '::handle']
            ),
            new Right(
                'podcast.radio_delete',
                $category,
                Right::SUBSONIC,
                $deleteRadio,
                $stations,
                [InternetRadioHandler::class . '::deleteinternetradiostation', OpenSubsonicInternetRadioHandler::class . '::deleteinternetradiostation']
            ),
            new Right(
                'podcast.export',
                $category,
                Right::WEB,
                T_('Export your podcast subscriptions as OPML'),
                $this->from(RightRoleEnum::USER, $podcasts),
                [ExportPodcastsAction::class . '::run']
            ),
        ];
    }

    /**
     * The rule of Catalog::can_remove(): a manager, or the uploader allowed to remove, and only while files may be
     * deleted from disk
     *
     * @param list<array{0: string, 1: string, 2?: string}> $when
     * @return array<string, bool|list<array{0: string, 1: string, 2?: string}>>
     */
    private function removal(array $when = []): array
    {
        $fromDisk = [...$when, ['config:delete_from_disk', PreferencePrerequisite::IS_ON]];

        return $this->from(RightRoleEnum::MANAGER, $fromDisk, [...$fromDisk, ['upload_allow_remove', PreferencePrerequisite::IS_ON]]);
    }

    /**
     * @return list<Right>
     */
    private function share(): array
    {
        $category   = RightCategoryEnum::SHARE;
        $sharing    = [['share', PreferencePrerequisite::IS_ON]];
        $anyAccount = $this->from(RightRoleEnum::GUEST, $sharing);
        $offered    = $this->fromLevelSetting('share_access_level', $sharing);
        $ownShares  = $this->from(RightRoleEnum::MANAGER, $sharing, $sharing);

        $create = T_('Share a song, album, artist or playlist through a link');
        $delete = T_('Delete a share');
        $list   = T_('See the list of your shares');

        return [
            new Right(
                'share.create',
                $category,
                Right::WEB,
                $create,
                $offered,
                [ShareCreateAction::class . '::run'],
                interface: [
                    AmpacheCatalogFavorites::class . '::display_home',
                    AlbumDiskViewAdapter::class . '::canShare',
                    AlbumViewAdapter::class . '::canShare',
                    FolderViewAdapter::class . '::canShare',
                    PlaylistViewAdapter::class . '::canShare',
                    SongViewAdapter::class . '::canShare',
                ],
            ),
            new Right(
                'share.create',
                $category,
                Right::API,
                $create,
                $offered,
                [AbstractShareCreateMethod::class . '::handle', ShareCreate5Method::class . '::handle', ShareCreate4Method::class . '::handle']
            ),
            new Right(
                'share.create',
                $category,
                Right::SUBSONIC,
                $create,
                $offered,
                [ShareHandler::class . '::createshare', OpenSubsonicShareHandler::class . '::createshare'],
                untested: 'ShareHandler::createshare() loads the shared item with `new`, straight from the database, before it reads the setting'
            ),
            new Right(
                'share.external',
                $category,
                Right::WEB,
                T_('Share through an external service'),
                $offered,
                [ExternalShareAction::class . '::run'],
                interface: [ShareLineView::class . '::isOfferedTo'],
            ),
            new Right(
                'share.list',
                $category,
                Right::WEB,
                $list,
                $anyAccount,
                [
                    StatsShareAction::class . '::run',
                    ShareRepository::class . '::getIdsByUser',
                ],
                untested: 'Stats\\ShareAction::run() prints the page header first and defines constants a second run cannot'
            ),
            new Right(
                'share.list',
                $category,
                Right::SUBSONIC,
                $list,
                $anyAccount,
                [ShareHandler::class . '::getshares', OpenSubsonicShareHandler::class . '::getshares']
            ),
            new Right(
                'share.edit',
                $category,
                Right::API,
                T_('Change what a share allows and when it expires'),
                $ownShares,
                [
                    ShareEditMethod::class . '::handle',
                    ShareEdit4Method::class . '::handle',
                    Share::class . '::isAccessible',
                    ShareRepository::class . '::update',
                ]
            ),
            new Right(
                'share.delete',
                $category,
                Right::WEB,
                $delete,
                $ownShares,
                [ShareDeleteAction::class . '::run', Share::class . '::isAccessible'],
                interface: [Share::class . '::show_action_buttons'],
            ),
            new Right(
                'share.delete',
                $category,
                Right::API,
                $delete,
                $ownShares,
                [ShareDeleteMethod::class . '::handle', ShareDelete4Method::class . '::handle', Share::class . '::isAccessible']
            ),
            new Right(
                'share.delete',
                $category,
                Right::SUBSONIC,
                $delete,
                $ownShares,
                [ShareHandler::class . '::deleteshare', OpenSubsonicShareHandler::class . '::deleteshare', Share::class . '::isAccessible']
            ),
            new Right(
                'share.clean',
                $category,
                Right::WEB,
                T_('Remove the expired shares of every user'),
                $this->from(RightRoleEnum::MANAGER, $sharing),
                [ShareCleanAction::class . '::run']
            ),
            new Right(
                'share.download',
                $category,
                Right::WEB,
                T_('Let the people a share is sent to download it'),
                $this->fromLevelSetting('share_access_level', [...$sharing, ['download', PreferencePrerequisite::IS_ON]]),
                [Share::class . '::is_valid'],
                untested: 'Share::is_valid() checks a share loaded from the database',
                interface: [
                    AddShareView::class . '::showDownload',
                    ShareEditFormRenderer::class . '::showDownload',
                ],
            ),
        ];
    }

    /**
     * @return list<Right>
     */
    private function social(): array
    {
        $category = RightCategoryEnum::SOCIAL;
        $ratings  = $this->from(RightRoleEnum::GUEST, [['config:ratings', PreferencePrerequisite::IS_ON]]);
        $sociable = [['config:sociable', PreferencePrerequisite::IS_ON]];

        $sociableUser = $this->from(RightRoleEnum::USER, $sociable);

        $rate    = T_('Rate a song, album, artist or playlist');
        $flag    = T_('Mark a song, album, artist or playlist as a favorite');
        $message = T_('Send a private message');
        $follow  = T_('Follow another user');

        $ajax     = 'DefaultAjaxHandler::handle() reads the item from filter_input() and the session user from Core, then writes with `new Rating()`';
        $subsonic = 'RatingHandler writes with `new Rating()` or `new Userflag()`, straight to the database, with no check before it';

        return [
            new Right(
                'social.rate',
                $category,
                Right::WEB,
                $rate,
                $ratings,
                [
                    DefaultAjaxHandler::class . '::handle',
                    User::class . '::is_registered',
                    IndexAjaxHandler::class . '::createRandomAlbumsView',
                ],
                untested: $ajax,
                interface: [
                    NowPlayingSongRowView::class . '::showRatings',
                    NowPlayingSongRowView::class . '::showUserBlock',
                ],
            ),
            new Right(
                'social.rate',
                $category,
                Right::API,
                $rate,
                $ratings,
                [AbstractRateMethod::class . '::handle', Rate5Method::class . '::handle', Rate4Method::class . '::handle', Rate3Method::class . '::handle']
            ),
            new Right(
                'social.rate',
                $category,
                Right::SUBSONIC,
                $rate,
                $ratings,
                [RatingHandler::class . '::setrating', OpenSubsonicRatingHandler::class . '::setrating'],
                untested: $subsonic
            ),
            new Right(
                'social.rate',
                $category,
                Right::JELLYFIN,
                $rate,
                $ratings,
                [RatingMethod::class . '::handle']
            ),
            new Right(
                'social.flag',
                $category,
                Right::WEB,
                $flag,
                $ratings,
                [
                    DefaultAjaxHandler::class . '::handle',
                    User::class . '::is_registered',
                ],
                untested: $ajax,
                interface: [Ui::class . '::showHeader'],
            ),
            new Right(
                'social.flag',
                $category,
                Right::API,
                $flag,
                $ratings,
                [AbstractFlagMethod::class . '::handle', Flag5Method::class . '::handle', Flag4Method::class . '::handle']
            ),
            new Right(
                'social.flag',
                $category,
                Right::SUBSONIC,
                $flag,
                $ratings,
                [RatingHandler::class . '::star', OpenSubsonicRatingHandler::class . '::star'],
                untested: $subsonic
            ),
            new Right(
                'social.flag',
                $category,
                Right::JELLYFIN,
                $flag,
                $ratings,
                [FavoriteMethod::class . '::handle']
            ),
            new Right(
                'social.shout',
                $category,
                Right::WEB,
                T_('Post a comment on a song, album or artist'),
                $sociableUser,
                [AddShoutAction::class . '::run'],
                T_('Reading the comments asks for the sociable setting as well.'),
                interface: [
                    ShowAddShoutAction::class . '::run',
                    ShoutRenderer::class . '::render',
                    AlbumDiskViewAdapter::class . '::canPostShout',
                    AlbumViewAdapter::class . '::canPostShout',
                    FolderViewAdapter::class . '::canPostShout',
                    SongViewAdapter::class . '::canPostShout',
                ],
            ),
            new Right(
                'social.shout_delete',
                $category,
                Right::WEB,
                T_('Delete a comment'),
                $this->from(RightRoleEnum::ADMIN, [], true),
                [
                    ShoutDeleteAction::class . '::run',
                    ShoutShowAction::class . '::run',
                    ShowDeleteAction::class . '::run',
                ]
            ),
            new Right(
                'social.shout_edit',
                $category,
                Right::WEB,
                T_('Edit the comments of others'),
                $this->from(RightRoleEnum::ADMIN),
                [
                    EditShoutAction::class . '::run',
                    ShowEditAction::class . '::run',
                ]
            ),
            new Right(
                'social.message',
                $category,
                Right::WEB,
                $message,
                $sociableUser,
                [
                    AddMessageAction::class . '::run',
                    ShowAddMessageAction::class . '::run',
                ]
            ),
            new Right(
                'social.message',
                $category,
                Right::SUBSONIC,
                $message,
                $sociableUser,
                [ChatHandler::class . '::addchatmessage', OpenSubsonicChatHandler::class . '::addchatmessage'],
                T_('Through the chat, which every user reads.')
            ),
            new Right(
                'social.follow',
                $category,
                Right::WEB,
                $follow,
                $sociableUser,
                [UserAjaxHandler::class . '::handle'],
                untested: 'UserAjaxHandler::handle() loads the user to follow with `new User()`, straight from the database, right after the check',
                interface: [UserListRenderer::class . '::isSociable'],
            ),
            new Right(
                'social.follow',
                $category,
                Right::API,
                $follow,
                $sociableUser,
                [
                    AbstractToggleFollowMethod::class . '::handle',
                    ToggleFollow5Method::class . '::handle',
                    ToggleFollow4Method::class . '::handle',
                    ToggleFollow3Method::class . '::handle',
                ],
                T_('Nobody follows themselves.')
            ),
            new Right(
                'social.record_play',
                $category,
                Right::API,
                T_('Record a play in the history of another user'),
                $this->from(RightRoleEnum::ADMIN),
                [AbstractRecordPlayMethod::class . '::handle', RecordPlay5Method::class . '::handle', RecordPlay4Method::class . '::handle']
            ),
            new Right(
                'social.message_read',
                $category,
                Right::WEB,
                T_('Read, mark as read and delete your private messages'),
                $sociableUser,
                [
                    MessageShowAction::class . '::run',
                    SetIsReadAction::class . '::run',
                    MessageConfirmDeleteAction::class . '::run',
                    MessageDeleteAction::class . '::run',
                ]
            ),
            new Right(
                'social.stats',
                $category,
                Right::WEB,
                T_('See the statistics of the server and the graphs of other users'),
                $this->from(RightRoleEnum::CONTENT_MANAGER),
                [
                    StatsShowAction::class . '::run',
                    AbstractGraphRendererAction::class . '::renderGraph',
                ],
                T_('Every user sees their own statistics and graphs.'),
                interface: [ShowUserAction::class . '::run'],
            ),
        ];
    }

    /**
     * @return list<Right>
     */
    private function upload(): array
    {
        $category = RightCategoryEnum::UPLOAD;
        $send     = $this->fromLevelSetting('upload_access_level', [['allow_upload', PreferencePrerequisite::IS_ON]]);
        $label    = T_('Upload files to the library');

        return [
            new Right(
                'upload.send',
                $category,
                Right::WEB,
                $label,
                $send,
                [
                    UploadAction::class . '::run',
                    Upload::class . '::process',
                ]
            ),
            new Right(
                'upload.send',
                $category,
                Right::API,
                $label,
                $send,
                [Upload8Method::class . '::handle']
            ),
            new Right(
                'upload.refile',
                $category,
                Right::WEB,
                T_('File an uploaded song under another artist or album'),
                $this->from(RightRoleEnum::CONTENT_MANAGER, [], [['upload_allow_edit', PreferencePrerequisite::IS_ON]]),
                [EditObjectAction::class . '::handle', UploaderRefilingResolver::class . '::resolve'],
                T_('An uploader only picks among the artists and albums they uploaded; a content manager picks any.')
            ),
            new Right(
                'upload.new_genres',
                $category,
                Right::WEB,
                T_('Create genres by uploading a file that names them'),
                $this->from(RightRoleEnum::CONTENT_MANAGER),
                [Song::class . '::insert'],
                T_('Anybody else who uploads is kept to the genres that already exist.'),
                untested: 'Song::insert() writes the song to the database'
            ),
        ];
    }

    /**
     * @return list<Right>
     */
    private function video(): array
    {
        $category = RightCategoryEnum::VIDEO;
        $videos   = [['allow_video', PreferencePrerequisite::IS_ON]];
        $see      = T_('See the videos');

        return [
            new Right(
                'video.see',
                $category,
                Right::WEB,
                $see,
                $this->from(RightRoleEnum::GUEST, $videos),
                [ShowVideoAction::class . '::run'],
                untested: 'ShowVideoAction::run() loads the video with `new Video()` from filter_input(), straight from the database'
            ),
            new Right(
                'video.see',
                $category,
                Right::API,
                $see,
                $this->from(RightRoleEnum::GUEST, $videos),
                [VideoMethod::class . '::handle', VideosMethod::class . '::handle', DeletedVideosMethod::class . '::handle', Videos5Method::class . '::handle']
            ),
            new Right(
                'video.see',
                $category,
                Right::SUBSONIC,
                $see,
                $this->from(RightRoleEnum::GUEST, $videos),
                [BrowsingHandler::class . '::getvideos', OpenSubsonicBrowsingHandler::class . '::getvideos'],
                untested: 'BrowsingHandler::getvideos() reads the videos with Catalog::get_videos(), straight from the database'
            ),
            new Right(
                'video.edit',
                $category,
                Right::WEB,
                T_('Edit the details of a video'),
                $this->from(RightRoleEnum::CONTENT_MANAGER, $videos),
                [
                    EditObjectAction::class . '::handle',
                    AbstractEditAction::class . '::run',
                ],
                interface: [VideoListRenderer::class . '::renderRow'],
            ),
            new Right(
                'video.delete',
                $category,
                Right::WEB,
                T_('Delete a video from disk'),
                $this->removal($videos),
                [VideoConfirmDeleteAction::class . '::run', Catalog::class . '::can_remove'],
                untested: 'Video\\ConfirmDeleteAction::run() loads the video with `new Video()` from filter_input(), straight from the database'
            ),
        ];
    }
}
