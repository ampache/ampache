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

use Ampache\Gui\Partial\ShareLineView;
use Ampache\Gui\Preferences\PreferencePrerequisite;
use Ampache\Module\Api\Ajax\Handler\BrowseAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\CollectionAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\DefaultAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\DemocraticPlaybackAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\LocalPlayAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\PlayerAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\PlaylistAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\PodcastAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\SongAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\UserAjaxHandler;
use Ampache\Module\Api\Daap_Api;
use Ampache\Module\Api\DaapApiApplication;
use Ampache\Module\Api\Edit\AbstractEditAction;
use Ampache\Module\Api\Edit\EditObjectAction;
use Ampache\Module\Api\Jellyfin\Method\Items\ItemDeleteMethod;
use Ampache\Module\Api\Jellyfin\Method\Items\ItemRefreshMethod;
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
use Ampache\Module\Api\Method\AbstractUpdateArtMethod;
use Ampache\Module\Api\Method\AbstractUpdateFromTagsMethod;
use Ampache\Module\Api\Method\AbstractUserDeleteMethod;
use Ampache\Module\Api\Method\AbstractUserEditMethod;
use Ampache\Module\Api\Method\Api3\Democratic3Method;
use Ampache\Module\Api\Method\Api3\Localplay3Method;
use Ampache\Module\Api\Method\Api3\PlaylistCreate3Method;
use Ampache\Module\Api\Method\Api3\Rate3Method;
use Ampache\Module\Api\Method\Api3\ToggleFollow3Method;
use Ampache\Module\Api\Method\Api4\CatalogFile4Method;
use Ampache\Module\Api\Method\Api4\Democratic4Method;
use Ampache\Module\Api\Method\Api4\Flag4Method;
use Ampache\Module\Api\Method\Api4\Localplay4Method;
use Ampache\Module\Api\Method\Api4\PlaylistCreate4Method;
use Ampache\Module\Api\Method\Api4\PlaylistEdit4Method;
use Ampache\Module\Api\Method\Api4\PodcastCreate4Method;
use Ampache\Module\Api\Method\Api4\PodcastEpisodeDelete4Method;
use Ampache\Module\Api\Method\Api4\Rate4Method;
use Ampache\Module\Api\Method\Api4\RecordPlay4Method;
use Ampache\Module\Api\Method\Api4\ShareCreate4Method;
use Ampache\Module\Api\Method\Api4\ShareDelete4Method;
use Ampache\Module\Api\Method\Api4\ShareEdit4Method;
use Ampache\Module\Api\Method\Api4\ToggleFollow4Method;
use Ampache\Module\Api\Method\Api4\UpdateArt4Method;
use Ampache\Module\Api\Method\Api4\UpdateFromTags4Method;
use Ampache\Module\Api\Method\Api4\UpdatePodcast4Method;
use Ampache\Module\Api\Method\Api5\CatalogFile5Method;
use Ampache\Module\Api\Method\Api5\Flag5Method;
use Ampache\Module\Api\Method\Api5\Localplay5Method;
use Ampache\Module\Api\Method\Api5\PlaylistCreate5Method;
use Ampache\Module\Api\Method\Api5\PlaylistEdit5Method;
use Ampache\Module\Api\Method\Api5\Rate5Method;
use Ampache\Module\Api\Method\Api5\RecordPlay5Method;
use Ampache\Module\Api\Method\Api5\ShareCreate5Method;
use Ampache\Module\Api\Method\Api5\ToggleFollow5Method;
use Ampache\Module\Api\Method\Api5\UpdateArt5Method;
use Ampache\Module\Api\Method\Api5\UpdateFromTags5Method;
use Ampache\Module\Api\Method\Api5\Videos5Method;
use Ampache\Module\Api\Method\Api8\CollectionAdd8Method;
use Ampache\Module\Api\Method\Api8\CollectionCreate8Method;
use Ampache\Module\Api\Method\Api8\CollectionDelete8Method;
use Ampache\Module\Api\Method\Api8\CollectionEdit8Method;
use Ampache\Module\Api\Method\Api8\CollectionRemove8Method;
use Ampache\Module\Api\Method\Api8\Download8Method;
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
use Ampache\Module\Api\Method\PlaylistCreateMethod;
use Ampache\Module\Api\Method\PlaylistDeleteMethod;
use Ampache\Module\Api\Method\PlaylistEditMethod;
use Ampache\Module\Api\Method\PlaylistMethod;
use Ampache\Module\Api\Method\PodcastCreateMethod;
use Ampache\Module\Api\Method\PodcastDeleteMethod;
use Ampache\Module\Api\Method\PodcastEditMethod;
use Ampache\Module\Api\Method\PodcastEpisodeDeleteMethod;
use Ampache\Module\Api\Method\PreferenceEditMethod;
use Ampache\Module\Api\Method\ShareDeleteMethod;
use Ampache\Module\Api\Method\ShareEditMethod;
use Ampache\Module\Api\Method\SmartlistDeleteMethod;
use Ampache\Module\Api\Method\SmartlistMethod;
use Ampache\Module\Api\Method\SongDeleteMethod;
use Ampache\Module\Api\Method\UpdatePodcastMethod;
use Ampache\Module\Api\Method\UserCreateMethod;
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
use Ampache\Module\Api\Upnp\ControlReplyApplication;
use Ampache\Module\Api\Upnp_Api;
use Ampache\Module\Application\Admin\Access\AddHostAction;
use Ampache\Module\Application\Admin\Access\DeleteRecordAction;
use Ampache\Module\Application\Admin\Access\ShowAction as AccessShowAction;
use Ampache\Module\Application\Admin\Access\UpdateRecordAction;
use Ampache\Module\Application\Admin\Catalog\AbstractCatalogAction;
use Ampache\Module\Application\Admin\Catalog\ClearNowPlayingAction;
use Ampache\Module\Application\Admin\Catalog\ClearStatsAction;
use Ampache\Module\Application\Admin\Catalog\DeleteCatalogAction;
use Ampache\Module\Application\Admin\Catalog\EnableDisabledAction;
use Ampache\Module\Application\Admin\Catalog\ShowCatalogsAction;
use Ampache\Module\Application\Admin\Filter\ShowAction as CatalogFilterShowAction;
use Ampache\Module\Application\Admin\Mail\SendMailAction;
use Ampache\Module\Application\Admin\Mail\ShowAction as MailShowAction;
use Ampache\Module\Application\Admin\Modules\InstallCatalogTypeAction;
use Ampache\Module\Application\Admin\Modules\InstallLocalplayAction;
use Ampache\Module\Application\Admin\Modules\InstallPluginAction;
use Ampache\Module\Application\Admin\Modules\ShowAction as ModulesShowAction;
use Ampache\Module\Application\Admin\Modules\UninstallCatalogTypeAction;
use Ampache\Module\Application\Admin\Modules\UninstallLocalplayAction;
use Ampache\Module\Application\Admin\Modules\UninstallPluginAction;
use Ampache\Module\Application\Admin\Modules\UpgradePluginAction;
use Ampache\Module\Application\Admin\Shout\DeleteAction as ShoutDeleteAction;
use Ampache\Module\Application\Admin\Shout\EditShoutAction;
use Ampache\Module\Application\Admin\System\ShowDebugAction;
use Ampache\Module\Application\Admin\User\AbstractUserAction;
use Ampache\Module\Application\Album\ConfirmDeleteAction as AlbumConfirmDeleteAction;
use Ampache\Module\Application\Album\ConfirmDeleteDiskAction;
use Ampache\Module\Application\Album\UpdateDiskFromTagsAction;
use Ampache\Module\Application\Album\UpdateFromTagsAction as AlbumUpdateFromTagsAction;
use Ampache\Module\Application\Art\AbstractArtAction;
use Ampache\Module\Application\Artist\ConfirmDeleteAction as ArtistConfirmDeleteAction;
use Ampache\Module\Application\Artist\UpdateFromTagsAction as ArtistUpdateFromTagsAction;
use Ampache\Module\Application\Batch\DefaultAction as BatchAction;
use Ampache\Module\Application\Broadcast\DeleteAction as BroadcastDeleteAction;
use Ampache\Module\Application\Collection\AddObjectAction;
use Ampache\Module\Application\Collection\CreateAction as CollectionCreateAction;
use Ampache\Module\Application\Collection\DeleteCollectionAction;
use Ampache\Module\Application\Collection\RemoveObjectAction;
use Ampache\Module\Application\Collection\SetTrackNumbersAction as CollectionSetTrackNumbersAction;
use Ampache\Module\Application\DemocraticPlayback\CreateAction as DemocraticCreateAction;
use Ampache\Module\Application\DemocraticPlayback\ShowCreateAction as DemocraticShowCreateAction;
use Ampache\Module\Application\Label\AddLabelAction;
use Ampache\Module\Application\Label\ConfirmDeleteAction as LabelConfirmDeleteAction;
use Ampache\Module\Application\LocalPlay\AbstractLocalPlayAction;
use Ampache\Module\Application\LocalPlay\ShowInstancesAction;
use Ampache\Module\Application\Playback\PlayAction;
use Ampache\Module\Application\Playlist\AddSongAction;
use Ampache\Module\Application\Playlist\CreateAction as PlaylistCreateAction;
use Ampache\Module\Application\Playlist\DeletePlaylistAction;
use Ampache\Module\Application\Playlist\ImportPlaylistAction;
use Ampache\Module\Application\Podcast\ConfirmDeleteAction as PodcastConfirmDeleteAction;
use Ampache\Module\Application\Podcast\CreateAction as PodcastCreateAction;
use Ampache\Module\Application\Podcast\ImportPodcastsAction;
use Ampache\Module\Application\Podcast\UpdateFromFeedAction;
use Ampache\Module\Application\PodcastEpisode\ConfirmDeleteAction as EpisodeConfirmDeleteAction;
use Ampache\Module\Application\Preferences\AdminUpdatePreferencesAction;
use Ampache\Module\Application\PrivateMessage\AddMessageAction;
use Ampache\Module\Application\Radio\CreateAction as RadioCreateAction;
use Ampache\Module\Application\Search\SaveAsPlaylistAction;
use Ampache\Module\Application\Search\SaveAsSmartPlaylistAction;
use Ampache\Module\Application\Share\CleanAction as ShareCleanAction;
use Ampache\Module\Application\Share\CreateAction as ShareCreateAction;
use Ampache\Module\Application\Share\DeleteAction as ShareDeleteAction;
use Ampache\Module\Application\Share\ExternalShareAction;
use Ampache\Module\Application\Shout\AddShoutAction;
use Ampache\Module\Application\SmartPlaylist\DeletePlaylistAction as SmartPlaylistDeleteAction;
use Ampache\Module\Application\Song\ConfirmDeleteAction as SongConfirmDeleteAction;
use Ampache\Module\Application\Song\ShowLyricsAction;
use Ampache\Module\Application\Song\UpdateFromTagsAction as SongUpdateFromTagsAction;
use Ampache\Module\Application\Stats\ShareAction as StatsShareAction;
use Ampache\Module\Application\Stream\AbstractStreamAction;
use Ampache\Module\Application\Stream\DownloadAction;
use Ampache\Module\Application\Upload\DefaultAction as UploadAction;
use Ampache\Module\Application\Video\ConfirmDeleteAction as VideoConfirmDeleteAction;
use Ampache\Module\Application\Video\ShowVideoAction;
use Ampache\Module\Authorization\Check\FunctionChecker;
use Ampache\Module\Authorization\GuiGatekeeper;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Search\WithdrawnFilter;
use Ampache\Module\Song\UploaderRefilingResolver;
use Ampache\Module\Util\ZipHandler;
use Ampache\Repository\Model\playlist_object;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\User;

/**
 * Who may do what, as Ampache should enforce it: a statement of the rule, never consulted by the guards
 *
 * An action reachable from several entry points has one row per entry point. The tests run every row against its
 * guard, so a guard that does not enforce its row fails them, until the guard or the row is changed.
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

    /**
     * @return list<Right>
     */
    public function all(): array
    {
        return [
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
            ...$this->administration(),
        ];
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
            foreach ($right->cells as $cell) {
                foreach ((is_array($cell)) ? $cell : [] as $condition) {
                    if (Right::isLevel($condition)) {
                        $settings[$condition[0]][$condition[1]] = $condition[1];
                    }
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
            foreach ($right->cells as $cell) {
                if (is_array($cell)) {
                    $settings = [...$settings, ...array_column($cell, 0)];
                }
            }
        }

        $settings = array_values(array_unique($settings));
        sort($settings);

        return $settings;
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
                [AbstractUserAction::class . '::run']
            ),
            new Right(
                'admin.users',
                $category,
                Right::API,
                $users,
                $admin,
                [UserCreateMethod::class . '::handle', AbstractUserEditMethod::class . '::handle', AbstractUserDeleteMethod::class . '::handle'],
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
                [AdminUpdatePreferencesAction::class . '::run']
            ),
            new Right(
                'admin.preferences',
                $category,
                Right::API,
                $settings,
                $admin,
                [PreferenceEditMethod::class . '::handle'],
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
                ],
                T_('Clearing the play statistics and the now playing list goes with it.')
            ),
            new Right(
                'admin.catalogs',
                $category,
                Right::API,
                $catalogs,
                $manager,
                [CatalogAddMethod::class . '::handle', AbstractCatalogActionMethod::class . '::handle', CatalogDeleteMethod::class . '::handle']
            ),
            new Right(
                'admin.catalogs',
                $category,
                Right::JELLYFIN,
                $catalogs,
                $manager,
                [LibraryRefreshMethod::class . '::handle', ItemRefreshMethod::class . '::handle'],
                T_('Jellyfin only scans the catalogs again.'),
                untested: 'an account let through has JellyfinCatalogRefresher::refreshAll() scan whatever catalog the database holds'
            ),
            new Right(
                'admin.access',
                $category,
                Right::WEB,
                T_('Manage the access control lists'),
                $admin,
                [AccessShowAction::class . '::run', AddHostAction::class . '::run', UpdateRecordAction::class . '::run', DeleteRecordAction::class . '::run']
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
                ]
            ),
            new Right(
                'admin.server',
                $category,
                Right::WEB,
                T_('See the server configuration and debug information'),
                $admin,
                [ShowDebugAction::class . '::run'],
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
                [AbstractLocalPlayAction::class . '::run', ShowInstancesAction::class . '::handle']
            ),
            new Right(
                'admin.catalog_filters',
                $category,
                Right::WEB,
                T_('See the list of catalog filters'),
                $this->from(RightRoleEnum::ADMIN, [['config:catalog_filter', PreferencePrerequisite::IS_ON]]),
                [CatalogFilterShowAction::class . '::run'],
                T_('Adding, editing or deleting a filter asks for the Admin level as well.')
            ),
            new Right(
                'admin.democratic',
                $category,
                Right::WEB,
                T_('Create or manage the democratic playlists'),
                $this->from(RightRoleEnum::MANAGER, [['allow_democratic_playback', PreferencePrerequisite::IS_ON]]),
                [DemocraticShowCreateAction::class . '::run', DemocraticCreateAction::class . '::run']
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
                [BroadcastDeleteAction::class . '::run']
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
                [CollectionCreateAction::class . '::run']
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
                [CollectionAjaxHandler::class . '::handle']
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
            if ($role !== RightRoleEnum::ANONYMOUS && $role->level()->value >= $lowest->level()->value) {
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
            if ($role !== RightRoleEnum::ANONYMOUS && $role->level()->value >= $lowest->level()->value) {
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
                [AddLabelAction::class . '::run']
            ),
            new Right(
                'label.edit',
                $category,
                Right::WEB,
                T_('Edit the details of a label'),
                $this->from(RightRoleEnum::CONTENT_MANAGER, $labels, $labels),
                [EditObjectAction::class . '::handle', AbstractEditAction::class . '::run']
            ),
            new Right(
                'label.delete',
                $category,
                Right::WEB,
                T_('Delete a label'),
                $this->from(RightRoleEnum::CONTENT_MANAGER, $labels, $labels),
                [LabelConfirmDeleteAction::class . '::run', Catalog::class . '::can_remove'],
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
                [AbstractEditAction::class . '::run', GuiGatekeeper::class . '::mayEditUpload']
            ),
            new Right(
                'library.lyrics',
                $category,
                Right::WEB,
                T_('Edit the lyrics of a song'),
                $uploadEdit,
                [ShowLyricsAction::class . '::run', GuiGatekeeper::class . '::mayEditUpload']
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
                [AbstractArtAction::class . '::getItem'],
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
                T_('Disable or enable a song'),
                $manager,
                [SongAjaxHandler::class . '::handle'],
                T_('A disabled song stays in the catalog but is hidden and cannot be played.')
            ),
            new Right(
                'library.enable_disabled',
                $category,
                Right::WEB,
                T_('Enable disabled songs in bulk'),
                $manager,
                [AbstractCatalogAction::class . '::run', EnableDisabledAction::class . '::handle'],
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
                [WithdrawnFilter::class . '::seesWithdrawn']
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
                [AudioStreamMethod::class . '::handle']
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
                [DownloadAction::class . '::run', AbstractStreamAction::class . '::preCheck', PlayAction::class . '::run'],
                untested: $playAction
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
                T_('Jellyfin downloads through the stream itself, so the Allow Downloads preference is not checked.')
            ),
            new Right(
                'playback.zip',
                $category,
                Right::WEB,
                $zipLabel,
                $zip,
                [BatchAction::class . '::run', FunctionChecker::class . '::check']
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
                [LocalPlayAjaxHandler::class . '::handle'],
                T_('The Localplay pages follow the same rule.')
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
                [PlaybackStateHandler::class . '::jukeboxcontrol', OpenSubsonicPlaybackStateHandler::class . '::jukeboxcontrol']
            ),
            new Right(
                'playback.democratic_vote',
                $category,
                Right::WEB,
                $vote,
                $voting,
                [DemocraticPlaybackAjaxHandler::class . '::handle']
            ),
            new Right(
                'playback.democratic_vote',
                $category,
                Right::API,
                $vote,
                $voting,
                [DemocraticMethod::class . '::handle', Democratic4Method::class . '::handle', Democratic3Method::class . '::handle']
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
                ],
                T_('A playlist made by adding songs to a new one from a list is public.')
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
                [playlist_object::class . '::update'],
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
                [AddSongAction::class . '::run', PlaylistAjaxHandler::class . '::handle'],
                $collaborator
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
                untested: $loaded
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
                [PodcastCreateAction::class . '::run', ImportPodcastsAction::class . '::run'],
                T_('One feed at a time, or many from an OPML file.')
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
                $dialog
            ),
            new Right(
                'podcast.edit',
                $category,
                Right::API,
                $editPodcast,
                $contentManager,
                [PodcastEditMethod::class . '::handle']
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
                [PodcastConfirmDeleteAction::class . '::run']
            ),
            new Right(
                'podcast.delete',
                $category,
                Right::API,
                $delete,
                $manager,
                [PodcastDeleteMethod::class . '::handle']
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
                [RadioCreateAction::class . '::run']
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
                $dialog
            ),
            new Right(
                'podcast.radio_edit',
                $category,
                Right::API,
                $editRadio,
                $stations,
                [LiveStreamEditMethod::class . '::handle']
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
                untested: 'BrowseAjaxHandler::handle() reads the item from $_REQUEST and loads it with `new`'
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
                [ShareCreateAction::class . '::run']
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
                [ExternalShareAction::class . '::run', ShareLineView::class . '::isOfferedTo']
            ),
            new Right(
                'share.list',
                $category,
                Right::WEB,
                $list,
                $anyAccount,
                [StatsShareAction::class . '::run'],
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
                [ShareEditMethod::class . '::handle', ShareEdit4Method::class . '::handle', Share::class . '::isAccessible']
            ),
            new Right(
                'share.delete',
                $category,
                Right::WEB,
                $delete,
                $ownShares,
                [ShareDeleteAction::class . '::run', Share::class . '::isAccessible']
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
                [DefaultAjaxHandler::class . '::handle', User::class . '::is_registered'],
                untested: $ajax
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
                [DefaultAjaxHandler::class . '::handle', User::class . '::is_registered'],
                untested: $ajax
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
                T_('Reading the comments asks for the sociable setting as well.')
            ),
            new Right(
                'social.shout_delete',
                $category,
                Right::WEB,
                T_('Delete a comment'),
                $this->from(RightRoleEnum::ADMIN, [], true),
                [ShoutDeleteAction::class . '::run']
            ),
            new Right(
                'social.shout_edit',
                $category,
                Right::WEB,
                T_('Edit the comments of others'),
                $this->from(RightRoleEnum::ADMIN),
                [EditShoutAction::class . '::run']
            ),
            new Right(
                'social.message',
                $category,
                Right::WEB,
                $message,
                $sociableUser,
                [AddMessageAction::class . '::run']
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
                untested: 'UserAjaxHandler::handle() loads the user to follow with `new User()`, straight from the database, right after the check'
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
                [UploadAction::class . '::run']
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
                [EditObjectAction::class . '::handle', AbstractEditAction::class . '::run']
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
