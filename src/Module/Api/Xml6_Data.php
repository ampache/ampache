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

use Ampache\Config\AmpConfig;
use Ampache\Module\Art\Art;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Query\Search;
use Ampache\Module\Playback\Democratic;
use Ampache\Module\Playback\Stream;
use Ampache\Module\Statistics\Rating;
use Ampache\Module\Statistics\Userflag;
use Ampache\Module\User\Activity\Useractivity;
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ApiChildRepositoryInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\LicenseRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Label;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\Live_Stream;
use Ampache\Repository\Model\Metadata;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\Shoutbox;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Tag;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Ampache\Repository\PodcastRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;

/**
 * Xml6_Data Class
 *
 * This class takes care of all of the api version 6 XML document stuff. It is a service resolved
 * through the container; only the three formatters that take no dependencies stay static, because
 * the legacy static Api6 class still calls them
 */
final class Xml6_Data
{
    private int $count  = 0;
    private ?int $limit = 5000;
    private int $offset = 0;

    public function __construct(
        private AlbumRepositoryInterface $albumRepository,
        private BookmarkRepositoryInterface $bookmarkRepository,
        private LabelRepositoryInterface $labelRepository,
        private LicenseRepositoryInterface $licenseRepository,
        private PodcastRepositoryInterface $podcastRepository,
        private SongRepositoryInterface $songRepository,
        private ApiChildRepositoryInterface $apiChildRepository,
    ) {}

    /**
     * empty
     *
     * This generates an empty root element
     */
    public static function empty(): string
    {
        return "<?xml version=\"1.0\" encoding=\"" . AmpConfig::get('site_charset', 'UTF-8') . "\" ?>\n<root>\n</root>\n";
    }

    /**
     * error
     *
     * This generates a standard XML Error message
     * nothing fancy here...
     */
    public static function error(int|string $code, string $string, string $action, string $type): string
    {
        $xml_string = "\t<error errorCode=\"$code\">\n\t\t<errorAction>" . XmlCdata::wrap($action) . "</errorAction>\n\t\t<errorType>" . XmlCdata::wrap($type) . "</errorType>\n\t\t<errorMessage>" . XmlCdata::wrap($string) . "</errorMessage>\n\t</error>";

        return Api::output_xml($xml_string);
    }

    /**
     * success
     *
     * This generates a standard XML Success message
     * nothing fancy here...
     *
     * @param string $string success message
     * @param array<string, string> $return_data
     */
    public static function success(string $string, array $return_data = []): string
    {
        $xml_string = "\t<success code=\"1\">\n\t<message>" . XmlCdata::wrap($string) . "</message></success>";
        foreach ($return_data as $title => $data) {
            $xml_string .= "\n\t<$title>" . XmlCdata::wrap($data) . "</$title>";
        }

        return Api::output_xml($xml_string);
    }

    /**
     * _genre_string
     *
     * This returns the formatted 'genre' string for an xml document
     * @param array<int, array{id: int, name: string, is_hidden: int, count: int}> $tags
     */
    private static function _genre_string(array $tags): string
    {
        $string = '';

        if (!empty($tags)) {
            $atags = [];
            foreach ($tags as $tag) {
                if (array_key_exists($tag['id'], $atags)) {
                    $atags[$tag['id']]['count']++;
                } else {
                    $atags[$tag['id']] = [
                        "name" => $tag['name'],
                        "count" => 1
                    ];
                }
            }

            foreach ($atags as $tag_id => $data) {
                $string .= "\t<genre id=\"" . $tag_id . "\">\t<name>" . XmlCdata::wrap($data['name']) . "</name></genre>\n";
            }
        }

        return $string;
    }

    /**
     * albums
     *
     * This echos out a standard albums XML document, it pays attention to the limit
     *
     * @param array<int|string> $objects Album id's to include
     * @param string[] $include Array of other items to include.
     * @param bool $full_xml whether to return a full XML document or just the node.
     */
    public function albums(array $objects, array $include, User $user, string $auth, bool $full_xml = true): string
    {
        $totalCount  = $this->count ?: Catalog::get_update_info('album', $user->id);
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml) ? "<total_count>" . $totalCount . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        // original year (fall back to regular year)
        $original_year = AmpConfig::get('use_original_year');

        Album::build_cache($objects);
        Rating::build_cache('album', $objects);
        Userflag::build_cache('album', $objects);
        // the songs of every album on the page, read once instead of once per album
        if (count($objects) > 1 && in_array('songs', $include, true)) {
            Song::build_cache($this->songRepository->getIdsByAlbums($objects));
        }

        foreach ($objects as $album_id) {
            $album = new Album((int) $album_id);
            if ($album->isNew()) {
                continue;
            }

            $album_artists = [];
            foreach ($album->get_artists() as $artist_id) {
                $album_artists[] = Artist::get_name_array_by_id($artist_id);
            }
            $song_artists = [];
            foreach ($album->get_song_artists() as $artist_id) {
                $song_artists[] = Artist::get_name_array_by_id($artist_id);
            }

            $rating      = new Rating($album->id, 'album');
            $user_rating = $rating->get_user_rating($user->getId());
            $flag        = new Userflag($album->id, 'album');
            $year        = ($original_year && $album->original_year)
                ? $album->original_year
                : $album->year;

            $string .= "<album id=\"" . $album->id . "\">\n\t<name>" . XmlCdata::wrap($album->get_fullname()) . "</name>\n\t<prefix>" . XmlCdata::wrap($album->prefix) . "</prefix>\n\t<basename>" . XmlCdata::wrap($album->name) . "</basename>\n";
            if ($album->get_parent_fullname() != "") {
                foreach ($album_artists as $album_artist) {
                    $string .= "\t<artist id=\"" . $album_artist['id'] . "\"><name>" . XmlCdata::wrap($album_artist['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($album_artist['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($album_artist['basename']) . "</basename>\n</artist>\n";
                }
            }
            foreach ($song_artists as $song_artist) {
                $string .= "\t<songartist id=\"" . $song_artist['id'] . "\"><name>" . XmlCdata::wrap($song_artist['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($song_artist['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($song_artist['basename']) . "</basename>\n</songartist>\n";
            }

            // Handle includes
            $songs = (in_array("songs", $include)) ? $this->songs($this->songRepository->getByAlbum($album->id), $user, $auth, false) : '';

            // Build the Art URL, include session
            $art_url = Art::url($album->id, 'album', $auth);
            $string .= "\t<time>" . $album->time . "</time>\n\t<year>" . $year . "</year>\n\t<tracks>" . $songs . "</tracks>\n\t<songcount>" . $album->song_count . "</songcount>\n\t<diskcount>" . $album->disk_count . "</diskcount>\n\t<type>" . $album->release_type . "</type>\n" . self::_genre_string($album->get_tags()) . "\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<has_art>" . ($album->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<mbid>" . XmlCdata::wrap($album->mbid) . "</mbid>\n\t<mbid_group>" . XmlCdata::wrap($album->mbid_group) . "</mbid_group>\n\t<addition_time>" . (int) $album->addition_time . "</addition_time>\n\t<playcount>" . $album->total_count . "</playcount>\n\t<skipcount>" . $album->total_skip . "</skipcount>\n\t<original_year>" . (int) $album->original_year . "</original_year>\n\t<release_status>" . XmlCdata::wrap($album->release_status) . "</release_status>\n\t<barcode>" . XmlCdata::wrap($album->barcode) . "</barcode>\n\t<catalog_number>" . XmlCdata::wrap($album->catalog_number) . "</catalog_number>\n\t<version>" . XmlCdata::wrap($album->version) . "</version>\n</album>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * artists
     *
     * This takes an array of artists and then returns a pretty xml document with the information
     * we want
     *
     * @param array<int|string> $objects Artist id's to include
     * @param string[] $include Array of other items to include.
     * @param bool $full_xml whether to return a full XML document or just the node.
     */
    public function artists(array $objects, array $include, User $user, string $auth, bool $full_xml = true): string
    {
        $totalCount  = $this->count ?: Catalog::get_update_info('artist', $user->id);
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml) ? "<total_count>" . $totalCount . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        Artist::build_cache($objects);
        Rating::build_cache('artist', $objects);
        Userflag::build_cache('artist', $objects);
        // the albums and songs of every artist on the page, read once instead of once per artist
        if (count($objects) > 1) {
            if (in_array('albums', $include, true)) {
                Album::build_cache($this->albumRepository->getIdsByArtists($objects));
            }
            if (in_array('songs', $include, true)) {
                Song::build_cache($this->songRepository->getIdsByArtists($objects));
            }
        }

        foreach ($objects as $artist_id) {
            $artist = new Artist((int) $artist_id);
            if ($artist->isNew()) {
                continue;
            }

            $rating      = new Rating($artist->id, 'artist');
            $user_rating = $rating->get_user_rating($user->getId());
            $flag        = new Userflag($artist->id, 'artist');
            $tag_string  = self::_genre_string($artist->get_tags());

            // Build the Art URL, include session
            $art_url = Art::url($artist->id, 'artist', $auth);

            // Handle includes
            $albums = (in_array("albums", $include)) ? $this->albums($this->albumRepository->getAlbumByArtist($artist->id), [], $user, $auth, false) : '';
            $songs  = (in_array("songs", $include)) ? $this->songs($this->songRepository->getByArtist($artist->id), $user, $auth, false) : '';

            $string .= "<artist id=\"" . $artist->id . "\">\n\t<name>" . XmlCdata::wrap($artist->get_fullname()) . "</name>\n\t<prefix>" . XmlCdata::wrap($artist->prefix) . "</prefix>\n\t<basename>" . XmlCdata::wrap($artist->name) . "</basename>\n" . $tag_string . "\t<albums>" . $albums . "</albums>\n\t<albumcount>" . $artist->album_count . "</albumcount>\n\t<songs>" . $songs . "</songs>\n\t<songcount>" . $artist->song_count . "</songcount>\n\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<has_art>" . ($artist->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<mbid>" . XmlCdata::wrap($artist->mbid) . "</mbid>\n\t<summary>" . XmlCdata::wrap($artist->summary) . "</summary>\n\t<time>" . XmlCdata::wrap($artist->time) . "</time>\n\t<yearformed>" . (int) $artist->yearformed . "</yearformed>\n\t<placeformed>" . XmlCdata::wrap($artist->placeformed) . "</placeformed>\n\t<addition_time>" . (int) $artist->addition_time . "</addition_time>\n\t<last_update>" . (int) $artist->last_update . "</last_update>\n\t<playcount>" . $artist->total_count . "</playcount>\n\t<skipcount>" . $artist->total_skip . "</skipcount>\n</artist>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * bookmarks
     *
     * This returns bookmarks to the user, in a pretty xml document with the information
     *
     * @param int[] $bookmarks Bookmark id's to include
     * @param bool $include if true include the object in the bookmark
     */
    public function bookmarks(array $bookmarks, string $auth, bool $include = false): string
    {
        $this->count = $this->count ?: count($bookmarks);
        $bookmarks   = Api::filter_objects($bookmarks, $this->count, $this->offset, $this->limit);

        $bookmarkRepository = $this->bookmarkRepository;

        $string = "";
        foreach ($bookmarks as $bookmark_id) {
            $bookmark = $bookmarkRepository->findById($bookmark_id);
            if ($bookmark === null) {
                continue;
            }

            $string .= "<bookmark id=\"$bookmark_id\">\n\t<user>" . XmlCdata::wrap($bookmark->getUserName()) . "</user>\n\t<object_type>" . XmlCdata::wrap($bookmark->object_type) . "</object_type>\n\t<object_id>" . $bookmark->object_id . "</object_id>\n\t<position>" . $bookmark->position . "</position>\n\t<client>" . XmlCdata::wrap($bookmark->comment) . "</client>\n\t<creation_date>" . $bookmark->creation_date . "</creation_date>\n\t<update_date>" . XmlCdata::wrap($bookmark->update_date) . "</update_date>\n";
            $user = User::get_from_username($bookmark->getUserName());
            if (
                $include
                && $user !== null
            ) {
                switch ($bookmark->object_type) {
                    case 'song':
                        $string .= $this->songs([$bookmark->object_id], $user, $auth, false);
                        break;
                    case 'podcast_episode':
                        $string .= $this->podcast_episodes([$bookmark->object_id], $user, $auth, false);
                        break;
                    case 'video':
                        $string .= $this->videos([$bookmark->object_id], $user, $auth, false);
                        break;
                }
            }
            $string .= "</bookmark>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * browses
     *
     * This takes a name array of objects and return the data in XML format
     *
     * @param array<int, array{id: int|string, name: string}> $objects Array of object_ids ["id" => 1, "name" => 'Artist Name']
     */
    public function browses(array $objects, string $parent_type, string $child_type, ?int $parent_id = null, ?int $catalog_id = null): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n";

        $string .= "<catalog_id>" . $catalog_id . "</catalog_id>\n"
            . "<parent_id>" . $parent_id . "</parent_id>\n"
            . "<parent_type>" . $parent_type . "</parent_type>\n"
            . "<child_type>" . $child_type . "</child_type>\n";

        $pattern = '/^(' . implode('\\s|', explode('|', AmpConfig::get('catalog_prefix_pattern', 'The|An|A|Die|Das|Ein|Eine|Les|Le|La'))) . '\\s)(.*)/i';
        foreach ($objects as $object) {
            $trimmed  = Catalog::trim_prefix(trim((string) $object['name']), $pattern);
            $prefix   = $trimmed['prefix'];
            $basename = $trimmed['string'];
            $string .= "<browse id=\"" . $object['id'] . "\">\n"
                . "\t<name>" . XmlCdata::wrap($object['name']) . "</name>\n"
                . "\t<prefix>" . XmlCdata::wrap($prefix) . "</prefix>\n"
                . "\t<basename>" . XmlCdata::wrap($basename) . "</basename>\n</browse>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * catalogs
     *
     * This returns catalogs to the user, in a pretty xml document with the information
     *
     * @param array<int|string> $objects group of catalog id's
     * @param bool $full_xml whether to return a full XML document or just the node.
     */
    public function catalogs(array $objects, User $user, bool $full_xml = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml) ? "<total_count>" . Catalog::get_update_info('catalog', $user->id) . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        Catalog::build_cache($objects);

        foreach ($objects as $catalog_id) {
            $catalog = Catalog::create_from_id((int) $catalog_id);
            if ($catalog === null) {
                break;
            }
            $string .= "<catalog id=\"$catalog_id\">\n\t<name>" . XmlCdata::wrap($catalog->name) . "</name>\n\t<type>" . XmlCdata::wrap($catalog->catalog_type) . "</type>\n\t<gather_types>" . XmlCdata::wrap($catalog->gather_types) . "</gather_types>\n\t<enabled>" . $catalog->enabled . "</enabled>\n\t<last_add>" . $catalog->last_add . "</last_add>\n\t<last_clean>" . $catalog->last_clean . "</last_clean>\n\t<last_update>" . $catalog->last_update . "</last_update>\n\t<path>" . XmlCdata::wrap($catalog->get_f_info()) . "</path>\n\t<rename_pattern>" . XmlCdata::wrap($catalog->rename_pattern) . "</rename_pattern>\n\t<sort_pattern>" . XmlCdata::wrap($catalog->sort_pattern) . "</sort_pattern>\n</catalog>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * deleted
     *
     * This takes an array of deleted objects and return XML based on the type of object
     * we want
     *
     * @param string $object_type ('song', 'podcast_episode', 'video')
     * @param array<int, array{
     *     id: int,
     *     addition_time: int,
     *     delete_time: int,
     *     title: string,
     *     file: string,
     *     catalog: int,
     *     total_count: int,
     *     total_skip: int,
     *     update_time?: int,
     *     album?: int,
     *     artist?: int,
     *     podcast?: int,
     * }> $objects deleted object list
     */
    public function deleted(string $object_type, array $objects): string
    {
        $this->count = $this->count ?: count($objects);
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = '';
        // here is where we call the object type
        foreach ($objects as $row) {
            switch ($object_type) {
                case 'song':
                    if (isset($row['album']) && isset($row['artist']) && isset($row['update_time'])) {
                        // id, addition_time, delete_time, title, file, `catalog`, total_count, total_skip, update_time, album, artist
                        $string .= "<deleted_song id=\"" . $row['id'] . "\">\n\t<addition_time>" . $row['addition_time'] . "</addition_time>\n\t<delete_time>" . $row['delete_time'] . "</delete_time>\n\t<title>" . XmlCdata::wrap($row['title']) . "</title>\n\t<file>" . XmlCdata::wrap($row['file']) . "</file>\n\t<catalog>" . $row['catalog'] . "</catalog>\n\t<total_count>" . $row['total_count'] . "</total_count>\n\t<total_skip>" . $row['total_skip'] . "</total_skip>\n\t<update_time>" . $row['update_time'] . "</update_time>\n\t<album>" . $row['album'] . "</album>\n\t<artist>" . $row['artist'] . "</artist>\n</deleted_song>\n";
                    }
                    break;
                case 'podcast_episode':
                    if (isset($row['podcast'])) {
                        // id, addition_time, delete_time, title, file, `catalog`, total_count, total_skip, podcast
                        $string .= "\t<deleted_podcast_episode id=\"" . $row['id'] . "\">\n\t<addition_time>" . $row['addition_time'] . "</addition_time>\n\t<delete_time>" . $row['delete_time'] . "</delete_time>\n\t<title>" . XmlCdata::wrap($row['title']) . "</title>\n\t<file>" . XmlCdata::wrap($row['file']) . "</file>\n\t<catalog>" . $row['catalog'] . "</catalog>\n\t<total_count>" . $row['total_count'] . "</total_count>\n\t<total_skip>" . $row['total_skip'] . "</total_skip>\n\t<podcast>" . $row['podcast'] . "</podcast>\n\t</deleted_podcast_episode>\n";
                    }
                    break;
                case 'video':
                    // id, addition_time, delete_time, title, file, catalog, total_count, total_skip
                    $string .= "<deleted_video id=\"" . $row['id'] . "\">\n\t<addition_time>" . $row['addition_time'] . "</addition_time>\n\t<delete_time>" . $row['delete_time'] . "</delete_time>\n\t<title>" . XmlCdata::wrap($row['title']) . "</title>\n\t<file>" . XmlCdata::wrap($row['file']) . "</file>\n\t<catalog>" . $row['catalog'] . "</catalog>\n\t<total_count>" . $row['total_count'] . "</total_count>\n\t<total_skip>" . $row['total_skip'] . "</total_skip>\n</deleted_video>\n";
            }
        }

        return Api::output_xml($string);
    }

    /**
     * democratic
     *
     * This handles creating an xml document for democratic items, this can be a little complicated
     * due to the votes and all of that
     *
     * @param array<int, array{
     *     object_type: LibraryItemEnum,
     *     object_id: int,
     *     track_id: int,
     *     track: int
     * }> $object_ids Object IDs
     */
    public function democratic(array $object_ids, User $user, string $auth): string
    {
        $democratic = Democratic::get_current_playlist($user);

        $string = '';
        foreach ($object_ids as $data) {
            $className = ObjectTypeToClassNameMapper::map($data['object_type']->value);
            /** @var Song $song */
            $song = new $className($data['object_id']);
            if ($song->isNew()) {
                continue;
            }
            $song->fill_ext_info();

            // FIXME: This is duplicate code and so wrong, functions need to be improved
            $tag         = new Tag((int) ($song->get_tags()[0]['id'] ?? 0));
            $song_album  = $this->albumRepository->getNames($song->album);
            $song_artist = Artist::get_name_array_by_id($song->artist);
            $tag_string  = self::_genre_string($song->get_tags());
            $rating      = new Rating($song->id, 'song');
            $user_rating = $rating->get_user_rating($user->getId());
            $art_url     = Art::url($song->album, 'album', $auth);
            $songType    = $song->type;
            $songMime    = $song->mime;
            $songBitrate = $song->bitrate;
            $play_url    = $song->play_url('', 'api', false, $user->id, $user->streamtoken);

            $string .= "<song id=\"" . $song->id . "\">\n\t<name>" . XmlCdata::wrap($song->get_fullname()) . "</name>\n\t<title>" . XmlCdata::wrap($song->get_fullname()) . "</title>\n"
                . "\t<artist id=\"" . $song->artist . "\"><name>" . XmlCdata::wrap($song_artist['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($song_artist['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($song_artist['basename']) . "</basename>\n</artist>\n"
                . "\t<album id=\"" . $song->album . "\"><name>" . XmlCdata::wrap($song_album['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($song_album['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($song_album['basename']) . "</basename>\n</album>\n"
                . "\t<genre id=\"" . ($tag->id ?: '') . "\"><name>" . XmlCdata::wrap(($tag->name ?: '')) . "</name></genre>\n";
            $string .= $tag_string . "\t<track>" . $song->track . "</track>\n\t<time>" . XmlCdata::wrap($song->time) . "</time>\n\t<format>" . $songType . "</format>\n\t<bitrate>" . $songBitrate . "</bitrate>\n\t<mime>" . XmlCdata::wrap($songMime) . "</mime>\n\t<url>" . XmlCdata::wrap($play_url) . "</url>\n\t<size>" . $song->size . "</size>\n\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<has_art>" . ($song->has_art() ? 1 : 0) . "</has_art>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n<playcount>" . $song->total_count . "</playcount>\n\t<vote>" . $democratic->get_vote($data['track_id']) . "</vote>\n</song>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * genres
     *
     * This returns genres to the user, in a pretty xml document with the information
     *
     * @param array<int|string> $objects Genre id's to include
     */
    public function genres(array $objects, User $user): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = "<total_count>" . Catalog::get_update_info('tag', $user->id) . "</total_count>\n<md5>" . $md5 . "</md5>\n";

        Tag::build_cache($objects);

        foreach ($objects as $tag_id) {
            $tag = new Tag((int) $tag_id);
            if ($tag->isNew()) {
                continue;
            }

            $merged = $tag->get_merged_tags();
            $merge  = '';
            foreach ($merged as $mergedTag) {
                $merge .= "<merge id=\"" . $mergedTag['id'] . "\">" . XmlCdata::wrap($mergedTag['name']) . "</merge>";
            }
            $string .= "<genre id=\"$tag_id\">\n\t<name>" . XmlCdata::wrap($tag->name) . "</name>\n\t<albums>" . $tag->album . "</albums>\n\t<artists>" . $tag->artist . "</artists>\n\t<songs>" . $tag->song . "</songs>\n\t<videos>" . $tag->video . "</videos>\n\t<playlists>0</playlists>\n\t<live_streams>0</live_streams><is_hidden>" . $tag->is_hidden . "</is_hidden>";

            $string .= (empty($merge))
                ? '<merge/>'
                : $merge;
            $string .= "\n</genre>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * index
     *
     * This takes an array of object_ids and return XML based on the type of object
     * we want
     *
     * @param array<int|string> $objects Array of object_ids (Mixed string|int)
     * @param string $object_type 'album_artist'|'album'|'artist'|'catalog'|'live_stream'|'playlist'|'podcast_episode'|'podcast'|'share'|'song_artist'|'song'|'video'
     * @param bool $include include children from objects that have them
     */
    public function index(array $objects, string $object_type, User $user, bool $include = false): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n";

        switch ($object_type) {
            case 'album_artist':
                foreach ($objects as $object_id) {
                    if ($include) {
                        $string .= "<artist id=\"" . $object_id . "\">\n";
                        foreach ($this->apiChildRepository->getAlbumIdsOfArtist((int) $object_id, 'album', false) as $childId) {
                            $string .= "<album id=\"" . $childId . "\"/>\n";
                        }
                        $string .= "</artist>\n";
                    } else {
                        $string .= "<artist id=\"" . $object_id . "\"/>\n";
                    }
                }
                break;
            case 'song_artist':
                foreach ($objects as $object_id) {
                    if ($include) {
                        $string .= "<artist id=\"" . $object_id . "\">\n";
                        foreach ($this->apiChildRepository->getAlbumIdsOfArtist((int) $object_id, 'song', false) as $childId) {
                            $string .= "<album id=\"" . $childId . "\"/>\n";
                        }
                        $string .= "</artist>\n";
                    } else {
                        $string .= "<artist id=\"" . $object_id . "\"/>\n";
                    }
                }
                break;
            case 'artist':
                foreach ($objects as $object_id) {
                    if ($include) {
                        $string .= "<artist id=\"" . $object_id . "\">\n";
                        foreach ($this->apiChildRepository->getAlbumIdsOfArtist((int) $object_id, null, false) as $childId) {
                            $string .= "<album id=\"" . $childId . "\"/>\n";
                        }
                        $string .= "</artist>\n";
                    } else {
                        $string .= "<artist id=\"" . $object_id . "\"/>\n";
                    }
                }
                break;
            case 'album':
                foreach ($objects as $object_id) {
                    if ($include) {
                        $string .= "<album id=\"" . $object_id . "\">\n";
                        foreach ($this->apiChildRepository->getSongIdsOfAlbum((int) $object_id, false) as $childId) {
                            $string .= "<song id=\"" . $childId . "\"/>\n";
                        }
                        $string .= "</album>\n";
                    } else {
                        $string .= "<album id=\"" . $object_id . "\"/>\n";
                    }
                }
                break;
            case 'playlist':
                foreach ($objects as $object_id) {
                    if ($include) {
                        $string .= "<playlist id=\"" . $object_id . "\">\n";
                        /**
                         * Strip smart_ from playlist id and compare to original
                         * smartlist = 'smart_1'
                         * playlist = 1000000
                         */
                        if ((int) $object_id === 0) {
                            $playlist = new Search((int) str_replace('smart_', '', (string) $object_id), 'song', $user);
                            foreach ($playlist->get_items() as $song) {
                                $string .= "<song id=\"" . $song['object_id'] . "\"></song>\n";
                            }
                        } else {
                            foreach ($this->apiChildRepository->getPlaylistItems((int) $object_id, false) as $item) {
                                $string .= "<" . $item['object_type'] . " id=\"" . $item['object_id'] . "\"></" . $item['object_type'] . ">\n";
                            }
                        }
                        $string .= "</playlist>\n";
                    } else {
                        $string .= "<playlist id=\"" . $object_id . "\"/>\n";
                    }
                }
                break;
            case 'podcast':
                foreach ($objects as $object_id) {
                    if ($include) {
                        $string .= "<podcast id=\"" . $object_id . "\">\n";
                        foreach ($this->apiChildRepository->getEpisodeIdsOfPodcast((int) $object_id) as $childId) {
                            $string .= "<podcast_episode id=\"" . $childId . "\"></podcast_episode>\n";
                        }
                        $string .= "</podcast>\n";
                    } else {
                        $string .= "<podcast id=\"" . $object_id . "\"/>\n";
                    }
                }
                break;
            case 'catalog':
            case 'live_stream':
            case 'podcast_episode':
            case 'share':
            case 'song':
            case 'video':
                foreach ($objects as $object_id) {
                    $string .= "<$object_type id=\"" . $object_id . "\"/>\n";
                }
                break;
        }

        return Api::output_xml($string);
    }

    /**
     * indexes
     *
     * This takes an array of object_ids and return XML based on the type of object
     * we want
     *
     * @param array<int|string> $objects Array of object_ids (Mixed string|int)
     * @param string $object_type 'album_artist'|'album'|'artist'|'catalog'|'live_stream'|'playlist'|'podcast_episode'|'podcast'|'share'|'song_artist'|'song'|'video'
     * @param bool $full_xml whether to return a full XML document or just the node.
     * @param bool $include include episodes from podcasts or tracks in a playlist
     */
    public function indexes(array $objects, string $object_type, User $user, string $auth, bool $full_xml = true, bool $include = false): string
    {
        // you might not want the joined tables for playlists
        $total_count = $this->count ?: ((AmpConfig::get('hide_search', false) && $object_type == 'playlist')
            ? Catalog::get_update_info('search', $user->id) + Catalog::get_update_info('playlist', $user->id)
            : Catalog::get_update_info($object_type, $user->id));
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);
        // the page's objects, and the children an include renders under each of them, read once
        switch ($object_type) {
            case 'song':
                Song::build_cache($objects);
                break;
            case 'album':
                Album::build_cache($objects);
                if ($include && count($objects) > 1) {
                    Song::build_cache($this->songRepository->getIdsByAlbums($objects));
                }
                break;
            case 'artist':
            case 'album_artist':
            case 'song_artist':
                Artist::build_cache($objects);
                if ($include && count($objects) > 1) {
                    Album::build_cache($this->albumRepository->getIdsByArtists($objects));
                    Song::build_cache($this->songRepository->getIdsByArtists($objects));
                }
                break;
        }

        $string = ($full_xml) ? "<total_count>" . $total_count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        // here is where we call the object type
        switch ($object_type) {
            case 'catalog':
                $string .= $this->catalogs($objects, $user, false);
                break;
            case 'album_artist':
            case 'artist':
            case 'song_artist':
                foreach ($objects as $object_id) {
                    if ($include) {
                        $string .= $this->artists([(int) $object_id], ['songs', 'albums'], $user, $auth, false);
                    } else {
                        $artist = new Artist((int) $object_id);
                        if ($artist->isNew()) {
                            continue;
                        }
                        $albums = $this->albumRepository->getAlbumByArtist((int) $object_id);
                        $string .= "<artist id=\"" . $object_id . "\">\n\t<name>" . XmlCdata::wrap($artist->get_fullname()) . "</name>\n\t<prefix>" . XmlCdata::wrap($artist->prefix) . "</prefix>\n\t<basename>" . XmlCdata::wrap($artist->name) . "</basename>\n";
                        foreach ($albums as $album_id) {
                            if ($album_id > 0) {
                                $album = new Album($album_id);
                                if ($album->isNew()) {
                                    continue;
                                }

                                $string .= "\t<album id=\"" . $album_id . "\">\t<name>" . XmlCdata::wrap($album->get_fullname()) . "</name>\n\t<prefix>" . XmlCdata::wrap($album->prefix) . "</prefix>\n\t<basename>" . XmlCdata::wrap($album->name) . "</basename>\n\t</album>\n";
                            }
                        }
                        $string .= "</artist>\n";
                    }
                }
                break;
            case 'album':
                foreach ($objects as $object_id) {
                    if ($include) {
                        $string .= $this->albums([(int) $object_id], ['songs'], $user, $auth, false);
                    } else {
                        $album = new Album((int) $object_id);
                        if ($album->isNew()) {
                            continue;
                        }

                        $string .= "<$object_type id=\"" . $object_id . "\">\n\t<name>" . XmlCdata::wrap($album->get_fullname()) . "</name>\n\t<prefix>" . XmlCdata::wrap($album->prefix) . "</prefix>\n\t<basename>" . XmlCdata::wrap($album->name) . "</basename>\n";
                        if ($album->get_parent_fullname() != "") {
                            $album_artist = [
                                "id" => $album->findAlbumArtist(),
                                "name" => $album->get_parent_fullname(),
                                "prefix" => $album->artist_prefix,
                                "basename" => $album->artist_name
                            ];
                            $string .= "\t<artist id=\"" . $album_artist['id'] . "\">\t<name>" . XmlCdata::wrap($album_artist['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($album_artist['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($album_artist['basename']) . "</basename>\n</artist>\n";
                        }
                        $string .= "</$object_type>\n";
                    }
                }
                break;
            case 'song':
                foreach ($objects as $object_id) {
                    $song = new Song((int) $object_id);
                    if ($song->isNew()) {
                        continue;
                    }

                    $song_album  = $this->albumRepository->getNames($song->album);
                    $song_artist = Artist::get_name_array_by_id($song->artist);
                    $string .= "<$object_type id=\"" . $object_id . "\">\n\t<title>" . XmlCdata::wrap($song->get_fullname()) . "</title>\n\t<name>" . XmlCdata::wrap($song->get_fullname()) . "</name>\n"
                        . "\t<artist id=\"" . $song->artist . "\"><name>" . XmlCdata::wrap($song_artist['name']) . "</name><prefix>" . XmlCdata::wrap($song_artist['prefix']) . "</prefix><basename>" . XmlCdata::wrap($song_artist['basename']) . "</basename></artist>\n"
                        . "\t<album id=\"" . $song->album . "\"><name>" . XmlCdata::wrap($song_album['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($song_album['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($song_album['basename']) . "</basename>\n</album>\n";
                    if ($song->get_album_artist_fullname() != "") {
                        $album_artist = ($song->artist !== $song->albumartist)
                            ? Artist::get_name_array_by_id($song->albumartist)
                            : $song_artist;
                        $string .= "\t<albumartist id=\"" . $song->albumartist . "\"><name>" . XmlCdata::wrap($album_artist['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($album_artist['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($album_artist['basename']) . "</basename>\n</albumartist>\n";
                    }
                    $string .= "\t<disk>" . XmlCdata::wrap($song->disk) . "</disk>\n\t<track>" . $song->track . "</track>\n</$object_type>\n";
                }
                break;
            case 'playlist':
                foreach ($objects as $object_id) {
                    if ((int) $object_id === 0) {
                        $playlist       = new Search((int) str_replace('smart_', '', (string) $object_id), 'song', $user);
                        $playitem_total = $playlist->last_count;
                    } else {
                        $playlist = new Playlist((int) $object_id);
                        if ($playlist->isNew()) {
                            continue;
                        }

                        $playitem_total = $playlist->last_count;
                    }
                    $playlist_name = $playlist->get_fullname();
                    $playlist_user = $playlist->username;

                    $songs = ($include) ? $playlist->get_items() : [];
                    $string .= "<$object_type id=\"" . $object_id . "\">\n\t<name>" . XmlCdata::wrap($playlist_name) . "</name>\n\t<items>" . (int) $playitem_total . "</items>\n\t<owner>" . XmlCdata::wrap($playlist_user) . "</owner>\n\t<type>" . XmlCdata::wrap($playlist->type) . "</type>\n";
                    foreach ($songs as $song_id) {
                        if ($song_id['object_type'] === LibraryItemEnum::SONG) {
                            $string .= "\t\t<playlisttrack id=\"" . $song_id['object_id'] . "\">" . $song_id['track'] . "</playlisttrack>\n";
                        }
                    }
                    $string .= "</$object_type>\n";
                }
                break;
            case 'share':
                $string .= $this->shares($objects, $user, false);
                break;
            case 'podcast':
                foreach ($objects as $object_id) {
                    $podcast = $this->podcastRepository->findById((int) $object_id);

                    if ($podcast !== null) {
                        $string .= "<podcast id=\"$object_id\">\n\t<name>" . XmlCdata::wrap($podcast->get_fullname()) . "</name>\n\t<description>" . XmlCdata::wrap($podcast->get_description()) . "</description>\n\t<language>" . XmlCdata::wrap(scrub_out($podcast->getLanguage())) . "</language>\n\t<copyright>" . XmlCdata::wrap(scrub_out($podcast->getCopyright())) . "</copyright>\n\t<feed_url>" . XmlCdata::wrap($podcast->getFeedUrl()) . "</feed_url>\n\t<generator>" . XmlCdata::wrap(scrub_out($podcast->getGenerator())) . "</generator>\n\t<website>" . XmlCdata::wrap(scrub_out($podcast->getWebsite())) . "</website>\n\t<build_date>" . XmlCdata::wrap($podcast->getLastBuildDate()->format(DATE_ATOM)) . "</build_date>\n\t<sync_date>" . XmlCdata::wrap($podcast->getLastSyncDate()->format(DATE_ATOM)) . "</sync_date>\n\t<public_url>" . XmlCdata::wrap($podcast->get_link()) . "</public_url>\n";
                        if ($include) {
                            $episodes = $podcast->getEpisodeIds();
                            foreach ($episodes as $episode_id) {
                                $string .= $this->podcast_episodes([$episode_id], $user, $auth, false);
                            }
                        }
                        $string .= "\t</podcast>\n";
                    }
                }
                break;
            case 'podcast_episode':
                $string .= $this->podcast_episodes($objects, $user, $auth, false);
                break;
            case 'video':
                $string .= $this->videos($objects, $user, $auth, false);
                break;
            case 'live_stream':
                $string .= $this->live_streams($objects, $user, false, $auth);
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * labels
     *
     * This returns labels to the user, in a pretty xml document with the information
     *
     * @param array<int|string> $objects
     */
    public function labels(array $objects, User $user, string $auth = ''): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = "<total_count>" . Catalog::get_update_info('label', $user->id) . "</total_count>\n<md5>" . $md5 . "</md5>\n";

        $labelRepository = $this->labelRepository;

        Label::build_cache($objects);

        foreach ($objects as $label_id) {
            $label = $labelRepository->findById((int) $label_id);
            if ($label === null) {
                continue;
            }

            $string .= "<label id=\"$label_id\">\n\t<name>" . XmlCdata::wrap($label->get_fullname()) . "</name>\n\t<artists>" . XmlCdata::wrap($label->get_artist_count()) . "</artists>\n\t<summary>" . XmlCdata::wrap($label->summary) . "</summary>\n\t<external_link>" . XmlCdata::wrap($label->get_link()) . "</external_link>\n\t<address>" . XmlCdata::wrap($label->address) . "</address>\n\t<category>" . XmlCdata::wrap($label->category) . "</category>\n\t<email>" . XmlCdata::wrap($label->email) . "</email>\n\t<website>" . XmlCdata::wrap($label->website) . "</website>\n\t<user>" . XmlCdata::wrap($label->user) . "</user>\n\t<creation_date>" . (int) $label->creation_date . "</creation_date>\n\t<mbid>" . XmlCdata::wrap($label->mbid) . "</mbid>\n\t<country>" . XmlCdata::wrap($label->country) . "</country>\n\t<active>" . ((bool) $label->active ? 1 : 0) . "</active>\n\t<art>" . XmlCdata::wrap(Art::url((int) $label_id, 'label', $auth)) . "</art>\n\t<has_art>" . ($label->has_art() ? 1 : 0) . "</has_art>\n</label>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * licenses
     *
     * This returns licenses to the user, in a pretty xml document with the information
     *
     * @param array<int|string> $objects License id's assigned to songs and artists
     */
    public function licenses(array $objects, User $user): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = "<total_count>" . Catalog::get_update_info('license', $user->id) . "</total_count>\n<md5>" . $md5 . "</md5>\n";

        $licenseRepository = $this->licenseRepository;

        foreach ($objects as $license_id) {
            $license = $licenseRepository->findById((int) $license_id);
            if ($license !== null) {
                $string .= "<license id=\"$license_id\">\n\t<name>" . XmlCdata::wrap($license->getName()) . "</name>\n\t<description>" . XmlCdata::wrap($license->getDescription()) . "</description>\n\t<external_link>" . XmlCdata::wrap($license->getExternalLink()) . "</external_link>\n</license>\n";
            }
        }

        return Api::output_xml($string);
    }

    /**
     * lists
     *
     * This takes a name array of objects and return the data in XML format
     *
     * @param array{id: int|string, name: string}[] $objects Array of object_ids ["id" => 1, "name" => 'Artist Name']
     */
    public function lists(array $objects): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n";

        $pattern = '/^(' . implode('\\s|', explode('|', AmpConfig::get('catalog_prefix_pattern', 'The|An|A|Die|Das|Ein|Eine|Les|Le|La'))) . '\\s)(.*)/i';
        foreach ($objects as $object) {
            $trimmed  = Catalog::trim_prefix(trim((string) $object['name']), $pattern);
            $prefix   = $trimmed['prefix'] ?? null;
            $basename = $trimmed['string'];
            $string .= "<list id=\"" . $object['id'] . "\">\n"
                . "\t<name>" . XmlCdata::wrap($object['name']) . "</name>\n"
                . "\t<prefix>" . XmlCdata::wrap($prefix) . "</prefix>\n"
                . "\t<basename>" . XmlCdata::wrap($basename) . "</basename>\n</list>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * live_streams
     *
     * This returns live_streams to the user, in a pretty xml document with the information
     *
     * @param array<int|string> $objects
     */
    public function live_streams(array $objects, User $user, bool $full_xml = true, string $auth = ''): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml) ? "<total_count>" . Catalog::get_update_info('live_stream', $user->id) . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        Live_Stream::build_cache($objects);

        foreach ($objects as $live_stream_id) {
            $live_stream = new Live_Stream((int) $live_stream_id);
            if ($live_stream->isNew()) {
                continue;
            }

            $string .= "<live_stream id=\"" . $live_stream_id . "\">\n\t<name>" . XmlCdata::wrap($live_stream->get_fullname()) . "</name>\n\t<url>" . XmlCdata::wrap($live_stream->url) . "</url>\n\t<codec>" . XmlCdata::wrap($live_stream->codec) . "</codec>\n\t<catalog>" . $live_stream->catalog . "</catalog>\n\t<site_url>" . XmlCdata::wrap($live_stream->site_url) . "</site_url>\n\t<art>" . XmlCdata::wrap(Art::url((int) $live_stream_id, 'live_stream', $auth)) . "</art>\n\t<has_art>" . ($live_stream->has_art() ? 1 : 0) . "</has_art>\n</live_stream>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * now_playing
     *
     * This handles creating a xml document for a now_playing list
     *
     * @param array<int, array{
     *     media: library_item,
     *     client: User,
     *     agent: string,
     *     expire: int
     * }> $results
     */
    public function now_playing(array $results): string
    {
        $string = "";

        foreach ($results as $now_playing) {
            $user = $now_playing['client'];
            if ($user->isNew()) {
                continue;
            }
            $media = $now_playing['media'];
            $string .= "\t<now_playing id=\"" . $media->getId() . "\">\n" . "\t\t<type>" . XmlCdata::wrap($media->getMediaType()->value) . "</type>\n" . "\t\t<client>" . XmlCdata::wrap($now_playing['agent']) . "</client>\n" . "\t\t<expire>" . (int) $now_playing['expire'] . "</expire>\n" . "\t\t<user id=\"" . $user->getId() . "\">\n\t\t\t<username>" . XmlCdata::wrap($user->getUsername()) . "</username>\n\t\t</user>\n" . "\t</now_playing>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * playlists
     *
     * This takes an array of playlist ids and then returns a nice pretty XML document
     *
     * @param array<int|string> $objects Playlist id's to include
     */
    public function playlists(array $objects, User $user, string $auth, bool $songs = false): string
    {
        $total_count = $this->count ?: ((AmpConfig::get('hide_search', false))
            ? Catalog::get_update_info('search', $user->id) + Catalog::get_update_info('playlist', $user->id)
            : Catalog::get_update_info('playlist', $user->id));
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = "<total_count>" . $total_count . "</total_count>\n<md5>" . $md5 . "</md5>\n";

        // ids mix real playlists with smart-playlist ("search") ids, so warm both types against the same list
        Playlist::build_cache($objects);
        Rating::build_cache('playlist', $objects);
        Rating::build_cache('search', $objects);
        Userflag::build_cache('playlist', $objects);
        Userflag::build_cache('search', $objects);

        // Foreach the playlist ids
        foreach ($objects as $playlist_id) {
            /**
             * Strip smart_ from playlist id and compare to original
             * smartlist = 'smart_1'
             * playlist = 1000000
             */
            if ((int) $playlist_id === 0) {
                $playlist = new Search((int) str_replace('smart_', '', (string) $playlist_id), 'song', $user);
                if ($playlist->isNew()) {
                    continue;
                }
                $object_type    = 'search';
                $playitem_total = (int) $playlist->last_count;
            } else {
                $playlist = new Playlist((int) $playlist_id);
                if ($playlist->isNew()) {
                    continue;
                }
                $object_type    = 'playlist';
                $playitem_total = (int) $playlist->last_count;
            }

            $duration = 0;
            if ($songs) {
                $items          = '';
                $playlisttracks = $playlist->get_items();
                foreach ($playlisttracks as $track) {
                    $duration += $track['time'];

                    if ($track['object_type'] === LibraryItemEnum::SONG) {
                        $items .= "\t\t<playlisttrack id=\"" . $track['object_id'] . "\">" . $track['track'] . "</playlisttrack>\n";
                    }
                }

                // hash the results
                $md5 = md5(serialize($playlisttracks));
            } else {
                $items = $playitem_total;
                $md5   = null;
            }

            $art_url           = Art::url($playlist->id, $object_type, $auth);
            $playlist_name     = $playlist->get_fullname();
            $playlist_user     = $playlist->user;
            $playlist_username = $playlist->username;
            $playlist_type     = $playlist->type;
            $last_update       = $playlist->last_update;
            $last_duration     = $playlist->last_duration;

            $rating          = new Rating($playlist->id, $object_type);
            $user_rating     = $rating->get_user_rating($user->getId());
            $flag            = new Userflag($playlist->id, $object_type);
            $has_access      = $playlist->has_access($user);
            $has_collaborate = $has_access ?: $playlist->has_collaborate($user);

            // Build this element
            $string .= "<playlist id=\"" . $playlist_id . "\">\n\t<name>" . XmlCdata::wrap($playlist_name) . "</name>\n\t<owner>" . XmlCdata::wrap($playlist_username) . "</owner>\n\t<user id=\"" . $playlist_user . "\">\n\t\t<username>" . XmlCdata::wrap($playlist_username) . "</username>\n\t</user>\n\t<items>" . $items . "</items>\n\t<type>" . $playlist_type . "</type>\n\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<has_access>" . (($has_access) ? 1 : 0) . "</has_access>\n\t<has_collaborate>" . (($has_collaborate) ? 1 : 0) . "</has_collaborate>\n\t<has_art>" . ($playlist->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<md5>" . $md5 . "</md5>\n\t<creation_date>" . $playlist->date . "</creation_date>\n\t<last_update>" . $last_update . "</last_update>\n\t<time>" . ($duration ?: $last_duration) . "</time>\n</playlist>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * podcast_episodes
     *
     * This returns podcasts to the user, in a pretty xml document with the information
     *
     * @param array<int|string> $objects Podcast_Episode id's to include
     * @param bool $full_xml whether to return a full XML document or just the node.
     */
    public function podcast_episodes(array $objects, User $user, string $auth, bool $full_xml = true): string
    {
        $totalCount  = $this->count ?: Catalog::get_update_info('podcast_episode', $user->id);
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml) ? "<total_count>" . $totalCount . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        Podcast_Episode::build_cache($objects);
        Rating::build_cache('podcast_episode', $objects);
        Userflag::build_cache('podcast_episode', $objects);

        foreach ($objects as $episode_id) {
            $episode = new Podcast_Episode((int) $episode_id);
            if ($episode->isNew()) {
                continue;
            }

            $rating      = new Rating($episode->id, 'podcast_episode');
            $user_rating = $rating->get_user_rating($user->getId());
            $flag        = new Userflag($episode->id, 'podcast_episode');
            $art_url     = Art::url($episode->podcast, 'podcast', $auth);
            $string .= "\t<podcast_episode id=\"$episode_id\">\n\t\t<title>" . XmlCdata::wrap($episode->get_fullname()) . "</title>\n\t\t<name>" . XmlCdata::wrap($episode->get_fullname()) . "</name>\n\t\t<podcast id=\"$episode->podcast\">\n\t\t\t<name>" . XmlCdata::wrap($episode->getPodcastName()) . "</name></podcast>\n\t\t<description>" . XmlCdata::wrap($episode->get_description()) . "</description>\n\t\t<category>" . XmlCdata::wrap($episode->getCategory()) . "</category>\n\t\t<author>" . XmlCdata::wrap($episode->getAuthor()) . "</author>\n\t\t<author_full>" . XmlCdata::wrap($episode->getAuthor()) . "</author_full>\n\t\t<website>" . XmlCdata::wrap($episode->getWebsite()) . "</website>\n\t\t<pubdate>" . XmlCdata::wrap($episode->getPubDate()->format(DATE_ATOM)) . "</pubdate>\n\t\t<state>" . XmlCdata::wrap($episode->getState()->toDescription()) . "</state>\n\t\t<filelength>" . XmlCdata::wrap($episode->get_f_time(true)) . "</filelength>\n\t\t<filesize>" . XmlCdata::wrap($episode->getSizeFormatted()) . "</filesize>\n\t\t<filename>" . XmlCdata::wrap($episode->getFileName()) . "</filename>\n\t\t<mime>" . XmlCdata::wrap(((isset($episode->mime)) ? $episode->mime : '')) . "</mime>\n\t\t<time>" . $episode->time . "</time>\n\t\t<size>" . $episode->size . "</size>\n\t<bitrate>" . $episode->bitrate . "</bitrate>\n\t<stream_bitrate>" . $episode->bitrate . "</stream_bitrate>\n\t<rate>" . $episode->rate . "</rate>\n\t<mode>" . XmlCdata::wrap($episode->mode) . "</mode>\n\t<channels>" . $episode->channels . "</channels>\n\t\t<public_url>" . XmlCdata::wrap($episode->get_link()) . "</public_url>\n\t\t<url>" . XmlCdata::wrap($episode->play_url('', 'api', false, $user->getId(), $user->streamtoken)) . "</url>\n\t\t<catalog>" . $episode->catalog . "</catalog>\n\t\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<has_art>" . ($episode->has_art() ? 1 : 0) . "</has_art>\n\t\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t\t\t<rating>" . $user_rating . "</rating>\n\t\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t\t<playcount>" . $episode->total_count . "</playcount>\n\t\t<played>" . $episode->played . "</played>\n\t\t\t<addition_time>" . (int) $episode->addition_time . "</addition_time>\n\t\t<update_time>" . (int) $episode->update_time . "</update_time>\n\t\t<guid>" . XmlCdata::wrap($episode->guid) . "</guid>\n\t\t<skipcount>" . $episode->total_skip . "</skipcount>\n</podcast_episode>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * podcasts
     *
     * This returns podcasts to the user, in a pretty xml document with the information
     *
     * @param array<int|string> $objects Podcast id's to include
     * @param bool $episodes include the episodes of the podcast //optional
     */
    public function podcasts(array $objects, User $user, string $auth, bool $episodes = false): string
    {
        $totalCount  = $this->count ?: Catalog::get_update_info('podcast', $user->id);
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $podcastRepository = $this->podcastRepository;

        $string = "<total_count>" . $totalCount . "</total_count>\n<md5>" . $md5 . "</md5>\n";

        Podcast::build_cache($objects);
        Rating::build_cache('podcast', $objects);
        Userflag::build_cache('podcast', $objects);

        foreach ($objects as $podcast_id) {
            $podcast = $podcastRepository->findById((int) $podcast_id);
            if ($podcast === null) {
                continue;
            }

            $rating      = new Rating($podcast->getId(), 'podcast');
            $user_rating = $rating->get_user_rating($user->getId());
            $flag        = new Userflag($podcast->getId(), 'podcast');
            $art_url     = Art::url($podcast->getId(), 'podcast', $auth);
            $string .= "<podcast id=\"$podcast_id\">\n\t<name>" . XmlCdata::wrap($podcast->get_fullname()) . "</name>\n\t<description>" . XmlCdata::wrap($podcast->get_description()) . "</description>\n\t<language>" . XmlCdata::wrap(scrub_out($podcast->getLanguage())) . "</language>\n\t<copyright>" . XmlCdata::wrap(scrub_out($podcast->getCopyright())) . "</copyright>\n\t<feed_url>" . XmlCdata::wrap($podcast->getFeedUrl()) . "</feed_url>\n\t<generator>" . XmlCdata::wrap(scrub_out($podcast->getGenerator())) . "</generator>\n\t<website>" . XmlCdata::wrap(scrub_out($podcast->getWebsite())) . "</website>\n\t<build_date>" . XmlCdata::wrap($podcast->getLastBuildDate()->format(DATE_ATOM)) . "</build_date>\n\t<sync_date>" . XmlCdata::wrap($podcast->getLastSyncDate()->format(DATE_ATOM)) . "</sync_date>\n\t<public_url>" . XmlCdata::wrap($podcast->get_link()) . "</public_url>\n\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<has_art>" . ($podcast->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<episodecount>" . $podcast->getEpisodeCount() . "</episodecount>\n\t<playcount>" . $podcast->getTotalCount() . "</playcount>\n\t<skipcount>" . $podcast->getTotalSkip() . "</skipcount>\n";
            if ($episodes) {
                $results = $podcast->getEpisodeIds();
                if (!empty($results)) {
                    $string .= $this->podcast_episodes($results, $user, $auth, false);
                }
            }
            $string .= "\t</podcast>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * searches
     *
     * This takes an array of object_ids and return XML based on the type of object
     * we want
     *
     * @param array{string?: array<int|string>} $searches Array of object_ids by object type
     * @param array{string?: int} $counts Array of counts for each object type
     */
    public function searches(array $searches, array $counts, User $user, string $auth): string
    {
        $string = "<search>\n";

        // here is where we call the object type
        foreach ($searches as $object_type => $objects) {
            $this->count = (isset($counts[$object_type]))
                ? $counts[$object_type]
                : count($objects);
            switch ($object_type) {
                case 'artist':
                    $objects = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);
                    Artist::build_cache($objects);
                    foreach ($objects as $object_id) {
                        $artist = new Artist((int) $object_id);
                        if ($artist->isNew()) {
                            continue;
                        }
                        $string .= "<$object_type id=\"" . $object_id . "\">\n\t<name>" . XmlCdata::wrap($artist->get_fullname()) . "</name>\n\t<prefix>" . XmlCdata::wrap($artist->prefix) . "</prefix>\n\t<basename>" . XmlCdata::wrap($artist->name) . "</basename>\n</$object_type>\n";
                    }
                    break;
                case 'album':
                    $objects = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);
                    Album::build_cache($objects);
                    foreach ($objects as $object_id) {
                        $album = new Album((int) $object_id);
                        if ($album->isNew()) {
                            continue;
                        }

                        $string .= "<$object_type id=\"" . $object_id . "\">\n\t<name>" . XmlCdata::wrap($album->get_fullname()) . "</name>\n\t<prefix>" . XmlCdata::wrap($album->prefix) . "</prefix>\n\t<basename>" . XmlCdata::wrap($album->name) . "</basename>\n";
                        if ($album->get_parent_fullname() != "") {
                            $album_artist = [
                                "id" => $album->findAlbumArtist(),
                                "name" => $album->get_parent_fullname(),
                                "prefix" => $album->artist_prefix,
                                "basename" => $album->artist_name
                            ];
                            $string .= "\t<artist id=\"" . $album_artist['id'] . "\">\t<name>" . XmlCdata::wrap($album_artist['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($album_artist['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($album_artist['basename']) . "</basename>\n</artist>\n";
                        }
                        $string .= "</$object_type>\n";
                    }
                    break;
                case 'song':
                    $objects = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);
                    Song::build_cache($objects);
                    foreach ($objects as $object_id) {
                        $song = new Song((int) $object_id);
                        if ($song->isNew()) {
                            continue;
                        }

                        $song_album  = $this->albumRepository->getNames($song->album);
                        $song_artist = Artist::get_name_array_by_id($song->artist);
                        $string .= "<$object_type id=\"" . $object_id . "\">\n\t<title>" . XmlCdata::wrap($song->get_fullname()) . "</title>\n\t<name>" . XmlCdata::wrap($song->get_fullname()) . "</name>\n"
                            . "\t<artist id=\"" . $song->artist . "\"><name>" . XmlCdata::wrap($song_artist['name']) . "</name><prefix>" . XmlCdata::wrap($song_artist['prefix']) . "</prefix><basename>" . XmlCdata::wrap($song_artist['basename']) . "</basename></artist>\n"
                            . "\t<album id=\"" . $song->album . "\"><name>" . XmlCdata::wrap($song_album['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($song_album['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($song_album['basename']) . "</basename>\n</album>\n";
                        if ($song->get_album_artist_fullname() != "") {
                            $album_artist = ($song->artist !== $song->albumartist)
                                ? Artist::get_name_array_by_id($song->albumartist)
                                : $song_artist;
                            $string .= "\t<albumartist id=\"" . $song->albumartist . "\"><name>" . XmlCdata::wrap($album_artist['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($album_artist['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($album_artist['basename']) . "</basename>\n</albumartist>\n";
                        }
                        $string .= "\t<disk>" . XmlCdata::wrap($song->disk) . "</disk>\n\t<track>" . $song->track . "</track>\n</$object_type>\n";
                    }
                    break;
                case 'playlist':
                    $objects = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);
                    foreach ($objects as $object_id) {
                        if ((int) $object_id === 0) {
                            $playlist       = new Search((int) str_replace('smart_', '', (string) $object_id), 'song', $user);
                            $playitem_total = $playlist->last_count;
                        } else {
                            $playlist       = new Playlist((int) $object_id);
                            $playitem_total = $playlist->last_count;
                        }

                        if ($playlist->isNew()) {
                            continue;
                        }
                        $playlist_name = $playlist->get_fullname();
                        $playlist_user = $playlist->username;

                        $string .= "<$object_type id=\"" . $object_id . "\">\n\t<name>" . XmlCdata::wrap($playlist_name) . "</name>\n\t<items>" . (int) $playitem_total . "</items>\n\t<owner>" . XmlCdata::wrap($playlist_user) . "</owner>\n\t<type>" . XmlCdata::wrap($playlist->type) . "</type>\n</$object_type>\n";
                    }
                    break;
                case 'share':
                    $string .= $this->shares($objects, $user, false);
                    break;
                case 'podcast':
                    $objects = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);
                    foreach ($objects as $object_id) {
                        $podcast = $this->podcastRepository->findById((int) $object_id);
                        if ($podcast !== null) {
                            $string .= "<podcast id=\"$object_id\">\n\t<name>" . XmlCdata::wrap($podcast->get_fullname()) . "</name>\n\t<description>" . XmlCdata::wrap($podcast->get_description()) . "</description>\n\t<language>" . XmlCdata::wrap(scrub_out($podcast->getLanguage())) . "</language>\n\t<copyright>" . XmlCdata::wrap(scrub_out($podcast->getCopyright())) . "</copyright>\n\t<feed_url>" . XmlCdata::wrap($podcast->getFeedUrl()) . "</feed_url>\n\t<generator>" . XmlCdata::wrap(scrub_out($podcast->getGenerator())) . "</generator>\n\t<website>" . XmlCdata::wrap(scrub_out($podcast->getWebsite())) . "</website>\n\t<build_date>" . XmlCdata::wrap($podcast->getLastBuildDate()->format(DATE_ATOM)) . "</build_date>\n\t<sync_date>" . XmlCdata::wrap($podcast->getLastSyncDate()->format(DATE_ATOM)) . "</sync_date>\n\t<public_url>" . XmlCdata::wrap($podcast->get_link()) . "</public_url>\n\t</podcast>\n";
                        }
                    }
                    break;
                case 'podcast_episode':
                    $objects = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);
                    $string .= $this->podcast_episodes($objects, $user, $auth, false);
                    break;
                case 'video':
                    $string .= $this->videos($objects, $user, $auth, false);
                    break;
                case 'live_stream':
                    $string .= $this->live_streams($objects, $user, false, $auth);
            }
        }
        $string .= "</search>";

        return Api::output_xml($string);
    }

    /**
     * set_count
     *
     * Set the total count of returned objects
     */
    public function set_count(int|string $count): void
    {
        $this->count = (int) $count;
    }

    /**
     * set_limit
     *
     * This sets the limit for any ampache transactions
     *
     * @param int|string $limit Set a limit on your results
     */
    public function set_limit(int|string $limit): bool
    {
        // a negative limit would slice from the end of the list, so it counts as no limit
        if (!$limit || (is_numeric($limit) && (int) $limit < 0)) {
            return false;
        }

        $this->limit = (strtolower((string) $limit) == "none") ? null : (int) $limit;

        return true;
    }

    /**
     * set_offset
     *
     * This takes an int and changes the offset
     *
     * @param int|string $offset Change the starting position of your results. (e.g 5001 when selecting in groups of 5000)
     */
    public function set_offset(int|string $offset): void
    {
        $this->offset = max(0, (int) $offset);
    }

    /**
     * shares
     *
     * This returns shares to the user, in a pretty xml document with the information
     *
     * @param array<int|string> $objects Share id's to include
     * @param bool $full_xml whether to return a full XML document or just the node.
     */
    public function shares(array $objects, User $user, bool $full_xml = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml) ? "<total_count>" . Catalog::get_update_info('share', $user->id) . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        foreach ($objects as $share_id) {
            $share = new Share((int) $share_id);
            if ($share->isNew() || !$share->isAccessible($user)) {
                continue;
            }

            $string .= "<share id=\"$share_id\">\n\t<name>" . XmlCdata::wrap($share->getObjectName()) . "</name>\n\t<user>" . XmlCdata::wrap($share->getUserName()) . "</user>\n\t<allow_stream>" . $share->allow_stream . "</allow_stream>\n\t<allow_download>" . $share->allow_download . "</allow_download>\n\t<creation_date>" . $share->creation_date . "</creation_date>\n\t<lastvisit_date>" . $share->lastvisit_date . "</lastvisit_date>\n\t<object_type>" . XmlCdata::wrap($share->object_type) . "</object_type>\n\t<object_id>" . $share->object_id . "</object_id>\n\t<expire_days>" . $share->expire_days . "</expire_days>\n\t<max_counter>" . $share->max_counter . "</max_counter>\n\t<counter>" . $share->counter . "</counter>\n\t<secret>" . XmlCdata::wrap($share->secret) . "</secret>\n\t<public_url>" . XmlCdata::wrap($share->public_url) . "</public_url>\n\t<description>" . XmlCdata::wrap($share->description) . "</description>\n</share>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * shouts
     *
     * This handles creating a xml document for a shout list
     *
     * @param array<Shoutbox> $shouts Shout identifier list
     */
    public function shouts(array $shouts): string
    {
        $string = "";

        foreach ($shouts as $shout) {
            $user = $shout->getUser();
            $string .= "\t<shout id=\"" . $shout->getId() . "\">\n\t\t<date>" . $shout->getDate()->getTimestamp() . "</date>\n\t\t<text>" . XmlCdata::wrap($shout->getText()) . "</text>\n\t\t<object_type>" . XmlCdata::wrap($shout->getObjectType()->value) . "</object_type>\n\t\t<object_id>" . XmlCdata::wrap($shout->getObjectId()) . "</object_id>\n";
            if ($user !== null) {
                $string .= "\t\t<user id=\"" . $user->getId() . "\">\n\t\t\t<username>" . XmlCdata::wrap($user->getUsername()) . "</username>\n\t\t</user>\n";
            }
            $string .= "\t</shout>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * song_tags
     *
     * This returns an array of song tags populated from an array of song ids.
     *
     * @param array<int|string> $objects
     */
    public function song_tags(array $objects, string $auth): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n";

        Stream::set_session($auth);

        $valid_tags = [
            'albumartist',
            'album',
            'artist',
            'artists',
            'art',
            'audio_codec',
            'barcode',
            'bitrate',
            'catalog',
            'catalog_number',
            'channels',
            'comment',
            'composer',
            'description',
            'disk',
            'disksubtitle',
            'display_x',
            'display_y',
            'encoding',
            'file',
            'frame_rate',
            'genre',
            'isrc',
            'language',
            'lyrics',
            'mb_albumartistid',
            'mb_albumartistid_array',
            'mb_albumid_group',
            'mb_albumid',
            'mb_artistid',
            'mb_artistid_array',
            'mb_trackid',
            'mime',
            'mode',
            'original_name',
            'original_year',
            'publisher',
            'r128_album_gain',
            'r128_track_gain',
            'rate',
            'rating',
            'release_date',
            'release_status',
            'release_type',
            'replaygain_album_gain',
            'replaygain_album_peak',
            'replaygain_track_gain',
            'replaygain_track_peak',
            'size',
            'version',
            'summary',
            'time',
            'title',
            'totaldisks',
            'totaltracks',
            'track',
            'year',
        ];
        // one song is not worth the page warm
        if (count($objects) > 1) {
            Song::build_cache($objects);
        }
        foreach ($objects as $song_id) {
            $song = new Song((int) $song_id);
            if ($song->isNew()) {
                continue;
            }
            $catalog = Catalog::create_from_id($song->catalog);
            if (!$catalog) {
                continue;
            }
            $results = $catalog->get_media_tags($song, ['music'], '', '');
            $string .= "<song_tag id=\"" . $song_id . "\">\n";

            foreach ($results as $tag => $value) {
                if (!in_array($tag, $valid_tags, true)) {
                    continue;
                }
                if (is_array($value)) {
                    foreach ($value as $item) {
                        $string .= "\t<" . $tag . ">" . XmlCdata::wrap($item) . "</" . $tag . ">\n";
                    }
                } else {
                    $string .= "\t<" . $tag . ">" . XmlCdata::wrap($value) . "</" . $tag . ">\n";
                }
            }

            $string .= "</song_tag>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * songs
     *
     * This returns an xml document from an array of song ids.
     * (Spiffy isn't it!)
     * @param array<int|string> $objects
     */
    public function songs(array $objects, User $user, string $auth, bool $full_xml = true): string
    {
        $totalCount  = $this->count ?: Catalog::get_update_info('song', $user->id);
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml) ? "<total_count>" . $totalCount . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        Song::build_cache($objects);
        Rating::build_cache('song', $objects);
        Userflag::build_cache('song', $objects);
        Art::build_cache($objects, 'song');
        Stream::set_session($auth);

        $playlist_track = 0;

        // Foreach the ids!
        foreach ($objects as $song_id) {
            $song = new Song((int) $song_id);

            // If the song id is invalid/null
            if ($song->isNew()) {
                continue;
            }

            $song->fill_ext_info();
            $song_album   = $this->albumRepository->getNames($song->album);
            $song_artist  = Artist::get_name_array_by_id($song->artist);
            $song_artists = [];
            foreach ($song->get_artists() as $artist_id) {
                $song_artists[] = Artist::get_name_array_by_id($artist_id);
            }
            $tag_string    = self::_genre_string(Tag::get_top_tags('song', $song->id));
            $rating        = new Rating($song->id, 'song');
            $user_rating   = $rating->get_user_rating($user->getId());
            $flag          = new Userflag($song->id, 'song');
            $show_song_art = AmpConfig::get('show_song_art', false);
            $has_art       = Art::has_db($song->id, 'song');
            $art_object    = ($show_song_art && $has_art) ? $song->id : $song->album;
            $art_type      = ($show_song_art && $has_art) ? 'song' : 'album';
            $art_url       = Art::url($art_object, $art_type, $auth);
            $songType      = $song->type;
            $songMime      = $song->mime;
            $songBitrate   = $song->bitrate;
            $play_url      = $song->play_url('', 'api', false, $user->id, $user->streamtoken);
            $license       = $song->getLicense();
            $licenseLink   = (string) ($license?->getExternalLink());

            $playlist_track++;

            $string .= "<song id=\"" . $song->id . "\">\n\t<name>" . XmlCdata::wrap($song->get_fullname()) . "</name>\n\t<title>" . XmlCdata::wrap($song->get_fullname()) . "</title>\n";
            foreach ($song_artists as $this_artist) {
                $string .= "\t<artist id=\"" . $this_artist['id'] . "\"><name>" . XmlCdata::wrap($this_artist['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($this_artist['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($this_artist['basename']) . "</basename>\n</artist>\n";
            }
            $string .= "\t<album id=\"" . $song->album . "\"><name>" . XmlCdata::wrap($song_album['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($song_album['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($song_album['basename']) . "</basename>\n</album>\n";
            if ($song->get_album_artist_fullname() != "") {
                $album_artist = ($song->artist !== $song->albumartist)
                    ? Artist::get_name_array_by_id($song->albumartist)
                    : $song_artist;
                $string .= "\t<albumartist id=\"" . $song->albumartist . "\"><name>" . XmlCdata::wrap($album_artist['name']) . "</name>\n\t<prefix>" . XmlCdata::wrap($album_artist['prefix']) . "</prefix>\n\t<basename>" . XmlCdata::wrap($album_artist['basename']) . "</basename>\n</albumartist>\n";
            }
            $string .= "\t<disk>" . XmlCdata::wrap($song->disk) . "</disk>\n\t<disksubtitle>" . XmlCdata::wrap($song->disksubtitle) . "</disksubtitle>\n\t<track>" . $song->track . "</track>\n" . $tag_string . "\t<filename>" . XmlCdata::wrap($song->file) . "</filename>\n\t<playlisttrack>" . $playlist_track . "</playlisttrack>\n\t<time>" . $song->time . "</time>\n\t<year>" . $song->year . "</year>\n\t<format>" . $songType . "</format>\n\t<stream_format>" . $song->type . "</stream_format>\n\t<bitrate>" . $songBitrate . "</bitrate>\n\t<stream_bitrate>" . $song->bitrate . "</stream_bitrate>\n\t<rate>" . $song->rate . "</rate>\n\t<mode>" . XmlCdata::wrap($song->mode) . "</mode>\n\t<mime>" . XmlCdata::wrap($songMime) . "</mime>\n\t<stream_mime>" . XmlCdata::wrap($song->mime) . "</stream_mime>\n\t<url>" . XmlCdata::wrap($play_url) . "</url>\n\t<size>" . $song->size . "</size>\n\t<mbid>" . XmlCdata::wrap($song->mbid) . "</mbid>\n\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<has_art>" . ($song->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<playcount>" . $song->total_count . "</playcount>\n\t<catalog>" . $song->getCatalogId() . "</catalog>\n\t<composer>" . XmlCdata::wrap($song->composer) . "</composer>\n\t<channels>" . $song->channels . "</channels>\n\t<comment>" . XmlCdata::wrap($song->comment) . "</comment>\n\t<license>" . XmlCdata::wrap($licenseLink) . "</license>\n\t<publisher>" . XmlCdata::wrap($song->label) . "</publisher>\n\t<language>" . $song->language . "</language>\n\t<lyrics>" . XmlCdata::wrap((($song->lyrics) ? html_entity_decode($song->lyrics) : null)) . "</lyrics>\n\t<replaygain_album_gain>" . $song->replaygain_album_gain . "</replaygain_album_gain>\n\t<replaygain_album_peak>" . $song->replaygain_album_peak . "</replaygain_album_peak>\n\t<replaygain_track_gain>" . $song->replaygain_track_gain . "</replaygain_track_gain>\n\t<replaygain_track_peak>" . $song->replaygain_track_peak . "</replaygain_track_peak>\n\t<r128_album_gain>" . $song->r128_album_gain . "</r128_album_gain>\n\t<r128_track_gain>" . $song->r128_track_gain . "</r128_track_gain>\n";

            /** @var Metadata $metadata */
            foreach ($song->getMetadata() as $metadata) {
                $field = $metadata->getField();

                if ($field !== null) {
                    $meta_name = Api::xml_element_name($field->getName());
                    $string .= "\t<" . $meta_name . ">" . XmlCdata::wrap($metadata->getData()) . "</" . $meta_name . ">\n";
                }
            }

            $string .= "\t<addition_time>" . (int) $song->addition_time . "</addition_time>\n";
            $string .= "\t<update_time>" . (int) $song->update_time . "</update_time>\n";
            $string .= "\t<skipcount>" . $song->total_skip . "</skipcount>\n";
            $string .= "</song>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * timeline
     *
     * This handles creating an xml document for an activity list
     *
     * @param int[] $activities Activity identifier list
     */
    public function timeline(array $activities): string
    {
        $string = "";
        foreach ($activities as $activity_id) {
            $activity = new Useractivity($activity_id);
            $user     = new User($activity->user);
            $string .= "\t<activity id=\"" . $activity_id . "\">\n\t\t<date>" . $activity->activity_date . "</date>\n\t\t<object_type>" . XmlCdata::wrap($activity->object_type) . "</object_type>\n\t\t<object_id>" . $activity->object_id . "</object_id>\n\t\t<action>" . XmlCdata::wrap($activity->action) . "</action>\n";
            if ($user->isNew() === false) {
                $string .= "\t\t<user id=\"" . $user->id . "\">\n\t\t\t<username>" . XmlCdata::wrap($user->username) . "</username>\n\t\t</user>\n";
            }
            $string .= "\t</activity>\n";
        }

        return Api::header() . $string . Api::footer();
    }

    /**
     * user
     *
     * This handles creating an xml document for a user
     */
    public function user(User $user, bool $fullinfo, string $auth): string
    {
        $art_url = Art::url($user->id, 'user', $auth);
        $string  = "<user id=\"" . $user->id . "\">\n\t<username>" . XmlCdata::wrap($user->username) . "</username>\n";
        if ($fullinfo) {
            $string .= "\t<auth>" . XmlCdata::wrap($user->apikey) . "</auth>\n\t<email>" . XmlCdata::wrap($user->email) . "</email>\n\t<access>" . $user->access . "</access>\n\t<streamtoken>" . $user->streamtoken . "</streamtoken>\n\t<fullname_public>" . (int) $user->fullname_public . "</fullname_public>\n\t<validation>" . XmlCdata::wrap($user->validation) . "</validation>\n\t<disabled>" . (int) $user->disabled . "</disabled>\n";
        }
        $string .= "\t<create_date>" . (int) $user->create_date . "</create_date>\n\t<last_seen>" . $user->last_seen . "</last_seen>\n\t<link>" . XmlCdata::wrap($user->get_link()) . "</link>\n\t<website>" . XmlCdata::wrap($user->website) . "</website>\n\t<state>" . XmlCdata::wrap($user->state) . "</state>\n\t<city>" . XmlCdata::wrap($user->city) . "</city>\n\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<has_art>" . XmlCdata::wrap($user->has_art()) . "</has_art>\n";
        if ($user->fullname_public || $fullinfo) {
            $string .= "\t<fullname>" . XmlCdata::wrap($user->fullname) . "</fullname>\n";
        }
        $string .= "</user>\n";

        return Api::output_xml($string);
    }

    /**
     * users
     *
     * This handles creating an xml document for a user list
     *
     * @param array<int|string> $objects User identifier list
     */
    public function users(array $objects): string
    {
        $this->count = $this->count ?: count($objects);
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = "";
        foreach ($objects as $user_id) {
            $user = new User((int) $user_id);
            if ($user->isNew() === false) {
                $string .= "<user id=\"" . $user->id . "\">\n\t<username>" . XmlCdata::wrap($user->username) . "</username>\n</user>\n";
            }
        }

        return Api::output_xml($string);
    }

    /**
     * videos
     *
     * This builds the xml document for displaying video objects
     *
     * @param array<int|string> $objects Video id's to include
     */
    public function videos(array $objects, User $user, string $auth, bool $full_xml = true): string
    {
        $totalCount  = $this->count ?: Catalog::get_update_info('video', $user->id);
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml) ? "<total_count>" . $totalCount . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        Video::build_cache($objects);
        Rating::build_cache('video', $objects);
        Userflag::build_cache('video', $objects);

        foreach ($objects as $video_id) {
            $video = new Video((int) $video_id);
            if ($video->isNew()) {
                continue;
            }
            $rating      = new Rating($video->id, 'video');
            $user_rating = $rating->get_user_rating($user->getId());
            $flag        = new Userflag($video->id, 'video');
            $art_url     = Art::url($video->id, 'video', $auth);

            $string .= "<video id=\"" . $video->id . "\">\n\t<name>" . XmlCdata::wrap($video->title) . "</name>\n\t<title>" . XmlCdata::wrap($video->title) . "</title>\n\t<mime>" . XmlCdata::wrap($video->mime) . "</mime>\n\t<resolution>" . XmlCdata::wrap($video->get_f_resolution()) . "</resolution>\n\t<size>" . $video->size . "</size>\n" . self::_genre_string($video->get_tags()) . "\t<time>" . XmlCdata::wrap($video->time) . "</time>\n\t<url>" . XmlCdata::wrap($video->play_url('', 'api', false, $user->getId(), $user->streamtoken)) . "</url>\n\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<has_art>" . ($video->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<playcount>" . $video->total_count . "</playcount>\n\t<addition_time>" . (int) $video->addition_time . "</addition_time>\n\t<update_time>" . (int) $video->update_time . "</update_time>\n\t<release_date>" . (int) $video->release_date . "</release_date>\n\t<skipcount>" . $video->total_skip . "</skipcount>\n</video>\n";
        }

        return Api::output_xml($string, $full_xml);
    }
}
