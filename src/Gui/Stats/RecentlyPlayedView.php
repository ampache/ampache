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

namespace Ampache\Gui\Stats;

use Ampache\Config\AmpConfig;
use Ampache\Gui\View\AbstractView;
use Ampache\Module\Api\Ajax;
use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\System\Core;
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Module\Util\Rss\Type\RssFeedTypeEnum;
use Ampache\Module\Util\Ui;
use Ampache\Repository\Model\Live_Stream;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Override;

/**
 * The recently played, recently played (all types) and recently skipped lists.
 *
 * They were three near-identical templates that each carried their own copy of the interval formatter, and
 * each left the agent cell unclosed whenever the agent string was empty.
 */
final class RecentlyPlayedView extends AbstractView
{
    /**
     * @param array<int, array{user: int, object_type: string, object_id: int, agent: string, user_recent: int, user_time: int, date?: null|int, activity_id: int}> $data
     */
    public function __construct(
        private readonly RecentlyPlayedMode $mode,
        private readonly array $data,
        private readonly int $userId,
        private readonly bool $userOnly,
        private readonly string $webPath,
    ) {}

    /**
     * The list read as the viewer, only the plays of `$userId` when `$userOnly`
     */
    public static function load(
        StatsListBuilderInterface $statsListBuilder,
        ?User $viewer,
        RecentlyPlayedMode $mode,
        int $userId,
        bool $userOnly,
    ): self {
        $countType  = 'stream';
        $objectType = 'song';
        if ($mode === RecentlyPlayedMode::SKIPPED) {
            $countType = 'skip';
        }

        if ($mode === RecentlyPlayedMode::ALL_TYPES) {
            $objectType = null;
        }

        $listenerId = 0;
        if ($userOnly) {
            $listenerId = $userId;
        }

        $data = $statsListBuilder->plays($viewer, $countType, $objectType, $listenerId);
        self::warm($data);

        return new self($mode, $data, $userId, $userOnly, AmpConfig::get_web_path('/client'));
    }

    /**
     * Warms what every row reads: the media by type, and the listener who played it
     *
     * @param array<int, array<string, mixed>> $data The rows get_recently_played() returns
     */
    public static function warm(array $data): void
    {
        foreach (['song' => Song::class, 'video' => Video::class, 'podcast_episode' => Podcast_Episode::class] as $type => $class) {
            $ids = array_column(array_filter($data, static fn(array $row): bool => $row['object_type'] === $type), 'object_id');
            if ($ids !== []) {
                $class::build_cache($ids);
            }
        }

        User::build_cache(array_column($data, 'user'));
    }

    public function getBoxClass(): string
    {
        return ($this->mode === RecentlyPlayedMode::SKIPPED) ? 'box box_recently_skipped' : 'box_recently_played';
    }

    public function getBoxTitle(): string
    {
        $title = ($this->mode === RecentlyPlayedMode::SKIPPED) ? T_('Recently Skipped') : T_('Recently Played');
        if ($this->mode === RecentlyPlayedMode::SONGS && AmpConfig::get('use_rss')) {
            // the viewer's own feed, so the link on another user's page never carries their token
            $title .= '&nbsp' . Ui::getRssLink(RssFeedTypeEnum::RECENTLY_PLAYED, Core::get_global('user'));
        }

        return $title . '&nbsp' . $this->getRefreshButton();
    }

    /**
     * @return list<array{class: string, label: string}>
     */
    public function getColumns(): array
    {
        $isAll   = $this->mode === RecentlyPlayedMode::ALL_TYPES;
        $columns = [
            ['class' => 'cel_play', 'label' => ''],
            ['class' => 'cel_song', 'label' => ($isAll) ? T_('Title') : T_('Song')],
            ['class' => 'cel_add', 'label' => ''],
            ['class' => 'cel_artist', 'label' => ($isAll) ? T_('Artist') : T_('Song Artist')],
            ['class' => 'cel_album', 'label' => T_('Album')],
            ['class' => 'cel_year', 'label' => T_('Year')],
        ];

        if ($this->showUser()) {
            $columns[] = ['class' => 'cel_username', 'label' => T_('Username')];
        }

        $columns[] = ['class' => $this->getPlayedColumnClass(), 'label' => T_('Last Played')];

        if ($this->isAdmin()) {
            $columns[] = ['class' => 'cel_agent', 'label' => T_('Agent')];
            $columns[] = ['class' => 'cel_delete', 'label' => ''];
        }

        return $columns;
    }

    public function getDeleteButton(int $activityId): string
    {
        $action = ($this->mode === RecentlyPlayedMode::SKIPPED) ? 'delete_skip' : 'delete_play';

        return Ajax::button(
            '?page=stats&action=' . $action . '&activity_id=' . $activityId . $this->getUserParam(),
            'close',
            T_('Delete'),
            'activity_remove_' . $activityId,
            '',
            '',
            T_('Are You Sure?')
        );
    }

    public function getMoreLink(): string
    {
        return $this->webPath . '/stats.php?action=recent_song' . (($this->userOnly) ? '&user_id=' . $this->userId : '');
    }

    public function getPlayedColumnClass(): string
    {
        return ($this->mode === RecentlyPlayedMode::SKIPPED) ? 'cel_lastskipped' : 'cel_lastplayed';
    }

    /**
     * The play, add and dialog controls all name the type, so a mixed list must not hardcode `song`.
     *
     * @return list<array{media: Live_Stream|Podcast_Episode|Song|Video, type: string, agent: string, time: string, userId: int, username: string, activityId: int}>
     */
    public function getRows(): array
    {
        $viewer = Core::get_global('user');
        $rows   = [];
        foreach ($this->data as $row) {
            $type      = ($this->mode === RecentlyPlayedMode::ALL_TYPES) ? $row['object_type'] : 'song';
            $className = ObjectTypeToClassNameMapper::map($type);
            /** @var Live_Stream|Podcast_Episode|Song|Video $media */
            $media = new $className($row['object_id']);
            if ($media->isNew() || !$media->isShownTo(($viewer instanceof User) ? $viewer : null)) {
                continue;
            }

            // a user who hides their recent activity drops out of the list entirely
            $rowUserId = ($row['user'] > 0) ? (int) $row['user'] : -1;
            $isOwn     = $this->isAdmin() || $viewer?->getId() === $rowUserId;
            if (!$isOwn && !$row['user_recent']) {
                continue;
            }

            $rows[] = [
                'media' => $media,
                'type' => $type,
                'agent' => ($this->isAdmin()) ? $row['agent'] : '',
                'time' => ($isOwn || $row['user_time']) ? $this->getTimeString($row['date'] ?? 0) : '-',
                'userId' => $rowUserId,
                'username' => (string) new User($rowUserId)->fullname,
                'activityId' => $row['activity_id'],
            ];
        }

        return $rows;
    }

    public function getUserUrl(int $userId): string
    {
        return $this->webPath . '/stats.php?action=show_user&user_id=' . $userId;
    }

    public function isAdmin(): bool
    {
        return Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN);
    }

    public function isAlbumGrouped(): bool
    {
        return $this->mode !== RecentlyPlayedMode::SKIPPED && AmpConfig::get('album_group');
    }

    public function isDirectPlay(): bool
    {
        return (bool) AmpConfig::get('directplay');
    }

    public function showMore(): bool
    {
        return $this->mode === RecentlyPlayedMode::SONGS;
    }

    public function showUser(): bool
    {
        return !$this->userOnly && $this->userId > 0;
    }

    #[Override]
    protected function templateFile(): string
    {
        return $this->findTemplate('recently_played.phtml');
    }

    private function getRefreshButton(): string
    {
        if ($this->mode === RecentlyPlayedMode::SKIPPED) {
            return Ajax::button('?page=stats&action=refresh_skipped' . $this->getUserParam(), 'refresh', T_('Refresh'), 'refresh_skipped', 'box box_recently_played');
        }

        return Ajax::button('?page=index&action=refresh_index' . $this->getUserParam(), 'refresh', T_('Refresh'), 'refresh_index', 'box box_recently_played');
    }

    /**
     * Rounds the age down to its largest whole unit, so "3 days ago" rather than a timestamp.
     */
    private function getTimeString(int $date): string
    {
        $interval = time() - $date;
        // a unit's strings stay literal inside its own nT_(), or they never reach the translators' catalog
        $units = [
            [60, 1, static fn(int $value): string => nT_('%d second ago', '%d seconds ago', $value)],
            [3600, 60, static fn(int $value): string => nT_('%d minute ago', '%d minutes ago', $value)],
            [86400, 3600, static fn(int $value): string => nT_('%d hour ago', '%d hours ago', $value)],
            [604800, 86400, static fn(int $value): string => nT_('%d day ago', '%d days ago', $value)],
            [2592000, 604800, static fn(int $value): string => nT_('%d week ago', '%d weeks ago', $value)],
            [31556926, 2592000, static fn(int $value): string => nT_('%d month ago', '%d months ago', $value)],
            [631138519, 31556926, static fn(int $value): string => nT_('%d year ago', '%d years ago', $value)],
        ];

        foreach ($units as [$ceiling, $divisor, $format]) {
            if ($interval < $ceiling) {
                $value = (int) floor($interval / $divisor);

                return sprintf($format($value), $value);
            }
        }

        $value = (int) floor($interval / 315569260);

        return sprintf(nT_('%d decade ago', '%d decades ago', $value), $value);
    }

    private function getUserParam(): string
    {
        return ($this->userOnly) ? '&user_only=1&user_id=' . $this->userId : '';
    }
}
