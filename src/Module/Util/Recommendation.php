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

namespace Ampache\Module\Util;

use Ampache\Config\AmpConfig;
use Ampache\Module\Art\Art;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\Database\Exception\DatabaseException;
use Ampache\Module\Database\Search\WithdrawnFilter;
use Ampache\Module\LastFm\Exception\LastFmQueryFailedException;
use Ampache\Module\LastFm\LastFmQueryInterface;
use Ampache\Module\System\Core;
use Ampache\Module\System\Dba;
use Ampache\Module\System\LegacyLogger;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Song;
use SimpleXMLElement;

class Recommendation
{
    /** A cached recommendation older than a year is dropped */
    private const int CACHE_LIFETIME = 31556952;

    /**
     * garbage_collection
     *
     * This cleans out old recommendations cache
     */
    public static function garbage_collection(): void
    {
        // the stale rows are named by a plain read first, so the delete locks only those rows and never song/artist/album
        $sql = <<<SQL
            SELECT `id` FROM `recommendation`
            WHERE `last_update` < ? OR
                (
                    (`object_type` = 'song' AND NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`id` = `recommendation`.`object_id`)) OR
                    (`object_type` = 'artist' AND NOT EXISTS (SELECT 1 FROM `artist` WHERE `artist`.`id` = `recommendation`.`object_id`)) OR
                    (`object_type` = 'album' AND NOT EXISTS (SELECT 1 FROM `album` WHERE `album`.`id` = `recommendation`.`object_id`))
                );
            SQL;
        // a failure is logged, or the rest of the catalog garbage collection never ran
        try {
            self::getDatabaseConnection()->deleteReadKeys($sql, 'DELETE FROM `recommendation` WHERE `id` IN', [(time() - self::CACHE_LIFETIME)]);
        } catch (DatabaseException) {
            debug_event(self::class, 'garbage_collection error: recommendation', 1);
        }

        Dba::write("UPDATE `recommendation_item` SET `mbid` = NULL WHERE `mbid` = '';");
    }

    /**
     * get_album_info
     * Returns album information
     * @return array{
     *     id: int,
     *     summary: ?string,
     *     lastfm_url: ?string,
     *     largephoto: ?string,
     *     smallphoto: ?string,
     *     mediumphoto: ?string,
     *     megaphoto: ?string
     * }
     */
    public static function get_album_info(int $album_id): array
    {
        $album = new Album($album_id);
        $query = ($album->mbid)
            ? 'mbid=' . rawurlencode($album->mbid)
            : 'artist=' . rawurlencode($album->get_parent_fullname()) . '&album=' . rawurlencode($album->get_fullname());

        $results = [
            'id' => $album_id,
            'summary' => null,
            'lastfm_url' => null,
            'largephoto' => null,
            'smallphoto' => null,
            'mediumphoto' => null,
            'megaphoto' => null,
        ];

        if ($album->isNew() === false && Art::isPublic()) {
            $results['largephoto']  = Art::url($album->id, 'album', null, 174);
            $results['smallphoto']  = Art::url($album->id, 'album', null, 34);
            $results['mediumphoto'] = Art::url($album->id, 'album', null, 64);
            $results['megaphoto']   = Art::url($album->id, 'album', null, 300);
        }

        try {
            $xml = self::get_lastfm_results('album.getinfo', $query);
        } catch (LastFmQueryFailedException) {
            return $results;
        }

        // Read before the wiki check: an album with no description still has a last.fm page to link to
        if (property_exists($xml->album, 'url') && $xml->album->url !== null) {
            $results['lastfm_url'] = (string) $xml->album->url;
        }

        // last.fm omits the wiki element entirely for albums without a description
        if (!property_exists($xml->album, 'wiki') || $xml->album->wiki === null) {
            return $results;
        }

        $results['summary'] = strip_tags(
            (string) preg_replace(
                "#<a href=([^<]*)Last\.fm</a>.#",
                "",
                (string) $xml->album->wiki->summary
            )
        );
        $results['summary'] = str_replace("Read more on Last.fm", "", $results['summary']);

        return $results;
    }

    /**
     * get_artist_info
     * Returns artist information
     * @return array{
     *     id: ?int,
     *     summary: ?string,
     *     placeformed: ?string,
     *     yearformed: ?int,
     *     lastfm_url: ?string,
     *     largephoto: ?string,
     *     smallphoto: ?string,
     *     mediumphoto: ?string,
     *     megaphoto: ?string
     * }
     */
    public static function get_artist_info(int $artist_id): array
    {
        $artist = new Artist($artist_id);
        $query  = ($artist->mbid)
            ? 'mbid=' . rawurlencode($artist->mbid)
            : 'artist=' . rawurlencode((string) $artist->get_fullname());

        $results = [
            'id' => $artist_id,
            'summary' => null,
            'placeformed' => null,
            'yearformed' => null,
            'lastfm_url' => null,
            'largephoto' => null,
            'smallphoto' => null,
            'mediumphoto' => null,
            'megaphoto' => null,
        ];

        // an id with no artist behind it has nothing to show and no name to ask last.fm about
        if ($artist->isNew()) {
            return $results;
        }

        if (Art::isPublic()) {
            $results['largephoto']  = Art::url($artist->id, 'artist', null, 174);
            $results['smallphoto']  = Art::url($artist->id, 'artist', null, 34);
            $results['mediumphoto'] = Art::url($artist->id, 'artist', null, 64);
            $results['megaphoto']   = Art::url($artist->id, 'artist', null, 300);
        }

        // Data newer than 6 months, use it
        if (($artist->last_update + 15768000) > time() || $artist->manual_update) {
            $results['summary']     = $artist->summary;
            $results['placeformed'] = $artist->placeformed;
            $results['yearformed']  = (int) $artist->yearformed;
            $results['lastfm_url']  = $artist->lastfm_url;

            return $results;
        }

        try {
            $xml = self::get_lastfm_results('artist.getinfo', $query);
        } catch (LastFmQueryFailedException) {
            return $results;
        }

        // Read before the bio check: an artist with no biography still has a last.fm page to link to
        if (property_exists($xml->artist, 'url') && $xml->artist->url !== null) {
            $results['lastfm_url'] = (string) $xml->artist->url;
        }

        if (!property_exists($xml->artist, 'bio') || $xml->artist->bio === null) {
            return $results;
        }

        $results['summary'] = strip_tags(
            (string) preg_replace(
                "#<a href=([^<]*)Last\.fm</a>.#",
                "",
                (string) $xml->artist->bio->summary
            )
        );
        $results['summary']     = str_replace("Read more on Last.fm", "", $results['summary']);
        $results['placeformed'] = (property_exists($xml->artist->bio, 'yearformed') && $xml->artist->bio->yearformed !== null)
            ? (string) $xml->artist->bio->placeformed
            : null;
        $results['yearformed'] = (property_exists($xml->artist->bio, 'yearformed') && $xml->artist->bio->yearformed !== null)
            ? (int) $xml->artist->bio->yearformed
            : null;

        if ($results['summary'] !== '' && $results['summary'] !== '0') {
            $artist->update_artist_info($results['summary'], $results['placeformed'], $results['yearformed'], false, $results['lastfm_url']);
        }

        return $results;
    }

    /**
     * get_artist_info_by_name
     * Returns artist information by full name.
     * @param string $fullname The full name of the artist.
     * @return array{
     *     summary: ?string,
     *     placeformed: ?string,
     *     yearformed: ?int
     * }
     */
    public static function get_artist_info_by_name(string $fullname): array
    {
        $query = 'artist=' . rawurlencode($fullname);

        $results = [
            'summary' => null,
            'placeformed' => null,
            'yearformed' => null,
        ];

        try {
            $xml = self::get_lastfm_results('artist.getinfo', $query);
        } catch (LastFmQueryFailedException) {
            return $results;
        }

        if (!property_exists($xml->artist, 'bio') || $xml->artist->bio === null) {
            return $results;
        }

        $results['summary'] = strip_tags(
            (string) preg_replace(
                "#<a href=([^<]*)Last\.fm</a>.#",
                "",
                (string) $xml->artist->bio->summary
            )
        );
        $results['summary']     = str_replace("Read more on Last.fm", "", $results['summary']);
        $results['placeformed'] = (string) $xml->artist->bio->placeformed;
        $results['yearformed']  = (property_exists($xml->artist->bio, 'yearformed') && $xml->artist->bio->yearformed !== null)
            ? (int) $xml->artist->bio->yearformed
            : null;

        return $results;
    }

    /**
     * get_artists_like
     * Returns a list of similar artists
     * @return array<int, array{
     *     id: ?int,
     *     name: string,
     *     rel?: ?string,
     *     mbid?: ?string
     * }>
     */
    public static function get_artists_like(int $artist_id, int $limit = 10, bool $local_only = true): array
    {
        if (!AmpConfig::get('lastfm_api_key')) {
            return [];
        }

        $cache = self::get_recommendation_cache('artist', $artist_id, true);
        if ($cache === null || !$cache['id']) {
            $artist   = new Artist($artist_id);
            $similars = [];
            $fullname = (string) $artist->get_fullname();
            $query    = ($artist->mbid) ? 'mbid=' . rawurlencode($artist->mbid) : 'artist=' . rawurlencode($fullname);

            try {
                $xml = self::get_lastfm_results('artist.getsimilar', $query);
                if ($xml->similarartists) {
                    $catalog_disable = AmpConfig::get('catalog_disable');
                    $enable_filter   = Catalog::get_enable_filter('artist', '`artist`.`id`');
                    $user_id         = Core::get_global('user')?->getId();
                    foreach ($xml->similarartists->children() as $child) {
                        $name     = (string) $child->name;
                        $mbid     = (string) $child->mbid;
                        $local_id = null;

                        // First we check by MBID
                        if ($mbid !== '' && $mbid !== '0') {
                            $sql = ($catalog_disable)
                                ? "SELECT `artist`.`id` FROM `artist` WHERE `mbid` = ? AND " . $enable_filter
                                : "SELECT `artist`.`id` FROM `artist` WHERE `mbid` = ?";
                            $sql = WithdrawnFilter::appendCondition($sql, 'artist', null, $user_id);

                            $db_result = Dba::read($sql, [$mbid]);
                            if ($result = Dba::fetch_assoc($db_result)) {
                                $local_id = $result['id'];
                            }
                        }

                        // Then we fall back to the less likely to work exact name match
                        if ($local_id === null) {
                            $searchname = Catalog::trim_prefix($name);
                            $s_name     = $searchname['string'];
                            $s_fullname = trim(trim((string) $searchname['prefix']) . ' ' . trim((string) $searchname['string']));
                            $sql        = ($catalog_disable)
                                ? "SELECT `artist`.`id` FROM `artist` WHERE (`artist`.`name` = ? OR LTRIM(CONCAT(COALESCE(`artist`.`prefix`, ''), ' ', `artist`.`name`)) = ?) AND " . $enable_filter
                                : "SELECT `artist`.`id` FROM `artist` WHERE (`artist`.`name` = ? OR LTRIM(CONCAT(COALESCE(`artist`.`prefix`, ''), ' ', `artist`.`name`)) = ?)";
                            $sql        = WithdrawnFilter::appendCondition($sql, 'artist', null, $user_id);

                            $db_result = Dba::read($sql, [$s_name, $s_fullname]);
                            if ($result = Dba::fetch_assoc($db_result)) {
                                $local_id = $result['id'];
                            }
                        }

                        // Then we give up
                        if ($local_id === null) {
                            //debug_event(self::class, "$name did not match any local artist", 5);
                            $similars[] = [
                                'id' => null,
                                'name' => $name,
                                'mbid' => $mbid
                            ];
                        } else {
                            debug_event(self::class, $name . ' matched local artist ' . $local_id, 5);
                            $similars[] = [
                                'id' => $local_id,
                                'name' => $name
                            ];
                        }
                    }

                    if ($similars !== []) {
                        self::update_recommendation_cache('artist', $artist_id, $similars);
                    }
                }
            } catch (LastFmQueryFailedException) {
                // Ignore request errors here
            }
        }

        if (!isset($similars) || $similars === []) {
            $similars = $cache['items'] ?? [];
        }

        $results = [];
        if ($similars) {
            foreach ($similars as $similar) {
                if (!$local_only || $similar['id'] !== null) {
                    $results[] = $similar;
                }

                if ($limit && count($results) >= $limit) {
                    break;
                }
            }
        }

        return $results;
    }

    /**
     * get_lastfm_results
     * Runs a last.fm query and returns the parsed results
     * @throws LastFmQueryFailedException
     */
    public static function get_lastfm_results(string $method, string $query): SimpleXMLElement
    {
        global $dic;

        return $dic->get(LastFmQueryInterface::class)->getLastFmResults($method, $query);
    }

    /**
     * get_songs_like
     * Returns a list of similar songs
     * @return array<int, array{
     *     id: ?int,
     *     name: string,
     *     rel: ?string,
     *     mbid?: ?string
     * }>
     */
    public static function get_songs_like(int $song_id, int $limit = 5, bool $local_only = true): array
    {
        if (!AmpConfig::get('lastfm_api_key')) {
            return [];
        }

        $song   = new Song($song_id);
        $artist = new Artist($song->artist);

        if ($artist->isNew()) {
            debug_event(
                self::class,
                sprintf(
                    'Artist `%d` of Song `%d` is invalid, skip recommendation lookup',
                    $song->artist,
                    $song->id
                ),
                LegacyLogger::LOG_LEVEL_WARNING
            );

            return [];
        }

        $query = self::songs_like_query((string) $artist->get_fullname(), (string) $song->title, $song->mbid);

        $cache = self::get_recommendation_cache('song', $song_id, true);
        if ($cache === null || !$cache['id']) {
            $similars = [];
            try {
                $xml = self::get_lastfm_results('track.getsimilar', $query);
                if ($xml->similartracks) {
                    $catalog_disable = AmpConfig::get('catalog_disable');
                    foreach ($xml->similartracks->children() as $child) {
                        $song_name   = $child->name;
                        $artist_name = $child->artist->name;
                        $searchname  = Catalog::trim_prefix((string) $artist_name);
                        $s_name      = $searchname['string'];
                        $s_fullname  = trim(trim((string) $searchname['prefix']) . ' ' . trim((string) $searchname['string']));

                        if ($catalog_disable) {
                            $sql = <<<SQL
                                SELECT `song`.`id`
                                FROM `song`
                                    LEFT JOIN `artist` ON `song`.`artist`=`artist`.`id`
                                    LEFT JOIN `catalog` ON `song`.`catalog` = `catalog`.`id`
                                WHERE `song`.`title` = ? AND
                                      (`artist`.`name` = ? OR LTRIM(CONCAT(COALESCE(`artist`.`prefix`, ''), ' ', `artist`.`name`)) = ?) AND
                                      `catalog`.`enabled` = '1'
                                SQL;
                        } else {
                            $sql = <<<SQL
                                SELECT `song`.`id`
                                FROM `song`
                                    LEFT JOIN `artist` ON `song`.`artist`=`artist`.`id`
                                WHERE `song`.`title` = ? AND
                                      (`artist`.`name` = ? OR LTRIM(CONCAT(COALESCE(`artist`.`prefix`, ''), ' ', `artist`.`name`)) = ?)
                                SQL;
                        }

                        $db_result = Dba::read($sql, [$song_name, $s_name, $s_fullname]);
                        if ($result = Dba::fetch_assoc($db_result)) {
                            $local_id = (int) $result['id'];
                            debug_event(self::class, sprintf('%s matched local song %d', $song_name, $local_id), 4);
                            $similars[] = [
                                'id' => $local_id,
                                'name' => $song_name,
                                'rel' => $artist_name
                            ];
                        } else {
                            //debug_event(self::class, "$name did not match any local song", 5);
                            $similars[] = [
                                'id' => null,
                                'name' => $song_name,
                                'rel' => $artist_name
                            ];
                        }
                    }

                    self::update_recommendation_cache('song', $song_id, $similars);
                }
            } catch (LastFmQueryFailedException) {
                // Ignore request errors here
            }
        }

        if (!isset($similars) || $similars === []) {
            $similars = $cache['items'] ?? [];
        }

        if ($similars) {
            $results = [];
            foreach ($similars as $similar) {
                /** @var array{id: ?int, name: string, rel: ?string, mbid: ?string} $similar */
                if (!$local_only || $similar['id'] !== null) {
                    $results[] = $similar;
                }

                if ($limit && count($results) >= $limit) {
                    break;
                }
            }
        }

        return $results ?? [];
    }

    /**
     * Migrate an object associate stats to a new object
     */
    public static function migrate(string $object_type, int $old_object_id): void
    {
        self::delete_recommendation_cache($object_type, $old_object_id);
    }

    /**
     * songs_like_query
     * Last.fm needs the track as well as the artist to find similar tracks
     */
    public static function songs_like_query(string $artist, string $title, ?string $mbid): string
    {
        if (!in_array($mbid, [null, '', '0'], true)) {
            return 'mbid=' . rawurlencode($mbid);
        }

        return 'artist=' . rawurlencode($artist) . '&track=' . rawurlencode($title);
    }

    /**
     * delete_recommendation_cache
     */
    protected static function delete_recommendation_cache(string $type, int $object_id): void
    {
        $cache = self::get_recommendation_cache($type, $object_id);
        if ($cache !== null && $cache['id']) {
            Dba::write('DELETE FROM `recommendation_item` WHERE `recommendation` = ?', [$cache['id']]);
            Dba::write('DELETE FROM `recommendation` WHERE `id` = ?', [$cache['id']]);
        }
    }

    /**
     * @return null|array{
     *     id: int,
     *     last_update: string,
     *     items?: array<int, array{
     *         id: ?int,
     *         name: string,
     *         rel: ?string,
     *         mbid: ?string
     *     }>
     * }
     */
    protected static function get_recommendation_cache(string $type, int $object_id, bool $get_items = false): ?array
    {
        $cache      = null;
        $sql        = "SELECT `id`, `last_update` FROM `recommendation` WHERE `object_type` = ? AND `object_id` = ?";
        $db_results = Dba::read($sql, [$type, $object_id]);
        if ($row = Dba::fetch_assoc($db_results)) {
            $cache = [
                'id' => (int) $row['id'],
                'last_update' => (string) $row['last_update'],
            ];

            // without cron the expiry happens here, and only for the one row asked about
            if (!AmpConfig::get('cron_cache') && ((int) $row['last_update']) < (time() - self::CACHE_LIFETIME)) {
                Dba::write('DELETE FROM `recommendation` WHERE `id` = ?', [$cache['id']]);

                return null;
            }
        }

        if (is_array($cache) && $get_items) {
            $cache['items'] = [];
            $sql            = "SELECT `recommendation_id` AS `id`, `name`, `rel`, `mbid` FROM `recommendation_item` WHERE `recommendation` = ?";
            $db_results     = Dba::read($sql, [$cache['id']]);
            while ($results = Dba::fetch_assoc($db_results)) {
                $cache['items'][] = [
                    'id' => ($results['id'] !== null) ? (int) $results['id'] : null,
                    'name' => (string) $results['name'],
                    'rel' => ($results['rel'] !== null) ? (string) $results['rel'] : null,
                    'mbid' => ($results['mbid'] !== null) ? (string) $results['mbid'] : null,
                ];
            }

            return $cache;
        }

        return null;
    }

    /**
     * update_recommendation_cache
     * Updates the recommendation cache for a given object type and object ID with provided recommendations.
     *
     * @param array<array{
     *     id?: ?int,
     *     name?: ?string,
     *     rel?: ?string,
     *     mbid?: ?string
     * }> $recommendations
     */
    protected static function update_recommendation_cache(string $type, int $object_id, array $recommendations): void
    {
        if ($recommendations !== []) {
            self::delete_recommendation_cache($type, $object_id);
            $sql = "INSERT INTO `recommendation` (`object_type`, `object_id`, `last_update`) VALUES (?, ?, ?)";
            Dba::write($sql, [$type, $object_id, time()]);
            $insertid = Dba::insert_id();
            foreach ($recommendations as $recommendation) {
                $sql = "INSERT INTO `recommendation_item` (`recommendation`, `recommendation_id`, `name`, `rel`, `mbid`) VALUES (?, ?, ?, ?, ?)";
                Dba::write($sql, [
                    $insertid,
                    $recommendation['id'] ?? null,
                    $recommendation['name'] ?? null,
                    $recommendation['rel'] ?? null,
                    $recommendation['mbid'] ?? null
                ]);
            }
        }
    }

    /**
     * @deprecated inject dependency
     */
    private static function getDatabaseConnection(): DatabaseConnectionInterface
    {
        global $dic;

        return $dic->get(DatabaseConnectionInterface::class);
    }
}
