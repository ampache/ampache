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
use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Query\Search;
use Ampache\Module\Playback\Localplay\LocalPlay;
use Ampache\Module\Playback\Stream;
use Ampache\Module\Playback\User_Playlist;
use Ampache\Module\Statistics\Rating;
use Ampache\Module\Statistics\Userflag;
use Ampache\Module\System\Preference;
use Ampache\Module\Util\InterfaceImplementationChecker;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\FolderRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Bookmark;
use Ampache\Repository\Model\Folder;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\Live_Stream;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\PrivateMsg;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Tag;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Ampache\Repository\SongRepositoryInterface;
use DateTime;
use DateTimeZone;
use Exception;
use SimpleXMLElement;

/**
 * OpenSubsonic_Xml_Data Class
 *
 * This class takes care of all of the xml document stuff for SubSonic Responses
 * https://opensubsonic.github.io/docs/responses/
 */
class OpenSubsonic_Xml_Data
{
    private AlbumRepositoryInterface $albumRepository;
    private FolderRepositoryInterface $folderRepository;
    private OpenSubsonic_Fields $openSubsonicFields;
    private SongRepositoryInterface $songRepository;

    public function __construct(
        AlbumRepositoryInterface $albumRepository,
        FolderRepositoryInterface $folderRepository,
        OpenSubsonic_Fields $openSubsonicFields,
        SongRepositoryInterface $songRepository,
    ) {
        $this->albumRepository      = $albumRepository;
        $this->folderRepository     = $folderRepository;
        $this->openSubsonicFields   = $openSubsonicFields;
        $this->songRepository       = $songRepository;
    }

    /**
     * addAlbum
     *
     * https://opensubsonic.github.io/docs/responses/child/
     */
    public function addAlbum(SimpleXMLElement $xml, Album $album, bool $songs = false, string $elementName = 'album'): void
    {
        if ($album->isNew()) {
            return;
        }

        $sub_id = OpenSubsonic_Api::getAlbumSubId($album->id);
        $xalbum = $this->_addChildToResultXml($xml, htmlspecialchars($elementName));
        $xalbum->addAttribute('id', $sub_id);
        $album_artist = $album->findAlbumArtist();
        if ($album_artist) {
            $xalbum->addAttribute('parent', OpenSubsonic_Api::getArtistSubId($album_artist));
        }
        $f_name = $album->get_fullname();
        $xalbum->addAttribute('album', $f_name);
        $xalbum->addAttribute('title', $f_name);
        $xalbum->addAttribute('isDir', 'true');
        $xalbum->addAttribute('isVideo', 'false');
        $xalbum->addAttribute('type', 'music');
        if ($album->has_art()) {
            $xalbum->addAttribute('coverArt', $sub_id);
        }
        $xalbum->addAttribute('created', date('c', (int) $album->addition_time));
        $xalbum->addAttribute('duration', (string) $album->time);
        if ($album_artist) {
            $xalbum->addAttribute('artistId', OpenSubsonic_Api::getArtistSubId($album_artist));
        }
        $xalbum->addAttribute('artist', $album->get_parent_fullname());
        // original year (fall back to regular year)
        $original_year = AmpConfig::get('use_original_year');
        $year          = ($original_year && $album->original_year)
            ? $album->original_year
            : $album->year;
        if ($year > 0) {
            $xalbum->addAttribute('year', (string) $year);
        }
        $tags = Tag::get_object_tags('album', $album->id);
        if (!empty($tags)) {
            $xalbum->addAttribute('genre', implode(',', array_column($tags, 'name')));
            foreach ($tags as $tag) {
                $xlastcat = $this->_addChildToResultXml($xalbum, 'genres');
                $xlastcat->addAttribute('name', (string) $tag['name']);
            }
        }

        $rating      = new Rating($album->id, 'album');
        $user_rating = ($rating->get_user_rating() ?? 0);
        if ($user_rating > 0) {
            $xalbum->addAttribute('userRating', (string) ceil($user_rating));
        }
        $avg_rating = $rating->get_average_rating();
        if ($avg_rating > 0) {
            $xalbum->addAttribute('averageRating', (string) $avg_rating);
        }

        $xalbum->addAttribute('playCount', (string) $album->total_count);

        $played = $this->openSubsonicFields->lastPlayed($album->last_played);
        if ($played !== null) {
            $xalbum->addAttribute('played', $played);
        }

        $this->_setIfStarred($xalbum, 'album', $album->id);

        if ($songs) {
            $media_ids = $this->albumRepository->getSongs($album->id);
            foreach ($media_ids as $song_id) {
                $song = new Song($song_id);
                if ($song->isNew() || !$song->enabled) {
                    continue;
                }
                $this->addSong($xalbum, $song);
            }
        }
    }

    /**
     * addAlbumID3
     *
     * An album from ID3 tags.
     * `parent`, `album`, `title` and `isDir` belong to `Child` only, so they are not emitted here.
     * https://opensubsonic.github.io/docs/responses/albumid3/
     */
    public function addAlbumID3(SimpleXMLElement $xml, Album $album, bool $songs = false, string $elementName = 'album'): SimpleXMLElement
    {
        if ($album->isNew()) {
            return $xml;
        }

        $sub_id = OpenSubsonic_Api::getAlbumSubId($album->id);
        $xalbum = $this->_addChildToResultXml($xml, htmlspecialchars($elementName));
        $xalbum->addAttribute('id', $sub_id);
        $album_artist = $album->findAlbumArtist();
        $f_name       = $album->get_fullname();
        $xalbum->addAttribute('name', $f_name);
        $xalbum->addAttribute('version', (string) $album->version);
        if ($album->has_art()) {
            $xalbum->addAttribute('coverArt', $sub_id);
        }
        $xalbum->addAttribute('songCount', (string) $album->song_count);
        $xalbum->addAttribute('created', date('c', (int) $album->addition_time));
        $xalbum->addAttribute('duration', (string) $album->time);
        if ($album_artist) {
            $xalbum->addAttribute('artistId', OpenSubsonic_Api::getArtistSubId($album_artist));
        }
        $xalbum->addAttribute('artist', $album->get_parent_fullname());
        // original year (fall back to regular year)
        $original_year = AmpConfig::get('use_original_year');
        $year          = ($original_year && $album->original_year)
            ? $album->original_year
            : $album->year;
        if ($year > 0) {
            $xalbum->addAttribute('year', (string) $year);
        }
        $tags = Tag::get_object_tags('album', $album->id);
        if (!empty($tags)) {
            $xalbum->addAttribute('genre', implode(',', array_column($tags, 'name')));
            foreach ($tags as $tag) {
                $xlastcat = $this->_addChildToResultXml($xalbum, 'genres');
                $xlastcat->addAttribute('name', (string) $tag['name']);
            }
        }

        $rating      = new Rating($album->id, 'album');
        $user_rating = ($rating->get_user_rating() ?? 0);
        if ($user_rating > 0) {
            $xalbum->addAttribute('userRating', (string) ceil($user_rating));
        }
        // `averageRating` is not part of the `AlbumID3` response, unlike `Child`.

        $xalbum->addAttribute('playCount', (string) $album->total_count);

        $played = $this->openSubsonicFields->lastPlayed($album->last_played);
        if ($played !== null) {
            $xalbum->addAttribute('played', $played);
        }

        $this->_setIfStarred($xalbum, 'album', $album->id);

        // These mirror OpenSubsonic_Json_Data::_getAlbumID3() through OpenSubsonic_Fields, so the formats cannot drift.
        $artist_names = [];
        foreach ($album->get_artists() as $artist_id) {
            $array          = Artist::get_name_array_by_id($artist_id);
            $artist_names[] = (string) $array['name'];
            $xartist        = $this->_addChildToResultXml($xalbum, 'artists');
            $xartist->addAttribute('id', OpenSubsonic_Api::getArtistSubId($artist_id));
            $xartist->addAttribute('name', (string) $array['name']);
        }

        if ($artist_names !== []) {
            $xalbum->addAttribute('displayArtist', implode(', ', $artist_names));
        }

        $xalbum->addAttribute('musicBrainzId', (string) $album->mbid);

        $sort_name = $this->openSubsonicFields->sortName($album->name, $f_name);
        if ($sort_name !== null) {
            $xalbum->addAttribute('sortName', $sort_name);
        }

        foreach (['releaseDate' => $album->year, 'originalReleaseDate' => $album->original_year] as $key => $value) {
            $date = $this->openSubsonicFields->itemDate($value);
            if ($date !== []) {
                $xdate = $this->_addChildToResultXml($xalbum, $key);
                $xdate->addAttribute('year', (string) $date['year']);
            }
        }

        foreach ($this->openSubsonicFields->albumReleaseTypes($album) as $release_type) {
            $this->_addChildToResultXml($xalbum, 'releaseTypes', $release_type);
        }

        foreach ($this->openSubsonicFields->albumMoods($album) as $mood) {
            $this->_addChildToResultXml($xalbum, 'moods', $mood);
        }

        foreach ($this->openSubsonicFields->albumDiscTitles($album) as $disc_title) {
            $xdisc = $this->_addChildToResultXml($xalbum, 'discTitles');
            $xdisc->addAttribute('disc', (string) $disc_title['disc']);
            $xdisc->addAttribute('title', $disc_title['title']);
        }

        foreach ($this->openSubsonicFields->albumRecordLabels($album) as $record_label) {
            $xlabel = $this->_addChildToResultXml($xalbum, 'recordLabels');
            $xlabel->addAttribute('name', $record_label['name']);
        }

        if ($songs) {
            $media_ids = $this->albumRepository->getSongs($album->id);
            foreach ($media_ids as $song_id) {
                $song = new Song($song_id);
                if ($song->isNew() || !$song->enabled) {
                    continue;
                }
                $this->addSong($xalbum, $song);
            }
        }

        return $xml;
    }

    /**
     * addAlbumInfo
     *
     * https://opensubsonic.github.io/docs/responses/albuminfo/
     * @param array{
     *     id: int,
     *     summary: ?string,
     *     lastfm_url: ?string,
     *     largephoto: ?string,
     *     smallphoto: ?string,
     *     mediumphoto: ?string,
     *     megaphoto: ?string
     * } $info
     */
    public function addAlbumInfo(SimpleXMLElement $xml, array $info, Album $album): SimpleXMLElement
    {
        $xartist = $this->_addChildToResultXml($xml, htmlspecialchars('albumInfo'));
        $xartist->addChild('notes', htmlspecialchars(trim((string) $info['summary'])));
        $xartist->addChild('musicBrainzId', (string) $album->mbid);
        // Only present once last.fm has answered for this album; the field is optional so an unknown one is omitted
        if (!empty($info['lastfm_url'])) {
            $xartist->addChild('lastFmUrl', htmlspecialchars((string) $info['lastfm_url']));
        }

        $xartist->addChild('smallImageUrl', htmlspecialchars(html_entity_decode((string) $info['smallphoto'])));
        $xartist->addChild('mediumImageUrl', htmlspecialchars(html_entity_decode((string) $info['mediumphoto'])));
        $xartist->addChild('largeImageUrl', htmlspecialchars(html_entity_decode((string) $info['largephoto'])));

        return $xml;
    }

    /**
     * addAlbumList
     *
     * https://opensubsonic.github.io/docs/responses/albumList/
     * @param int[] $albums
     */
    public function addAlbumList(SimpleXMLElement $xml, array $albums): SimpleXMLElement
    {
        $xlist = $this->_addChildToResultXml($xml, htmlspecialchars('albumList'));
        $this->openSubsonicFields->warmAlbums($albums);
        foreach ($albums as $album_id) {
            $album = new Album($album_id);
            if ($album->isNew()) {
                continue;
            }

            // `AlbumList` holds `Child` albums; `AlbumList2` is the ID3 variant.
            $this->addAlbum($xlist, $album);
        }

        return $xml;
    }

    /**
     * addAlbumList2
     *
     * https://opensubsonic.github.io/docs/responses/albumList2/
     * @param int[] $albums
     */
    public function addAlbumList2(SimpleXMLElement $xml, array $albums): SimpleXMLElement
    {
        $xlist = $this->_addChildToResultXml($xml, htmlspecialchars('albumList2'));
        $this->openSubsonicFields->warmAlbums($albums);
        foreach ($albums as $album_id) {
            $album = new Album($album_id);
            if ($album->isNew()) {
                continue;
            }

            $this->addAlbumID3($xlist, $album);
        }

        return $xml;
    }

    /**
     * addArtist
     *
     * https://opensubsonic.github.io/docs/responses/artist/
     */
    public function addArtist(SimpleXMLElement $xml, Artist $artist): SimpleXMLElement
    {
        if ($artist->isNew()) {
            return $xml;
        }

        $sub_id  = OpenSubsonic_Api::getArtistSubId($artist->id);
        $xartist = $this->_addChildToResultXml($xml, 'artist');
        $xartist->addAttribute('id', $sub_id);
        $xartist->addAttribute('name', (string) $artist->get_fullname());
        // `coverArt` and `albumCount` belong to `ArtistID3` only, see $this->addArtistID3()
        $this->_setIfStarred($xartist, 'artist', $artist->id);

        return $xml;
    }

    /**
     * addArtistID3
     *
     * An artist from ID3 tags.
     * https://opensubsonic.github.io/docs/responses/artistid3/
     */
    public function addArtistID3(SimpleXMLElement $xml, Artist $artist, bool $albums = false): SimpleXMLElement
    {
        if ($artist->isNew()) {
            return $xml;
        }

        $sub_id  = OpenSubsonic_Api::getArtistSubId($artist->id);
        $xartist = $this->_addChildToResultXml($xml, 'artist');
        $xartist->addAttribute('id', $sub_id);
        $xartist->addAttribute('name', (string) $artist->get_fullname());

        if ($artist->has_art()) {
            $xartist->addAttribute('coverArt', $sub_id);
        }

        $xartist->addAttribute('albumCount', (string) $artist->album_count);

        $this->_setIfStarred($xartist, 'artist', $artist->id);

        $rating = (new Rating($artist->id, 'artist'))->get_user_rating();
        if ($rating !== null && $rating > 0) {
            $xartist->addAttribute('userRating', (string) $rating);
        }

        // [OPENSUBSONIC] roles: repeated <role> children (see _addArtistRoles).
        $this->_addArtistRoles($xartist, $artist->album_count, $artist->song_count);

        $xartist->addAttribute('musicBrainzId', (string) $artist->mbid);

        $sort_name = $this->openSubsonicFields->sortName($artist->name, $artist->get_fullname());
        if ($sort_name !== null) {
            $xartist->addAttribute('sortName', $sort_name);
        }

        $image_url = $this->openSubsonicFields->artistImageUrl($artist);
        if ($image_url !== null) {
            $xartist->addAttribute('artistImageUrl', $image_url);
        }

        if ($albums) {
            $allalbums = $this->albumRepository->getAlbumByArtist($artist->id);
            foreach ($allalbums as $album_id) {
                $album = new Album($album_id);
                if ($album->isNew()) {
                    continue;
                }

                $this->addAlbumID3($xartist, $album);
            }
        }

        return $xml;
    }

    /**
     * addArtistInfo
     *
     * https://opensubsonic.github.io/docs/responses/artistinfo/
     * @param array{
     *     id: ?int,
     *     summary: ?string,
     *     placeformed: ?string,
     *     yearformed: ?int,
     *     lastfm_url: ?string,
     *     largephoto: ?string,
     *     smallphoto: ?string,
     *     mediumphoto: ?string,
     *     megaphoto: ?string
     * } $info
     * @param array<int, array{
     *     id: ?int,
     *     name: string,
     *     rel?: ?string,
     *     mbid?: ?string
     * }> $similars
     */
    public function addArtistInfo(SimpleXMLElement $xml, array $info, Artist $artist, array $similars, string $elementName = 'artistInfo'): SimpleXMLElement
    {
        $xartist   = $this->_addChildToResultXml($xml, htmlspecialchars($elementName));
        $biography = trim((string) $info['summary']);
        if (!empty($biography)) {
            $xartist->addChild('biography', htmlspecialchars($biography));
        }
        $xartist->addChild('musicBrainzId', (string) $artist->mbid);
        // Only present once last.fm has answered for this artist; the field is optional so an unknown one is omitted
        if (!empty($info['lastfm_url'])) {
            $xartist->addChild('lastFmUrl', htmlspecialchars((string) $info['lastfm_url']));
        }

        $xartist->addChild('smallImageUrl', htmlspecialchars(html_entity_decode((string) $info['smallphoto'])));
        $xartist->addChild('mediumImageUrl', htmlspecialchars(html_entity_decode((string) $info['mediumphoto'])));
        $xartist->addChild('largeImageUrl', htmlspecialchars(html_entity_decode((string) $info['largephoto'])));

        $unknownCount = 0;
        foreach ($similars as $similar) {
            $xsimilar = $this->_addChildToResultXml($xartist, 'similarArtist');
            $xsimilar->addAttribute('id', (($similar['id'] !== null) ? OpenSubsonic_Api::getArtistSubId($similar['id']) : '-' . $unknownCount++));
            $xsimilar->addAttribute('name', (string) $similar['name']);
        }

        return $xml;
    }

    /**
     * addArtistInfo2
     *
     * https://opensubsonic.github.io/docs/responses/artistinfo2/
     * @param array{
          *     id: ?int,
          *     summary: ?string,
          *     placeformed: ?string,
          *     yearformed: ?int,
          *     lastfm_url: ?string,
          *     largephoto: ?string,
          *     smallphoto: ?string,
          *     mediumphoto: ?string,
          *     megaphoto: ?string
          * } $info
     * @param array<int, array{
          *     id: ?int,
          *     name: string,
          *     rel?: ?string,
          *     mbid?: ?string
          * }> $similars
     */
    public function addArtistInfo2(SimpleXMLElement $xml, array $info, Artist $artist, array $similars): SimpleXMLElement
    {
        return $this->addArtistInfo($xml, $info, $artist, $similars, 'artistInfo2');
    }

    /**
     * addArtists
     *
     * https://opensubsonic.github.io/docs/responses/artistsid3/
     * @param array<int, array{
     *     id: int,
     *     f_name: string,
     *     name: string,
     *     album_count: int,
     *     song_count: int,
     *     catalog_id: int,
     *     has_art: int
     * }> $artists
     */
    public function addArtists(SimpleXMLElement $xml, array $artists): SimpleXMLElement
    {
        Rating::build_cache('artist', array_column($artists, 'id'));
        $xartists = $this->_addChildToResultXml($xml, 'artists');
        $this->_addIgnoredArticles($xartists);
        $this->_addIndex($xartists, $artists);

        return $xml;
    }

    /**
     * addBookmarks
     *
     * https://opensubsonic.github.io/docs/responses/bookmarks/
     * @param list<Bookmark> $bookmarks
     */
    public function addBookmarks(SimpleXMLElement $xml, array $bookmarks): SimpleXMLElement
    {
        $xbookmarks = $this->_addChildToResultXml($xml, 'bookmarks');
        foreach ($bookmarks as $bookmark) {
            $this->_addBookmark($xbookmarks, $bookmark);
        }

        return $xml;
    }

    /**
     * addChatMessages
     *
     * https://opensubsonic.github.io/docs/responses/chatmessages/
     * @param int[] $messages
     */
    public function addChatMessages(SimpleXMLElement $xml, array $messages): SimpleXMLElement
    {
        $xmessages = $this->_addChildToResultXml($xml, 'chatMessages');
        if (empty($messages)) {
            return $xml;
        }

        foreach ($messages as $message) {
            $chat = new PrivateMsg($message);
            $this->_addMessage($xmessages, $chat);
        }

        return $xml;
    }

    /**
     * addDirectory
     *
     * Create the directory element based on the type
     * https://opensubsonic.github.io/docs/responses/directory/
     */
    public function addDirectory(SimpleXMLElement $xml, Artist|Album|Catalog|Folder $object, int $userId = -1): SimpleXMLElement
    {
        if ($object instanceof Artist) {
            $this->_addDirectory_Artist($xml, $object);
        } elseif ($object instanceof Album) {
            $this->_addDirectory_Album($xml, $object);
        } elseif ($object instanceof Catalog) {
            $this->_addDirectory_Catalog($xml, $object);
        } elseif ($object instanceof Folder) {
            $this->_addDirectory_Folder($xml, $object, $userId);
        }

        return $xml;
    }

    /**
     * addError
     * Add a failed subsonic-response with error information.
     * https://opensubsonic.github.io/docs/responses/error/
     */
    public function addError(int $code, string $function): SimpleXMLElement
    {
        $xml  = $this->_createFailedResponse($function);
        $xerr = $this->_addChildToResultXml($xml, 'error');
        $xerr->addAttribute('code', (string) $code);

        $message = "Error creating response.";
        switch ($code) {
            case OpenSubsonic_Api::SSERROR_MISSINGPARAM:
                $message = "Required parameter is missing.";
                break;
            case OpenSubsonic_Api::SSERROR_APIVERSION_CLIENT:
                $message = "Incompatible Subsonic REST protocol version. Client must upgrade.";
                break;
            case OpenSubsonic_Api::SSERROR_APIVERSION_SERVER:
                $message = "Incompatible Subsonic REST protocol version. Server must upgrade.";
                break;
            case OpenSubsonic_Api::SSERROR_BADAUTH:
                $message = "Wrong username or password.";
                break;
            case OpenSubsonic_Api::SSERROR_TOKENAUTHNOTSUPPORTED:
                $message = "Token authentication not supported.";
                break;
            case OpenSubsonic_Api::SSERROR_UNAUTHORIZED:
                $message = "User is not authorized for the given operation.";
                break;
            case OpenSubsonic_Api::SSERROR_TRIAL:
                $message = "The trial period for the Subsonic server is over. Please upgrade to Subsonic Premium. Visit subsonic.org for details.";
                break;
            case OpenSubsonic_Api::SSERROR_DATA_NOTFOUND:
                $message = "The requested data was not found.";
                break;
            case OpenSubsonic_Api::SSERROR_AUTHMETHODNOTSUPPORTED:
                $message = "Provided authentication mechanism not supported.";
                break;
            case OpenSubsonic_Api::SSERROR_AUTHMETHODCONFLICT:
                $message = "Multiple conflicting authentication mechanisms provided.";
                break;
            case OpenSubsonic_Api::SSERROR_BADAPIKEY:
                $message = "Invalid API key.";
                break;
        }
        $xerr->addAttribute('message', $message);
        $xerr->addAttribute('helpUrl', 'https://ampache.org/api/subsonic');

        return $xml;
    }

    /**
     * addFolderIndexes
     *
     * @param array<int, array{object_type: LibraryItemEnum, object_id: int}> $children
     */
    public function addFolderIndexes(SimpleXMLElement $xml, array $children, ?int $lastModified = 0): SimpleXMLElement
    {
        $xindexes = $this->_addChildToResultXml($xml, 'indexes');
        $xindexes->addAttribute('lastModified', number_format($lastModified * 1000, 0, '.', ''));
        $this->_addIgnoredArticles($xindexes);

        $this->_warmChildObjectCaches($children);

        $folders = [];
        $media   = [];
        foreach ($children as $child) {
            if ($child['object_type'] === LibraryItemEnum::FOLDER) {
                $folder = new Folder($child['object_id']);
                if (!$folder->isNew()) {
                    $folders[] = $folder;
                }

                continue;
            }

            $media[] = $child;
        }

        // `Indexes` is an ordered sequence of shortcut, index then child: a client that reads the document as it
        // arrives has stopped looking for indexes by the time the children start, and lists no folder at all
        $this->_addFolderIndex($xindexes, $folders);
        foreach ($media as $child) {
            $this->_addChildObject($xindexes, $child);
        }

        return $xml;
    }

    /**
     * addGenres
     *
     * https://opensubsonic.github.io/docs/responses/genres/
     * @param array<int, array{id: int, name: string, is_hidden: int, count: int}> $tags
     */
    public function addGenres(SimpleXMLElement $xml, array $tags): SimpleXMLElement
    {
        $xgenres = $this->_addChildToResultXml($xml, 'genres');

        foreach ($tags as $tag) {
            $otag = new Tag($tag['id']);
            if ($otag->isNew()) {
                continue;
            }

            $xgenre = $this->_addChildToResultXml($xgenres, 'genre', htmlspecialchars((string) $otag->name));
            $xgenre->addAttribute('songCount', (string) ($otag->song));
            $xgenre->addAttribute('albumCount', (string) ($otag->album));
        }

        return $xml;
    }

    /**
     * addIndexes
     *
     * https://opensubsonic.github.io/docs/responses/indexes/
     * @param array<int, array{
     *     id: int,
     *     f_name: string,
     *     name: string,
     *     album_count: int,
     *     song_count: int,
     *     catalog_id: int,
     *     has_art: int
     * }> $artists
     */
    public function addIndexes(SimpleXMLElement $xml, array $artists, ?int $lastModified = 0): SimpleXMLElement
    {
        $xindexes = $this->_addChildToResultXml($xml, 'indexes');
        $xindexes->addAttribute('lastModified', number_format($lastModified * 1000, 0, '.', ''));
        $this->_addIgnoredArticles($xindexes);
        // `Indexes` holds the plain `Artist` type; `ArtistsID3` (addArtists) is the ID3 variant.
        $this->_addIndex($xindexes, $artists, false);

        return $xml;
    }

    /**
     * addInternetRadioStations
     *
     * https://opensubsonic.github.io/docs/responses/internetradiostations/
     * @param int[] $radios
     */
    public function addInternetRadioStations(SimpleXMLElement $xml, array $radios): SimpleXMLElement
    {
        $xradios = $this->_addChildToResultXml($xml, 'internetRadioStations');
        foreach ($radios as $radio_id) {
            $radio = new Live_Stream($radio_id);
            if ($radio->isNew()) {
                continue;
            }

            $this->_addInternetRadioStation($xradios, $radio);
        }

        return $xml;
    }

    /**
     * addJukeboxPlaylist
     *
     * https://opensubsonic.github.io/docs/responses/jukeboxplaylist/
     */
    public function addJukeboxPlaylist(SimpleXMLElement $xml, LocalPlay $localplay): SimpleXMLElement
    {
        $xjbox  = $this->addJukeboxStatus($xml, $localplay, 'jukeboxPlaylist');
        $tracks = $localplay->get();
        foreach ($tracks as $track) {
            if (array_key_exists('oid', $track)) {
                $song = new Song((int) $track['oid']);
                if ($song->isNew() || !$song->enabled) {
                    continue;
                }
                $this->addSong($xjbox, $song, 'entry');
            }
            // TODO This can be random play, democratic, podcasts, etc. not just songs
        }

        return $xml;
    }

    /**
     * addJukeboxStatus
     *
     * https://opensubsonic.github.io/docs/responses/jukeboxstatus/
     */
    public function addJukeboxStatus(SimpleXMLElement $xml, LocalPlay $localplay, string $elementName = 'jukeboxStatus'): SimpleXMLElement
    {
        $xjbox  = $this->_addChildToResultXml($xml, htmlspecialchars($elementName));
        $status = $localplay->status();
        if (empty($status)) {
            $xjbox->addAttribute('currentIndex', '0');
            $xjbox->addAttribute('playing', 'false');
            $xjbox->addAttribute('gain', '0');

            return $xml;
        }
        $index = (((int) $status['track']) === 0)
            ? 0
            : $status['track'] - 1;
        $xjbox->addAttribute('currentIndex', (string) $index);
        $xjbox->addAttribute('playing', ($status['state'] == 'play') ? 'true' : 'false');
        $xjbox->addAttribute('gain', (string) min(1.0, max(0.0, (float) $status['volume'] / 100)));
        $xjbox->addAttribute('position', '0'); // TODO Not supported

        return $xml;
    }

    /**
     * addLicense
     *
     * getLicense result.
     * https://opensubsonic.github.io/docs/responses/license/
     */
    public function addLicense(SimpleXMLElement $xml): SimpleXMLElement
    {
        $xlic = $this->_addChildToResultXml($xml, 'license');
        $xlic->addAttribute('valid', 'true');
        $xlic->addAttribute('email', 'webmaster@ampache.org');

        return $xml;
    }

    /**
     * addLyrics
     *
     * https://opensubsonic.github.io/docs/responses/lyrics/
     */
    public function addLyrics(SimpleXMLElement $xml, string $artist, string $title, Song $song): SimpleXMLElement
    {
        if ($song->isNew() || !$song->enabled) {
            return $xml;
        }

        $lyrics = $song->get_lyrics();

        if (!empty($lyrics) && $lyrics['text']) {
            $text    = preg_replace('/\<br(\s*)?\/?\>/i', "\n", $lyrics['text']);
            $text    = preg_replace('/\\n\\n/i', "\n", (string) $text);
            $text    = str_replace("\r", '', (string) $text);
            $xlyrics = $this->_addChildToResultXml($xml, 'lyrics', html_entity_decode($text));
            if ($artist) {
                $xlyrics->addAttribute('artist', $artist);
            }
            if ($title) {
                $xlyrics->addAttribute('title', $title);
            }
        }

        return $xml;
    }

    /**
     * addLyricsList
     *
     * https://opensubsonic.github.io/docs/responses/lyricslist/
     */
    public function addLyricsList(SimpleXMLElement $xml, Song $song, bool $enhanced = false): SimpleXMLElement
    {
        if ($song->isNew() || !$song->enabled) {
            return $xml;
        }

        $xlist  = $this->_addChildToResultXml($xml, 'lyricsList');
        $lyrics = $this->openSubsonicFields->structuredLyrics($song, $enhanced);
        if ($lyrics === []) {
            return $xml;
        }

        $xlyrics = $this->_addChildToResultXml($xlist, 'structuredLyrics');
        $xlyrics->addAttribute('displayArtist', $lyrics['displayArtist']);
        $xlyrics->addAttribute('displayTitle', $lyrics['displayTitle']);
        $xlyrics->addAttribute('lang', $lyrics['lang']);
        $xlyrics->addAttribute('synced', ($lyrics['synced']) ? 'true' : 'false');
        if (isset($lyrics['offset'])) {
            $xlyrics->addAttribute('offset', (string) $lyrics['offset']);
        }

        foreach ($lyrics['line'] as $line) {
            $xline = $this->_addChildToResultXml($xlyrics, 'line', htmlspecialchars($line['value'], ENT_XML1 | ENT_QUOTES, 'UTF-8'));
            if (isset($line['start'])) {
                $xline->addAttribute('start', (string) $line['start']);
            }

            if (isset($line['end'])) {
                $xline->addAttribute('end', (string) $line['end']);
            }
        }

        foreach ($lyrics['cueLine'] ?? [] as $cueLine) {
            $xcueline = $this->_addChildToResultXml($xlyrics, 'cueLine');
            $xcueline->addAttribute('index', (string) $cueLine['index']);
            $xcueline->addAttribute('start', (string) $cueLine['start']);
            if (isset($cueLine['end'])) {
                $xcueline->addAttribute('end', (string) $cueLine['end']);
            }

            $xcueline->addAttribute('value', $cueLine['value']);
            foreach ($cueLine['cue'] as $cue) {
                $xcue = $this->_addChildToResultXml($xcueline, 'cue', htmlspecialchars($cue['value'], ENT_XML1 | ENT_QUOTES, 'UTF-8'));
                $xcue->addAttribute('start', (string) $cue['start']);
                if (isset($cue['end'])) {
                    $xcue->addAttribute('end', (string) $cue['end']);
                }

                $xcue->addAttribute('byteStart', (string) $cue['byteStart']);
                $xcue->addAttribute('byteEnd', (string) $cue['byteEnd']);
            }
        }

        return $xml;
    }

    /**
     * addMixedIndexes
     *
     * One catalog's folder tree and another's artist fallback, interleaved into a single index -
     * a catalog without a folder tree of its own must not disappear just because a sibling has one.
     * @param array<int, array{object_type: LibraryItemEnum, object_id: int}> $children
     * @param array<int, array{
     *     id: int,
     *     f_name: string,
     *     name: string,
     *     album_count: int,
     *     song_count: int,
     *     catalog_id: int,
     *     has_art: int
     * }> $artists
     */
    public function addMixedIndexes(SimpleXMLElement $xml, array $children, array $artists, ?int $lastModified = 0): SimpleXMLElement
    {
        $xindexes = $this->_addChildToResultXml($xml, 'indexes');
        $xindexes->addAttribute('lastModified', number_format($lastModified * 1000, 0, '.', ''));
        $this->_addIgnoredArticles($xindexes);

        $this->_warmChildObjectCaches($children);

        $folders = [];
        $media   = [];
        foreach ($children as $child) {
            if ($child['object_type'] === LibraryItemEnum::FOLDER) {
                $folder = new Folder($child['object_id']);
                if (!$folder->isNew()) {
                    $folders[] = $folder;
                }

                continue;
            }

            $media[] = $child;
        }

        $this->_addMixedIndex($xindexes, $folders, $artists);
        foreach ($media as $child) {
            $this->_addChildObject($xindexes, $child);
        }

        return $xml;
    }

    /**
     * addMusicFolders
     *
     * https://opensubsonic.github.io/docs/responses/musicfolders/
     * @param int[] $catalogs
     */
    public function addMusicFolders(SimpleXMLElement $xml, array $catalogs): SimpleXMLElement
    {
        $xfolders = $this->_addChildToResultXml($xml, 'musicFolders');
        foreach ($catalogs as $catalog_id) {
            $catalog = Catalog::create_from_id($catalog_id);
            if ($catalog === null) {
                break;
            }
            $xfolder = $this->_addChildToResultXml($xfolders, 'musicFolder');
            $xfolder->addAttribute('id', (string) $catalog_id);
            $xfolder->addAttribute('name', (string) $catalog->name);
        }

        return $xml;
    }

    /**
     * addNewestPodcasts
     *
     * https://opensubsonic.github.io/docs/responses/newestpodcasts/
     * @param Podcast_Episode[] $episodes
     */
    public function addNewestPodcasts(SimpleXMLElement $xml, array $episodes): SimpleXMLElement
    {
        $xpodcasts = $this->_addChildToResultXml($xml, 'newestPodcasts');
        Podcast_Episode::build_cache(array_column($episodes, 'id'));
        foreach ($episodes as $episode) {
            $this->_addPodcastEpisode($xpodcasts, $episode);
        }

        return $xml;
    }

    /**
     * addNowPlaying
     *
     * https://opensubsonic.github.io/docs/responses/nowplaying/
     * @param array<int, array{
     *     media: library_item,
     *     client: User,
     *     agent: string,
     *     expire: int,
     *     position_ms?: ?int,
     *     playback_rate?: ?float,
     *     state?: ?string
     * }> $data
     */
    public function addNowPlaying(SimpleXMLElement $xml, array $data): SimpleXMLElement
    {
        $xplaynow = $this->_addChildToResultXml($xml, 'nowPlaying');
        foreach ($data as $row) {
            if (
                $row['media'] instanceof Song
                && $row['media']->isNew() === false
                && $row['media']->enabled
            ) {
                $attributes = [
                    'username' => (string) $row['client']->username,
                    'minutesAgo' => (string) ((int) abs((time() - ($row['expire'] - $row['media']->time)) / 60)),
                    'playerId' => '0',
                    'playerName' => (string) $row['agent'],
                ];

                // Only a client that called `reportPlayback` has these; an unreported one is omitted, not guessed
                if (isset($row['position_ms'])) {
                    $attributes['positionMs'] = (string) $row['position_ms'];
                }

                if (isset($row['playback_rate'])) {
                    $attributes['playbackRate'] = (string) $row['playback_rate'];
                }

                if (isset($row['state'])) {
                    $attributes['state'] = $row['state'];
                }

                $this->addSong($xplaynow, $row['media'], 'entry', $attributes);
            }
        }

        return $xml;
    }

    /**
     * addOpenSubsonicExtensions
     *
     * https://opensubsonic.github.io/docs/responses/opensubsonicextensions/
     * @param array<string, int[]> $extensions
     */
    public function addOpenSubsonicExtensions(SimpleXMLElement $xml, array $extensions): SimpleXMLElement
    {
        foreach ($extensions as $name => $versions) {
            $xextension = $this->_addChildToResultXml($xml, 'openSubsonicExtensions');
            $xextension->addAttribute('name', $name);
            foreach ($versions as $version) {
                $xextension->addChild('versions', (string) $version);
            }
        }

        return $xml;
    }

    /**
     * addPlaylist
     * https://opensubsonic.github.io/docs/responses/playlist/
     * https://opensubsonic.github.io/docs/responses/playlistwithsongs/
     */
    public function addPlaylist(SimpleXMLElement $xml, Playlist|Search $playlist, User $user, bool $songs = false): SimpleXMLElement
    {
        if ($playlist instanceof Playlist && $playlist->isNew() === false) {
            $xml = $this->_addPlaylist_Playlist($xml, $playlist, $user, $songs);
        }
        if ($playlist instanceof Search && $playlist->isNew() === false) {
            $xml = $this->_addPlaylist_Search($xml, $playlist, $songs);
        }

        return $xml;
    }

    /**
     * addPlaylists
     *
     * return playlists object with nested playlist items
     * https://opensubsonic.github.io/docs/responses/playlists/
     * https://opensubsonic.github.io/docs/responses/playlist/
     * @param int[]|string[] $playlists
     */
    public function addPlaylists(SimpleXMLElement $xml, User $user, array $playlists): SimpleXMLElement
    {
        $xplaylists = $this->_addChildToResultXml($xml, 'playlists');
        $this->openSubsonicFields->warmPlaylists($playlists);
        foreach ($playlists as $playlist_id) {
            /**
             * Strip smart_ from playlist id and compare to original
             * smartlist = 'smart_1'
             * playlist = 1000000
             */
            $playlist = ((int) $playlist_id === 0)
                ? new Search((int) str_replace('smart_', '', (string) $playlist_id), 'song', $user)
                : new Playlist((int) $playlist_id);

            if ($playlist->isNew()) {
                continue;
            }

            $this->addPlaylist($xplaylists, $playlist, $user);
        }

        return $xml;
    }

    /**
     * addPlayQueue
     *
     * https://opensubsonic.github.io/docs/responses/playqueue/
     */
    public function addPlayQueue(SimpleXMLElement $xml, User_Playlist $playQueue, string $username): SimpleXMLElement
    {
        $items = $playQueue->get_items();
        if (!empty($items)) {
            $current   = $playQueue->get_current_object();
            $play_time = date("Y-m-d H:i:s", $playQueue->get_time());
            $date      = new DateTime($play_time);
            $date->setTimezone(new DateTimeZone('UTC'));
            $changedBy  = $playQueue->client ?? '';
            $xplayqueue = $this->_addChildToResultXml($xml, 'playQueue');
            if (!empty($current)) {
                $xplayqueue->addAttribute('current', OpenSubsonic_Api::getSongSubId($current['object_id']));
                $xplayqueue->addAttribute('position', (string) ($current['current_time'] * 1000));
                $xplayqueue->addAttribute('username', $username);
                $xplayqueue->addAttribute('changed', $date->format('c'));
                $xplayqueue->addAttribute('changedBy', $changedBy);
            }

            foreach ($items as $row) {
                $song = new Song((int) $row['object_id']);
                if ($song->isNew() || !$song->enabled) {
                    continue;
                }
                $this->addSong($xplayqueue, $song, 'entry');
            }
        }

        return $xml;
    }

    /**
     * addPlayQueueByIndex
     *
     * https://opensubsonic.github.io/docs/responses/playqueue/
     */
    public function addPlayQueueByIndex(SimpleXMLElement $xml, User_Playlist $playQueue, string $username): SimpleXMLElement
    {
        $items = $playQueue->get_items();
        if (!empty($items)) {
            $current   = $playQueue->get_current_object();
            $play_time = date("Y-m-d H:i:s", $playQueue->get_time());
            try {
                $date = new DateTime($play_time);
            } catch (Exception $error) {
                debug_event(self::class, 'DateTime error: ' . $error->getMessage(), 3);

                return $xml;
            }
            $date->setTimezone(new DateTimeZone('UTC'));
            $changedBy  = $playQueue->client ?? '';
            $xplayqueue = $this->_addChildToResultXml($xml, 'playQueueByIndex');
            if (!empty($current)) {
                $xplayqueue->addAttribute('currentIndex', '0');
                $xplayqueue->addAttribute('position', (string) ($current['current_time'] * 1000));
                $xplayqueue->addAttribute('username', $username);
                $xplayqueue->addAttribute('changed', $date->format('c'));
                $xplayqueue->addAttribute('changedBy', $changedBy);
            }

            // the index counts the entries sent, so a song left out does not shift it
            $index = 0;
            foreach ($items as $row) {
                $song = new Song((int) $row['object_id']);
                if ($song->isNew() || !$song->enabled) {
                    continue;
                }
                if ((int) $row['current_track'] === 1) {
                    $xplayqueue['currentIndex'] = (string) $index;
                }
                $this->addSong($xplayqueue, $song, 'entry');
                $index++;
            }
        }

        return $xml;
    }

    /**
     * addPodcastEpisode
     *
     * https://opensubsonic.github.io/docs/responses/podcastepisode/
     */
    public function addPodcastEpisode(SimpleXMLElement $xml, Podcast_Episode $episode): SimpleXMLElement
    {
        $xepisode = $this->_addChildToResultXml($xml, 'podcastEpisode');
        $this->_addPodcastEpisode($xepisode, $episode);

        return $xml;
    }

    /**
     * addPodcasts
     *
     * https://opensubsonic.github.io/docs/responses/podcasts/
     * @param Podcast[] $podcasts
     */
    public function addPodcasts(SimpleXMLElement $xml, array $podcasts, bool $includeEpisodes = true, ?string $sub_id = null): SimpleXMLElement
    {
        $xpodcasts = $this->_addChildToResultXml($xml, 'podcasts');

        $episodeIdsByPodcast = [];
        if ($includeEpisodes) {
            $allEpisodeIds = [];
            foreach ($podcasts as $podcast) {
                $episodeIdsByPodcast[$podcast->getId()] = $podcast->getEpisodeIds();
                array_push($allEpisodeIds, ...$episodeIdsByPodcast[$podcast->getId()]);
            }
            Podcast_Episode::build_cache($allEpisodeIds);
        }

        foreach ($podcasts as $podcast) {
            $sub_id = (!empty($sub_id))
                ? $sub_id
                : Subsonic_Api::getPodcastSubId($podcast->getId());
            $xchannel = $this->_addChildToResultXml($xpodcasts, 'channel');
            $xchannel->addAttribute('id', $sub_id);
            $xchannel->addAttribute('url', $podcast->getFeedUrl());
            $xchannel->addAttribute('title', (string) $podcast->get_fullname());
            $xchannel->addAttribute('description', $podcast->get_description());
            if ($podcast->has_art()) {
                $xchannel->addAttribute('coverArt', $sub_id);
            }
            $xchannel->addAttribute('status', 'completed');
            if ($includeEpisodes) {
                foreach ($episodeIdsByPodcast[$podcast->getId()] as $episode_id) {
                    $episode = new Podcast_Episode($episode_id);
                    if ($episode->isNew()) {
                        continue;
                    }

                    $this->_addPodcastEpisode($xchannel, $episode);
                }
            }
        }

        return $xml;
    }

    /**
     * addRandomSongs
     *
     * https://opensubsonic.github.io/docs/responses/randomsongs/
     * @param int[] $songs
     */
    public function addRandomSongs(SimpleXMLElement $xml, array $songs): SimpleXMLElement
    {
        $xsongs = $this->_addChildToResultXml($xml, 'randomSongs');
        Song::build_cache($songs);
        foreach ($songs as $song_id) {
            $song = new Song($song_id);
            if ($song->isNew() || !$song->enabled) {
                continue;
            }
            $this->addSong($xsongs, $song);
        }

        return $xml;
    }

    /**
     * addResponse
     *
     * Generate a subsonic-response
     * https://opensubsonic.github.io/docs/responses/subsonic-response/
     */
    public function addResponse(string $function): SimpleXMLElement
    {
        return $this->_createSuccessResponse($function);
    }

    /**
     * addScanStatus
     *
     * https://opensubsonic.github.io/docs/responses/scanstatus/
     */
    public function addScanStatus(SimpleXMLElement $xml, User $user): SimpleXMLElement
    {
        $counts = Catalog::get_server_counts($user->id);
        $count  = $counts['artist'] + $counts['album'] + $counts['song'] + $counts['podcast_episode'];
        $xscan  = $this->_addChildToResultXml($xml, htmlspecialchars('scanStatus'));
        $xscan->addAttribute('scanning', "false");
        $xscan->addAttribute('count', (string) $count);

        return $xml;
    }

    /**
     * addSearchResult
     *
     * https://opensubsonic.github.io/docs/responses/searchresult/
     * @param int[] $songs
     */
    public function addSearchResult(SimpleXMLElement $xml, array $songs, int $offset, int $total): SimpleXMLElement
    {
        $xresult = $this->_addChildToResultXml($xml, htmlspecialchars('searchResult'));
        $xresult->addAttribute('offset', (string) $offset);
        $xresult->addAttribute('totalHits', (string) $total);
        Song::build_cache($songs);
        foreach ($songs as $song_id) {
            $song = new Song($song_id);
            if ($song->isNew() || !$song->enabled) {
                continue;
            }
            $this->addSong($xresult, $song, 'match');
        }

        return $xml;
    }

    /**
     * addSearchResult2
     *
     * https://opensubsonic.github.io/docs/responses/searchresult2/
     * @param int[] $artists
     * @param int[] $albums
     * @param int[] $songs
     */
    public function addSearchResult2(SimpleXMLElement $xml, array $artists, array $albums, array $songs): SimpleXMLElement
    {
        $xresult = $this->_addChildToResultXml($xml, htmlspecialchars('searchResult2'));
        $this->openSubsonicFields->warmArtists($artists);
        foreach ($artists as $artist_id) {
            $artist = new Artist($artist_id);
            if ($artist->isNew()) {
                continue;
            }

            $this->addArtist($xresult, $artist);
        }
        $this->openSubsonicFields->warmAlbums($albums);
        foreach ($albums as $album_id) {
            $album = new Album($album_id);
            if ($album->isNew()) {
                continue;
            }

            $this->addAlbum($xresult, $album);
        }
        Song::build_cache($songs);
        foreach ($songs as $song_id) {
            $song = new Song($song_id);
            if ($song->isNew() || !$song->enabled) {
                continue;
            }
            $this->addSong($xresult, $song);
        }

        return $xml;
    }

    /**
     * addSearchResult3
     *
     * https://opensubsonic.github.io/docs/responses/searchresult3/
     * @param int[] $artists
     * @param int[] $albums
     * @param int[] $songs
     */
    public function addSearchResult3(SimpleXMLElement $xml, array $artists, array $albums, array $songs): SimpleXMLElement
    {
        $xresult = $this->_addChildToResultXml($xml, htmlspecialchars('searchResult3'));
        $this->openSubsonicFields->warmArtists($artists);
        foreach ($artists as $artist_id) {
            $artist = new Artist($artist_id);
            if ($artist->isNew()) {
                continue;
            }

            $this->addArtistID3($xresult, $artist);
        }
        $this->openSubsonicFields->warmAlbums($albums);
        foreach ($albums as $album_id) {
            $album = new Album($album_id);
            if ($album->isNew()) {
                continue;
            }

            $this->addAlbumID3($xresult, $album);
        }
        Song::build_cache($songs);
        foreach ($songs as $song_id) {
            $song = new Song($song_id);
            if ($song->isNew() || !$song->enabled) {
                continue;
            }
            $this->addSong($xresult, $song);
        }

        return $xml;
    }

    /**
     * addShares
     *
     * https://opensubsonic.github.io/docs/responses/shares/
     * @param int[] $shares
     */
    public function addShares(SimpleXMLElement $xml, array $shares): SimpleXMLElement
    {
        $xshares = $this->_addChildToResultXml($xml, 'shares');
        foreach ($shares as $share_id) {
            $share = new Share($share_id);
            if ($share->isNew()) {
                continue;
            }

            // Don't add share with max counter already reached
            if ($share->max_counter === 0 || $share->counter < $share->max_counter) {
                $this->_addShare($xshares, $share);
            }
        }

        return $xml;
    }

    /**
     * addSimilarSongs
     *
     * https://opensubsonic.github.io/docs/responses/similarsongs/
     * @param array<int, array{
     *     id: ?int,
     *     name?: ?string,
     *     rel?: ?string,
     *     mbid?: ?string,
     * }> $similar_songs
     */
    public function addSimilarSongs(SimpleXMLElement $xml, array $similar_songs): SimpleXMLElement
    {
        $xsimilar = $this->_addChildToResultXml($xml, 'similarSongs');
        Song::build_cache(array_values(array_filter(array_column($similar_songs, 'id'))));
        foreach ($similar_songs as $similar_song) {
            if ($similar_song['id'] !== null) {
                $song = new Song($similar_song['id']);
                if ($song->isNew() || !$song->enabled) {
                    continue;
                }
                $this->addSong($xsimilar, $song);
            }
        }

        return $xml;
    }

    /**
     * addSimilarSongs2
     *
     * https://opensubsonic.github.io/docs/responses/similarsongs2/
     * @param array<int, array{
     *     id: ?int,
     *     name?: ?string,
     *     rel?: ?string,
     *     mbid?: ?string,
     * }> $similar_songs
     */
    public function addSimilarSongs2(SimpleXMLElement $xml, array $similar_songs): SimpleXMLElement
    {
        $xsimilar = $this->_addChildToResultXml($xml, 'similarSongs2');
        Song::build_cache(array_values(array_filter(array_column($similar_songs, 'id'))));
        foreach ($similar_songs as $similar_song) {
            if ($similar_song['id'] !== null) {
                $song = new Song($similar_song['id']);
                if ($song->isNew() || !$song->enabled) {
                    continue;
                }
                $this->addSong($xsimilar, $song);
            }
        }

        return $xml;
    }

    /**
     * addSong
     *
     * https://opensubsonic.github.io/docs/responses/song/
     * @param array<string, string> $attributes
     */
    public function addSong(SimpleXMLElement $xml, Song $song, string $elementName = 'song', array $attributes = []): SimpleXMLElement
    {
        return $this->_addChildSong($xml, $song, $elementName, $attributes);
    }

    /**
     * addSongsByGenre
     *
     * https://opensubsonic.github.io/docs/responses/songsbygenre/
     * @param int[] $songs
     */
    public function addSongsByGenre(SimpleXMLElement $xml, array $songs): SimpleXMLElement
    {
        $xsongs = $this->_addChildToResultXml($xml, 'songsByGenre');
        Song::build_cache($songs);
        foreach ($songs as $song_id) {
            $song = new Song($song_id);
            if ($song->isNew() || !$song->enabled) {
                continue;
            }
            $this->addSong($xsongs, $song);
        }

        return $xml;
    }

    /**
     * addSonicMatches
     *
     * The ordered sonicMatch list shared by getSonicSimilarTracks and findSonicPath. It sits directly on the
     * response rather than under a wrapper element, and a song that has since gone is dropped from the list.
     *
     * https://opensubsonic.github.io/docs/responses/sonicmatch/
     * @param list<array{'id': int, 'similarity': float}> $matches
     */
    public function addSonicMatches(SimpleXMLElement $xml, array $matches): SimpleXMLElement
    {
        foreach ($matches as $match) {
            $song = new Song($match['id']);
            if ($song->isNew() || !$song->enabled) {
                continue;
            }

            $xmatch = $this->_addChildToResultXml($xml, 'sonicMatch');
            $xmatch->addAttribute('similarity', (string) $match['similarity']);
            $this->addSong($xmatch, $song, 'entry');
        }

        return $xml;
    }

    /**
     * addStarred
     *
     * https://opensubsonic.github.io/docs/responses/starred/
     * @param int[] $artists
     * @param int[] $albums
     * @param int[] $songs
     */
    public function addStarred(SimpleXMLElement $xml, array $artists, array $albums, array $songs): SimpleXMLElement
    {
        $xstarred = $this->_addChildToResultXml($xml, htmlspecialchars('starred'));

        $this->openSubsonicFields->warmArtists($artists);
        foreach ($artists as $artist_id) {
            $artist = new Artist($artist_id);
            if ($artist->isNew()) {
                continue;
            }

            $this->addArtist($xstarred, $artist);
        }

        $this->openSubsonicFields->warmAlbums($albums);
        foreach ($albums as $album_id) {
            $album = new Album($album_id);
            if ($album->isNew()) {
                continue;
            }

            // `Starred` holds `Child` albums; `Starred2` is the ID3 variant.
            $this->addAlbum($xstarred, $album);
        }

        Song::build_cache($songs);
        foreach ($songs as $song_id) {
            $song = new Song($song_id);
            if ($song->isNew() || !$song->enabled) {
                continue;
            }
            $this->addSong($xstarred, $song);
        }

        return $xml;
    }

    /**
     * addStarred2
     *
     * https://opensubsonic.github.io/docs/responses/starred2/
     * @param int[] $artists
     * @param int[] $albums
     * @param int[] $songs
     */
    public function addStarred2(SimpleXMLElement $xml, array $artists, array $albums, array $songs): SimpleXMLElement
    {
        $xstarred = $this->_addChildToResultXml($xml, htmlspecialchars('starred2'));

        $this->openSubsonicFields->warmArtists($artists);
        foreach ($artists as $artist_id) {
            $artist = new Artist($artist_id);
            if ($artist->isNew()) {
                continue;
            }

            $this->addArtistID3($xstarred, $artist);
        }

        $this->openSubsonicFields->warmAlbums($albums);
        foreach ($albums as $album_id) {
            $album = new Album($album_id);
            if ($album->isNew()) {
                continue;
            }

            $this->addAlbumID3($xstarred, $album);
        }

        Song::build_cache($songs);
        foreach ($songs as $song_id) {
            $song = new Song($song_id);
            if ($song->isNew() || !$song->enabled) {
                continue;
            }
            $this->addSong($xstarred, $song);
        }

        return $xml;
    }

    /**
     * addTokenInfo
     *
     * Information about an API key
     * https://opensubsonic.github.io/docs/responses/tokeninfo/
     */
    public function addTokenInfo(SimpleXMLElement $xml, User $user): SimpleXMLElement
    {
        $xscan = $this->_addChildToResultXml($xml, htmlspecialchars('tokenInfo'));
        $xscan->addAttribute('username', (string) $user->username);

        return $xml;
    }

    /**
     * addTopSongs
     *
     * https://opensubsonic.github.io/docs/responses/topsongs/
     * @param int[] $songs
     */
    public function addTopSongs(SimpleXMLElement $xml, array $songs): SimpleXMLElement
    {
        $xsongs = $this->_addChildToResultXml($xml, 'topSongs');
        Song::build_cache($songs);
        foreach ($songs as $song_id) {
            $song = new Song($song_id);
            if ($song->isNew() || !$song->enabled) {
                continue;
            }
            $this->addSong($xsongs, $song);
        }

        return $xml;
    }

    /**
     * addTranscodeDecision
     *
     * https://opensubsonic.github.io/docs/responses/transcodedecision/
     * @param array<string, mixed> $decision
     */
    public function addTranscodeDecision(SimpleXMLElement $xml, array $decision): SimpleXMLElement
    {
        $xdecision = $this->_addChildToResultXml($xml, 'transcodeDecision');
        foreach (['canDirectPlay', 'canTranscode'] as $key) {
            $xdecision->addAttribute($key, ($decision[$key] ?? false) ? 'true' : 'false');
        }

        foreach (['errorReason', 'transcodeParams'] as $key) {
            if (isset($decision[$key])) {
                $xdecision->addAttribute($key, (string) $decision[$key]);
            }
        }

        foreach ((array) ($decision['transcodeReason'] ?? []) as $reason) {
            $this->_addChildToResultXml($xdecision, 'transcodeReason', (string) $reason);
        }

        // Both stream blocks are flat scalar maps, so each becomes one element carrying the values as attributes.
        foreach (['sourceStream', 'transcodeStream'] as $key) {
            if (!is_array($decision[$key] ?? null)) {
                continue;
            }

            $xstream = $this->_addChildToResultXml($xdecision, $key);
            foreach ($decision[$key] as $name => $value) {
                $xstream->addAttribute((string) $name, (string) $value);
            }
        }

        return $xml;
    }

    /**
     * addUser
     *
     * https://opensubsonic.github.io/docs/responses/user/
     */
    public function addUser(SimpleXMLElement $xml, User $user): SimpleXMLElement
    {
        $xuser = $this->_addChildToResultXml($xml, 'user');
        $xuser->addAttribute('username', (string) $user->username);
        $xuser->addAttribute('email', (string) $user->email);
        $xuser->addAttribute('maxBitRate', (string) $this->openSubsonicFields->userMaxBitRate($user));
        $xuser->addAttribute('scrobblingEnabled', 'true');
        $isManager = ($user->access >= 75);
        $isAdmin   = ($user->access === 100);
        $xuser->addAttribute('adminRole', ($isAdmin) ? 'true' : 'false');
        $xuser->addAttribute('settingsRole', 'true');
        $xuser->addAttribute('downloadRole', (Preference::get_by_user($user->id, 'download')) ? 'true' : 'false');
        $xuser->addAttribute('uploadRole', (Preference::get_by_user($user->id, 'allow_upload')) ? 'true' : 'false');
        $xuser->addAttribute('playlistRole', 'true');
        $xuser->addAttribute('coverArtRole', ($isManager) ? 'true' : 'false');
        $xuser->addAttribute('commentRole', (AmpConfig::get('social')) ? 'true' : 'false');
        $xuser->addAttribute('podcastRole', (AmpConfig::get('podcast')) ? 'true' : 'false');
        $xuser->addAttribute('streamRole', 'true');
        $xuser->addAttribute('jukeboxRole', (AmpConfig::get('allow_localplay_playback') && AmpConfig::get('localplay_controller') && Access::check(AccessTypeEnum::LOCALPLAY, AccessLevelEnum::GUEST, $user->getId())) ? 'true' : 'false');
        $xuser->addAttribute('shareRole', (Preference::get_by_user($user->id, 'share')) ? 'true' : 'false');
        $xuser->addAttribute('videoConversionRole', 'false');

        return $xml;
    }

    /**
     * addUsers
     *
     * https://opensubsonic.github.io/docs/responses/users/
     * @param int[] $users
     */
    public function addUsers(SimpleXMLElement $xml, array $users): SimpleXMLElement
    {
        $xusers = $this->_addChildToResultXml($xml, 'users');
        foreach ($users as $user_id) {
            $user = new User($user_id);
            if ($user->isNew() === false) {
                $this->addUser($xusers, $user);
            }
        }

        return $xml;
    }

    /**
     * addVideoInfo
     *
     * https://opensubsonic.github.io/docs/responses/videoinfo/
     */
    public function addVideoInfo(SimpleXMLElement $xml, int $video_id): SimpleXMLElement
    {
        $xvideoinfo = $this->_addChildToResultXml($xml, 'videoInfo');
        $xvideoinfo->addAttribute('id', OpenSubsonic_Api::getVideoSubId($video_id));

        return $xml;
    }

    /**
     * addVideos
     *
     * https://opensubsonic.github.io/docs/responses/videos/
     * @param Video[] $videos
     */
    public function addVideos(SimpleXMLElement $xml, array $videos): SimpleXMLElement
    {
        $xvideos = $this->_addChildToResultXml($xml, 'videos');
        Video::build_cache(array_column($videos, 'id'));
        foreach ($videos as $video) {
            $this->_addVideo($xvideos, $video);
        }

        return $xml;
    }

    /**
     * @param array{object_type: LibraryItemEnum, object_id: int} $child
     */
    protected function _addChildObject(SimpleXMLElement $xml, array $child): void
    {
        switch ($child['object_type']) {
            case LibraryItemEnum::SONG:
                $song = new Song($child['object_id']);
                if (!$song->isNew() && $song->enabled) {
                    $this->addSong($xml, $song, 'child');
                }

                break;
            case LibraryItemEnum::VIDEO:
                $this->_addVideo($xml, new Video($child['object_id']), 'child');
                break;
            case LibraryItemEnum::PODCAST_EPISODE:
                $this->_addPodcastEpisode($xml, new Podcast_Episode($child['object_id']), 'child');
                break;
            default:
                break;
        }
    }

    /**
     * _addArtistArray
     * @param array{
     *     id: int,
     *     f_name: string,
     *     name: string,
     *     album_count: int,
     *     song_count: int,
     *     catalog_id: int,
     *     has_art: int
     * } $artist
     */
    private function _addArtistArray(SimpleXMLElement $xml, array $artist, bool $id3 = true): void
    {
        $sub_id  = OpenSubsonic_Api::getArtistSubId($artist['id']);
        $xartist = $this->_addChildToResultXml($xml, 'artist');
        $xartist->addAttribute('id', $sub_id);
        $xartist->addAttribute('name', $artist['f_name']);
        // `coverArt` and `albumCount` are `ArtistID3` only; a plain `Index` holds the `Artist` type.
        if ($id3) {
            if ($artist['has_art']) {
                $xartist->addAttribute('coverArt', $sub_id);
            }
            $xartist->addAttribute('albumCount', (string) $artist['album_count']);
            $rating = (new Rating($artist['id'], 'artist'))->get_user_rating();
            if ($rating !== null && $rating > 0) {
                $xartist->addAttribute('userRating', (string) $rating);
            }
            $sort_name = $this->openSubsonicFields->sortName($artist['name'], $artist['f_name']);
            if ($sort_name !== null) {
                $xartist->addAttribute('sortName', $sort_name);
            }
        }
        $this->_setIfStarred($xartist, 'artist', $artist['id']);

        // [OPENSUBSONIC] roles: tell an album artist apart from a song-only artist regardless of the
        // `subsonic_force_album_artist` server preference (see _addArtistRoles).
        $this->_addArtistRoles($xartist, $artist['album_count'], $artist['song_count']);
    }

    /**
     * _addArtistRoles
     *
     * Add the OpenSubsonic `roles` list as repeated <role> children: `albumartist` when the artist is
     * credited on at least one album, `artist` when credited on at least one song.
     */
    private function _addArtistRoles(SimpleXMLElement $xartist, int $album_count, int $song_count): void
    {
        if ($album_count > 0) {
            $xartist->addChild('role', 'albumartist');
        }
        if ($song_count > 0) {
            $xartist->addChild('role', 'artist');
        }
    }

    /**
     * _addBookmark
     *
     * https://opensubsonic.github.io/docs/responses/bookmark/
     */
    private function _addBookmark(SimpleXMLElement $xml, Bookmark $bookmark): void
    {
        $object = match ($bookmark->object_type) {
            'song' => new Song($bookmark->object_id),
            'video' => new Video($bookmark->object_id),
            'podcast_episode' => new Podcast_Episode($bookmark->object_id),
            default => null,
        };
        // a bookmark whose media is gone or disabled has nothing to resume
        if ($object === null || $object->isNew() || !$object->enabled) {
            return;
        }

        $xbookmark = $this->_addChildToResultXml($xml, 'bookmark');
        $xbookmark->addAttribute('position', (string) $bookmark->position);
        $xbookmark->addAttribute('username', $bookmark->getUserName());
        $xbookmark->addAttribute('comment', (string) $bookmark->comment);
        $xbookmark->addAttribute('created', date("c", $bookmark->creation_date));
        $xbookmark->addAttribute('changed', date("c", $bookmark->update_date));
        if ($object instanceof Song) {
            $this->addSong($xbookmark, $object, 'entry');
        } elseif ($object instanceof Video) {
            $this->_addVideo($xbookmark, $object, 'entry');
        } elseif ($object instanceof Podcast_Episode) {
            $this->_addPodcastEpisode($xbookmark, $object, 'entry');
        }
    }

    /**
     * _addChildArray
     * @param array{
     *     id: int,
     *     f_name: string,
     *     name: string,
     *     album_count: int,
     *     catalog_id: int,
     *     has_art: int
     * } $child
     */
    private function _addChildArray(SimpleXMLElement $xml, array $child): void
    {
        $sub_id = OpenSubsonic_Api::getArtistSubId($child['id']);
        $xchild = $this->_addChildToResultXml($xml, 'child');
        $xchild->addAttribute('id', $sub_id);
        $xchild->addAttribute('parent', OpenSubsonic_Api::getCatalogSubId($child['catalog_id']));
        $xchild->addAttribute('isDir', 'true');
        $xchild->addAttribute('title', $child['f_name']);
        $xchild->addAttribute('artist', $child['f_name']);
        if ($child['has_art']) {
            $xchild->addAttribute('coverArt', $sub_id);
        }
    }

    /**
     * A sub-folder shown as a `Child` directory stub, inside a `Directory` response
     */
    private function _addChildFolder(SimpleXMLElement $xml, Folder $folder): void
    {
        $sub_id = OpenSubsonic_Api::getFolderSubId($folder->getId());
        $xchild = $this->_addChildToResultXml($xml, 'child');
        $xchild->addAttribute('id', $sub_id);
        $xchild->addAttribute('parent', OpenSubsonic_Api::getFolderSubId($folder->parent ?? -1));
        $xchild->addAttribute('isDir', 'true');
        $xchild->addAttribute('title', (string) $folder->name);
        // a folder holding tracks is an album to the client, and getCoverArt serves it that album's art
        if ($folder->has_art() || $folder->playable) {
            $xchild->addAttribute('coverArt', $sub_id);
        }
    }

    /**
     * _addChildSong
     *
     * https://opensubsonic.github.io/docs/responses/child/
     * @param array<string, string> $attributes
     */
    private function _addChildSong(SimpleXMLElement $xml, Song $song, string $elementName, array $attributes = []): SimpleXMLElement
    {
        $sub_id    = OpenSubsonic_Api::getSongSubId($song->id);
        $subParent = OpenSubsonic_Api::getAlbumSubId($song->album);
        $xsong     = $this->_addChildToResultXml($xml, htmlspecialchars($elementName));
        $xsong->addAttribute('id', $sub_id);
        $xsong->addAttribute('parent', $subParent);
        //$xsong->addAttribute('created', );
        $xsong->addAttribute('title', (string) $song->title);
        $xsong->addAttribute('isDir', 'false');
        $xsong->addAttribute('isVideo', 'false');
        $xsong->addAttribute('type', 'music');
        $xsong->addAttribute('albumId', $subParent);
        $xsong->addAttribute('album', $song->get_album_fullname());
        $xsong->addAttribute('artistId', ($song->artist) ? OpenSubsonic_Api::getArtistSubId($song->artist) : '');
        $xsong->addAttribute('artist', $song->get_parent_fullname());
        if ($song->has_art()) {
            $art_id = (AmpConfig::get('show_song_art', false)) ? $sub_id : $subParent;
            $xsong->addAttribute('coverArt', $art_id);
        }
        $xsong->addAttribute('duration', (string) $song->time);
        $xsong->addAttribute('bitRate', (string) ((int) ($song->bitrate / 1000)));
        $rating      = new Rating($song->id, 'song');
        $user_rating = ($rating->get_user_rating() ?? 0);
        if ($user_rating > 0) {
            $xsong->addAttribute('userRating', (string) ceil($user_rating));
        }
        $avg_rating = $rating->get_average_rating();
        if ($avg_rating > 0) {
            $xsong->addAttribute('averageRating', (string) $avg_rating);
        }

        $xsong->addAttribute('playCount', (string) $song->total_count);

        $played = $this->openSubsonicFields->lastPlayed($song->last_played);
        if ($played !== null) {
            $xsong->addAttribute('played', $played);
        }

        $this->_setIfStarred($xsong, 'song', $song->id);
        if ($song->track > 0) {
            $xsong->addAttribute('track', (string) $song->track);
        }
        if ($song->year > 0) {
            $xsong->addAttribute('year', (string) $song->year);
        }
        $tags = Tag::get_object_tags('song', $song->id);
        if (!empty($tags)) {
            $xsong->addAttribute('genre', implode(',', array_column($tags, 'name')));
            foreach ($tags as $tag) {
                $xlastcat = $this->_addChildToResultXml($xsong, 'genres');
                $xlastcat->addAttribute('name', (string) $tag['name']);
            }
        }
        $xsong->addAttribute('size', (string) $song->size);
        $disk = $song->disk;
        if ($disk > 0) {
            $xsong->addAttribute('discNumber', (string) $disk);
        }
        $xsong->addAttribute('suffix', $song->type);
        $xsong->addAttribute('contentType', (string) $song->mime);
        // Always return the original filename, not the transcoded one
        $xsong->addAttribute('path', (string) $song->file);

        // These mirror OpenSubsonic_Json_Data::_getChildSong() through OpenSubsonic_Fields, so the formats cannot drift.
        $artists = [];
        foreach ($song->get_artists() as $artist_id) {
            $array     = Artist::get_name_array_by_id($artist_id);
            $artists[] = (string) $array['name'];
            $xartist   = $this->_addChildToResultXml($xsong, 'artists');
            $xartist->addAttribute('id', OpenSubsonic_Api::getArtistSubId($artist_id));
            $xartist->addAttribute('name', (string) $array['name']);
        }

        // one list per album rather than one per song
        $album_artists = $this->openSubsonicFields->songAlbumArtists($song);
        foreach ($album_artists as $album_artist) {
            $xalbumartist = $this->_addChildToResultXml($xsong, 'albumArtists');
            $xalbumartist->addAttribute('id', $album_artist['id']);
            $xalbumartist->addAttribute('name', $album_artist['name']);
        }

        $xsong->addAttribute('displayArtist', $song->get_parent_fullname());
        if ($album_artists !== []) {
            $xsong->addAttribute('displayAlbumArtist', $this->openSubsonicFields->songDisplayAlbumArtist($song));
        }

        $composer = trim((string) $song->composer);
        if ($composer !== '') {
            $xsong->addAttribute('displayComposer', $composer);
        }

        foreach ($this->openSubsonicFields->songContributors($song) as $contributor) {
            $xcontributor = $this->_addChildToResultXml($xsong, 'contributors');
            $xcontributor->addAttribute('role', $contributor['role']);
            $xartist = $this->_addChildToResultXml($xcontributor, 'artist');
            $xartist->addAttribute('id', $contributor['artist']['id']);
            $xartist->addAttribute('name', $contributor['artist']['name']);
        }

        $xsong->addAttribute('musicBrainzId', (string) $song->mbid);
        $xsong->addAttribute('mediaType', 'song');

        if ($song->rate > 0) {
            $xsong->addAttribute('samplingRate', (string) $song->rate);
        }

        if ($song->channels !== null && $song->channels > 0) {
            $xsong->addAttribute('channelCount', (string) $song->channels);
        }

        foreach ($this->openSubsonicFields->songIsrc($song) as $isrc) {
            $this->_addChildToResultXml($xsong, 'isrc', $isrc);
        }

        $bookmark_position = $this->openSubsonicFields->songBookmarkPosition($song);
        if ($bookmark_position !== null) {
            $xsong->addAttribute('bookmarkPosition', (string) $bookmark_position);
        }

        $bpm = $this->openSubsonicFields->songBpm($song);
        if ($bpm !== null) {
            $xsong->addAttribute('bpm', (string) $bpm);
        }

        foreach ($this->openSubsonicFields->songMoods($song) as $mood) {
            $this->_addChildToResultXml($xsong, 'moods', $mood);
        }

        // replayGain is required on a Child even when Ampache holds no gain tags, so the element is always added.
        $xreplaygain = $this->_addChildToResultXml($xsong, 'replayGain');
        foreach ($this->openSubsonicFields->songReplayGain($song) as $key => $value) {
            $xreplaygain->addAttribute($key, (string) $value);
        }

        if (AmpConfig::get('transcode', 'default') != 'never') {
            $cache_path     = (string) AmpConfig::get('cache_path', '');
            $cache_target   = (string) AmpConfig::get('cache_target', '');
            $file_target    = Catalog::get_cached_file($song->getId(), $song->getCatalogId(), $cache_path, $cache_target);
            $transcode_type = ($file_target !== null)
                ? $cache_target
                : Stream::get_transcode_format($song->type, null, 'api');

            if (!empty($transcode_type) && $song->type !== $transcode_type) {
                // Set transcoding information
                $xsong->addAttribute('transcodedSuffix', $transcode_type);
                $xsong->addAttribute('transcodedContentType', Song::type_to_mime($transcode_type));
            }
        }
        foreach ($attributes as $key => $value) {
            $xsong->addAttribute($key, $value);
        }

        return $xml;
    }

    /**
     * Adds a child to an existing result xml structure
     */
    private function _addChildToResultXml(SimpleXMLElement $xml, string $qualifiedName, ?string $value = null): SimpleXMLElement
    {
        /** @var SimpleXMLElement $child */
        $child = $xml->addChild($qualifiedName, $value);

        return $child;
    }

    /**
     * addDirectory_Album for subsonic album id
     */
    private function _addDirectory_Album(SimpleXMLElement $xml, Album $album): void
    {
        $album_id = $album->id;
        $xdir     = $this->_addChildToResultXml($xml, 'directory');
        $xdir->addAttribute('id', OpenSubsonic_Api::getAlbumSubId($album_id));
        $album_artist = $album->findAlbumArtist();
        if ($album_artist) {
            $xdir->addAttribute('parent', OpenSubsonic_Api::getArtistSubId($album_artist));
        } else {
            $xdir->addAttribute('parent', OpenSubsonic_Api::getCatalogSubId($album->catalog));
        }
        $xdir->addAttribute('name', $album->get_fullname());
        $this->_setIfStarred($xdir, 'album', $album->id);

        $media_ids = $this->albumRepository->getSongs($album->id);
        foreach ($media_ids as $song_id) {
            // TODO addChild || use addChildArray
            $song = new Song($song_id);
            if ($song->isNew() || !$song->enabled) {
                continue;
            }
            $this->addSong($xdir, $song, 'child');
        }
    }

    /**
     * addDirectory_Artist for subsonic artist id
     */
    private function _addDirectory_Artist(SimpleXMLElement $xml, Artist $artist): void
    {
        $artist_id = $artist->id;
        $data      = Artist::get_id_array($artist_id);
        $xdir      = $this->_addChildToResultXml($xml, 'directory');
        $xdir->addAttribute('id', OpenSubsonic_Api::getArtistSubId($artist_id));
        if ($data['catalog_id']) {
            $xdir->addAttribute('parent', OpenSubsonic_Api::getCatalogSubId($data['catalog_id']));
        }
        $xdir->addAttribute('name', (string) $data['f_name']);
        $this->_setIfStarred($xdir, 'artist', $artist_id);
        $allalbums = $this->albumRepository->getAlbumByArtist($artist_id);
        foreach ($allalbums as $album_id) {
            $album = new Album($album_id);
            if ($album->isNew()) {
                continue;
            }

            // TODO addChild || use addChildArray
            $this->addAlbum($xdir, $album, false, 'child');
        }
    }

    /**
     * addDirectory_Catalog for subsonic artist id
     */
    private function _addDirectory_Catalog(SimpleXMLElement $xml, Catalog $catalog): void
    {
        $catalog_id = $catalog->id;
        $xdir       = $this->_addChildToResultXml($xml, 'directory');
        $xdir->addAttribute('id', OpenSubsonic_Api::getCatalogSubId($catalog_id));
        $xdir->addAttribute('name', (string) $catalog->name);
        $allartists = Catalog::get_artist_arrays([$catalog_id]);
        foreach ($allartists as $artist) {
            $this->_addChildArray($xdir, $artist);
        }
    }

    /**
     * addDirectory_Folder for a real filesystem folder; -1 is the virtual root above every catalog
     */
    private function _addDirectory_Folder(SimpleXMLElement $xml, Folder $folder, int $userId = -1): void
    {
        $xdir = $this->_addChildToResultXml($xml, 'directory');
        $xdir->addAttribute('id', OpenSubsonic_Api::getFolderSubId($folder->getId()));
        if ($folder->parent !== null) {
            $xdir->addAttribute('parent', OpenSubsonic_Api::getFolderSubId($folder->parent));
        } elseif ($folder->getId() !== -1) {
            $xdir->addAttribute('parent', OpenSubsonic_Api::getCatalogSubId($folder->catalog));
        }
        $xdir->addAttribute('name', (string) $folder->name);

        $childFolderId = ($folder->getId() === -1) ? null : $folder->getId();
        $children      = $this->folderRepository->getObjects($childFolderId, $userId);
        $this->_warmChildObjectCaches($children);
        foreach ($children as $child) {
            if ($child['object_type'] === LibraryItemEnum::FOLDER) {
                $childFolder = new Folder($child['object_id']);
                if (!$childFolder->isNew()) {
                    $this->_addChildFolder($xdir, $childFolder);
                }

                continue;
            }

            $this->_addChildObject($xdir, $child);
        }
    }

    /**
     * A sub-folder shown as the `Artist` type inside an `Index`, exactly like `_addArtistArray`
     */
    private function _addFolderArray(SimpleXMLElement $xml, Folder $folder): void
    {
        $sub_id  = OpenSubsonic_Api::getFolderSubId($folder->getId());
        $xartist = $this->_addChildToResultXml($xml, 'artist');
        $xartist->addAttribute('id', $sub_id);
        $xartist->addAttribute('name', (string) $folder->name);
        if ($folder->has_art()) {
            $xartist->addAttribute('coverArt', $sub_id);
        }
    }

    /**
     * Buckets folders by the first letter of their name, same rule `_addIndex` uses for artists
     *
     * @param Folder[] $folders
     */
    private function _addFolderIndex(SimpleXMLElement $xml, array $folders): void
    {
        $xlastcat    = null;
        $sharpletter = [];
        $xlastletter = '';
        foreach ($folders as $folder) {
            $name = (string) $folder->name;
            if (strlen($name) > 0) {
                $letter = strtoupper($name[0]);
                if ($letter == 'X' || $letter == 'Y' || $letter == 'Z') {
                    $letter = 'X-Z';
                } elseif (!preg_match("/^[A-W]$/", $letter)) {
                    $sharpletter[] = $folder;
                    continue;
                }

                if ($letter != $xlastletter) {
                    $xlastletter = $letter;
                    $xlastcat    = $this->_addChildToResultXml($xml, 'index');
                    $xlastcat->addAttribute('name', $xlastletter);
                }
            }

            if ($xlastcat != null) {
                $this->_addFolderArray($xlastcat, $folder);
            }
        }

        // Always add # index at the end
        if (count($sharpletter) > 0) {
            $xsharpcat = $this->_addChildToResultXml($xml, 'index');
            $xsharpcat->addAttribute('name', '#');

            foreach ($sharpletter as $folder) {
                $this->_addFolderArray($xsharpcat, $folder);
            }
        }
    }

    /**
     * _addIgnoredArticles
     */
    private function _addIgnoredArticles(SimpleXMLElement $xml): void
    {
        $ignoredArticles = AmpConfig::get('catalog_prefix_pattern', 'The|An|A|Die|Das|Ein|Eine|Les|Le|La');
        if (!empty($ignoredArticles)) {
            $ignoredArticles = str_replace('|', ' ', $ignoredArticles);
            $xml->addAttribute('ignoredArticles', (string) $ignoredArticles);
        }
    }

    /**
     * _addIndex
     *
     * https://opensubsonic.github.io/docs/responses/index_/
     * @param array<int, array{
     *     id: int,
     *     f_name: string,
     *     name: string,
     *     album_count: int,
     *     song_count: int,
     *     catalog_id: int,
     *     has_art: int
     * }> $artists
     */
    private function _addIndex(SimpleXMLElement $xml, array $artists, bool $id3 = true): void
    {
        $this->openSubsonicFields->warmArtists(array_column($artists, 'id'));

        $xlastcat     = null;
        $sharpartists = [];
        $xlastletter  = '';
        foreach ($artists as $artist) {
            if (strlen((string) $artist['name']) > 0) {
                $letter = strtoupper((string) $artist['name'][0]);
                if ($letter == 'X' || $letter == 'Y' || $letter == 'Z') {
                    $letter = 'X-Z';
                } elseif (!preg_match("/^[A-W]$/", $letter)) {
                    $sharpartists[] = $artist;
                    continue;
                }

                if ($letter != $xlastletter) {
                    $xlastletter = $letter;
                    $xlastcat    = $this->_addChildToResultXml($xml, 'index');
                    $xlastcat->addAttribute('name', $xlastletter);
                }
            }

            if ($xlastcat != null) {
                $this->_addArtistArray($xlastcat, $artist, $id3);
            }
        }

        // Always add # index at the end
        if (count($sharpartists) > 0) {
            $xsharpcat = $this->_addChildToResultXml($xml, 'index');
            $xsharpcat->addAttribute('name', '#');

            foreach ($sharpartists as $artist) {
                $this->_addArtistArray($xsharpcat, $artist, $id3);
            }
        }
    }

    /**
     * _addInternetRadioStation
     *
     * https://opensubsonic.github.io/docs/responses/internetradiostation/
     */
    private function _addInternetRadioStation(SimpleXMLElement $xml, Live_Stream $radio): void
    {
        $sub_id = OpenSubsonic_Api::getLiveStreamSubId($radio->id);
        $xradio = $this->_addChildToResultXml($xml, 'internetRadioStation');
        $xradio->addAttribute('id', $sub_id);
        $xradio->addAttribute('name', (string) $radio->name);
        $xradio->addAttribute('streamUrl', (string) $radio->url);
        $xradio->addAttribute('homePageUrl', (string) $radio->site_url);
        if ($radio->has_art()) {
            $xradio->addAttribute('coverArt', $sub_id);
        }
    }

    /**
     * _addMessage
     *
     * A chatMessage.
     * https://opensubsonic.github.io/docs/responses/chatmessage/
     */
    private function _addMessage(SimpleXMLElement $xml, PrivateMsg $message): void
    {
        $user = new User($message->getSenderUserId());
        if ($user->isNew()) {
            return;
        }

        $xbookmark = $this->_addChildToResultXml($xml, 'chatMessage');
        if ($user->fullname_public) {
            $xbookmark->addAttribute('username', (string) $user->fullname);
        } else {
            $xbookmark->addAttribute('username', (string) $user->username);
        }
        $xbookmark->addAttribute('time', (string) ($message->getCreationDate() * 1000));
        $xbookmark->addAttribute('message', $message->getMessage());
    }

    /**
     * Buckets folders and fallback artists together by the first letter of their name, so a catalog
     * with no folder tree of its own still appears under the right letter instead of being left out
     *
     * @param Folder[] $folders
     * @param array<int, array{
     *     id: int,
     *     f_name: string,
     *     name: string,
     *     album_count: int,
     *     song_count: int,
     *     catalog_id: int,
     *     has_art: int
     * }> $artists
     */
    private function _addMixedIndex(SimpleXMLElement $xml, array $folders, array $artists): void
    {
        $items = array_merge(
            array_map(static fn(Folder $folder): array => ['name' => (string) $folder->name, 'folder' => $folder], $folders),
            array_map(static fn(array $artist): array => ['name' => (string) $artist['name'], 'artist' => $artist], $artists),
        );
        usort($items, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        $xlastcat    = null;
        $sharpitems  = [];
        $xlastletter = '';
        foreach ($items as $item) {
            if (strlen($item['name']) > 0) {
                $letter = strtoupper($item['name'][0]);
                if ($letter == 'X' || $letter == 'Y' || $letter == 'Z') {
                    $letter = 'X-Z';
                } elseif (!preg_match("/^[A-W]$/", $letter)) {
                    $sharpitems[] = $item;
                    continue;
                }

                if ($letter != $xlastletter) {
                    $xlastletter = $letter;
                    $xlastcat    = $this->_addChildToResultXml($xml, 'index');
                    $xlastcat->addAttribute('name', $xlastletter);
                }
            }

            if ($xlastcat != null) {
                $this->_addMixedIndexItem($xlastcat, $item);
            }
        }

        // Always add # index at the end
        if (count($sharpitems) > 0) {
            $xsharpcat = $this->_addChildToResultXml($xml, 'index');
            $xsharpcat->addAttribute('name', '#');

            foreach ($sharpitems as $item) {
                $this->_addMixedIndexItem($xsharpcat, $item);
            }
        }
    }

    /**
     * @param array{name: string, folder?: Folder, artist?: array{
     *     id: int,
     *     f_name: string,
     *     name: string,
     *     album_count: int,
     *     song_count: int,
     *     catalog_id: int,
     *     has_art: int
     * }} $item
     */
    private function _addMixedIndexItem(SimpleXMLElement $xml, array $item): void
    {
        if (isset($item['folder'])) {
            $this->_addFolderArray($xml, $item['folder']);

            return;
        }

        if (isset($item['artist'])) {
            $this->_addArtistArray($xml, $item['artist'], false);
        }
    }

    /**
     * _addPlaylist_Playlist
     *
     * https://opensubsonic.github.io/docs/responses/playlist/
     * https://opensubsonic.github.io/docs/responses/playlistwithsongs/
     */
    private function _addPlaylist_Playlist(SimpleXMLElement $xml, Playlist $playlist, User $user, bool $songs = false): SimpleXMLElement
    {
        $sub_id    = OpenSubsonic_Api::getPlaylistSubId($playlist->id);
        // the stored totals, the same source the smartlists in this class already serve: a page of
        // playlists used to pay two joined queries per row for these two numbers
        $songcount = (int) $playlist->last_count;
        $duration  = (int) $playlist->last_duration;
        $xplaylist = $this->_addChildToResultXml($xml, 'playlist');
        $xplaylist->addAttribute('id', $sub_id);
        $xplaylist->addAttribute('name', (string) $playlist->get_fullname());
        $xplaylist->addAttribute('owner', (string) $playlist->username);
        $xplaylist->addAttribute('public', ($playlist->type != 'private') ? 'true' : 'false');
        $xplaylist->addAttribute('songCount', (string) $songcount);
        $xplaylist->addAttribute('duration', (string) $duration);
        $xplaylist->addAttribute('created', date('c', $playlist->date));
        $xplaylist->addAttribute('changed', date('c', (int) $playlist->last_update));
        if ($playlist->has_art()) {
            $xplaylist->addAttribute('coverArt', $sub_id);
        }

        $readonly = 'true';
        if ($playlist->has_access($user)) {
            $readonly = 'false';
        }
        $xplaylist->addAttribute('readonly', $readonly);

        foreach ($this->openSubsonicFields->allowedUsers($playlist) as $allowed_user) {
            $this->_addChildToResultXml($xplaylist, 'allowedUser', $allowed_user);
        }

        try {
            $date = new DateTime(date("Y-m-d H:i:s", time() + 300));
            $date->setTimezone(new DateTimeZone('UTC'));
            $xplaylist->addAttribute('validUntil', $date->format('c'));
        } catch (Exception $error) {
            debug_event(self::class, 'DateTime error: ' . $error->getMessage(), 3);
        }
        if ($songs) {
            $allsongs = $playlist->get_songs();
            Song::build_cache($allsongs);
            foreach ($allsongs as $song_id) {
                $song = new Song($song_id);
                if ($song->isNew() || !$song->enabled) {
                    continue;
                }
                $this->addSong($xplaylist, $song, 'entry');
            }
        }

        return $xml;
    }

    /**
     * _addPlaylist_Search
     *
     * https://opensubsonic.github.io/docs/responses/playlist/
     * https://opensubsonic.github.io/docs/responses/playlistwithsongs/
     */
    private function _addPlaylist_Search(SimpleXMLElement $xml, Search $search, bool $songs = false): SimpleXMLElement
    {
        $sub_id    = OpenSubsonic_Api::getSmartPlaylistSubId($search->id);
        $xplaylist = $this->_addChildToResultXml($xml, 'playlist');
        $xplaylist->addAttribute('id', $sub_id);
        $xplaylist->addAttribute('name', (string) $search->get_fullname());
        $xplaylist->addAttribute('owner', (string) $search->username);
        $xplaylist->addAttribute('public', ($search->type != 'private') ? 'true' : 'false');
        if ($songs) {
            $allitems  = $search->get_items();
            $songcount = count($allitems);
            $duration  = ($songcount > 0) ? Search::get_total_duration($allitems) : 0;
        } else {
            $allitems = [];
            // both are integers in the schema, so an unset counter must serialize as 0 rather than ''
            $songcount = (int) $search->last_count;
            $duration  = (int) $search->last_duration;
        }
        $xplaylist->addAttribute('songCount', (string) $songcount);
        $xplaylist->addAttribute('duration', (string) $duration);
        $xplaylist->addAttribute('created', date('c', $search->date));
        $xplaylist->addAttribute('changed', date('c', time()));
        $xplaylist->addAttribute('coverArt', $sub_id);
        // updatePlaylist refuses a smartlist
        $xplaylist->addAttribute('readonly', 'true');

        try {
            $date = new DateTime(date("Y-m-d H:i:s", time() + 300));
            $date->setTimezone(new DateTimeZone('UTC'));
            $xplaylist->addAttribute('validUntil', $date->format('c'));
        } catch (Exception $error) {
            debug_event(self::class, 'DateTime error: ' . $error->getMessage(), 3);
        }

        foreach ($allitems as $item) {
            $song = new Song((int) $item['object_id']);
            if ($song->isNew() || !$song->enabled) {
                continue;
            }
            $this->addSong($xplaylist, $song, 'entry');
        }

        return $xml;
    }

    /**
     * _addPodcastEpisode
     *
     * A Child plus `channelId`, `description`, `publishDate`, `status` and `streamId`.
     *
     * https://opensubsonic.github.io/docs/responses/podcastepisode/
     */
    private function _addPodcastEpisode(SimpleXMLElement $xml, Podcast_Episode $episode, string $elementName = 'episode'): void
    {
        if ($episode->isNew()) {
            return;
        }

        $sub_id    = OpenSubsonic_Api::getPodcastEpisodeSubId($episode->id);
        $subParent = OpenSubsonic_Api::getPodcastSubId($episode->podcast);
        $xepisode  = $this->_addChildToResultXml($xml, htmlspecialchars($elementName));
        $xepisode->addAttribute('id', $sub_id);
        $xepisode->addAttribute('channelId', $subParent);
        $xepisode->addAttribute('title', (string) $episode->get_fullname());
        $xepisode->addAttribute('album', $episode->getPodcastName());
        $xepisode->addAttribute('description', $episode->get_description());
        $xepisode->addAttribute('duration', (string) $episode->time);
        $xepisode->addAttribute('isDir', "false");
        $xepisode->addAttribute('isVideo', "false");
        $xepisode->addAttribute('type', 'podcast');
        $xepisode->addAttribute('publishDate', $episode->getPubDate()->format(DATE_ATOM));
        $xepisode->addAttribute('status', (string) $episode->state);
        $xepisode->addAttribute('parent', $subParent);
        if ($episode->has_art()) {
            $xepisode->addAttribute('coverArt', $subParent);
        }
        $xepisode->addAttribute('bitRate', (string) ((int) ($episode->bitrate / 1000)));

        // Episodes are rarely tagged, so the long standing "Podcast" genre remains the fallback when none are set.
        $tags = Tag::get_object_tags('podcast_episode', $episode->id);
        if (!empty($tags)) {
            $xepisode->addAttribute('genre', implode(',', array_column($tags, 'name')));
            foreach ($tags as $tag) {
                $xlastcat = $this->_addChildToResultXml($xepisode, 'genres');
                $xlastcat->addAttribute('name', (string) $tag['name']);
            }
        } else {
            $xepisode->addAttribute('genre', "Podcast");
        }

        $rating      = new Rating($episode->id, 'podcast_episode');
        $user_rating = ($rating->get_user_rating() ?? 0);
        if ($user_rating > 0) {
            $xepisode->addAttribute('userRating', (string) ceil($user_rating));
        }
        $avg_rating = $rating->get_average_rating();
        if ($avg_rating > 0) {
            $xepisode->addAttribute('averageRating', (string) $avg_rating);
        }

        $xepisode->addAttribute('playCount', (string) $episode->total_count);

        $played = $this->openSubsonicFields->lastPlayed($episode->last_played);
        if ($played !== null) {
            $xepisode->addAttribute('played', $played);
        }

        $xepisode->addAttribute('created', date("Y-m-d\TH:i:s\Z", $episode->addition_time));

        $this->_setIfStarred($xepisode, 'podcast_episode', $episode->id);

        if ($episode->file) {
            $xepisode->addAttribute('streamId', $sub_id);
            $xepisode->addAttribute('size', (string) $episode->size);
            $xepisode->addAttribute('suffix', $episode->type);
            $xepisode->addAttribute('contentType', (string) $episode->mime);
            // Create a clean fake path instead of song real file path to have better offline mode storage on Subsonic clients
            $path = basename($episode->file);
            $xepisode->addAttribute('path', $path);
        }
    }

    /**
     * _addShare
     *
     * https://opensubsonic.github.io/docs/responses/share/
     */
    private function _addShare(SimpleXMLElement $xml, Share $share): void
    {
        $xshare = $this->_addChildToResultXml($xml, 'share');
        $xshare->addAttribute('id', OpenSubsonic_Api::getShareSubId($share->id));
        $xshare->addAttribute('url', (string) $share->public_url);
        $xshare->addAttribute('description', (string) $share->description);
        $user = new User($share->user);
        $xshare->addAttribute('username', (string) $user->username);
        $xshare->addAttribute('created', date('c', $share->creation_date));
        if ($share->lastvisit_date > 0) {
            $xshare->addAttribute('lastVisited', date('c', $share->lastvisit_date));
        }
        if ($share->expire_days > 0) {
            $xshare->addAttribute('expires', date('c', $share->creation_date + ($share->expire_days * 86400)));
        }
        $xshare->addAttribute('visitCount', (string) $share->counter);

        if ($share->object_type == 'song') {
            $song = new Song($share->object_id);
            if ($song->isNew() === false && $song->enabled) {
                $this->addSong($xshare, $song, 'entry');
            }
        } elseif ($share->object_type == 'playlist') {
            $playlist = new Playlist($share->object_id);
            $songs    = $playlist->get_songs();
            Song::build_cache($songs);
            foreach ($songs as $song_id) {
                $song = new Song($song_id);
                if ($song->isNew() || !$song->enabled) {
                    continue;
                }
                $this->addSong($xshare, $song, 'entry');
            }
        } elseif ($share->object_type == 'album') {
            $songs = $this->songRepository->getByAlbum($share->object_id);
            Song::build_cache($songs);
            foreach ($songs as $song_id) {
                $song = new Song($song_id);
                if ($song->isNew() || !$song->enabled) {
                    continue;
                }
                $this->addSong($xshare, $song, 'entry');
            }
        }
    }

    /**
     * _addVideo
     *
     * https://opensubsonic.github.io/docs/responses/child/
     */
    private function _addVideo(SimpleXMLElement $xml, Video $video, string $elementName = 'video'): void
    {
        if ($video->isNew()) {
            return;
        }

        $sub_id    = OpenSubsonic_Api::getVideoSubId($video->id);
        $subParent = OpenSubsonic_Api::getCatalogSubId($video->catalog);
        $xvideo    = $this->_addChildToResultXml($xml, htmlspecialchars($elementName));
        $xvideo->addAttribute('id', $sub_id);
        $xvideo->addAttribute('parent', $subParent);
        $xvideo->addAttribute('title', $video->getFileName());
        $xvideo->addAttribute('isDir', 'false');
        if ($video->has_art()) {
            $xvideo->addAttribute('coverArt', $sub_id);
        }
        $xvideo->addAttribute('isVideo', 'true');
        $xvideo->addAttribute('type', 'video');
        $xvideo->addAttribute('duration', (string) $video->time);
        $xvideo->addAttribute('bitRate', (string) ((int) ($video->bitrate / 1000)));
        if (isset($video->year) && $video->year > 0) {
            $xvideo->addAttribute('year', (string) $video->year);
        }
        $tags = Tag::get_object_tags('video', $video->id);
        if (!empty($tags)) {
            $xvideo->addAttribute('genre', implode(',', array_column($tags, 'name')));
            foreach ($tags as $tag) {
                $xlastcat = $this->_addChildToResultXml($xvideo, 'genres');
                $xlastcat->addAttribute('name', (string) $tag['name']);
            }
        }
        $xvideo->addAttribute('size', (string) $video->size);
        $xvideo->addAttribute('suffix', $video->type);
        $xvideo->addAttribute('contentType', (string) $video->mime);
        // Create a clean fake path instead of song real file path to have better offline mode storage on Subsonic clients
        $path = basename($video->file ?? '');
        $xvideo->addAttribute('path', $path);

        // The source dimensions, so a client can decide for itself whether a transcode would downscale the video.
        if ($video->resolution_x > 0 && $video->resolution_y > 0) {
            $xvideo->addAttribute('originalWidth', (string) $video->resolution_x);
            $xvideo->addAttribute('originalHeight', (string) $video->resolution_y);
        }

        $rating      = new Rating($video->id, 'video');
        $user_rating = ($rating->get_user_rating() ?? 0);
        if ($user_rating > 0) {
            $xvideo->addAttribute('userRating', (string) ceil($user_rating));
        }
        $avg_rating = $rating->get_average_rating();
        if ($avg_rating > 0) {
            $xvideo->addAttribute('averageRating', (string) $avg_rating);
        }

        $xvideo->addAttribute('playCount', (string) $video->total_count);

        $played = $this->openSubsonicFields->lastPlayed($video->last_played);
        if ($played !== null) {
            $xvideo->addAttribute('played', $played);
        }

        $xvideo->addAttribute('created', date("Y-m-d\TH:i:s\Z", (int) $video->addition_time));

        $this->_setIfStarred($xvideo, 'video', $video->id);
        // Set transcoding information if required
        $transcode_cfg = AmpConfig::get('transcode', 'default');
        $valid_types   = Stream::get_stream_types_for_type($video->type, 'api');
        if ($transcode_cfg == 'always' || ($transcode_cfg != 'never' && !in_array('native', $valid_types))) {
            $transcode_settings = $video->get_transcode_settings(null, 'api');
            if (!empty($transcode_settings['format'])) {
                $transcode_type = $transcode_settings['format'];
                $xvideo->addAttribute('transcodedSuffix', (string) $transcode_type);
                $xvideo->addAttribute('transcodedContentType', Video::type_to_mime($transcode_type));
            }
        }
    }

    /**
     * _createFailedResponse
     *
     * https://opensubsonic.github.io/docs/responses/subsonic-response/
     */
    private function _createFailedResponse(string $function = ''): SimpleXMLElement
    {
        $response = $this->_createResponse('failed');
        debug_event(self::class, 'API fail in function ' . $function . '-' . OpenSubsonic_Api::API_VERSION, 3);

        return $response;
    }

    /**
     * _createResponse
     *
     * Common answer wrapper.
     * https://opensubsonic.github.io/docs/responses/subsonicresponse/
     */
    private function _createResponse(string $status = 'ok'): SimpleXMLElement
    {
        $response = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><subsonic-response/>');
        $response->addAttribute('xmlns', 'http://subsonic.org/restapi');
        $response->addAttribute('status', $status);
        $response->addAttribute('version', OpenSubsonic_Api::API_VERSION);
        $response->addAttribute('type', 'ampache');
        $response->addAttribute('serverVersion', AmpConfig::get('version'));
        $response->addAttribute('openSubsonic', "1");

        return $response;
    }

    /**
     * _createSuccessResponse
     *
     * https://opensubsonic.github.io/docs/responses/subsonicresponse/
     */
    private function _createSuccessResponse(string $function = ''): SimpleXMLElement
    {
        $response = $this->_createResponse();
        debug_event(self::class, 'API success in function ' . $function . '-' . OpenSubsonic_Api::API_VERSION, 5);

        return $response;
    }

    /**
     * _setIfStarred
     */
    private function _setIfStarred(SimpleXMLElement $xml, string $objectType, int $object_id): void
    {
        if (InterfaceImplementationChecker::is_library_item($objectType)) {
            if (AmpConfig::get('ratings')) {
                $starred = new Userflag($object_id, $objectType);
                $result  = $starred->get_flag(null, true);
                if (is_array($result)) {
                    $xml->addAttribute('starred', date("Y-m-d\TH:i:s\Z", $result[1]));
                }
            }
        }
    }

    /**
     * @param array<int, array{object_type: LibraryItemEnum, object_id: int}> $children
     */
    private function _warmChildObjectCaches(array $children): void
    {
        $songIds = [];
        foreach ($children as $child) {
            if ($child['object_type'] === LibraryItemEnum::SONG) {
                $songIds[] = $child['object_id'];
            }
        }

        if ($songIds === []) {
            return;
        }

        Song::build_cache($songIds);
        Rating::build_cache('song', $songIds);
        Userflag::build_cache('song', $songIds);
        Tag::build_object_tag_cache('song', $songIds);
    }
}
