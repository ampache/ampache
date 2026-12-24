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

namespace Ampache\Gui\User;

use Ampache\Config\AmpConfig;
use Ampache\Gui\Stats\RecentlyPlayedView;
use Ampache\Gui\View\AbstractView;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Playback\Stream;
use Ampache\Module\Playback\Tmp_Playlist;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\System\Plugin\Plugin;
use Ampache\Module\System\Plugin\PluginTypeEnum;
use Ampache\Module\System\Preference;
use Ampache\Module\User\Activity\Useractivity;
use Ampache\Module\User\Activity\UserActivityRendererInterface;
use Ampache\Module\User\Following\UserFollowStateRendererInterface;
use Ampache\Module\Util\Upload;
use Ampache\Plugin\PluginDisplayUserFieldInterface;
use Ampache\Repository\Model\displayable_item;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ShownItemInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use Override;

/**
 * A user's public page: their details and the tabbed play history, uploads, lists and timeline.
 */
final class UserPageView extends AbstractView
{
    private ?displayable_item $nowPlayingMedia = null;
    private bool $nowPlayingResolved           = false;

    /**
     * @param array<int> $following
     * @param array<int> $followers
     * @param array<int> $activities
     */
    public function __construct(
        private readonly User $client,
        private readonly ?User $currentUser,
        private readonly array $following,
        private readonly array $followers,
        private readonly array $activities,
        private readonly BrowseFactoryInterface $browseFactory,
        private readonly UserActivityRendererInterface $userActivityRenderer,
        private readonly UserFollowStateRendererInterface $userFollowStateRenderer,
        private readonly LibraryItemLoaderInterface $libraryItemLoader,
        private readonly UserPlaylistRepositoryInterface $userPlaylistRepository,
        private readonly StatsListBuilderInterface $statsListBuilder,
        private readonly string $webPath,
        private readonly bool $mayUse,
        private readonly bool $mayManage,
        private readonly bool $isAdmin,
    ) {}

    public function createBrowse(): Browse
    {
        return $this->browseFactory->create();
    }

    public function getActivities(): string
    {
        if (!Preference::get_by_user($this->getClientId(), 'allow_personal_info_recent')) {
            return '';
        }

        Useractivity::build_cache($this->activities);
        $viewer = $this->currentUser ?? new User(-1);
        $output = '';
        foreach ($this->activities as $activityId) {
            $output .= $this->userActivityRenderer->show(new Useractivity($activityId), $viewer);
        }

        return $output;
    }

    public function getAdminPath(): string
    {
        return AmpConfig::get_web_path('/admin');
    }

    public function getAvatar(): string
    {
        return $this->client->get_f_avatar('f_avatar');
    }

    public function getClient(): User
    {
        return $this->client;
    }

    public function getClientId(): int
    {
        return $this->client->getId();
    }

    public function getCreateDate(): string
    {
        return ($this->client->create_date) ? get_datetime((int) $this->client->create_date) : T_('Unknown');
    }

    /**
     * @return array<int>
     */
    public function getFollowers(): array
    {
        return $this->followers;
    }

    /**
     * @return array<int>
     */
    public function getFollowing(): array
    {
        return $this->following;
    }

    public function getFollowState(): string
    {
        return ($this->currentUser instanceof User)
            ? $this->userFollowStateRenderer->render($this->client, $this->currentUser)
            : '';
    }

    public function getFullname(): string
    {
        return (string) $this->client->get_fullname();
    }

    public function getLastSeen(): string
    {
        if (!Preference::get_by_user($this->getClientId(), 'allow_personal_info_time')) {
            return T_('Never');
        }

        return ($this->client->last_seen) ? get_datetime($this->client->last_seen) : T_('Never');
    }

    public function getNowPlayingLink(): string
    {
        return $this->resolveNowPlayingMedia()?->get_f_link() ?? '';
    }

    public function getNowPlayingParentLink(): string
    {
        return $this->resolveNowPlayingMedia()?->get_f_parent_link() ?? '';
    }

    /**
     * @return array<int>
     */
    public function getPlaylistIds(): array
    {
        return $this->client->get_playlists($this->isSelf() || $this->isAdmin);
    }

    public function getPlayQueues(): string
    {
        return new PlayQueuesView($this->userPlaylistRepository, $this->libraryItemLoader, $this->client->getId())->render();
    }

    /**
     * The widgets a plugin contributes to a user's page, already rendered.
     *
     * @return list<string>
     */
    public function getPluginFields(): array
    {
        if (!$this->currentUser instanceof User || !AmpConfig::get('sociable')) {
            return [];
        }

        $fields = [];
        foreach (Plugin::get_plugins(PluginTypeEnum::USER_FIELD_WIDGET) as $name) {
            $plugin = new Plugin($name);
            if ($plugin->_plugin instanceof PluginDisplayUserFieldInterface && $plugin->load($this->client)) {
                ob_start();
                $plugin->_plugin->display_user_field();
                $fields[] = (string) ob_get_clean();
            }
        }

        return $fields;
    }

    /**
     * The recently played and skipped lists, already configured for this user.
     */
    public function getRecentlyPlayed(): RecentlyPlayedViewFactoryResult
    {
        $allTypes   = (bool) AmpConfig::get('home_recently_played_all');
        $objectType = 'song';
        if ($allTypes) {
            $objectType = null;
        }

        // read as the viewer, so a user who keeps their recent plays private is not listed to others
        $data = $this->statsListBuilder->plays(
            $this->currentUser,
            'stream',
            $objectType,
            $this->getClientId()
        );
        RecentlyPlayedView::warm($data);

        return new RecentlyPlayedViewFactoryResult($allTypes, $data);
    }

    /**
     * @return list<array{object_id: int, user: int, object_type: string, date: int, agent: string, geo_latitude: ?float, geo_longitude: ?float, geo_name: ?string, user_recent: int, user_time: int, activity_id: int}>
     */
    public function getRecentlySkipped(): array
    {
        $data = $this->statsListBuilder->plays($this->currentUser, 'skip', 'song', $this->getClientId());
        RecentlyPlayedView::warm($data);

        return $data;
    }

    /**
     * @return array<int, array{object_type: mixed, object_id: int}>
     */
    public function getTemporaryPlaylistItems(): array
    {
        $listId = Tmp_Playlist::get_from_username((string) $this->client->username);
        if (!$listId) {
            return [];
        }

        /** @var array<int, array{object_type: mixed, object_id: int}> $items */
        $items = new Tmp_Playlist($listId)->get_items();

        return $items;
    }

    public function getUploadsSql(): string
    {
        return Catalog::get_uploads_sql('artist', $this->getClientId());
    }

    public function getUsage(): string
    {
        return $this->client->get_f_usage();
    }

    public function getUsername(): string
    {
        return (string) $this->client->username;
    }

    public function getWebPath(): string
    {
        return $this->webPath;
    }

    public function getWrappedYear(): string
    {
        return date('Y') ?: '';
    }

    public function hasNowPlayingMedia(): bool
    {
        return $this->resolveNowPlayingMedia() instanceof displayable_item;
    }

    public function isAdmin(): bool
    {
        return $this->isAdmin;
    }

    public function isOnline(): bool
    {
        return $this->client->is_logged_in() && $this->client->is_online();
    }

    public function isSelf(): bool
    {
        return $this->currentUser instanceof User && $this->getClientId() === $this->currentUser->getId();
    }

    public function itemLink(mixed $objectType, int $objectId): string
    {
        $item = $this->libraryItemLoader->load($objectType, $objectId);

        $hidden = $item instanceof ShownItemInterface && !$item->isShownTo($this->currentUser);

        return ($item instanceof displayable_item && !$hidden) ? $item->get_f_link() : '';
    }

    public function mayManage(): bool
    {
        return $this->mayManage;
    }

    public function mayUpload(): bool
    {
        return Upload::can_upload($this->currentUser);
    }

    public function mayUse(): bool
    {
        return $this->mayUse;
    }

    public function showGraphs(): bool
    {
        return (bool) AmpConfig::get('statistical_graphs');
    }

    public function showNowPlaying(): bool
    {
        return (bool) AmpConfig::get('use_now_playing_embedded');
    }

    public function showPlayQueues(): bool
    {
        return $this->isSelf();
    }

    public function showSociable(): bool
    {
        return (bool) AmpConfig::get('sociable');
    }

    public function showWrapped(): bool
    {
        if (!AmpConfig::get('show_wrapped')) {
            return false;
        }

        return $this->isSelf() || (bool) Preference::get_by_user($this->getClientId(), 'allow_personal_info_recent');
    }

    #[Override]
    protected function templateFile(): string
    {
        return $this->findTemplate('user/user.phtml');
    }

    /**
     * The song or video this user is currently streaming, if any and if the viewer is allowed to see it.
     * `Stream::get_now_playing()` already applies the `allow_personal_info_now` preference and catalog access.
     */
    private function resolveNowPlayingMedia(): ?displayable_item
    {
        if (!$this->nowPlayingResolved) {
            $this->nowPlayingResolved = true;
            foreach (Stream::get_now_playing($this->getClientId()) as $item) {
                if ($item['media'] instanceof displayable_item) {
                    $this->nowPlayingMedia = $item['media'];
                    break;
                }
            }
        }

        return $this->nowPlayingMedia;
    }
}
