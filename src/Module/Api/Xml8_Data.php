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
use Ampache\Module\Util\Ui;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ApiChildRepositoryInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\LicenseRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Collection;
use Ampache\Repository\Model\Folder;
use Ampache\Repository\Model\Label;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\Live_Stream;
use Ampache\Repository\Model\Metadata;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\PlaylistFolder;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\Shoutbox;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Tag;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Ampache\Repository\PlaylistFolderRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;
use DOMDocument;
use SimpleXMLElement;

/**
 * Xml8_Data Class
 *
 * This class takes care of all of the api version 8 XML document stuff. It is a service resolved
 * through the container; only the three formatters that take no dependencies stay static, because
 * the legacy static Api class still calls them
 */
final class Xml8_Data
{
    private int $count  = 0;
    private ?int $limit = 5000;
    private int $offset = 0;

    public function __construct(
        private AlbumRepositoryInterface $albumRepository,
        private BookmarkRepositoryInterface $bookmarkRepository,
        private LabelRepositoryInterface $labelRepository,
        private LicenseRepositoryInterface $licenseRepository,
        private PlaylistFolderRepositoryInterface $playlistFolderRepository,
        private PodcastRepositoryInterface $podcastRepository,
        private SongRepositoryInterface $songRepository,
        private ApiChildRepositoryInterface $apiChildRepository,
    ) {}

    /**
     * empty
     *
     * This generates an empty root element, carrying the count of a list that has nothing in it
     */
    public static function empty(?string $type = null): string
    {
        http_response_code(404);
        header(sprintf('Content-type: text/xml; charset=%s', AmpConfig::get('site_charset')));
        header('Content-Disposition: inline; filename=information.xml');

        $header = (!empty($type))
            ? "<total_count>0</total_count>\n<md5>" . md5(serialize([])) . "</md5>\n"
            : '';

        return "<?xml version=\"1.0\" encoding=\"" . AmpConfig::get('site_charset', 'UTF-8') . "\" ?>\n<root>\n" . $header . "</root>\n";
    }

    /**
     * error
     *
     * This generates a standard XML Error message
     * nothing fancy here...
     */
    public static function error(int|string $code, string $string, string $action, string $type): string
    {
        http_response_code(Api::getHttpCode($code));
        header(sprintf('Content-type: text/xml; charset=%s', AmpConfig::get('site_charset')));
        header('Content-Disposition: inline; filename=information.xml');

        $xml_string = "\t<error errorCode=\"$code\">\n\t\t<errorAction><![CDATA[" . $action . "]]></errorAction>\n\t\t<errorType><![CDATA[" . $type . "]]></errorType>\n\t\t<errorMessage><![CDATA[" . $string . "]]></errorMessage>\n\t</error>";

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
        $xml_string = "\t<success code=\"1\">\n\t<message><![CDATA[" . $string . "]]></message></success>";
        foreach ($return_data as $title => $data) {
            $xml_string .= "\n\t<$title><![CDATA[" . $data . "]]></$title>";
        }

        return Api::output_xml($xml_string);
    }

    /**
     * The opening tag and scalar fields of a collection, left unclosed so contents can be nested inside it.
     */
    private static function _collection_row(Collection $collection): string
    {
        return "<collection id=\"" . $collection->getId() . "\">
"
            . "	<name><![CDATA[" . $collection->get_fullname() . "]]></name>
"
            . "	<owner><![CDATA[" . $collection->username . "]]></owner>
"
            . "	<type>" . $collection->type . "</type>
"
            . "	<object_type>" . ($collection->object_type ?? '') . "</object_type>
"
            . "	<items>" . $collection->get_item_count() . "</items>
"
            . "	<has_art>" . ((int) $collection->has_art()) . "</has_art>
"
            . "	<creation_date>" . (int) $collection->date . "</creation_date>
"
            . "	<last_update>" . (int) $collection->last_update . "</last_update>
";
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
                $string .= "\t<genre id=\"" . $tag_id . "\">\t<name><![CDATA[" . $data['name'] . "]]></name></genre>\n";
            }
        }

        return $string;
    }

    /**
     * _mood_string
     *
     * This returns the formatted 'mood' string for an xml document
     *
     * @param list<array{id: int, name: string, user: int, count: int}> $moods
     */
    private static function _mood_string(array $moods): string
    {
        $string = '';
        foreach ($moods as $mood) {
            $string .= "\t<mood id=\"" . $mood['id'] . "\">\t<name><![CDATA[" . $mood['name'] . "]]></name></mood>\n";
        }

        return $string;
    }

    /**
     * Where this user has filed a list, or nothing at all when they never have.
     *
     * The elements are absent rather than zero for an unfiled list, because the root is the absence of a
     * placement and a `0` would read as a folder that exists.
     *
     * @param array<string, array{folder: int, sort_order: int}> $placements
     */
    private static function _placement_row(array $placements, string $objectType, int $objectId): string
    {
        $placement = $placements[sprintf('%s-%d', $objectType, $objectId)] ?? null;
        if ($placement === null) {
            return '';
        }

        return "\t<playlist_folder_id>" . $placement['folder'] . "</playlist_folder_id>\n\t<playlist_folder_sort_order>" . $placement['sort_order'] . "</playlist_folder_sort_order>\n";
    }

    /**
     * album_disks
     *
     * This echos out a standard album_disks XML document, it pays attention to the limit
     *
     * A disk is a child of an album, so it carries the album reference and its own disk identity
     * instead of the album-level `diskcount`.
     *
     * @param array<int|string> $objects AlbumDisk id's to include
     * @param string[] $include Array of other items to include.
     * @param bool $full_xml whether to return a full XML document or just the node.
     */
    public function album_disks(array $objects, array $include, User $user, string $auth, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';
        // original year (fall back to regular year)
        $original_year = AmpConfig::get('use_original_year');

        AlbumDisk::build_cache($objects);
        Rating::build_cache('album_disk', $objects);
        Userflag::build_cache('album_disk', $objects);

        foreach ($objects as $album_disk_id) {
            $album_disk = new AlbumDisk((int) $album_disk_id);
            if ($album_disk->isNew()) {
                continue;
            }

            $album_artists = [];
            foreach ($album_disk->get_artists() as $artist_id) {
                $album_artists[] = Artist::get_name_array_by_id($artist_id);
            }
            $song_artists = [];
            foreach ($album_disk->get_song_artists() as $artist_id) {
                $song_artists[] = Artist::get_name_array_by_id($artist_id);
            }

            $rating      = new Rating($album_disk->id, 'album_disk');
            $user_rating = $rating->get_user_rating($user->getId());
            $flag        = new Userflag($album_disk->id, 'album_disk');
            $year        = ($original_year && $album_disk->original_year)
                ? $album_disk->original_year
                : $album_disk->year;

            $string .= "<album_disk id=\"" . $album_disk->id . "\">\n\t<name><![CDATA[" . $album_disk->get_fullname() . "]]></name>\n\t<prefix><![CDATA[" . $album_disk->prefix . "]]></prefix>\n\t<basename><![CDATA[" . $album_disk->name . "]]></basename>\n";
            // the simple fullname is the album name without the disk suffix, so the parent needs no extra lookup
            $string .= "\t<album id=\"" . $album_disk->album_id . "\"><name><![CDATA[" . $album_disk->get_fullname(true) . "]]></name>\n\t<prefix><![CDATA[" . $album_disk->prefix . "]]></prefix>\n\t<basename><![CDATA[" . $album_disk->name . "]]></basename>\n</album>\n";
            if ($album_disk->get_parent_fullname() != "") {
                foreach ($album_artists as $album_artist) {
                    $string .= "\t<artist id=\"" . $album_artist['id'] . "\"><name><![CDATA[" . $album_artist['name'] . "]]></name>\n\t<prefix><![CDATA[" . $album_artist['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $album_artist['basename'] . "]]></basename>\n</artist>\n";
                }
            }
            foreach ($song_artists as $song_artist) {
                $string .= "\t<songartist id=\"" . $song_artist['id'] . "\"><name><![CDATA[" . $song_artist['name'] . "]]></name>\n\t<prefix><![CDATA[" . $song_artist['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $song_artist['basename'] . "]]></basename>\n</songartist>\n";
            }

            // Handle includes (get_songs() is already scoped to the disk and honors catalog_disable)
            $songs = (in_array("songs", $include)) ? $this->songs($album_disk->get_songs(), $user, $auth, false) : '';

            // Build the Art URL, include session
            $art_url = Art::url($album_disk->id, 'album_disk', $auth);
            $string .= "\t<disk>" . $album_disk->disk . "</disk>\n\t<disksubtitle><![CDATA[" . $album_disk->disksubtitle . "]]></disksubtitle>\n\t<time>" . $album_disk->time . "</time>\n\t<year>" . $year . "</year>\n\t<tracks>" . $songs . "</tracks>\n\t<songcount>" . $album_disk->song_count . "</songcount>\n\t<type>" . $album_disk->release_type . "</type>\n" . self::_genre_string($album_disk->get_tags()) . "\t<art><![CDATA[" . $art_url . "]]></art>\n\t<has_art>" . ($album_disk->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<mbid><![CDATA[" . $album_disk->mbid . "]]></mbid>\n\t<mbid_group><![CDATA[" . $album_disk->mbid_group . "]]></mbid_group>\n\t<catalog>" . $album_disk->getCatalogId() . "</catalog>\n\t<addition_time>" . (int) $album_disk->addition_time . "</addition_time>\n\t<playcount>" . $album_disk->total_count . "</playcount>\n\t<skipcount>" . $album_disk->total_skip . "</skipcount>\n\t<original_year>" . (int) $album_disk->original_year . "</original_year>\n\t<release_status><![CDATA[" . $album_disk->release_status . "]]></release_status>\n\t<barcode><![CDATA[" . $album_disk->barcode . "]]></barcode>\n\t<catalog_number><![CDATA[" . $album_disk->catalog_number . "]]></catalog_number>\n\t<version><![CDATA[" . $album_disk->version . "]]></version>\n</album_disk>\n";
        }

        return Api::output_xml($string, $full_xml);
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
    public function albums(array $objects, array $include, User $user, string $auth, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';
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

            $string .= "<album id=\"" . $album->id . "\">\n\t<name><![CDATA[" . $album->get_fullname() . "]]></name>\n\t<prefix><![CDATA[" . $album->prefix . "]]></prefix>\n\t<basename><![CDATA[" . $album->name . "]]></basename>\n";
            if ($album->get_parent_fullname() != "") {
                foreach ($album_artists as $album_artist) {
                    $string .= "\t<artist id=\"" . $album_artist['id'] . "\"><name><![CDATA[" . $album_artist['name'] . "]]></name>\n\t<prefix><![CDATA[" . $album_artist['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $album_artist['basename'] . "]]></basename>\n</artist>\n";
                }
            }
            foreach ($song_artists as $song_artist) {
                $string .= "\t<songartist id=\"" . $song_artist['id'] . "\"><name><![CDATA[" . $song_artist['name'] . "]]></name>\n\t<prefix><![CDATA[" . $song_artist['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $song_artist['basename'] . "]]></basename>\n</songartist>\n";
            }

            // Handle includes
            $songs = (in_array("songs", $include)) ? $this->songs($this->songRepository->getByAlbum($album->id), $user, $auth, false) : '';

            // Build the Art URL, include session
            $art_url = Art::url($album->id, 'album', $auth);
            $string .= "\t<time>" . $album->time . "</time>\n\t<year>" . $year . "</year>\n\t<tracks>" . $songs . "</tracks>\n\t<songcount>" . $album->song_count . "</songcount>\n\t<diskcount>" . $album->disk_count . "</diskcount>\n\t<type>" . $album->release_type . "</type>\n" . self::_genre_string($album->get_tags()) . "\t<art><![CDATA[" . $art_url . "]]></art>\n\t<has_art>" . ($album->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<mbid><![CDATA[" . $album->mbid . "]]></mbid>\n\t<mbid_group><![CDATA[" . $album->mbid_group . "]]></mbid_group>\n\t<catalog>" . $album->getCatalogId() . "</catalog>\n\t<addition_time>" . (int) $album->addition_time . "</addition_time>\n\t<last_played>" . ($album->last_played ? date(DATE_ATOM, $album->last_played) : '') . "</last_played>\n\t<playcount>" . $album->total_count . "</playcount>\n\t<skipcount>" . $album->total_skip . "</skipcount>\n\t<original_year>" . (int) $album->original_year . "</original_year>\n\t<release_status><![CDATA[" . $album->release_status . "]]></release_status>\n\t<barcode><![CDATA[" . $album->barcode . "]]></barcode>\n\t<catalog_number><![CDATA[" . $album->catalog_number . "]]></catalog_number>\n\t<version><![CDATA[" . $album->version . "]]></version>\n</album>\n";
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
    public function artists(array $objects, array $include, User $user, string $auth, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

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

            $string .= "<artist id=\"" . $artist->id . "\">\n\t<name><![CDATA[" . $artist->get_fullname() . "]]></name>\n\t<prefix><![CDATA[" . $artist->prefix . "]]></prefix>\n\t<basename><![CDATA[" . $artist->name . "]]></basename>\n" . $tag_string . "\t<albums>" . $albums . "</albums>\n\t<albumcount>" . $artist->album_count . "</albumcount>\n\t<songs>" . $songs . "</songs>\n\t<songcount>" . $artist->song_count . "</songcount>\n\t<art><![CDATA[" . $art_url . "]]></art>\n\t<has_art>" . ($artist->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<mbid><![CDATA[" . $artist->mbid . "]]></mbid>\n\t<summary><![CDATA[" . $artist->summary . "]]></summary>\n\t<time><![CDATA[" . $artist->time . "]]></time>\n\t<yearformed>" . (int) $artist->yearformed . "</yearformed>\n\t<placeformed><![CDATA[" . $artist->placeformed . "]]></placeformed>\n\t<addition_time>" . (int) $artist->addition_time . "</addition_time>\n\t<last_update>" . (int) $artist->last_update . "</last_update>\n\t<playcount>" . $artist->total_count . "</playcount>\n\t<skipcount>" . $artist->total_skip . "</skipcount>\n</artist>\n";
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
     * @param bool $list false for a single bookmark, which carries no total_count or md5
     */
    public function bookmarks(array $bookmarks, string $auth, bool $include = false, bool $list = true): string
    {
        $this->count = $this->count ?: count($bookmarks);
        $md5         = md5(serialize($bookmarks));
        $bookmarks   = Api::filter_objects($bookmarks, $this->count, $this->offset, $this->limit, $list);

        $bookmarkRepository = $this->bookmarkRepository;

        $string = ($list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';
        foreach ($bookmarks as $bookmark_id) {
            $bookmark = $bookmarkRepository->findById($bookmark_id);
            if ($bookmark === null) {
                continue;
            }

            $string .= "<bookmark id=\"$bookmark_id\">\n\t<owner><![CDATA[" . $bookmark->getUserName() . "]]></owner>\n\t<object_type><![CDATA[" . $bookmark->object_type . "]]></object_type>\n\t<object_id>" . $bookmark->object_id . "</object_id>\n\t<position>" . $bookmark->position . "</position>\n\t<client><![CDATA[" . $bookmark->comment . "]]></client>\n\t<creation_date>" . $bookmark->creation_date . "</creation_date>\n\t<update_date><![CDATA[" . $bookmark->update_date . "]]></update_date>\n";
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
                . "\t<name><![CDATA[" . $object['name'] . "]]></name>\n"
                . "\t<prefix><![CDATA[" . $prefix . "]]></prefix>\n"
                . "\t<basename><![CDATA[" . $basename . "]]></basename>\n</browse>\n";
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
    public function catalogs(array $objects, User $user, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        Catalog::build_cache($objects);

        foreach ($objects as $catalog_id) {
            $catalog = Catalog::create_from_id((int) $catalog_id);
            if ($catalog === null) {
                break;
            }
            $string .= "<catalog id=\"$catalog_id\">\n\t<name><![CDATA[" . $catalog->name . "]]></name>\n\t<type><![CDATA[" . $catalog->catalog_type . "]]></type>\n\t<gather_types><![CDATA[" . $catalog->gather_types . "]]></gather_types>\n\t<enabled>" . $catalog->enabled . "</enabled>\n\t<last_add>" . $catalog->last_add . "</last_add>\n\t<last_clean>" . $catalog->last_clean . "</last_clean>\n\t<last_update>" . $catalog->last_update . "</last_update>\n\t<path><![CDATA[" . $catalog->get_f_info() . "]]></path>\n\t<rename_pattern><![CDATA[" . $catalog->rename_pattern . "]]></rename_pattern>\n\t<sort_pattern><![CDATA[" . $catalog->sort_pattern . "]]></sort_pattern>\n</catalog>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * collection_items
     *
     * One collection's contents, in curated order.
     *
     * Every entry names its own position and type, so a client renders the list in the order it arrives.
     *
     * The type builders return XML as one blob per call, which cannot be split back apart into the curated
     * order, so this renders a member at a time. That is one call per distinct member, where the JSON side
     * manages one per type -- the memo below is what keeps a repeated member from paying twice.
     */
    public function collection_items(Collection $collection, User $user, string $auth): string
    {
        $ordered = $collection->get_ordered_items();

        $this->count = $this->count ?: count($ordered);
        $ordered     = Api::filter_objects($ordered, $this->count, $this->offset, $this->limit);

        // `contents` rather than `items`, which the collection row already uses for the member count
        $string = self::_collection_row($collection) . "	<contents>
";

        $rendered = [];
        foreach ($ordered as $item) {
            $objectType = $item['object_type'];
            $key        = $objectType . '-' . $item['object_id'];
            if (!array_key_exists($key, $rendered)) {
                $rendered[$key] = $this->collection_group($objectType, [$item['object_id']], $user, $auth);
            }

            // A member the builder had nothing for drops out rather than leaving an empty `<item>`
            if ($rendered[$key] === null || $rendered[$key] === '') {
                continue;
            }

            $string .= "		<item track=\"" . $item['track'] . "\" track_id=\"" . $item['track_id'] . "\" object_type=\"" . $objectType . "\">
" . $rendered[$key] . "		</item>
";
        }

        $string .= "	</contents>
</collection>
";

        return Api::output_xml($string);
    }

    /**
     * collections
     *
     * A list of collections, without their contents.
     *
     * @param list<int> $objects
     */
    public function collections(array $objects, User $user, string $auth, bool $full_xml = true, bool $list = true): string
    {
        unset($auth);
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $placements = $this->playlistFolderRepository->getPlacementMap($user);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';
        foreach ($objects as $collectionId) {
            $collection = new Collection((int) $collectionId);
            if ($collection->isNew() || !$collection->isVisible($user)) {
                continue;
            }

            $string .= self::_collection_row($collection) . self::_placement_row($placements, 'collection', $collection->getId()) . "</collection>
";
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
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n";
        // here is where we call the object type
        foreach ($objects as $row) {
            switch ($object_type) {
                case 'song':
                    if (isset($row['album']) && isset($row['artist']) && isset($row['update_time'])) {
                        // id, addition_time, delete_time, title, file, `catalog`, total_count, total_skip, update_time, album, artist
                        $string .= "<deleted_song id=\"" . $row['id'] . "\">\n\t<addition_time>" . $row['addition_time'] . "</addition_time>\n\t<delete_time>" . $row['delete_time'] . "</delete_time>\n\t<title><![CDATA[" . $row['title'] . "]]></title>\n\t<file><![CDATA[" . $row['file'] . "]]></file>\n\t<catalog>" . $row['catalog'] . "</catalog>\n\t<total_count>" . $row['total_count'] . "</total_count>\n\t<total_skip>" . $row['total_skip'] . "</total_skip>\n\t<update_time>" . $row['update_time'] . "</update_time>\n\t<album>" . $row['album'] . "</album>\n\t<artist>" . $row['artist'] . "</artist>\n</deleted_song>\n";
                    }
                    break;
                case 'podcast_episode':
                    if (isset($row['podcast'])) {
                        // id, addition_time, delete_time, title, file, `catalog`, total_count, total_skip, podcast
                        $string .= "\t<deleted_podcast_episode id=\"" . $row['id'] . "\">\n\t<addition_time>" . $row['addition_time'] . "</addition_time>\n\t<delete_time>" . $row['delete_time'] . "</delete_time>\n\t<title><![CDATA[" . $row['title'] . "]]></title>\n\t<file><![CDATA[" . $row['file'] . "]]></file>\n\t<catalog>" . $row['catalog'] . "</catalog>\n\t<total_count>" . $row['total_count'] . "</total_count>\n\t<total_skip>" . $row['total_skip'] . "</total_skip>\n\t<podcast>" . $row['podcast'] . "</podcast>\n\t</deleted_podcast_episode>\n";
                    }
                    break;
                case 'video':
                    // id, addition_time, delete_time, title, file, catalog, total_count, total_skip
                    $string .= "<deleted_video id=\"" . $row['id'] . "\">\n\t<addition_time>" . $row['addition_time'] . "</addition_time>\n\t<delete_time>" . $row['delete_time'] . "</delete_time>\n\t<title><![CDATA[" . $row['title'] . "]]></title>\n\t<file><![CDATA[" . $row['file'] . "]]></file>\n\t<catalog>" . $row['catalog'] . "</catalog>\n\t<total_count>" . $row['total_count'] . "</total_count>\n\t<total_skip>" . $row['total_skip'] . "</total_skip>\n</deleted_video>\n";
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

        $string = "<total_count>" . count($object_ids) . "</total_count>\n<md5>" . md5(serialize($object_ids)) . "</md5>\n";
        foreach ($object_ids as $data) {
            $className = ObjectTypeToClassNameMapper::map($data['object_type']->value);
            /** @var Song $song */
            $song = new $className($data['object_id']);
            if ($song->isNew()) {
                continue;
            }
            $song->fill_ext_info();

            // FIXME: This is duplicate code and so wrong, functions need to be improved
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

            $string .= "<song id=\"" . $song->id . "\">\n\t<title><![CDATA[" . $song->get_fullname() . "]]></title>\n"
                . "\t<artist id=\"" . $song->artist . "\"><name><![CDATA[" . $song_artist['name'] . "]]></name>\n\t<prefix><![CDATA[" . $song_artist['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $song_artist['basename'] . "]]></basename>\n</artist>\n"
                . "\t<album id=\"" . $song->album . "\"><name><![CDATA[" . $song_album['name'] . "]]></name>\n\t<prefix><![CDATA[" . $song_album['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $song_album['basename'] . "]]></basename>\n</album>\n";
            $string .= $tag_string . "\t<track>" . $song->track . "</track>\n\t<time><![CDATA[" . $song->time . "]]></time>\n\t<format>" . $songType . "</format>\n\t<bitrate>" . $songBitrate . "</bitrate>\n\t<mime><![CDATA[" . $songMime . "]]></mime>\n\t<url><![CDATA[" . $play_url . "]]></url>\n\t<size>" . $song->size . "</size>\n\t<art><![CDATA[" . $art_url . "]]></art>\n\t<has_art>" . ($song->has_art() ? 1 : 0) . "</has_art>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n<playcount>" . $song->total_count . "</playcount>\n\t<vote>" . $democratic->get_vote($data['track_id']) . "</vote>\n</song>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * folder_list
     *
     * Folders as standalone objects, for a caller listing folders rather than walking into one. The nested
     * `items` of the `folders` method are deliberately absent: a member of a list is a reference, not a tree.
     *
     * @param array<int|string> $objects Folder id's to include
     */
    public function folder_list(array $objects, User $user, string $auth, bool $full_xml = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        foreach ($objects as $folder_id) {
            $folder = new Folder((int) $folder_id);
            if ($folder->isNew()) {
                continue;
            }

            $rating      = new Rating($folder->getId(), 'folder');
            $user_rating = $rating->get_user_rating($user->getId());
            $flag        = new Userflag($folder->getId(), 'folder');

            $string .= "<folder id=\"" . $folder->getId() . "\">\n\t<name><![CDATA[" . $folder->get_fullname() . "]]></name>\n\t<parent>" . $folder->getParentId() . "</parent>\n\t<path><![CDATA[" . $folder->path_name . "]]></path>\n\t<catalog>" . $folder->catalog . "</catalog>\n\t<time>" . $folder->time . "</time>\n\t<items>" . (int) $folder->object_count . "</items>\n\t<playable>" . ($folder->playable ? '1' : '0') . "</playable>\n\t<art><![CDATA[" . Art::url($folder->getId(), 'folder', $auth) . "]]></art>\n\t<has_art>" . ($folder->has_art() ? '1' : '0') . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . ($rating->get_average_rating() ?? '') . "</averagerating>\n</folder>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * folders
     *
     * This returns folders to the user in an xml document.
     *
     * @param array<int|string> $objects Folder children id's in object_type-Object_id format.
     */
    public function folders(array $objects, Folder $folder, User $user, string $auth): string
    {
        $this->count = $this->count ?: count($objects);
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $xml = new SimpleXMLElement(
            sprintf(
                '<?xml version="1.0" encoding="%s"?><root/>',
                AmpConfig::get('site_charset', 'UTF-8')
            )
        );
        $xml->addChild('total_count', (string) $this->count);
        $xml->addChild('md5', md5(serialize($objects)));

        $xml_folder = $xml->addChild('folder');
        $xml_folder->addAttribute('id', (string) $folder->getId());
        $xml_folder->addChild('title', str_replace('&', '&amp;', (string) $folder->get_fullname()));
        $xml_folder->addChild('parent', (string) $folder->getParentId());
        $xml_folder->addChild('path', str_replace('&', '&amp;', (string) $folder->path_name));
        $xml_folder->addChild('catalog', (string) $folder->catalog);
        $xml_folder->addChild('time', (string) $folder->time);
        $xml_items = $xml_folder->addChild('items');

        $this->warmFolderItemCaches($objects);
        foreach ($objects as $object) {
            preg_match('/([a-z_]+)-([0-9]+)/', (string) $object, $matches);
            $object_type = $matches[1] ?? null;
            $object_id   = (int) ($matches[2] ?? 0);
            $libitem     = null;
            switch ($object_type) {
                case 'folder':
                    $libitem = new Folder($object_id);
                    break;
                case 'podcast_episode':
                    $libitem = new Podcast_Episode($object_id);
                    break;
                case 'song':
                    $libitem = new Song($object_id);
                    break;
                case 'video':
                    $libitem = new Video($object_id);
                    break;
                default:
                    $libitem = null;
                    break;
            }

            if ($libitem === null || $libitem->isNew() || $object_type === null) {
                continue;
            }

            $rating      = new Rating($libitem->getId(), $object_type);
            $user_rating = $rating->get_user_rating($user->getId());
            $art_url     = Art::url($libitem->getId(), $object_type, $auth);
            $play_url    = ($libitem instanceof Folder) ? '' : $libitem->play_url('', 'api', false, $user->id, $user->streamtoken);
            if (property_exists($libitem, 'file')) {
                $p_info   = pathinfo((string) $libitem->file);
                $filename = $p_info['basename'];
                $dirname  = $p_info['dirname'] ?? '';
            } else {
                /** @var Folder $libitem */
                $filename = $libitem->get_fullname();
                $dirname  = $libitem->path_name ?? '';
            }
            $time = property_exists($libitem, 'time') ? $libitem->time : null;

            $item = $xml_items->addChild('item');
            $item->addAttribute('id', (string) $libitem->id);
            $item->addChild('object_type', $object_type);
            // addChild() escapes '<' and '>' but not '&', so escape ampersands to keep the XML valid.
            $item->addChild('title', str_replace('&', '&amp;', (string) $filename));
            $item->addChild('parent', (string) $folder->getId());
            $item->addChild('path', str_replace('&', '&amp;', $dirname));
            $item->addChild('time', (string) ($time ?? ''));
            $item->addChild('art', str_replace('&', '&amp;', (string) $art_url));
            $item->addChild('has_art', $libitem->has_art() ? '1' : '0');
            $item->addChild('play_url', str_replace('&', '&amp;', (string) $play_url));
            $item->addChild('rating', (string) $user_rating);
            $item->addChild('averagerating', (string) ($rating->get_average_rating() ?? ''));
        }

        $xml_string = $xml->asXML();
        if ($xml_string === false) {
            return self::empty();
        }

        $xml_string              = Ui::clean_utf8($xml_string);
        $dom                     = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        if (!$dom->loadXML($xml_string)) {
            return $xml_string;
        }
        $dom->encoding     = AmpConfig::get('site_charset', 'UTF-8');
        $dom->formatOutput = true;

        return $dom->saveXML() ?: $xml_string;
    }

    /**
     * genres
     *
     * This returns genres to the user, in a pretty xml document with the information
     *
     * @param array<int|string> $objects Genre id's to include
     */
    public function genres(array $objects, User $user, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = ($list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        Tag::build_cache($objects);

        foreach ($objects as $tag_id) {
            $tag = new Tag((int) $tag_id);
            if ($tag->isNew()) {
                continue;
            }

            $merged = $tag->get_merged_tags();
            $merge  = '';
            foreach ($merged as $mergedTag) {
                $merge .= "<merge id=\"" . $mergedTag['id'] . "\"><![CDATA[" . $mergedTag['name'] . "]]></merge>";
            }
            $string .= "<genre id=\"$tag_id\">\n\t<name><![CDATA[" . $tag->name . "]]></name>\n\t<albums>" . $tag->album . "</albums>\n\t<artists>" . $tag->artist . "</artists>\n\t<songs>" . $tag->song . "</songs>\n\t<videos>" . $tag->video . "</videos>\n\t<playlists>0</playlists>\n\t<live_streams>0</live_streams><is_hidden>" . $tag->is_hidden . "</is_hidden>";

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
                        foreach ($this->apiChildRepository->getAlbumIdsOfArtist((int) $object_id, 'album', true) as $childId) {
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
                        foreach ($this->apiChildRepository->getAlbumIdsOfArtist((int) $object_id, 'song', true) as $childId) {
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
                        foreach ($this->apiChildRepository->getAlbumIdsOfArtist((int) $object_id, null, true) as $childId) {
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
                        foreach ($this->apiChildRepository->getSongIdsOfAlbum((int) $object_id, true) as $childId) {
                            $string .= "<song id=\"" . $childId . "\"/>\n";
                        }
                        $string .= "</album>\n";
                    } else {
                        $string .= "<album id=\"" . $object_id . "\"/>\n";
                    }
                }
                break;
            case 'album_disk':
                foreach ($objects as $object_id) {
                    if ($include) {
                        $string .= "<album_disk id=\"" . $object_id . "\">\n";
                        foreach ($this->apiChildRepository->getSongIdsOfAlbumDisk((int) $object_id) as $childId) {
                            $string .= "<song id=\"" . $childId . "\"/>\n";
                        }
                        $string .= "</album_disk>\n";
                    } else {
                        $string .= "<album_disk id=\"" . $object_id . "\"/>\n";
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
                            foreach ($this->apiChildRepository->getPlaylistItems((int) $object_id, true) as $item) {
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
     * Each type is handed to that type's own list method, so the response is the full object document
     * (`<total_count>`, `<md5>` then repeated `<type>` elements) you would get from calling it directly.
     * 'album_artist' and 'song_artist' are both returned as `<artist>` elements.
     *
     * @param array<int|string> $objects Array of object_ids (Mixed string|int)
     * @param string $object_type 'album_artist'|'album'|'artist'|'catalog'|'live_stream'|'playlist'|'podcast_episode'|'podcast'|'share'|'song_artist'|'song'|'video'
     * @param bool $full_xml whether to return a full XML document or just the node.
     * @param bool $include include episodes from podcasts or tracks in a playlist
     */
    public function indexes(array $objects, string $object_type, User $user, string $auth, bool $full_xml = true, bool $include = false): string
    {
        // you might not want the joined tables for playlists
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

        $string = ($full_xml) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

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
                        $string .= "<artist id=\"" . $object_id . "\">\n\t<name><![CDATA[" . $artist->get_fullname() . "]]></name>\n\t<prefix><![CDATA[" . $artist->prefix . "]]></prefix>\n\t<basename><![CDATA[" . $artist->name . "]]></basename>\n";
                        foreach ($albums as $album_id) {
                            if ($album_id > 0) {
                                $album = new Album($album_id);
                                if ($album->isNew()) {
                                    continue;
                                }

                                $string .= "\t<album id=\"" . $album_id . "\">\t<name><![CDATA[" . $album->get_fullname() . "]]></name>\n\t<prefix><![CDATA[" . $album->prefix . "]]></prefix>\n\t<basename><![CDATA[" . $album->name . "]]></basename>\n\t</album>\n";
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

                        $string .= "<$object_type id=\"" . $object_id . "\">\n\t<name><![CDATA[" . $album->get_fullname() . "]]></name>\n\t<prefix><![CDATA[" . $album->prefix . "]]></prefix>\n\t<basename><![CDATA[" . $album->name . "]]></basename>\n";
                        if ($album->get_parent_fullname() != "") {
                            $album_artist = [
                                "id" => $album->findAlbumArtist(),
                                "name" => $album->get_parent_fullname(),
                                "prefix" => $album->artist_prefix,
                                "basename" => $album->artist_name
                            ];
                            $string .= "\t<artist id=\"" . $album_artist['id'] . "\">\t<name><![CDATA[" . $album_artist['name'] . "]]></name>\n\t<prefix><![CDATA[" . $album_artist['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $album_artist['basename'] . "]]></basename>\n</artist>\n";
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
                    $string .= "<$object_type id=\"" . $object_id . "\">\n\t<title><![CDATA[" . $song->get_fullname() . "]]></title>\n\t<name><![CDATA[" . $song->get_fullname() . "]]></name>\n"
                        . "\t<artist id=\"" . $song->artist . "\"><name><![CDATA[" . $song_artist['name'] . "]]></name><prefix><![CDATA[" . $song_artist['prefix'] . "]]></prefix><basename><![CDATA[" . $song_artist['basename'] . "]]></basename></artist>\n"
                        . "\t<album id=\"" . $song->album . "\"><name><![CDATA[" . $song_album['name'] . "]]></name>\n\t<prefix><![CDATA[" . $song_album['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $song_album['basename'] . "]]></basename>\n</album>\n";
                    if ($song->get_album_artist_fullname() != "") {
                        $album_artist = ($song->artist !== $song->albumartist)
                            ? Artist::get_name_array_by_id($song->albumartist)
                            : $song_artist;
                        $string .= "\t<albumartist id=\"" . $song->albumartist . "\"><name><![CDATA[" . $album_artist['name'] . "]]></name>\n\t<prefix><![CDATA[" . $album_artist['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $album_artist['basename'] . "]]></basename>\n</albumartist>\n";
                    }
                    $string .= "\t<disk><![CDATA[" . $song->disk . "]]></disk>\n\t<track>" . $song->track . "</track>\n</$object_type>\n";
                }
                break;
            case 'playlist':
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

                    $songs = ($include) ? $playlist->get_items() : [];
                    $string .= "<$object_type id=\"" . $object_id . "\">\n\t<name><![CDATA[" . $playlist_name . "]]></name>\n\t<items>" . (int) $playitem_total . "</items>\n\t<owner><![CDATA[" . $playlist_user . "]]></owner>\n\t<type><![CDATA[" . $playlist->type . "]]></type>\n";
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
                        $string .= "<podcast id=\"$object_id\">\n\t<name><![CDATA[" . $podcast->get_fullname() . "]]></name>\n\t<description><![CDATA[" . $podcast->get_description() . "]]></description>\n\t<language><![CDATA[" . scrub_out($podcast->getLanguage()) . "]]></language>\n\t<copyright><![CDATA[" . scrub_out($podcast->getCopyright()) . "]]></copyright>\n\t<feed_url><![CDATA[" . $podcast->getFeedUrl() . "]]></feed_url>\n\t<generator><![CDATA[" . scrub_out($podcast->getGenerator()) . "]]></generator>\n\t<website><![CDATA[" . scrub_out($podcast->getWebsite()) . "]]></website>\n\t<build_date><![CDATA[" . $podcast->getLastBuildDate()->format(DATE_ATOM) . "]]></build_date>\n\t<sync_date><![CDATA[" . $podcast->getLastSyncDate()->format(DATE_ATOM) . "]]></sync_date>\n\t<public_url><![CDATA[" . $podcast->get_link() . "]]></public_url>\n";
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
                $string .= $this->live_streams($objects, $user, false);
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
    public function labels(array $objects, User $user, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = ($list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        $labelRepository = $this->labelRepository;

        Label::build_cache($objects);

        foreach ($objects as $label_id) {
            $label = $labelRepository->findById((int) $label_id);
            if ($label === null) {
                continue;
            }

            $string .= "<label id=\"$label_id\">\n\t<name><![CDATA[" . $label->get_fullname() . "]]></name>\n\t<artists><![CDATA[" . $label->get_artist_count() . "]]></artists>\n\t<summary><![CDATA[" . $label->summary . "]]></summary>\n\t<external_link><![CDATA[" . $label->get_link() . "]]></external_link>\n\t<address><![CDATA[" . $label->address . "]]></address>\n\t<category><![CDATA[" . $label->category . "]]></category>\n\t<email><![CDATA[" . $label->email . "]]></email>\n\t<website><![CDATA[" . $label->website . "]]></website>\n\t<user><![CDATA[" . $label->user . "]]></user>\n\t<creation_date>" . (int) $label->creation_date . "</creation_date>\n\t<mbid><![CDATA[" . $label->mbid . "]]></mbid>\n\t<country><![CDATA[" . $label->country . "]]></country>\n\t<active>" . ((bool) $label->active ? 1 : 0) . "</active>\n</label>\n";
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
    public function licenses(array $objects, User $user, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $string = ($list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        $licenses = $this->licenseRepository->findByIds(array_values(array_map(intval(...), $objects)));

        foreach ($objects as $license_id) {
            $license = $licenses[(int) $license_id] ?? null;
            if ($license !== null) {
                $string .= "<license id=\"$license_id\">\n\t<name><![CDATA[" . $license->getName() . "]]></name>\n\t<description><![CDATA[" . $license->getDescription() . "]]></description>\n\t<external_link><![CDATA[" . $license->getExternalLink() . "]]></external_link>\n</license>\n";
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
                . "\t<name><![CDATA[" . $object['name'] . "]]></name>\n"
                . "\t<prefix><![CDATA[" . $prefix . "]]></prefix>\n"
                . "\t<basename><![CDATA[" . $basename . "]]></basename>\n</list>\n";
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
    public function live_streams(array $objects, User $user, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        Live_Stream::build_cache($objects);

        foreach ($objects as $live_stream_id) {
            $live_stream = new Live_Stream((int) $live_stream_id);
            if ($live_stream->isNew()) {
                continue;
            }

            $string .= "<live_stream id=\"" . $live_stream_id . "\">\n\t<name><![CDATA[" . $live_stream->get_fullname() . "]]></name>\n\t<url><![CDATA[" . $live_stream->url . "]]></url>\n\t<codec><![CDATA[" . $live_stream->codec . "]]></codec>\n\t<catalog>" . $live_stream->catalog . "</catalog>\n\t<site_url><![CDATA[" . $live_stream->site_url . "]]></site_url>\n</live_stream>\n";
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
        $string = "<total_count>" . count($results) . "</total_count>\n<md5>" . md5(serialize(array_map(static fn($row): array => [$row['media']->getId(), $row['client']->getId(), $row['expire']], $results))) . "</md5>\n";

        foreach ($results as $now_playing) {
            $user = $now_playing['client'];
            if ($user->isNew()) {
                continue;
            }
            $media = $now_playing['media'];
            $string .= "\t<now_playing id=\"" . $media->getId() . "\">\n" . "\t\t<type><![CDATA[" . $media->getMediaType()->value . "]]></type>\n" . "\t\t<client><![CDATA[" . $now_playing['agent'] . "]]></client>\n" . "\t\t<expire>" . (int) $now_playing['expire'] . "</expire>\n" . "\t\t<user id=\"" . $user->getId() . "\">\n\t\t\t<username><![CDATA[" . $user->getUsername() . "]]></username>\n\t\t</user>\n" . "\t</now_playing>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * play_queues
     *
     * A list of saved play queues, or one queue with its contents.
     *
     * @param array<int, array{
     *     id: int,
     *     client: string,
     *     name: null|string,
     *     time: int,
     *     count: int,
     *     current_track?: int,
     *     current_time?: int,
     *     contents?: list<array{track: int, object_type: string, id: int}>
     * }> $queues
     */
    public function play_queues(array $queues, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($queues);
        $md5         = md5(serialize($queues));
        $queues      = Api::filter_objects($queues, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';
        foreach ($queues as $queue) {
            $string .= "<play_queue id=\"" . $queue['id'] . "\">\n"
                . "\t<client><![CDATA[" . $queue['client'] . "]]></client>\n"
                . "\t<name><![CDATA[" . ($queue['name'] ?? '') . "]]></name>\n"
                . "\t<time>" . $queue['time'] . "</time>\n"
                . "\t<items>" . $queue['count'] . "</items>\n";
            if (isset($queue['contents'])) {
                $current = $queue['current_track'] ?? 0;
                $string .= "\t<current_track>" . $current . "</current_track>\n"
                    . "\t<current_time>" . ($queue['current_time'] ?? 0) . "</current_time>\n";
                foreach ($queue['contents'] as $item) {
                    $string .= "\t<contents track=\"" . $item['track'] . "\">\n"
                        . "\t\t<object_type>" . $item['object_type'] . "</object_type>\n"
                        . "\t\t<id>" . $item['id'] . "</id>\n"
                        . "\t\t<current>" . (($item['track'] === $current) ? 1 : 0) . "</current>\n"
                        . "\t</contents>\n";
                }
            }

            $string .= "</play_queue>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * playlist_folder_items
     *
     * The lists filed in one folder. A null folder is the root, which has no row of its own, so it is
     * reported with id 0 and an empty name rather than being left out of the response.
     *
     * @param list<array{object_id: int, object_type: string, sort_order: int}> $items
     */
    public function playlist_folder_items(?PlaylistFolder $folder, array $items, User $user, string $auth): string
    {
        $this->count = $this->count ?: count($items);
        $items       = array_values(Api::filter_objects($items, $this->count, $this->offset, $this->limit));

        $folderId  = $folder?->getId() ?? PlaylistFolder::ROOT;
        $hiddenIds = array_map(static fn(PlaylistFolder $hidden): int => $hidden->getId(), $this->playlistFolderRepository->getHiddenFolders($user->getId()));

        $string = "<total_count>" . $this->count . "</total_count>\n<md5>" . md5(serialize($items)) . "</md5>\n";
        $string .= "<playlist_folder id=\"" . $folderId . "\">\n";
        $string .= "\t<name><![CDATA[" . ($folder?->getName() ?? '') . "]]></name>\n";
        $string .= "\t<parent>" . ($folder?->getParentId() ?? PlaylistFolder::ROOT) . "</parent>\n";
        $string .= "\t<sort_order>" . ($folder?->getSortOrder() ?? 0) . "</sort_order>\n";
        $string .= "\t<type>" . ($folder?->getType() ?? 'private') . "</type>\n";
        $string .= "\t<hidden>" . (in_array($folderId, $hiddenIds, true) ? 1 : 0) . "</hidden>\n";
        $string .= "\t<items>" . count($items) . "</items>\n";
        $string .= "\t<contents>\n";

        foreach ($items as $item) {
            $apiType  = PlaylistFolder::denormalizeType($item['object_type']);
            $rendered = $this->playlist_folder_member($item, $user, $auth);
            if ($rendered === '') {
                continue;
            }

            $string .= "\t\t<item sort_order=\"" . $item['sort_order'] . "\" object_type=\"" . $apiType . "\">\n" . $rendered . "\t\t</item>\n";
        }

        $string .= "\t</contents>\n</playlist_folder>\n";

        return Api::output_xml($string);
    }

    /**
     * playlist_folders
     *
     * The calling user's folder tree as a flat list; clients rebuild the hierarchy from each `parent`.
     * A null entry is the root, which has no row of its own, reported as id 0.
     *
     * @param list<?PlaylistFolder> $folders
     */
    public function playlist_folders(array $folders, User $user, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($folders);
        $md5         = md5(serialize(array_map(static fn(?PlaylistFolder $folder): int => $folder?->getId() ?? PlaylistFolder::ROOT, $folders)));
        $folders     = array_values(Api::filter_objects($folders, $this->count, $this->offset, $this->limit, $full_xml));
        $counts      = $this->playlistFolderItemCounts($folders, $user);
        $hiddenIds   = array_map(static fn(PlaylistFolder $folder): int => $folder->getId(), $this->playlistFolderRepository->getHiddenFolders($user->getId()));

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        foreach ($folders as $folder) {
            $folderId = $folder?->getId() ?? PlaylistFolder::ROOT;
            $hidden   = in_array($folderId, $hiddenIds, true) ? 1 : 0;
            $string .= "<playlist_folder id=\"" . $folderId . "\">\n\t<name><![CDATA[" . ($folder?->getName() ?? '') . "]]></name>\n\t<parent>" . ($folder?->getParentId() ?? PlaylistFolder::ROOT) . "</parent>\n\t<sort_order>" . ($folder?->getSortOrder() ?? 0) . "</sort_order>\n\t<type>" . ($folder?->getType() ?? 'private') . "</type>\n\t<hidden>" . $hidden . "</hidden>\n\t<items>" . ($counts[$folderId] ?? 0) . "</items>\n\t<creation_date>" . (($folder instanceof PlaylistFolder) ? $folder->date : 0) . "</creation_date>\n\t<last_update>" . (($folder instanceof PlaylistFolder) ? $folder->last_update : 0) . "</last_update>\n</playlist_folder>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * playlists
     *
     * This takes an array of playlist ids and then returns a nice pretty XML document
     *
     * @param array<int|string> $objects Playlist id's to include
     */
    public function playlists(array $objects, User $user, string $auth, bool $songs = false, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        $placements = $this->playlistFolderRepository->getPlacementMap($user);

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
                // a private list is only exposed to its owner or a collaborator, whatever route reached it
                if ($playlist->isNew() || !$playlist->isVisible($user)) {
                    continue;
                }
                $object_type    = 'search';
                $playitem_total = (int) $playlist->last_count;
            } else {
                $playlist = new Playlist((int) $playlist_id);
                if ($playlist->isNew() || !$playlist->isVisible($user)) {
                    continue;
                }
                $object_type    = 'playlist';
                $playitem_total = (int) $playlist->last_count;
            }

            $duration = 0;
            if ($songs) {
                $items          = '';
                $playlisttracks = array_values(
                    array_filter(
                        $playlist->get_items(),
                        static fn(array $track): bool => $track['object_type'] === LibraryItemEnum::SONG
                    )
                );
                foreach ($playlisttracks as $track) {
                    $duration += $track['time'];

                    $items .= "\t\t<playlisttrack id=\"" . $track['object_id'] . "\">" . $track['track'] . "</playlisttrack>\n";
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
            $string .= "<playlist id=\"" . $playlist_id . "\">\n\t<name><![CDATA[" . $playlist_name . "]]></name>\n\t<owner><![CDATA[" . $playlist_username . "]]></owner>\n\t<user id=\"" . $playlist_user . "\">\n\t\t<username><![CDATA[" . $playlist_username . "]]></username>\n\t</user>\n\t<items>" . $items . "</items>\n\t<type>" . $playlist_type . "</type>\n\t<art><![CDATA[" . $art_url . "]]></art>\n\t<has_access>" . (($has_access) ? 1 : 0) . "</has_access>\n\t<has_collaborate>" . (($has_collaborate) ? 1 : 0) . "</has_collaborate>\n\t<has_art>" . ($playlist->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<md5>" . $md5 . "</md5>\n\t<creation_date>" . $playlist->date . "</creation_date>\n\t<last_update>" . $last_update . "</last_update>\n\t<time>" . ($duration ?: $last_duration) . "</time>\n" . self::_placement_row($placements, $object_type, $playlist->id) . "</playlist>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * podcast_episodes
     *
     * This returns podcasts to the user, in a pretty xml document with the information
     *
     * @param array<int|string> $objects Podcast_Episode id's to include
     * @param bool $full_xml whether to return a full XML document or just the node.
     */
    public function podcast_episodes(array $objects, User $user, string $auth, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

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
            $string .= "\t<podcast_episode id=\"$episode_id\">\n\t\t<title><![CDATA[" . $episode->get_fullname() . "]]></title>\n\t\t<name><![CDATA[" . $episode->get_fullname() . "]]></name>\n\t\t<podcast id=\"$episode->podcast\">\n\t\t\t<name><![CDATA[" . $episode->getPodcastName() . "]]></name></podcast>\n\t\t<description><![CDATA[" . $episode->get_description() . "]]></description>\n\t\t<category><![CDATA[" . $episode->getCategory() . "]]></category>\n\t\t<author><![CDATA[" . $episode->getAuthor() . "]]></author>\n\t\t<author_full><![CDATA[" . $episode->getAuthor() . "]]></author_full>\n\t\t<website><![CDATA[" . $episode->getWebsite() . "]]></website>\n\t\t<pubdate><![CDATA[" . $episode->getPubDate()->format(DATE_ATOM) . "]]></pubdate>\n\t\t<state><![CDATA[" . $episode->getState()->toDescription() . "]]></state>\n\t\t<filelength><![CDATA[" . $episode->get_f_time(true) . "]]></filelength>\n\t\t<filesize><![CDATA[" . $episode->getSizeFormatted() . "]]></filesize>\n\t\t<filename><![CDATA[" . $episode->getFileName() . "]]></filename>\n\t\t<mime><![CDATA[" . ((isset($episode->mime)) ? $episode->mime : '') . "]]></mime>\n\t\t<time>" . $episode->time . "</time>\n\t\t<size>" . $episode->size . "</size>\n\t<bitrate>" . $episode->bitrate . "</bitrate>\n\t<stream_bitrate>" . $episode->bitrate . "</stream_bitrate>\n\t<rate>" . $episode->rate . "</rate>\n\t<mode><![CDATA[" . $episode->mode . "]]></mode>\n\t<channels>" . $episode->channels . "</channels>\n\t\t<public_url><![CDATA[" . $episode->get_link() . "]]></public_url>\n\t\t<url><![CDATA[" . $episode->play_url('', 'api', false, $user->getId(), $user->streamtoken) . "]]></url>\n\t\t<catalog>" . $episode->catalog . "</catalog>\n\t\t<art><![CDATA[" . $art_url . "]]></art>\n\t<has_art>" . ($episode->has_art() ? 1 : 0) . "</has_art>\n\t\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t\t\t<rating>" . $user_rating . "</rating>\n\t\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t\t<playcount>" . $episode->total_count . "</playcount>\n\t\t<last_played><![CDATA[" . (($episode->last_played) ? date(DATE_ATOM, $episode->last_played) : '') . "]]></last_played>\n\t\t<played>" . $episode->played . "</played>\n\t\t\t<addition_time>" . (int) $episode->addition_time . "</addition_time>\n\t\t<update_time>" . (int) $episode->update_time . "</update_time>\n\t\t<guid><![CDATA[" . $episode->guid . "]]></guid>\n\t\t<skipcount>" . $episode->total_skip . "</skipcount>\n</podcast_episode>\n";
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
    public function podcasts(array $objects, User $user, string $auth, bool $episodes = false, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        $podcastRepository = $this->podcastRepository;

        $string = ($list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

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
            $string .= "<podcast id=\"$podcast_id\">\n\t<name><![CDATA[" . $podcast->get_fullname() . "]]></name>\n\t<description><![CDATA[" . $podcast->get_description() . "]]></description>\n\t<language><![CDATA[" . scrub_out($podcast->getLanguage()) . "]]></language>\n\t<copyright><![CDATA[" . scrub_out($podcast->getCopyright()) . "]]></copyright>\n\t<feed_url><![CDATA[" . $podcast->getFeedUrl() . "]]></feed_url>\n\t<generator><![CDATA[" . scrub_out($podcast->getGenerator()) . "]]></generator>\n\t<website><![CDATA[" . scrub_out($podcast->getWebsite()) . "]]></website>\n\t<build_date><![CDATA[" . $podcast->getLastBuildDate()->format(DATE_ATOM) . "]]></build_date>\n\t<sync_date><![CDATA[" . $podcast->getLastSyncDate()->format(DATE_ATOM) . "]]></sync_date>\n\t<public_url><![CDATA[" . $podcast->get_link() . "]]></public_url>\n\t<art><![CDATA[" . $art_url . "]]></art>\n\t<has_art>" . ($podcast->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<catalog>" . $podcast->getCatalogId() . "</catalog>\n\t<episodecount>" . $podcast->getEpisodeCount() . "</episodecount>\n\t<playcount>" . $podcast->getTotalCount() . "</playcount>\n\t<skipcount>" . $podcast->getTotalSkip() . "</skipcount>\n";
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
                        $string .= "<$object_type id=\"" . $object_id . "\">\n\t<name><![CDATA[" . $artist->get_fullname() . "]]></name>\n\t<prefix><![CDATA[" . $artist->prefix . "]]></prefix>\n\t<basename><![CDATA[" . $artist->name . "]]></basename>\n</$object_type>\n";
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

                        $string .= "<$object_type id=\"" . $object_id . "\">\n\t<name><![CDATA[" . $album->get_fullname() . "]]></name>\n\t<prefix><![CDATA[" . $album->prefix . "]]></prefix>\n\t<basename><![CDATA[" . $album->name . "]]></basename>\n";
                        if ($album->get_parent_fullname() != "") {
                            $album_artist = [
                                "id" => $album->findAlbumArtist(),
                                "name" => $album->get_parent_fullname(),
                                "prefix" => $album->artist_prefix,
                                "basename" => $album->artist_name
                            ];
                            $string .= "\t<artist id=\"" . $album_artist['id'] . "\">\t<name><![CDATA[" . $album_artist['name'] . "]]></name>\n\t<prefix><![CDATA[" . $album_artist['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $album_artist['basename'] . "]]></basename>\n</artist>\n";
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
                        $string .= "<$object_type id=\"" . $object_id . "\">\n\t<title><![CDATA[" . $song->get_fullname() . "]]></title>\n\t<name><![CDATA[" . $song->get_fullname() . "]]></name>\n"
                            . "\t<artist id=\"" . $song->artist . "\"><name><![CDATA[" . $song_artist['name'] . "]]></name><prefix><![CDATA[" . $song_artist['prefix'] . "]]></prefix><basename><![CDATA[" . $song_artist['basename'] . "]]></basename></artist>\n"
                            . "\t<album id=\"" . $song->album . "\"><name><![CDATA[" . $song_album['name'] . "]]></name>\n\t<prefix><![CDATA[" . $song_album['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $song_album['basename'] . "]]></basename>\n</album>\n";
                        if ($song->get_album_artist_fullname() != "") {
                            $album_artist = ($song->artist !== $song->albumartist)
                                ? Artist::get_name_array_by_id($song->albumartist)
                                : $song_artist;
                            $string .= "\t<albumartist id=\"" . $song->albumartist . "\"><name><![CDATA[" . $album_artist['name'] . "]]></name>\n\t<prefix><![CDATA[" . $album_artist['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $album_artist['basename'] . "]]></basename>\n</albumartist>\n";
                        }
                        $string .= "\t<disk><![CDATA[" . $song->disk . "]]></disk>\n\t<track>" . $song->track . "</track>\n</$object_type>\n";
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

                        $string .= "<$object_type id=\"" . $object_id . "\">\n\t<name><![CDATA[" . $playlist_name . "]]></name>\n\t<items>" . (int) $playitem_total . "</items>\n\t<owner><![CDATA[" . $playlist_user . "]]></owner>\n\t<type><![CDATA[" . $playlist->type . "]]></type>\n</$object_type>\n";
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
                            $string .= "<podcast id=\"$object_id\">\n\t<name><![CDATA[" . $podcast->get_fullname() . "]]></name>\n\t<description><![CDATA[" . $podcast->get_description() . "]]></description>\n\t<language><![CDATA[" . scrub_out($podcast->getLanguage()) . "]]></language>\n\t<copyright><![CDATA[" . scrub_out($podcast->getCopyright()) . "]]></copyright>\n\t<feed_url><![CDATA[" . $podcast->getFeedUrl() . "]]></feed_url>\n\t<generator><![CDATA[" . scrub_out($podcast->getGenerator()) . "]]></generator>\n\t<website><![CDATA[" . scrub_out($podcast->getWebsite()) . "]]></website>\n\t<build_date><![CDATA[" . $podcast->getLastBuildDate()->format(DATE_ATOM) . "]]></build_date>\n\t<sync_date><![CDATA[" . $podcast->getLastSyncDate()->format(DATE_ATOM) . "]]></sync_date>\n\t<public_url><![CDATA[" . $podcast->get_link() . "]]></public_url>\n\t</podcast>\n";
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
                    $string .= $this->live_streams($objects, $user, false);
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
    public function shares(array $objects, User $user, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        Share::build_cache($objects);
        foreach ($objects as $share_id) {
            $share = new Share((int) $share_id);
            if ($share->isNew() || !$share->isAccessible($user)) {
                continue;
            }

            $string .= "<share id=\"$share_id\">\n\t<name><![CDATA[" . $share->getObjectName() . "]]></name>\n\t<owner><![CDATA[" . $share->getUserName() . "]]></owner>\n\t<allow_stream>" . (int) $share->allow_stream . "</allow_stream>\n\t<allow_download>" . (int) $share->allow_download . "</allow_download>\n\t<creation_date>" . $share->creation_date . "</creation_date>\n\t<lastvisit_date>" . $share->lastvisit_date . "</lastvisit_date>\n\t<object_type><![CDATA[" . $share->object_type . "]]></object_type>\n\t<object_id>" . $share->object_id . "</object_id>\n\t<expire_days>" . $share->expire_days . "</expire_days>\n\t<max_counter>" . $share->max_counter . "</max_counter>\n\t<counter>" . $share->counter . "</counter>\n\t<secret><![CDATA[" . $share->secret . "]]></secret>\n\t<public_url><![CDATA[" . $share->public_url . "]]></public_url>\n\t<description><![CDATA[" . $share->description . "]]></description>\n</share>\n";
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
        $string = "<total_count>" . count($shouts) . "</total_count>\n<md5>" . md5(serialize(array_map(static fn($shout): int => $shout->getId(), $shouts))) . "</md5>\n";

        foreach ($shouts as $shout) {
            $user = $shout->getUser();
            $string .= "\t<shout id=\"" . $shout->getId() . "\">\n\t\t<date>" . $shout->getDate()->getTimestamp() . "</date>\n\t\t<text><![CDATA[" . $shout->getText() . "]]></text>\n\t\t<object_type><![CDATA[" . $shout->getObjectType()->value . "]]></object_type>\n\t\t<object_id><![CDATA[" . $shout->getObjectId() . "]]></object_id>\n";
            if ($user !== null) {
                $string .= "\t\t<user id=\"" . $user->getId() . "\">\n\t\t\t<username><![CDATA[" . $user->getUsername() . "]]></username>\n\t\t</user>\n";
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
            'bpm',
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

            foreach ($valid_tags as $tag) {
                $value = $results[$tag] ?? null;
                if (is_array($value)) {
                    foreach ($value as $item) {
                        $string .= "\t<" . $tag . "><![CDATA[" . $item . "]]></" . $tag . ">\n";
                    }
                } else {
                    $string .= "\t<" . $tag . "><![CDATA[" . $value . "]]></" . $tag . ">\n";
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
    public function songs(array $objects, User $user, string $auth, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        // a page continues the numbering of the pages before it
        $playlist_track = ($full_xml && $this->limit !== null && ($this->count > $this->limit || $this->offset > 0)) ? $this->offset : 0;
        $objects        = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

        Song::build_cache($objects);
        Rating::build_cache('song', $objects);
        Userflag::build_cache('song', $objects);
        Art::build_cache($objects, 'song');
        Stream::set_session($auth);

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
            $mood_string   = self::_mood_string($song->get_moods());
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

            $string .= "<song id=\"" . $song->id . "\">\n\t<name><![CDATA[" . $song->get_fullname() . "]]></name>\n\t<title><![CDATA[" . $song->get_fullname() . "]]></title>\n";
            foreach ($song_artists as $this_artist) {
                $string .= "\t<artist id=\"" . $this_artist['id'] . "\"><name><![CDATA[" . $this_artist['name'] . "]]></name>\n\t<prefix><![CDATA[" . $this_artist['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $this_artist['basename'] . "]]></basename>\n</artist>\n";
            }
            $string .= "\t<album id=\"" . $song->album . "\"><name><![CDATA[" . $song_album['name'] . "]]></name>\n\t<prefix><![CDATA[" . $song_album['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $song_album['basename'] . "]]></basename>\n</album>\n";
            if ($song->get_album_artist_fullname() != "") {
                $album_artist = ($song->artist !== $song->albumartist)
                    ? Artist::get_name_array_by_id($song->albumartist)
                    : $song_artist;
                $string .= "\t<albumartist id=\"" . $song->albumartist . "\"><name><![CDATA[" . $album_artist['name'] . "]]></name>\n\t<prefix><![CDATA[" . $album_artist['prefix'] . "]]></prefix>\n\t<basename><![CDATA[" . $album_artist['basename'] . "]]></basename>\n</albumartist>\n";
            }
            $string .= "\t<disk><![CDATA[" . $song->disk . "]]></disk>\n\t<disksubtitle><![CDATA[" . $song->disksubtitle . "]]></disksubtitle>\n\t<bpm>" . $song->bpm . "</bpm>\n\t<track>" . $song->track . "</track>\n" . $tag_string . $mood_string . "\t<filename><![CDATA[" . $song->file . "]]></filename>\n\t<playlisttrack>" . $playlist_track . "</playlisttrack>\n\t<time>" . $song->time . "</time>\n\t<year>" . $song->year . "</year>\n\t<format>" . $songType . "</format>\n\t<stream_format>" . $song->type . "</stream_format>\n\t<bitrate>" . $songBitrate . "</bitrate>\n\t<stream_bitrate>" . $song->bitrate . "</stream_bitrate>\n\t<rate>" . $song->rate . "</rate>\n\t<mode><![CDATA[" . $song->mode . "]]></mode>\n\t<mime><![CDATA[" . $songMime . "]]></mime>\n\t<stream_mime><![CDATA[" . $song->mime . "]]></stream_mime>\n\t<url><![CDATA[" . $play_url . "]]></url>\n\t<size>" . $song->size . "</size>\n\t<mbid><![CDATA[" . $song->mbid . "]]></mbid>\n\t<art><![CDATA[" . $art_url . "]]></art>\n\t<has_art>" . ($song->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<playcount>" . $song->total_count . "</playcount>\n\t<last_played><![CDATA[" . (($song->last_played) ? date(DATE_ATOM, $song->last_played) : '') . "]]></last_played>\n\t<catalog>" . $song->getCatalogId() . "</catalog>\n\t<composer><![CDATA[" . $song->composer . "]]></composer>\n\t<channels>" . $song->channels . "</channels>\n\t<comment><![CDATA[" . $song->comment . "]]></comment>\n\t<license><![CDATA[" . $licenseLink . "]]></license>\n\t<publisher><![CDATA[" . $song->label . "]]></publisher>\n\t<language>" . $song->language . "</language>\n\t<lyrics><![CDATA[" . (($song->lyrics) ? html_entity_decode($song->lyrics) : null) . "]]></lyrics>\n\t<replaygain_album_gain>" . $song->replaygain_album_gain . "</replaygain_album_gain>\n\t<replaygain_album_peak>" . $song->replaygain_album_peak . "</replaygain_album_peak>\n\t<replaygain_track_gain>" . $song->replaygain_track_gain . "</replaygain_track_gain>\n\t<replaygain_track_peak>" . $song->replaygain_track_peak . "</replaygain_track_peak>\n\t<r128_album_gain>" . $song->r128_album_gain . "</r128_album_gain>\n\t<r128_track_gain>" . $song->r128_track_gain . "</r128_track_gain>\n";

            /** @var Metadata $metadata */
            foreach ($song->getMetadata() as $metadata) {
                $field = $metadata->getField();

                if ($field !== null) {
                    $meta_name = Api::xml_element_name($field->getName());
                    $string .= "\t<" . $meta_name . "><![CDATA[" . $metadata->getData() . "]]></" . $meta_name . ">\n";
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
     * sonic_matches
     *
     * Songs that sound like a query song, each carrying its similarity score.
     *
     * The score shares the OpenSubsonic `sonicMatch` scale so a client sees the same number from either API: 1.0 is
     * the same recording, 0.0 the most different, and -1 when the analysis backend gives no comparable score.
     *
     * @param list<array{'id': int, 'similarity': float}> $matches
     */
    public function sonic_matches(array $matches, User $user, string $auth): string
    {
        $similarity = [];
        foreach ($matches as $match) {
            $similarity[(int) $match['id']] = (float) $match['similarity'];
        }

        // songs() skips its own windowing when asked for a fragment, so the window is applied to the id list here
        // instead; without it the xml form would ignore an offset the json form honors.
        $this->count = $this->count ?: count($similarity);
        $windowed    = Api::filter_objects(array_keys($similarity), $this->count, $this->offset, $this->limit);

        // Each match wraps the shared song builder rather than patching its output, so the song body stays whatever
        // `songs()` says it is and only the score is added around it.
        $string = '';
        foreach ($windowed as $song_id) {
            $score = $similarity[$song_id] ?? -1;
            $string .= "<sonic_match similarity=\"" . $score . "\">\n";
            $string .= $this->songs([$song_id], $user, $auth, false);
            $string .= "</sonic_match>\n";
        }

        return Api::output_xml($string);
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
        $string = "<total_count>" . count($activities) . "</total_count>\n<md5>" . md5(serialize($activities)) . "</md5>\n";
        foreach ($activities as $activity_id) {
            $activity = new Useractivity($activity_id);
            $user     = new User($activity->user);
            $string .= "\t<activity id=\"" . $activity_id . "\">\n\t\t<date>" . $activity->activity_date . "</date>\n\t\t<object_type><![CDATA[" . $activity->object_type . "]]></object_type>\n\t\t<object_id>" . $activity->object_id . "</object_id>\n\t\t<action><![CDATA[" . $activity->action . "]]></action>\n";
            if ($user->isNew() === false) {
                $string .= "\t\t<user id=\"" . $user->id . "\">\n\t\t\t<username><![CDATA[" . $user->username . "]]></username>\n\t\t</user>\n";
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
        $string  = "<user id=\"" . $user->id . "\">\n\t<username><![CDATA[" . $user->username . "]]></username>\n";
        if ($fullinfo) {
            $string .= "\t<auth><![CDATA[" . $user->apikey . "]]></auth>\n\t<email><![CDATA[" . $user->email . "]]></email>\n\t<access>" . $user->access . "</access>\n\t<streamtoken>" . $user->streamtoken . "</streamtoken>\n\t<fullname_public>" . (int) $user->fullname_public . "</fullname_public>\n\t<validation><![CDATA[" . $user->validation . "]]></validation>\n\t<disabled>" . (int) $user->disabled . "</disabled>\n";
        }
        $string .= "\t<create_date>" . (int) $user->create_date . "</create_date>\n\t<last_seen>" . $user->last_seen . "</last_seen>\n\t<link><![CDATA[" . $user->get_link() . "]]></link>\n\t<website><![CDATA[" . $user->website . "]]></website>\n\t<state><![CDATA[" . $user->state . "]]></state>\n\t<city><![CDATA[" . $user->city . "]]></city>\n\t<art><![CDATA[" . $art_url . "]]></art>\n\t<has_art>" . (int) $user->has_art() . "</has_art>\n";
        if ($user->fullname_public || $fullinfo) {
            $string .= "\t<fullname><![CDATA[" . $user->fullname . "]]></fullname>\n";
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
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit);

        User::build_cache($objects);
        $string = "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n";
        foreach ($objects as $user_id) {
            $user = new User((int) $user_id);
            if ($user->isNew() === false) {
                $string .= "<user id=\"" . $user->id . "\">\n\t<username><![CDATA[" . $user->username . "]]></username>\n</user>\n";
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
    public function videos(array $objects, User $user, string $auth, bool $full_xml = true, bool $list = true): string
    {
        $this->count = $this->count ?: count($objects);
        $md5         = md5(serialize($objects));
        $objects     = Api::filter_objects($objects, $this->count, $this->offset, $this->limit, $full_xml);

        $string = ($full_xml && $list) ? "<total_count>" . $this->count . "</total_count>\n<md5>" . $md5 . "</md5>\n" : '';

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

            $string .= "<video id=\"" . $video->id . "\">\n\t<title><![CDATA[" . $video->title . "]]></title>\n\t<mime><![CDATA[" . $video->mime . "]]></mime>\n\t<resolution><![CDATA[" . $video->get_f_resolution() . "]]></resolution>\n\t<size>" . $video->size . "</size>\n" . self::_genre_string($video->get_tags()) . "\t<time><![CDATA[" . $video->time . "]]></time>\n\t<url><![CDATA[" . $video->play_url('', 'api', false, $user->getId(), $user->streamtoken) . "]]></url>\n\t<art><![CDATA[" . $art_url . "]]></art>\n\t<has_art>" . ($video->has_art() ? 1 : 0) . "</has_art>\n\t<flag>" . (!$flag->get_flag($user->getId()) ? 0 : 1) . "</flag>\n\t<rating>" . $user_rating . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<playcount>" . $video->total_count . "</playcount>\n\t<last_played><![CDATA[" . (($video->last_played) ? date(DATE_ATOM, $video->last_played) : '') . "]]></last_played>\n\t<catalog>" . $video->getCatalogId() . "</catalog>\n\t<addition_time>" . (int) $video->addition_time . "</addition_time>\n\t<update_time>" . (int) $video->update_time . "</update_time>\n\t<release_date>" . (int) $video->release_date . "</release_date>\n\t<skipcount>" . $video->total_skip . "</skipcount>\n</video>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * Render one type group through that type's own builder. Null when the type has no builder.
     *
     * @param list<int> $ids
     */
    private function collection_group(string $objectType, array $ids, User $user, string $auth): ?string
    {
        // `false` asks each builder for the fragment rather than a whole document, so rows nest in the group.
        return match ($objectType) {
            'album' => $this->albums($ids, [], $user, $auth, false),
            'album_disk' => $this->album_disks($ids, [], $user, $auth, false),
            'artist' => $this->artists($ids, [], $user, $auth, false),
            'folder' => $this->folder_list($ids, $user, $auth, false),
            'genre' => $this->genres($ids, $user),
            'label' => $this->labels($ids, $user),
            'live_stream' => $this->live_streams($ids, $user, false),
            'playlist' => $this->playlists($ids, $user, $auth, false, false),
            'podcast' => $this->podcasts($ids, $user, $auth),
            'podcast_episode' => $this->podcast_episodes($ids, $user, $auth, false),
            'song' => $this->songs($ids, $user, $auth, false),
            'video' => $this->videos($ids, $user, $auth, false),
            default => null,
        };
    }

    /**
     * One member rendered through its own type's builder, or an empty string when that builder skipped it.
     *
     * @param array{object_id: int, object_type: string, sort_order: int} $item
     */
    private function playlist_folder_member(array $item, User $user, string $auth): string
    {
        $limit        = $this->limit;
        $count        = $this->count;
        $offset       = $this->offset;
        $this->limit  = null;
        $this->count  = 0;
        $this->offset = 0;

        // A smartlist is stored as `search` but its builder wants the prefixed id the rest of the API uses
        $rendered = match ($item['object_type']) {
            'collection' => $this->collections([$item['object_id']], $user, $auth, false),
            'search' => $this->playlists(['smart_' . $item['object_id']], $user, $auth, false, false),
            default => $this->playlists([$item['object_id']], $user, $auth, false, false),
        };

        $this->limit  = $limit;
        $this->count  = $count;
        $this->offset = $offset;

        return $rendered;
    }

    /**
     * Item counts for $user's own tree, plus each shared folder's owner, since a merged root mixes both
     *
     * @param list<?PlaylistFolder> $folders
     * @return array<int, int>
     */
    private function playlistFolderItemCounts(array $folders, User $user): array
    {
        $counts        = $this->playlistFolderRepository->getItemCounts($user->getId());
        $foreignOwners = [];
        foreach ($folders as $folder) {
            if ($folder !== null && $folder->getUserId() !== $user->getId()) {
                $foreignOwners[$folder->getUserId()] = true;
            }
        }

        foreach (array_keys($foreignOwners) as $ownerId) {
            $counts += $this->playlistFolderRepository->getItemCounts($ownerId);
        }

        return $counts;
    }

    /**
     * @param array<int|string> $objects
     */
    private function warmFolderItemCaches(array $objects): void
    {
        $idsByType = [];
        foreach ($objects as $item) {
            preg_match('/([a-z_]+)-([0-9]+)/', (string) $item, $matches);
            $type = $matches[1] ?? null;
            $id   = (int) ($matches[2] ?? 0);
            if ($type === null || $id <= 0) {
                continue;
            }

            $idsByType[$type][] = $id;
        }

        foreach ($idsByType as $type => $ids) {
            Rating::build_cache($type, $ids);
            Art::build_cache($ids, $type);
        }

        Song::build_cache($idsByType['song'] ?? []);
        Video::build_cache($idsByType['video'] ?? []);
        Podcast_Episode::build_cache($idsByType['podcast_episode'] ?? []);
        Folder::build_cache($idsByType['folder'] ?? []);
    }
}
