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

namespace Ampache\Module\Playback;

use Ampache\Config\AmpConfig;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Catalog\Catalog_remote;
use Ampache\Module\Catalog\Catalog_subsonic;
use Ampache\Module\Util\InterfaceImplementationChecker;
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Repository\Model\Live_Stream;
use Ampache\Repository\Model\LyricsSourceEnum;
use Ampache\Repository\Model\Media;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Song_Preview;
use Ampache\Repository\Model\Video;

class WebPlayer
{
    /**
     * Get add_media javascript. $autoPlay plays the first item immediately instead of only previewing it,
     * so a random/democratic placeholder resolves its stream once rather than once per trigger.
     */
    public static function add_media_js(Stream_Playlist $playlist, string $callback_container = '', bool $autoPlay = false): string
    {
        $transcode_cfg = AmpConfig::get('transcode', 'default');
        $addjs         = "";
        $first         = true;
        foreach ($playlist->urls as $item) {
            if ($item->type == 'broadcast') {
                $addjs .= $callback_container . "startBroadcastListening('" . $item->url . "');";
                break;
            }

            $playNow = ($first && $autoPlay) ? ', true' : '';
            $addjs .= $callback_container . "addMedia(" . self::get_media_js_param($item, (string) $transcode_cfg) . $playNow . ");";
            $first = false;
        }

        return $addjs;
    }

    /**
     * Check if we can transcode this file type
     * @param array{
     *     real: string,
     *     player: string,
     * } $types
     */
    public static function can_transcode(
        string $media_type,
        string $file_type,
        array  $types,
        string $transcode_cfg,
        string $force_type = '',
    ): bool {
        $transcode = false;

        // Check transcode is required
        $valid_types = Stream::get_stream_types_for_type($file_type);
        if (($transcode_cfg === 'always' || $force_type !== '' && $force_type !== '0' || !in_array('native', $valid_types) || $types['real'] != $file_type) && ($transcode_cfg === 'always' || $transcode_cfg !== 'never' && in_array('transcode', $valid_types))) {
            // Transcode forced from client side
            if ($force_type !== '' && $force_type !== '0' && AmpConfig::get('transcode_player_customize')) {
                debug_event(self::class, sprintf('Forcing type to {%s}', $force_type), 5);
                // Transcode only if excepted type available
                $transcode_settings = Stream::get_transcode_settings_for_media($file_type, $force_type, 'webplayer', $media_type);
                if ($transcode_settings !== []) {
                    $transcode = true;
                }
            }

            // Transcode is not forced, transcode only if required
            if (!$transcode && ($transcode_cfg === 'always' || !in_array('native', $valid_types))) {
                $transcode_settings = Stream::get_transcode_settings_for_media($file_type, $force_type, 'webplayer', $media_type);
                if ($transcode_settings !== []) {
                    $transcode = true;
                }
            }
        }

        return $transcode;
    }

    /**
     * Get media javascript parameters.
     */
    public static function get_media_js_param(
        Stream_Url $item,
        string $transcode_cfg,
        string $force_type = '',
    ): string {
        $json = [];
        foreach (['title', 'author'] as $member) {
            $kmember = $member === "author" ? "artist" : $member;

            $json[$kmember] = $item->$member;
        }

        $url_data = Stream_Url::parse($item->url);
        $types    = self::get_types($item, $url_data, $transcode_cfg, $force_type);
        $url      = $url_data['base_url'];
        $media    = self::get_media_object($url_data);
        // marks the stream as the web player's own, which holds back the scrobble until the skip timer has passed
        if (str_contains($url, '/play/') && !array_key_exists('player', $url_data)) {
            $url .= '&player=webplayer';
        }

        // stream urls that don't send a type (democratic playlists)
        $item->type = (empty($item->type) && !empty($url_data['type']))
            ? $url_data['type']
            : $item->type;

        //debug_event(self::class, "get_media_js_param: " . print_r($item, true), 3);
        if ($media != null) {
            /** @var Live_Stream|Podcast_Episode|Song|Song_Preview|Video $media */
            if ($url_data['type'] == 'song' && $media instanceof Song) {
                $json['artist_id'] = $media->artist;
                if (AmpConfig::get('album_group')) {
                    $json['album_id'] = $media->album;
                } else {
                    $json['albumdisk_id'] = $media->album_disk;
                }

                $json['album_name'] = $media->get_album_disk_fullname();
                // get replaygain from the song_data table
                $media->fill_ext_info(Song::PARTIAL_FILTER);
                $json['replaygain_track_gain'] = $media->replaygain_track_gain;
                $json['replaygain_track_peak'] = $media->replaygain_track_peak;
                $json['replaygain_album_gain'] = $media->replaygain_album_gain;
                $json['replaygain_album_peak'] = $media->replaygain_album_peak;
                $json['r128_track_gain']       = $media->r128_track_gain;
                $json['r128_album_gain']       = $media->r128_album_gain;
                $json['duration']              = $media->time;
                $json['has_lyrics']            = $media->lyrics_source instanceof LyricsSourceEnum;
            }

            $json['media_id']   = $media->id;
            $json['media_type'] = $url_data['type'];
            $json['remote']     = self::is_remote_media($media);
        } else {
            // items like live streams need to keep an id for us as well
            switch ($item->type) {
                case 'live_stream':
                    $regex           = "/radio=(\\d*)/";
                    $types['player'] = $item->codec;
                    break;
                case 'democratic':
                    $regex           = "/demo_id=(\\d*)/";
                    $types['player'] = 'mp3';
                    break;
                case 'random':
                    $regex           = "/random_id=(\\d*)/";
                    $types['player'] = 'mp3';
                    break;
                default:
                    $regex = "/" . $item->type . "=([0-9]*)/";
                    break;
            }

            if (!empty($item->info_url)) {
                preg_match($regex, $item->info_url, $matches);
                $json['media_id'] = $matches[1] ?? null;
            }

            if (!empty($url)) {
                preg_match($regex, $item->url, $matches);
                $json['media_id'] = $matches[1] ?? null;
            }

            $json['media_type'] = $item->type;
            // a station always redirects to its stream url; democratic/random resolve to another play url whose remoteness isn't known yet
            $json['remote'] = ($item->type === 'live_stream');
        }

        $json['filetype'] = $types['player'];
        $json['url']      = $url;
        if ($item->image_url) {
            $json['poster'] = $item->image_url;
        }

        //debug_event(self::class, "get_media_js_param: " . print_r($json, true), 3);

        // the object sits inside a script block, where a `<` in a title would be read as html
        return json_encode($json, JSON_HEX_TAG) ?: '';
    }

    /**
     * Check if the playlist is a video playlist.
     * @param array<string, string> $urlinfo
     */
    public static function get_media_object(array $urlinfo): ?Media
    {
        if (array_key_exists('id', $urlinfo) && InterfaceImplementationChecker::is_media($urlinfo['type'])) {
            $className = ObjectTypeToClassNameMapper::map($urlinfo['type']);
            /** @var Media $media */
            $media = new $className((int) $urlinfo['id']);

            return $media;
        }

        if (array_key_exists('id', $urlinfo) && $urlinfo['type'] == 'song_preview') {
            return new Song_Preview((int) $urlinfo['id']);
        }

        return null;
    }

    /**
     * Check if the playlist is a video playlist.
     * @param array<string, string> $urlinfo
     * @param array{
     *     real: string,
     *     player: string,
     * } $types
     * @return array{
     *     real: string,
     *     player: string,
     * }
     */
    public static function get_media_types(array $urlinfo, array $types, string $file_type, bool $transcode): array
    {
        $types['real'] = ($transcode)
            ? Stream::get_transcode_format($file_type, null, 'webplayer', $urlinfo['type']) ?? $file_type
            : $file_type;

        if (in_array($urlinfo['type'], ['song', 'podcast_episode', 'live_stream'], true)) {
            if (in_array($types['real'], ["ogg", "vorbis", "opus", "opus_rg", "opus_car"], true)) {
                $types['player'] = "oga";
            } elseif (in_array($types['real'], ["mp4", "aac"], true)) {
                $types['player'] = "m4a";
            } elseif ($types['real'] == "mp3_rg" || $types['real'] == "mp3_car") {
                $types['player'] = "mp3";
            }
        }

        if ($urlinfo['type'] == 'video') {
            if ($types['real'] == "ogg") {
                $types['player'] = "ogv";
            } elseif ($types['real'] == "webm") {
                $types['player'] = "webmv";
            } elseif ($types['real'] == "mp4") {
                $types['player'] = "m4v";
            }
        }

        return $types;
    }

    /**
     * Check if the playlist is a democratic playlist.
     */
    public static function is_playlist_democratic(Stream_Playlist $playlist): bool
    {
        return ($playlist->urls !== [] && $playlist->urls[0]->title == "Democratic");
    }

    /**
     * Check if the playlist is a random playlist.
     */
    public static function is_playlist_random(Stream_Playlist $playlist): bool
    {
        return ($playlist->urls !== [] && $playlist->urls[0]->title == "Random");
    }

    /**
     * Check if the playlist is a video playlist.
     */
    public static function is_playlist_video(Stream_Playlist $playlist): bool
    {
        return ($playlist->urls !== [] && $playlist->urls[0]->type == "video");
    }

    /**
     * Get play_next javascript.
     */
    public static function play_next_js(Stream_Playlist $playlist, string $callback_container = ''): string
    {
        $transcode_cfg = AmpConfig::get('transcode', 'default');
        $addjs         = "";
        // play next for groups of items needs to be reversed to be in correct order
        foreach (array_reverse($playlist->urls) as $item) {
            if ($item->type == 'broadcast') {
                $addjs .= $callback_container . "startBroadcastListening('" . $item->url . "');";
                break;
            }

            $addjs .= $callback_container . "playNext(" . self::get_media_js_param($item, (string) $transcode_cfg) . ");";
        }

        return $addjs;
    }

    /**
     * Get types information for an item.
     * @param array<string, string> $urlinfo
     * @return array{
     *     real: string,
     *     player: string,
     * }
     */
    protected static function get_types(
        Stream_Url $item,
        array $urlinfo,
        string $transcode_cfg,
        string $force_type = '',
    ): array {
        $types = ['real' => 'mp3', 'player' => ''];

        if ($item->codec && array_key_exists('type', $urlinfo)) {
            $transcode = self::can_transcode($urlinfo['type'], $item->codec, $types, $transcode_cfg, $force_type);
            $types     = self::get_media_types($urlinfo, $types, $item->codec, $transcode);
        } elseif (($media = self::get_media_object($urlinfo)) instanceof Media) {
            /** @var Video|Podcast_Episode|Song|Song_Preview $media */
            $transcode = self::can_transcode(strtolower($media::class), $media->type, $types, $transcode_cfg, $force_type);
            $types     = self::get_media_types($urlinfo, $types, $media->type, $transcode);
        } elseif ($item->type == 'live_stream') {
            $types['real'] = $item->codec;
            if ($types['real'] == "ogg" || $types['real'] == "opus") {
                $types['player'] = "oga";
            }
        } else {
            $ext = pathinfo($item->url, PATHINFO_EXTENSION);
            if (!empty($ext)) {
                $types['real'] = (string) $ext;
            }
        }

        if (!$types['player']) {
            $types['player'] = (string) $types['real'];
        }

        return $types;
    }

    /**
     * Whether $media streams from somewhere other than this Ampache server (so PlayAction proxies or
     * redirects it), which the web player must know before ever routing it through the shared Web Audio
     * graph: a cross-origin resource plays silently there, and stays silent for the life of the shared
     * audio element even after switching back to local media.
     */
    protected static function is_remote_media(Media $media): bool
    {
        if ($media instanceof Live_Stream || $media instanceof Song_Preview) {
            return true;
        }

        if (($media instanceof Song || $media instanceof Podcast_Episode || $media instanceof Video) && $media->catalog) {
            $catalog = Catalog::create_from_id($media->catalog);

            return ($catalog instanceof Catalog_remote || $catalog instanceof Catalog_subsonic);
        }

        return false;
    }
}
