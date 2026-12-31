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

namespace Ampache\Module\Database\Query;

use Ampache\Config\AmpConfig;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\RandomIdSamplerInterface;
use Ampache\Module\Database\Search\RatingFilter;
use Ampache\Module\Database\Search\WithdrawnFilter;
use Ampache\Module\Playback\Stream;
use Ampache\Module\Playback\Stream_Url;
use Ampache\Module\System\Core;
use Ampache\Module\System\Dba;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\User;
use Ampache\Repository\SongRepositoryInterface;

/**
 * Random Class
 *
 * All of the 'random' type events, elements
 */
class Random
{
    public const array VALID_TYPES = [
        'album',
        'artist',
        'song',
        'video',
    ];

    public function __construct(
        private readonly SongRepositoryInterface $songRepository,
    ) {}

    /**
     * artist
     * This returns the ID of a random artist, nothing special here for now
     */
    public static function artist(): int
    {
        $catalog_filter = (AmpConfig::get('catalog_disable') || AmpConfig::get('catalog_filter'));
        $user_id        = Core::get_global('user')?->getId() ?? -1;
        $where          = ($catalog_filter)
            ? "WHERE EXISTS (SELECT 1 FROM `catalog_map` WHERE `catalog_map`.`object_type` = 'artist' AND `catalog_map`.`object_id` = `artist`.`id` AND `catalog_map`.`catalog_id` IN (" . implode(',', Catalog::get_catalogs('', $user_id, true)) . ")) "
            : "WHERE 1=1 ";

        $rating_filter = AmpConfig::get_rating_filter();
        if ($rating_filter > 0 && $rating_filter <= 5 && $user_id) {
            $where .= sprintf("AND `artist`.`id` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'artist' AND `rating`.`rating` <=%d AND `rating`.`user` = %d) ", $rating_filter, $user_id);
        }

        $where = WithdrawnFilter::appendCondition(rtrim($where), 'artist', null, $user_id);

        $ids = self::getRandomIdSampler()->sample('artist', 'id', $where, [], 1);

        return $ids[0] ?? 0;
    }

    /**
     * get_album
     * Randomly picks a song from the album
     * @return int[]
     */
    public static function get_album(int $limit, ?User $user = null, int $object_id = 0, bool $disk = false): array
    {
        $results = [];

        if (!$user instanceof User) {
            $user = Core::get_global('user');
        }

        if (!$user instanceof User) {
            return [];
        }

        $sql       = "SELECT `song`.`id` FROM `song` ";
        $user_id   = $user->id;
        $where_sql = "";

        if (AmpConfig::get('catalog_disable') || AmpConfig::get('catalog_filter')) {
            $where_sql .= "WHERE `song`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $user_id, true)) . ") ";
        }

        $rating_filter = AmpConfig::get_rating_filter();
        if ($rating_filter > 0 && $rating_filter <= 5) {
            $where_sql .= ($where_sql === "")
                ? sprintf("WHERE `song`.`album` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'album' AND `rating`.`rating` <=%d AND `rating`.`user` = %d) ", $rating_filter, $user_id)
                : sprintf("AND `song`.`album` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'album' AND `rating`.`rating` <=%d AND `rating`.`user` = %d) ", $rating_filter, $user_id);
        }

        // a filter narrows the pick to that one album, or to a single disk of it when `$disk` is set
        if ($object_id > 0) {
            $column     = ($disk) ? 'album_disk' : 'album';
            $where_sql .= ($where_sql === "")
                ? sprintf('WHERE `song`.`%s` = %d ', $column, $object_id)
                : sprintf('AND `song`.`%s` = %d ', $column, $object_id);
        }

        $song_filter = WithdrawnFilter::conditionFor('song', null, $user_id);
        if ($song_filter !== '') {
            $where_sql .= ($where_sql === "")
                ? "WHERE $song_filter "
                : "AND $song_filter ";
        }

        $song_rating = RatingFilter::condition('song', $user_id);
        if ($song_rating !== '') {
            $where_sql .= ($where_sql === "")
                ? "WHERE $song_rating "
                : "AND $song_rating ";
        }

        $sql .= sprintf('%s ORDER BY RAND() LIMIT %d', $where_sql, $limit);
        $db_results = Dba::read($sql);

        while ($row = Dba::fetch_assoc($db_results)) {
            $results[] = (int) $row['id'];
        }

        return $results;
    }

    /**
     * get_artist
     * Randomly picks a song from the artist
     * @return int[]
     */
    public static function get_artist(int $limit, ?User $user = null, int $object_id = 0, string $role = 'any'): array
    {
        $results = [];

        if (!$user instanceof User) {
            $user = Core::get_global('user');
        }

        if (!$user instanceof User) {
            return [];
        }

        $sql       = "SELECT `song`.`id` FROM `song` ";
        $user_id   = $user->id;
        $where_sql = "";

        if (AmpConfig::get('catalog_disable') || AmpConfig::get('catalog_filter')) {
            $where_sql .= "WHERE `song`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $user_id, true)) . ") ";
        }

        $rating_filter = AmpConfig::get_rating_filter();
        if ($rating_filter > 0 && $rating_filter <= 5) {
            $where_sql .= ($where_sql === "")
                ? sprintf("WHERE `song`.`artist` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'artist' AND `rating`.`rating` <=%d AND `rating`.`user` = %d) ", $rating_filter, $user_id)
                : sprintf("AND `song`.`artist` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'artist' AND `rating`.`rating` <=%d AND `rating`.`user` = %d) ", $rating_filter, $user_id);
        }

        // a filter narrows the pick to that one artist. artist_map splits the credit: an `object_type` of `song`
        // is the song artist, `album` is the album artist, and `any` accepts either.
        if ($object_id > 0) {
            $song_credit  = sprintf("`song`.`id` IN (SELECT `object_id` FROM `artist_map` WHERE `artist_id` = %d AND `object_type` = 'song')", $object_id);
            $album_credit = sprintf("`song`.`album` IN (SELECT `object_id` FROM `artist_map` WHERE `artist_id` = %d AND `object_type` = 'album')", $object_id);
            $credit_sql   = match ($role) {
                'song' => $song_credit,
                'album' => $album_credit,
                default => sprintf('(%s OR %s)', $song_credit, $album_credit),
            };

            $where_sql .= ($where_sql === "")
                ? 'WHERE ' . $credit_sql . ' '
                : 'AND ' . $credit_sql . ' ';
        }

        $song_filter = WithdrawnFilter::conditionFor('song', null, $user_id);
        if ($song_filter !== '') {
            $where_sql .= ($where_sql === "")
                ? "WHERE $song_filter "
                : "AND $song_filter ";
        }

        $song_rating = RatingFilter::condition('song', $user_id);
        if ($song_rating !== '') {
            $where_sql .= ($where_sql === "")
                ? "WHERE $song_rating "
                : "AND $song_rating ";
        }

        $sql .= sprintf('%s ORDER BY RAND() LIMIT %d', $where_sql, $limit);
        $db_results = Dba::read($sql);

        while ($row = Dba::fetch_assoc($db_results)) {
            $results[] = (int) $row['id'];
        }

        return $results;
    }

    /**
     * get_catalog
     * Randomly picks a song from one catalog
     * @return int[]
     */
    public static function get_catalog(int $limit, ?User $user = null, int $object_id = 0): array
    {
        // song carries its own catalog column, so this never needs a catalog_map join
        return self::_get_filtered($limit, $user, sprintf('`song`.`catalog` = %d', $object_id));
    }

    /**
     * get_default
     * This just randomly picks a song at whim from all catalogs
     * @return int[]
     */
    public static function get_default(int $limit, ?User $user = null): array
    {
        if (!$user instanceof User) {
            $user = Core::get_global('user');
        }

        $user_id   = $user?->getId();
        $where_sql = (AmpConfig::get('catalog_disable') || AmpConfig::get('catalog_filter'))
            ? "WHERE `song`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $user_id, true)) . ") "
            : "WHERE 1=1 ";

        $rating_filter = AmpConfig::get_rating_filter();
        if ($rating_filter > 0 && $rating_filter <= 5 && $user_id !== null) {
            $where_sql .= sprintf("AND `song`.`artist` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'artist' AND `rating`.`rating` <=%d AND `rating`.`user` = %d)", $rating_filter, $user_id);
            $where_sql .= sprintf(" AND `song`.`album` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'album' AND `rating`.`rating` <=%d AND `rating`.`user` = %d)", $rating_filter, $user_id);
        }

        $where_sql   = WithdrawnFilter::appendCondition(rtrim($where_sql), 'song', null, $user_id);
        $song_rating = RatingFilter::condition('song', $user_id);
        if ($song_rating !== '') {
            $where_sql .= ' AND ' . $song_rating;
        }

        return self::getRandomIdSampler()->sample('song', 'id', $where_sql, [], $limit);
    }

    /**
     * get_favorite
     * Randomly picks a song the user has flagged
     * @return int[]
     */
    public static function get_favorite(int $limit, ?User $user = null, bool $flagged = true): array
    {
        $user ??= Core::get_global('user');
        if (!$user instanceof User) {
            return [];
        }

        // the song's own flag; a flagged album or artist does not make its songs favorites
        return self::_get_filtered(
            $limit,
            $user,
            sprintf(
                "`song`.`id` %s (SELECT `object_id` FROM `user_flag` WHERE `user` = %d AND `object_type` = 'song')",
                ($flagged) ? 'IN' : 'NOT IN',
                $user->getId()
            )
        );
    }

    /**
     * get_genre
     * Randomly picks a song carrying one genre
     * @return int[]
     */
    public static function get_genre(int $limit, ?User $user = null, int $object_id = 0): array
    {
        // the song's own genre, matching how a song browse filters on `tag`; an album or artist tag is not inherited
        return self::_get_filtered(
            $limit,
            $user,
            sprintf("`song`.`id` IN (SELECT `object_id` FROM `tag_map` WHERE `tag_id` = %d AND `object_type` = 'song')", $object_id)
        );
    }

    /**
     * get_label
     * Randomly picks a song released on one label
     * @return int[]
     */
    public static function get_label(int $limit, ?User $user = null, int $object_id = 0): array
    {
        // label_asso records the label against an artist, an album, or both, so either association counts
        return self::_get_filtered(
            $limit,
            $user,
            sprintf(
                '(`song`.`artist` IN (SELECT `artist` FROM `label_asso` WHERE `label` = %d AND `artist` IS NOT NULL) '
                . 'OR `song`.`album` IN (SELECT `album` FROM `label_asso` WHERE `label` = %d AND `album` IS NOT NULL))',
                $object_id,
                $object_id
            )
        );
    }

    /**
     * get_play_url
     * This returns the special play URL for random play
     */
    public static function get_play_url(string $object_type, int $object_id): string
    {
        $user         = Core::get_global('user');
        $sessionToken = $user?->streamtoken ?: (string) session_id();
        $link         = Stream::get_base_url(false, $sessionToken) . 'uid=' . scrub_out((string) ($user->id ?? '')) . '&random=1&random_type=' . scrub_out($object_type) . '&random_id=' . scrub_out((string) $object_id);

        return Stream_Url::format($link);
    }

    /**
     * get_playlist
     * Get a random song from a playlist (that you own)
     * @return int[]
     */
    public static function get_playlist(User $user, int $playlist_id = 0): array
    {
        $results  = [];
        $playlist = new Playlist($playlist_id);
        if (
            $playlist->isNew() === false
            && (
                $playlist->type === 'public'
                || $playlist->has_collaborate($user)
            )
        ) {
            foreach ($playlist->get_random_items('1') as $songs) {
                $results[] = $songs['object_id'];
            }
        }

        return $results;
    }

    /**
     * get_rating
     * Randomly picks a song the user rated at or above the given star count
     * @return int[]
     */
    public static function get_rating(int $limit, ?User $user = null, int $stars = 1): array
    {
        $user ??= Core::get_global('user');
        if (!$user instanceof User) {
            return [];
        }

        // a star count rather than an object id: 0 asks for the unrated, 1-5 for anything at or above that many stars
        if ($stars === 0) {
            return self::_get_filtered(
                $limit,
                $user,
                sprintf("`song`.`id` NOT IN (SELECT `object_id` FROM `rating` WHERE `user` = %d AND `object_type` = 'song')", $user->getId())
            );
        }

        $stars = ($stars > 0 && $stars <= 5)
            ? $stars
            : 1;

        return self::_get_filtered(
            $limit,
            $user,
            sprintf(
                "`song`.`id` IN (SELECT `object_id` FROM `rating` WHERE `user` = %d AND `object_type` = 'song' AND `rating` >= %d)",
                $user->getId(),
                $stars
            )
        );
    }

    /**
     * get_search
     * Get a random song from a search (that you own)
     * @return int[]
     */
    public static function get_search(User $user, int $search_id = 0): array
    {
        $results = [];
        $search  = new Search($search_id, 'song', $user);
        if (
            $search->isNew() === false
            && (
                $search->type === 'public'
                || $search->has_access($user)
            )
        ) {
            foreach ($search->get_random_items('1') as $songs) {
                $results[] = (int) $songs['object_id'];
            }
        }

        return $results;
    }

    /**
     * get_single_song
     * This returns a single song pulled based on the passed random method
     */
    public static function get_single_song(string $random_type, User $user, ?int $object_id = 0): int
    {
        $song_ids = match ($random_type) {
            'album' => self::get_album(1, $user, (int) $object_id),
            'album_disk' => self::get_album(1, $user, (int) $object_id, true),
            'catalog' => self::get_catalog(1, $user, (int) $object_id),
            'genre' => self::get_genre(1, $user, (int) $object_id),
            'label' => self::get_label(1, $user, (int) $object_id),
            'favorite' => self::get_favorite(1, $user, $object_id === null || $object_id !== 0),
            'rating' => self::get_rating(1, $user, $object_id ?? 1),
            'artist' => self::get_artist(1, $user, (int) $object_id),
            'song_artist' => self::get_artist(1, $user, (int) $object_id, 'song'),
            'album_artist' => self::get_artist(1, $user, (int) $object_id, 'album'),
            'playlist' => self::get_playlist($user, (int) $object_id),
            'search' => self::get_search($user, (int) $object_id),
            default => self::get_default(1, $user),
        };
        $song = array_pop($song_ids);
        //debug_event(self::class, "get_single_song:" . $song, 5);

        return (int) $song;
    }

    /**
     * playlist
     * This returns a random Playlist with songs little bit of extra
     * logic require
     */
    public static function playlist(int $user_id): int
    {
        $sql = "SELECT `playlist`.`id` FROM `playlist` WHERE (`playlist`.`type` = 'public' OR `playlist`.`user` = ? OR FIND_IN_SET(?, `playlist`.`collaborate`) > 0) AND EXISTS (SELECT 1 FROM `playlist_data` WHERE `playlist_data`.`playlist` = `playlist`.`id`) ORDER BY RAND() LIMIT 1;";

        $db_results = Dba::read($sql, [$user_id, $user_id]);
        $results    = Dba::fetch_assoc($db_results);

        return (int) ($results['id'] ?? 0);
    }

    /**
     * Picks random songs subject to the catalog and rating rules every random query honors, plus one extra clause.
     *
     * @return int[]
     */
    private static function _get_filtered(int $limit, ?User $user, string $filter_sql): array
    {
        if (!$user instanceof User) {
            $user = Core::get_global('user');
        }

        if (!$user instanceof User) {
            return [];
        }

        $user_id   = $user->getId();
        $where_sql = (AmpConfig::get('catalog_disable') || AmpConfig::get('catalog_filter'))
            ? "WHERE `song`.`catalog` IN (" . implode(',', Catalog::get_catalogs('', $user_id, true)) . ") AND "
            : "WHERE ";

        $rating_filter = AmpConfig::get_rating_filter();
        if ($rating_filter > 0 && $rating_filter <= 5) {
            $where_sql .= sprintf(
                "`song`.`album` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'album' AND `rating`.`rating` <=%d AND `rating`.`user` = %d) AND ",
                $rating_filter,
                $user_id
            );
        }

        $song_filter = WithdrawnFilter::conditionFor('song', null, $user_id);
        if ($song_filter !== '') {
            $where_sql .= $song_filter . ' AND ';
        }

        $song_rating = RatingFilter::condition('song', $user_id);
        if ($song_rating !== '') {
            $where_sql .= $song_rating . ' AND ';
        }

        $results    = [];
        $db_results = Dba::read(sprintf('SELECT `song`.`id` FROM `song` %s%s ORDER BY RAND() LIMIT %d', $where_sql, $filter_sql, $limit));
        while ($row = Dba::fetch_assoc($db_results)) {
            $results[] = (int) $row['id'];
        }

        return $results;
    }

    /**
     * @deprecated inject dependency
     */
    private static function getRandomIdSampler(): RandomIdSamplerInterface
    {
        global $dic;

        return $dic->get(RandomIdSamplerInterface::class);
    }

    /**
     * advanced
     * This processes the results of a post from a form and returns an
     * array of song items that were returned from said randomness
     * @param array<string, mixed> $data
     * @return int[]
     */
    public function advanced(string $type, array $data): array
    {
        /* Figure out our object limit */
        $limit     = (int) ($data['limit'] ?? -1);
        $limit_sql = "LIMIT " . $limit;

        /* If they've passed -1 as limit then get everything */
        if ($limit === -1) {
            if (array_key_exists('limit', $data)) {
                unset($data['limit']);
            }

            $limit_sql = "";
        }

        $plain = $limit > 0
            && in_array($type, ['album', 'artist', 'song', 'video'], true)
            && ($data['size_limit'] ?? 0) <= 0
            && ($data['length'] ?? 0) <= 0
            && array_filter(array_keys($data), static fn(string|int $key): bool => str_starts_with((string) $key, 'rule_')) === [];
        if ($plain) {
            // a pick with no rules and no size or time target takes random ids instead of sorting every row by RAND()
            $enabled = (AmpConfig::get('catalog_disable'))
                ? (($type === 'artist')
                    ? Catalog::artist_catalog_filter("'artist'", Catalog::get_enabled_catalog_ids())
                    : Catalog::id_list_filter(sprintf('`%s`.`catalog`', $type), Catalog::get_enabled_catalog_ids()))
                : '1 = 1';

            $where = (in_array($type, ['song', 'video'], true)) ? sprintf('WHERE `enabled` = 1 AND %s', $enabled) : 'WHERE ' . $enabled;

            return $this->get_songs($type, self::getRandomIdSampler()->sample($type, 'id', $where, [], $limit));
        }

        $search  = $this->_advanced_sql($data, $type, $limit_sql);
        $results = $this->_advanced_results($search['sql'], $search['parameters'], $data);
        //debug_event(self::class, 'advanced ' . print_r($search, true), 5);

        return $this->get_songs($type, $results);
    }

    /**
     * get_songs
     * This processes the results of a post from a form and returns an
     * array of song items that were returned from said randomness
     * @param int[] $results
     * @return int[]
     */
    public function get_songs(string $type, array $results): array
    {
        switch ($type) {
            case 'song':
            case 'video':
                return $results;
            case 'album':
                $songs = [];
                foreach ($results as $object_id) {
                    foreach ($this->songRepository->getByAlbum($object_id) as $song_id) {
                        $songs[] = $song_id;
                    }
                }

                return $songs;
            case 'artist':
                $songs = [];
                foreach ($results as $object_id) {
                    foreach ($this->songRepository->getByArtist($object_id) as $song_id) {
                        $songs[] = $song_id;
                    }
                }

                return $songs;
            default:
                return [];
        }
    }

    /**
     * _advanced_results
     * Run the query generated above by self::advanced so we can while it
     * @param array<int, mixed> $sql_params
     * @param array<string, mixed> $data
     * @return int[]
     */
    private function _advanced_results(string $sql_query, array $sql_params, array $data): array
    {
        // Run the query generated above so we can while it
        $db_results = Dba::read($sql_query, $sql_params);
        $results    = [];

        $size_total = 0;
        $fuzzy_size = 0;
        $time_total = 0;
        $fuzzy_time = 0;
        $size_limit = (array_key_exists('size_limit', $data) && $data['size_limit'] > 0);
        $length     = (array_key_exists('length', $data) && $data['length'] > 0);
        while ($row = Dba::fetch_assoc($db_results)) {
            // If size limit is specified
            if ($size_limit) {
                // Convert
                $new_size = ($row['size'] / 1024) / 1024;

                // Only fuzzy 100 times
                if ($fuzzy_size > 100) {
                    break;
                }

                // Add and check, skip if over size
                if (($size_total + $new_size) > $data['size_limit']) {
                    ++$fuzzy_size;
                    continue;
                }

                $size_total += $new_size;
                $results[] = (int) $row['id'];

                // If we are within 4mb of target then jump ship
                if (($data['size_limit'] - floor($size_total)) < 4) {
                    break;
                }
            } // if size_limit

            // If length really does matter
            if ($length) {
                // base on min, seconds are for chumps and chumpettes
                $new_time = floor($row['time'] / 60);

                if ($fuzzy_time > 100) {
                    break;
                }

                // If the new one would go over skip!
                if (($time_total + $new_time) > $data['length']) {
                    ++$fuzzy_time;
                    continue;
                }

                $time_total += $new_time;
                $results[] = (int) $row['id'];

                // If there are less then 2 min of free space return
                if (($data['length'] - $time_total) < 2) {
                    return $results;
                }
            } // if length does matter

            if (!$size_limit && !$length) {
                $results[] = (int) $row['id'];
            }
        }

        return $results;
    }

    /**
     * _advanced_sql
     * Generate the sql query for self::advanced
     * @param array<string, mixed> $data
     * @return array{
     *     sql: string,
     *     parameters: array<int, mixed>
     * }
     */
    private function _advanced_sql(array $data, string $type, string $limit_sql): array
    {
        $search = new Search(0, $type);
        $search->set_rules($data);

        $search_info     = $search->to_sql();
        $catalog_disable = AmpConfig::get('catalog_disable');

        $catalog_disable_sql = "";
        if ($catalog_disable) {
            $catalog_disable_sql = "LEFT JOIN `catalog` ON `catalog`.`id` = `song`.`catalog` WHERE `catalog`.`enabled` = '1'";
        }

        $sql = "";
        switch ($type) {
            case 'video':
            case 'song':
                $sql = sprintf('SELECT `%s`.`id`, `%s`.`size`, `%s`.`time` FROM `%s` ', $type, $type, $type, $type);
                if (!empty($search_info['table_sql'])) {
                    $sql .= $search_info['table_sql'];
                }

                $sql .= $catalog_disable_sql;
                if (!empty($search_info['where_sql'])) {
                    $sql .= ($catalog_disable)
                        ? " AND " . $search_info['where_sql']
                        : " WHERE " . $search_info['where_sql'];
                }

                break;
            case 'album':
            case 'artist':
                $sql = sprintf('SELECT `%s`.`id`, SUM(`song`.`size`) AS `size`, SUM(`%s`.`time`) AS `time` FROM `%s` ', $type, $type, $type);
                if (!array_key_exists('song', $search_info['join']) || !$search_info['join']['song']) {
                    $sql .= sprintf('LEFT JOIN `song` ON `song`.`%s`=`%s`.`id` ', $type, $type);
                }

                if (!empty($search_info['table_sql'])) {
                    $sql .= $search_info['table_sql'];
                }

                $sql .= $catalog_disable_sql;
                if (!empty($search_info['where_sql'])) {
                    $sql .= ($catalog_disable)
                        ? " AND " . $search_info['where_sql']
                        : " WHERE " . $search_info['where_sql'];
                }

                $sql .= sprintf(' GROUP BY `%s`.`id`', $type);
                break;
        }

        $sql .= ' ORDER BY RAND() ' . $limit_sql;

        return [
            'sql' => $sql,
            'parameters' => $search_info['parameters'],
        ];
    }
}
