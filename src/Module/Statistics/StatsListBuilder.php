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

namespace Ampache\Module\Statistics;

use Ampache\Config\AmpConfig;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Database\Query\PlayHistoryQuery;
use Ampache\Module\System\Core;
use Ampache\Repository\Model\User;
use Override;

/**
 * Builds the newest, recent and top lists as browses that are never stored, so a widget costs no tmp_browse row.
 */
final readonly class StatsListBuilder implements StatsListBuilderInterface
{
    /** @var list<string> Types whose browse is restricted to enabled catalogs */
    private const array CATALOG_TYPES = ['album', 'album_artist', 'album_disk', 'artist', 'live_stream', 'podcast', 'podcast_episode', 'song', 'song_artist', 'video'];
    /** @var array<string, string> Types a newest list orders by their own sort, the rest order by addition_time */
    private const array NEWEST_SORTS = [
        'collection' => 'date',
        'live_stream' => 'id',
        'playlist' => 'last_update',
        'podcast' => 'lastsync',
    ];

    public function __construct(
        private BrowseFactoryInterface $browseFactory,
        private PlayHistoryLoaderInterface $playHistoryLoader,
    ) {}

    #[Override]
    public function flagged(string $type, ?User $user = null, int $count = 0, int $offset = 0, int $since = 0, int $before = 0, bool $byUser = false, int $catalogId = 0): array
    {
        $type   = $this->browseType($type);
        $browse = $this->open($type, $count, $offset, $user);
        $browse->set_filter('flagged', 1);
        if ($byUser && $user instanceof User && $user->getId() > 0) {
            $browse->set_filter('flagged_by', $user->getId());
        }

        if ($since > 0) {
            $browse->set_filter('flagged_gt', $since);
        }

        if ($before > 0) {
            $browse->set_filter('flagged_lt', $before);
        }

        if ($catalogId > 0 && in_array($type, self::CATALOG_TYPES, true)) {
            $browse->set_filter('catalog', $catalogId);
        }

        $browse->set_sort('flag_date', 'DESC', false);

        return $this->ids($browse, $count, $offset);
    }

    #[Override]
    public function highest(string $type, int $count = 0, int $offset = 0, ?int $userId = null, bool $byUser = false, int $catalogId = 0): array
    {
        $type   = $this->browseType($type);
        $browse = $this->open($type, $count, $offset, ($userId !== null && $userId > 0) ? new User($userId) : null);
        $browse->set_filter('rated', 1);
        if ($byUser && $userId !== null && $userId > 0) {
            $browse->set_filter('rated_by', $userId);
        }

        if ($catalogId > 0 && in_array($type, self::CATALOG_TYPES, true)) {
            $browse->set_filter('catalog', $catalogId);
        }

        $browse->set_sort('rating_avg', 'DESC', false);

        return $this->ids($browse, $count, $offset);
    }

    #[Override]
    public function newest(string $type, int $count = 0, int $offset = 0, int $catalogId = 0, ?User $user = null): array
    {
        $type   = $this->browseType($type);
        $browse = $this->open($type, $count, $offset, $user);
        if (in_array($type, self::CATALOG_TYPES, true)) {
            $browse->set_filter('catalog_enabled', 1);
            if ($catalogId > 0) {
                $browse->set_filter('catalog', $catalogId);
            }
        }

        $browse->set_sort(self::NEWEST_SORTS[$type] ?? 'addition_time', 'DESC', false);

        return $this->ids($browse, $count, $offset);
    }

    #[Override]
    public function plays(
        ?User $viewer,
        string $countType = 'stream',
        ?string $objectType = null,
        int $listenerId = 0,
        int $count = 0,
    ): array {
        if ($count === 0) {
            $count = AmpConfig::get_int('popular_threshold', 10);
        }

        // one type walks its date index and stops at the limit, so the mixed list asks each type and merges
        $types = (!in_array($objectType, [null, '', '0'], true))
            ? [$objectType]
            : PlayHistoryQuery::MEDIA_TYPES;
        $rows = [];
        foreach ($types as $type) {
            $browse = $this->browseFactory->create(null, false);
            $browse->set_type('play_history');
            if ($viewer instanceof User && $viewer->getId() > 0) {
                $browse->set_user_id($viewer);
            }

            $browse->set_limit($count);
            $browse->set_filter('count_type', $countType);
            $browse->set_filter('object_type', $type);
            if ($listenerId > 0) {
                $browse->set_filter('user', $listenerId);
            }

            $browse->set_sort('date', 'DESC', false);
            array_push($rows, ...$this->playHistoryLoader->load($this->ids($browse)));
        }

        if (count($types) > 1) {
            usort($rows, static fn(array $a, array $b): int => $b['date'] <=> $a['date']);
        }

        return array_slice($rows, 0, $count);
    }

    #[Override]
    public function rated(string $type, ?User $user = null, int $count = 0, int $offset = 0, int $since = 0, int $before = 0, int $catalogId = 0): array
    {
        $type   = $this->browseType($type);
        $browse = $this->open($type, $count, $offset, $user);
        $browse->set_filter('rated', 1);
        if ($user instanceof User && $user->getId() > 0) {
            $browse->set_filter('rated_by', $user->getId());
        }

        if ($since > 0) {
            $browse->set_filter('rated_gt', $since);
        }

        if ($before > 0) {
            $browse->set_filter('rated_lt', $before);
        }

        if ($catalogId > 0 && in_array($type, self::CATALOG_TYPES, true)) {
            $browse->set_filter('catalog', $catalogId);
        }

        $browse->set_sort('rating_avg', 'DESC', false);

        return $this->ids($browse, $count, $offset);
    }

    #[Override]
    public function recent(
        string $type,
        int $count = 0,
        int $offset = 0,
        ?User $user = null,
        bool $newest = true,
        int $catalogId = 0,
        ?User $viewer = null,
    ): array {
        $type = $this->browseType($type);
        if ($newest && $count !== -1 && $catalogId === 0 && $user instanceof User && $user->getId() > 0 && in_array($type, ['album', 'artist', 'song'], true)) {
            $ids = $this->recentByUser($type, $count, $offset, $user);
            if ($ids !== null) {
                return $ids;
            }
        }

        $browse = $this->open($type, $count, $offset, $user ?? $viewer);
        if ($user instanceof User) {
            $browse->set_filter('played_by', $user->getId());
        } else {
            $browse->set_filter('played', 1);
        }

        if ($catalogId > 0 && in_array($type, self::CATALOG_TYPES, true)) {
            $browse->set_filter('catalog', $catalogId);
        }

        $browse->set_sort('play_date', ($newest) ? 'DESC' : 'ASC', false);

        return $this->ids($browse, $count, $offset);
    }

    #[Override]
    public function shownTo(string $type, array $objectIds, ?User $viewer): array
    {
        $type = $this->browseType($type);
        if ($objectIds !== [] && $type === 'playlist') {
            return $this->playlistsShownTo($objectIds, $viewer);
        }

        if ($objectIds === [] || !in_array($type, self::CATALOG_TYPES, true)) {
            return array_values($objectIds);
        }

        $browse = $this->open($type, -1, 0, $viewer);
        $browse->set_filter('id', $objectIds);

        $kept = array_flip($this->ids($browse));

        return array_values(array_filter(array_map(intval(...), $objectIds), static fn(int $id): bool => isset($kept[$id])));
    }

    #[Override]
    public function top(
        string $type,
        int $count,
        int $threshold = 0,
        int $offset = 0,
        ?User $user = null,
        bool $random = false,
        int $since = 0,
        int $before = 0,
        bool $byUser = false,
        int $catalogId = 0,
        ?User $viewer = null,
    ): array {
        $type   = $this->browseType($type);
        $viewer = $user ?? $viewer;
        $player = $user ?? (($byUser) ? Core::get_global('user') : null);
        if (!$random && $count !== -1 && $catalogId === 0 && $player instanceof User && $player->getId() > 0 && in_array($type, ['album', 'artist', 'song'], true)) {
            $from = ($since > 0 || $threshold <= 0) ? $since : time() - ($threshold * 86400);
            $ids  = $this->rankedByUser(
                $type,
                $count,
                $offset,
                $viewer,
                static fn(int $span): array => PlayHistoryQuery::topObjectIds($player->getId(), $type, $span, $from, ($since > 0) ? $before : 0)
            );
            if ($ids !== null) {
                return $ids;
            }
        }

        $browse = $this->open($type, $count, $offset, $viewer);
        if ($player instanceof User && $player->getId() > 0) {
            $browse->set_filter('played_by', $player->getId());
        }

        if ($since > 0) {
            $browse->set_filter('played_gt', $since);
            if ($before > 0) {
                $browse->set_filter('played_lt', $before);
            }
        } elseif ($threshold > 0) {
            $browse->set_filter('played_days', $threshold);
        }

        $browse->set_filter('played', 1);
        if ($catalogId > 0 && in_array($type, self::CATALOG_TYPES, true)) {
            $browse->set_filter('catalog', $catalogId);
        }

        $browse->set_sort(($random) ? 'rand' : 'play_count', 'DESC', false);

        return $this->ids($browse, $count, $offset);
    }

    /**
     * An unknown type is a song list, as every one of these lists has always treated it
     */
    private function browseType(string $type): string
    {
        return match ($type) {
            'album', 'album_artist', 'album_disk', 'artist', 'collection', 'live_stream', 'playlist', 'podcast', 'podcast_episode', 'song', 'song_artist', 'video' => $type,
            'genre', 'tag' => 'tag',
            default => 'song',
        };
    }

    /**
     * @return list<int>
     */
    private function ids(Browse $browse, int $count = 0, int $offset = 0): array
    {
        // a filter or sort resets the start of a browse, so the offset is applied once they are all set; an unlimited list has no pages
        if ($offset > 0 && $count !== -1) {
            $browse->set_start($offset);
        }

        return array_values(array_map(intval(...), $browse->get_objects()));
    }

    private function open(string $type, int $count, int $offset, ?User $user): Browse
    {
        if ($count === 0) {
            $count = AmpConfig::get_int('popular_threshold', 10);
        }

        if ($count === -1) {
            $count  = 0;
            $offset = 0;
        }

        $browse = $this->browseFactory->create(null, false);
        $browse->set_type($type);
        if ($user instanceof User) {
            $browse->set_user_id($user);
        }

        if ($count > 0) {
            $browse->set_limit($count);
        }

        return $browse;
    }

    /**
     * Another user's private playlists and smartlists stay out of the list and its total_count
     *
     * @param array<int|string> $objectIds
     * @return list<int|string>
     */
    private function playlistsShownTo(array $objectIds, ?User $viewer): array
    {
        $viewerId = -1;
        if ($viewer instanceof User) {
            $viewerId = $viewer->getId();
        }

        $browse = $this->open('playlist_search', -1, 0, $viewer);
        $browse->set_filter('id', array_map(strval(...), $objectIds));
        $browse->set_filter('playlist_open', $viewerId);

        $kept = array_flip(array_map(strval(...), $browse->get_objects()));

        return array_values(
            array_filter($objectIds, static fn(int|string $id): bool => isset($kept[(string) $id]))
        );
    }

    /**
     * Reads a ranked window of a user's played objects, keeps the ones the viewer can see, and widens it until the page is full
     *
     * @param callable(int): array{ids: list<int>, complete: bool} $fetch
     * @return list<int>|null
     */
    private function rankedByUser(string $type, int $count, int $offset, ?User $user, callable $fetch): ?array
    {
        $limit = ($count === 0) ? AmpConfig::get_int('popular_threshold', 10) : max($count, 0);
        $want  = ($limit > 0) ? $offset + $limit : 0;
        $span  = max(200, $want * 5);
        for ($round = 0; $round < 3; $round++) {
            $window = $fetch($span);
            $ids    = $this->shownTo($type, $window['ids'], $user);

            if ($window['complete'] || ($want > 0 && count($ids) >= $want)) {
                return ($want === 0) ? $ids : array_slice($ids, $offset, $limit);
            }

            $span *= 4;
        }

        return null;
    }

    /**
     * A user's newest plays are read from the end of the play history and widened until the page is full, null when it never fills
     *
     * @return list<int>|null
     */
    private function recentByUser(string $type, int $count, int $offset, User $user): ?array
    {
        return $this->rankedByUser($type, $count, $offset, $user, static fn(int $span): array => PlayHistoryQuery::recentObjectIds($user->getId(), $type, $span));
    }
}
