<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPLv3)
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
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 */

namespace Ampache\Module\Api;

use Ampache\Module\Playback\Stream;
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Art;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Democratic;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Rating;
use Ampache\Repository\Model\Shoutbox;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Tag;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Useractivity;
use Ampache\Repository\Model\Video;
use Ampache\Repository\SongRepositoryInterface;
use Traversable;

/**
 * Xml3_Data Class
 *
 * This class takes care of all of the xml document stuff in Ampache these
 * are all static calls
 *
 */
class Xml3_Data
{
    private static ?int $count  = null;
    private static ?int $limit  = 5000;
    private static int $offset  = 0;

    /**
     * constructor
     *
     * We don't use this, as its really a static class
     */
    private function __construct()
    {
    }

    /**
     * albums
     *
     * This echos out a standard albums XML document, it pays attention to the limit
     *
     * @param array<int|string> $objects
     * @param string[] $include Array of other items to include
     * @param bool $full_xml whether to return a full XML document or just the node
     */
    public static function albums(array $objects, array $include, User $user, string $auth, bool $full_xml = true): string
    {
        self::$count = self::$count ?: count($objects);
        $objects     = Api::filter_objects($objects, self::$count, self::$offset, self::$limit, $full_xml);

        $string = "<total_count>" . self::$count . "</total_count>\n";

        Rating::build_cache('album', $objects);

        foreach ($objects as $album_id) {
            $album = new Album((int) $album_id);
            if ($album->isNew()) {
                continue;
            }

            $rating      = new Rating($album->id, 'album');
            $user_rating = $rating->get_user_rating($user->getId());

            // Build the Art URL, include session
            $art_url = Art::url($album->id, 'album', $auth);

            $string .= "<album id=\"" . $album->id . "\">\n\t<name>" . XmlCdata::wrap($album->name) . "</name>\n";

            if ($album->get_parent_fullname() != "") {
                $string .= "\t<artist id=\"$album->album_artist\">" . XmlCdata::wrap($album->get_parent_fullname()) . "</artist>\n";
            }

            // Handle includes
            if (in_array("songs", $include)) {
                $songs = self::songs(self::getSongRepository()->getByAlbum($album->id), $user, $auth, [], false);
            } else {
                $songs = $album->song_count;
            }

            $string .= "\t<year>" . $album->year . "</year>\n\t<tracks>" . $songs . "</tracks>\n\t<disk>" . $album->disk_count . "</disk>\n" . self::_tags_string($album->get_tags()) . "\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<preciserating>" . ($user_rating ?? 0) . "</preciserating>\n\t<rating>" . ($user_rating ?? 0) . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<mbid>" . $album->mbid . "</mbid>\n</album>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * artists
     *
     * This takes an array of artists and then returns a pretty xml document with the information
     * we want
     *
     * @param array<int|string> $objects
     * @param string[] $include Array of other items to include
     * @param bool $full_xml whether to return a full XML document or just the node
     */
    public static function artists(array $objects, array $include, User $user, string $auth, bool $full_xml = true): string
    {
        if (null == $include) {
            $include = [];
        }

        self::$count = self::$count ?: count($objects);
        $objects     = Api::filter_objects($objects, self::$count, self::$offset, self::$limit, $full_xml);

        $string = "<total_count>" . self::$count . "</total_count>\n";

        Rating::build_cache('artist', $objects);

        foreach ($objects as $artist_id) {
            $artist = new Artist((int) $artist_id);
            if ($artist->isNew()) {
                continue;
            }

            $rating      = new Rating($artist->id, 'artist');
            $user_rating = $rating->get_user_rating($user->getId());
            $tag_string  = self::_tags_string($artist->get_tags());

            // Build the Art URL, include session
            $art_url = Art::url($artist->id, 'artist', $auth);

            // Handle includes
            if (in_array("albums", $include)) {
                $albums = self::albums(self::getAlbumRepository()->getAlbumByArtist($artist->id), $include, $user, $auth, false);
            } else {
                $albums = $artist->album_count;
            }
            if (in_array("songs", $include)) {
                $songs = self::songs(self::getSongRepository()->getByArtist($artist->id), $user, $auth, [], false);
            } else {
                $songs = $artist->song_count;
            }

            $string .= "<artist id=\"" . $artist->id . "\">\n\t<name>" . XmlCdata::wrap($artist->get_fullname()) . "</name>\n" . $tag_string . "\t<albums>" . $albums . "</albums>\n\t<songs>" . $songs . "</songs>\n\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<preciserating>" . ($user_rating ?? 0) . "</preciserating>\n\t<rating>" . ($user_rating ?? 0) . "</rating>\n\t<averagerating>" . ($rating->get_average_rating() ?? 0) . "</averagerating>\n\t<mbid>" . $artist->mbid . "</mbid>\n\t<summary>" . XmlCdata::wrap($artist->summary) . "</summary>\n\t<yearformed>" . $artist->yearformed . "</yearformed>\n\t<placeformed>" . XmlCdata::wrap($artist->placeformed) . "</placeformed>\n</artist>\n";
        }

        return Api::output_xml($string, $full_xml);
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
    public static function democratic(array $object_ids, User $user, string $auth): string
    {
        $democratic = Democratic::get_current_playlist($user);
        $string     = '';

        foreach ($object_ids as $data) {
            $className = ObjectTypeToClassNameMapper::map($data['object_type']->value);
            /** @var Song $song */
            $song = new $className($data['object_id']);
            if ($song->isNew()) {
                continue;
            }
            $song->fill_ext_info();

            //FIXME: This is duplicate code and so wrong, functions need to be improved
            $tag         = new Tag((int) ($song->get_tags()[0]['id'] ?? 0));
            $tag_string  = self::_tags_string($song->get_tags());
            $rating      = new Rating($song->id, 'song');
            $user_rating = $rating->get_user_rating($user->getId());
            $art_url     = Art::url($song->album, 'album', $auth);
            $songMime    = $song->mime;
            $play_url    = $song->play_url('', 'api', false, $user->id, $user->streamtoken);

            $string .= "<song id=\"" . $song->id . "\">\n\t<title>" . XmlCdata::wrap($song->title) . "</title>\n\t<name>" . XmlCdata::wrap($song->title) . "</name>\n"
                . "\t<artist id=\"" . $song->artist . "\">" . XmlCdata::wrap($song->get_parent_fullname()) . "</artist>\n"
                . "\t<album id=\"" . $song->album . "\">" . XmlCdata::wrap($song->get_album_fullname()) . "</album>\n"
                . "\t<genre id=\"" . ($tag->id ?: '') . "\">" . XmlCdata::wrap(($tag->name ?: '')) . "</genre>\n" . $tag_string . "\t<track>" . $song->track . "</track>\n\t<time>" . $song->time . "</time>\n\t<mime>" . $songMime . "</mime>\n\t<url>" . XmlCdata::wrap($play_url) . "</url>\n\t<size>" . $song->size . "</size>\n\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<preciserating>" . ($user_rating ?? 0) . "</preciserating>\n\t<rating>" . ($user_rating ?? 0) . "</rating>\n\t<averagerating>" . $rating->get_average_rating() . "</averagerating>\n\t<vote>" . $democratic->get_vote($data['track_id']) . "</vote>\n</song>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * error
     *
     * This generates a standard XML Error message
     */
    public static function error(int $code, string $string): string
    {
        $string = "\t<error code=\"$code\">" . XmlCdata::wrap($string) . "</error>";

        return Api::output_xml($string);
    }

    /**
     * playlists
     *
     * This takes an array of playlist ids and then returns a nice pretty XML document
     *
     * @param array<int|string> $objects
     */
    public static function playlists(array $objects): string
    {
        self::$count = self::$count ?: count($objects);
        $objects     = Api::filter_objects($objects, self::$count, self::$offset, self::$limit);

        $string = "<total_count>" . self::$count . "</total_count>\n";

        // Foreach the playlist ids
        foreach ($objects as $playlist_id) {
            $playlist = new Playlist((int) $playlist_id);
            if ($playlist->isNew()) {
                continue;
            }

            $item_total = $playlist->get_media_count('song');

            // Build this element
            $string .= "<playlist id=\"" . $playlist->id . "\">\n\t<name>" . XmlCdata::wrap($playlist->name) . "</name>\n\t<owner>" . XmlCdata::wrap($playlist->username) . "</owner>\n\t<items>" . $item_total . "</items>\n\t<type>" . $playlist->type . "</type>\n</playlist>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * set_limit
     *
     * This sets the limit for any ampache transactions
     */
    public static function set_limit(int|string $limit): bool
    {
        if (!$limit) {
            return false;
        }

        self::$limit = (strtolower((string) $limit) == "none") ? null : (int) $limit;

        return true;
    }

    /**
     * set_offset
     *
     * This takes an int and changes the offset
     *
     */
    public static function set_offset(int|string $offset): void
    {
        self::$offset = (int) $offset;
    }

    /**
     * shouts
     *
     * This handles creating an xml document for a shout list
     *
     * @param Traversable<Shoutbox> $objects Shout identifier list
     */
    public static function shouts(Traversable $objects): string
    {
        $string = "<shouts>\n";

        /** @var Shoutbox $shout */
        foreach ($objects as $shout) {
            $user = $shout->getUser();
            $string .= "\t<shout id=\"" . $shout->getId() . "\">\n\t\t<date>" . $shout->getDate()->getTimestamp() . "</date>\n\t\t<text>" . XmlCdata::wrap($shout->getText()) . "</text>\n";
            if ($user !== null) {
                $string .= "\t\t<username>" . XmlCdata::wrap($user->getUsername()) . "</username>";
            }
            $string .= "\t</shout>n";
        }
        $string .= "</shouts>\n";

        return Api::output_xml($string);
    }

    /**
     * single_string
     *
     * This takes two values, first the key second the string
     */
    public static function single_string(string $key, string $string = ''): string
    {
        $final = Api::header();
        if (!empty($string)) {
            $final .= "\t<$key>" . XmlCdata::wrap($string) . "</$key>";
        } else {
            $final .= "\t<$key />";
        }
        $final .= Api::footer();

        return $final;
    }

    /**
     * songs
     *
     * This returns an xml document from an array of song ids
     * @param int[]|string[] $objects
     * @param null|array<int, array{
     *     object_type: LibraryItemEnum,
     *     object_id: int,
     *     track_id: int,
     *     track: int
     * }> $playlist_data
     */
    public static function songs(array $objects, User $user, string $auth, ?array $playlist_data = [], bool $full_xml = true): string
    {
        self::$count = self::$count ?: count($objects);
        $objects     = Api::filter_objects($objects, self::$count, self::$offset, self::$limit, $full_xml);

        $string = "<total_count>" . self::$count . "</total_count>\n";

        Song::build_cache($objects);
        Stream::set_session($auth);

        // Foreach the ids!
        foreach ($objects as $song_id) {
            $song = new Song((int) $song_id);

            // If the song id is invalid/null
            if ($song->isNew() || !ApiVisibility::isSongVisible($song, $user)) {
                continue;
            }

            $song->fill_ext_info();
            $playlist_track_string = self::_playlist_song_tracks_string($song, $playlist_data);
            $tag_string            = self::_tags_string(Tag::get_top_tags('song', $song->id));
            $rating                = new Rating($song->id, 'song');
            $user_rating           = $rating->get_user_rating($user->getId());
            $art_url               = Art::url($song->album, 'album', $auth);
            $songMime              = $song->mime;
            $songBitrate           = $song->bitrate;
            $play_url              = $song->play_url('', 'api', false, $user->id, $user->streamtoken);

            $string .= "<song id=\"" . $song->id . "\">\n\t<title>" . XmlCdata::wrap($song->title) . "</title>\n\t<name>" . XmlCdata::wrap($song->title) . "</name>\n"
                . "\t<artist id=\"" . $song->artist . "\">" . XmlCdata::wrap($song->get_parent_fullname()) . "</artist>\n"
                . "\t<album id=\"" . $song->album . "\">" . XmlCdata::wrap($song->get_album_fullname()) . "</album>\n";
            if ($song->albumartist) {
                $string .= "\t<albumartist id=\"" . $song->albumartist . "\">" . XmlCdata::wrap($song->get_album_artist_fullname()) . "</albumartist>\n";
            }
            $string .= $tag_string . "\t<filename>" . XmlCdata::wrap($song->file) . "</filename>\n\t<track>" . $song->track . "</track>\n" . $playlist_track_string . "\t<time>" . $song->time . "</time>\n\t<year>" . $song->year . "</year>\n\t<bitrate>" . $songBitrate . "</bitrate>\n\t<rate>" . $song->rate . "</rate>\n\t<mode>" . $song->mode . "</mode>\n\t<mime>" . $songMime . "</mime>\n\t<url>" . XmlCdata::wrap($play_url) . "</url>\n\t<size>" . $song->size . "</size>\n\t<mbid>" . $song->mbid . "</mbid>\n\t<album_mbid>" . $song->get_album_mbid() . "</album_mbid>\n\t<artist_mbid>" . $song->get_artist_mbid() . "</artist_mbid>\n\t<albumartist_mbid>" . $song->get_album_mbid() . "</albumartist_mbid>\n\t<art>" . XmlCdata::wrap($art_url) . "</art>\n\t<preciserating>" . ($user_rating ?? 0) . "</preciserating>\n\t<rating>" . ($user_rating ?? 0) . "</rating>\n\t<averagerating>" . ($rating->get_average_rating() ?? 0) . "</averagerating>\n\t<composer>" . XmlCdata::wrap($song->composer) . "</composer>\n\t<channels>" . $song->channels . "</channels>\n\t<comment>" . XmlCdata::wrap($song->comment) . "</comment>\n";

            $string .= "\t<publisher>" . XmlCdata::wrap($song->label) . "</publisher>\n\t<language>" . $song->language . "</language>\n\t<replaygain_album_gain>" . $song->replaygain_album_gain . "</replaygain_album_gain>\n\t<replaygain_album_peak>" . $song->replaygain_album_peak . "</replaygain_album_peak>\n\t<replaygain_track_gain>" . $song->replaygain_track_gain . "</replaygain_track_gain>\n\t<replaygain_track_peak>" . $song->replaygain_track_peak . "</replaygain_track_peak>\n";
            foreach ($song->get_tags() as $tag) {
                $string .= "\t<genre>" . XmlCdata::wrap($tag['name']) . "</genre>\n";
            }

            $string .= "</song>\n";
        }

        return Api::output_xml($string, $full_xml);
    }

    /**
     * tags
     *
     * This returns tags to the user, in a pretty xml document with the information
     *
     * @param array<int|string> $objects
     */
    public static function tags(array $objects): string
    {
        self::$count = self::$count ?: count($objects);
        $objects     = Api::filter_objects($objects, self::$count, self::$offset, self::$limit);

        $string = "<total_count>" . self::$count . "</total_count>\n";

        foreach ($objects as $tag_id) {
            $tag = new Tag((int) $tag_id);
            if ($tag->isNew()) {
                continue;
            }

            $string .= "<tag id=\"$tag_id\">\n\t<name>" . XmlCdata::wrap($tag->name) . "</name>\n\t<albums>" . $tag->album . "</albums>\n\t<artists>" . $tag->artist . "</artists>\n\t<songs>" . $tag->song . "</songs>\n\t<videos>" . $tag->video . "</videos>\n\t<playlists>0</playlists>\n\t<stream>0</stream>\n</tag>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * timeline
     *
     * This handles creating an xml document for an activity list
     *
     * @param int[] $objects    Activity identifier list
     */
    public static function timeline(array $objects): string
    {
        $string = "<timeline>\n";
        foreach ($objects as $aid) {
            $activity = new Useractivity($aid);
            $user     = new User($activity->user);
            $string .= "\t<activity id=\"" . $aid . "\">\n\t\t<date>" . $activity->activity_date . "</date>\n\t\t<object_type>" . XmlCdata::wrap($activity->object_type) . "</object_type>\n\t\t<object_id>" . $activity->object_id . "</object_id>\n\t\t<action>" . XmlCdata::wrap($activity->action) . "</action>\n";
            if ($user->isNew() === false) {
                $string .= "\t\t<username>" . XmlCdata::wrap($user->username) . "</username>\n";
            }
            $string .= "\t</activity>\n";
        }
        $string .= "</timeline>\n";

        return Api::header() . $string . Api::footer();
    }

    /**
     * user
     *
     * This handles creating an xml document for a user
     */
    public static function user(User $user): string
    {
        $string = "<user id=\"" . $user->id . "\">\n\t<username>" . XmlCdata::wrap($user->username) . "</username>\n\t<create_date>" . $user->create_date . "</create_date>\n\t<last_seen>" . $user->last_seen . "</last_seen>\n\t<website>" . XmlCdata::wrap($user->website) . "</website>\n\t<state>" . XmlCdata::wrap($user->state) . "</state>\n\t<city>" . XmlCdata::wrap($user->city) . "</city>\n";
        if ($user->fullname_public) {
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
     * @param array<int|string> $objects    User identifier list
     */
    public static function users(array $objects): string
    {
        $string = "<users>\n";
        foreach ($objects as $user_id) {
            $user = new User((int) $user_id);
            if ($user->isNew() === false) {
                $string .= "\t<username>" . XmlCdata::wrap($user->username) . "</username>\n";
            }
        }
        $string .= "</users>\n";

        return Api::output_xml($string);
    }

    /**
     * videos
     *
     * This builds the xml document for displaying video objects
     *
     * @param array<int|string> $objects
     */
    public static function videos(array $objects): string
    {
        self::$count = self::$count ?: count($objects);
        $objects     = Api::filter_objects($objects, self::$count, self::$offset, self::$limit);

        $string = "<total_count>" . self::$count . "</total_count>\n";

        foreach ($objects as $video_id) {
            $video = new Video((int) $video_id);
            if ($video->isNew()) {
                continue;
            }

            $string .= "<video id=\"" . $video->id . "\">\n\t<title>" . XmlCdata::wrap($video->title) . "</title>\n\t<name>" . XmlCdata::wrap($video->title) . "</name>\n\t<mime>" . XmlCdata::wrap($video->mime) . "</mime>\n\t<resolution>" . $video->get_f_resolution() . "</resolution>\n\t<size>" . $video->size . "</size>\n" . self::_tags_string($video->get_tags()) . "\t<url>" . XmlCdata::wrap($video->play_url('', 'api')) . "</url>\n</video>\n";
        }

        return Api::output_xml($string);
    }

    /**
     * playlist_song_tracks_string
     *
     * This returns the formatted 'playlistTrack' string for an xml document
     * @param null|array<int, array{
     *     object_type: LibraryItemEnum,
     *     object_id: int,
     *     track_id: int,
     *     track: int
     * }> $playlist_data
     */
    private static function _playlist_song_tracks_string(Song $song, ?array $playlist_data = []): string
    {
        if (empty($playlist_data)) {
            return "";
        }
        $playlist_track = "";
        foreach ($playlist_data as $playlist) {
            if ($playlist["object_id"] == $song->id) {
                $playlist_track .= "\t<playlisttrack>" . $playlist["track"] . "</playlisttrack>\n";
            }
        }

        return $playlist_track;
    }

    /**
     * tags_string
     *
     * This returns the formatted 'tags' string for an xml document
     * @param array<int, array{id: int, name: string, is_hidden: int, count: int}> $tags
     */
    private static function _tags_string(array $tags): string
    {
        $string = '';

        if (!empty($tags)) {
            $atags = [];
            foreach ($tags as $tag) {
                if (array_key_exists($tag['id'], $atags)) {
                    $atags[$tag['id']]['count']++;
                } else {
                    $atags[$tag['id']] = [
                        'name' => $tag['name'],
                        'count' => 1
                    ];
                }
            }

            foreach ($atags as $tag_id => $data) {
                $string .= "\t<tag id=\"" . $tag_id . "\" count=\"" . $data['count'] . "\" >" . XmlCdata::wrap($data['name']) . "</tag>\n";
            }
        }

        return $string;
    }

    /**
     * @deprecated
     */
    private static function getAlbumRepository(): AlbumRepositoryInterface
    {
        global $dic;

        return $dic->get(AlbumRepositoryInterface::class);
    }

    /**
     * @deprecated
     */
    private static function getSongRepository(): SongRepositoryInterface
    {
        global $dic;

        return $dic->get(SongRepositoryInterface::class);
    }
}
