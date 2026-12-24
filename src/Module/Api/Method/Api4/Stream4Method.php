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

namespace Ampache\Module\Api\Method\Api4;

use Ampache\Module\Api\Api4;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\MediaVisibilityTrait;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Playback\Stream;
use Ampache\Module\System\Session;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

final class Stream4Method implements MethodInterface
{
    use MediaVisibilityTrait;

    public const string ACTION = 'stream';

    /**
     * stream
     * MINIMUM_API_VERSION=400001
     *
     * Streams a given media file.
     * Takes the file id in parameter with optional max bit rate, file format, time offset, size and estimate content length option.
     *
     * id = (string) $song_id|$podcast_episode_id
     * type = (string) 'song'|'podcast'
     * bitrate = (integer) max bitrate for transcoding in bits per second (e.g. 192000 = 192 kbps)
     * format = (string) 'mp3'|'ogg', etc use 'raw' to skip transcoding SONG ONLY
     * offset = (integer) time offset in seconds
     * length = (integer) 0,1 // ask for an estimated Content-Length; unreliable unless the transcode is cached
     *
     * @param array{
     *     id: string,
     *     type: string,
     *     bitrate?: int,
     *     format?: string,
     *     offset?: int,
     *     length?: int,
     *     stats?: string,
     *     api_format: string,
     *     auth: string,
     * } $input
     * @param 4 $apiVersion
     */
    public function handle(
        GatekeeperInterface $gatekeeper,
        ResponseInterface $response,
        ApiOutputInterface $output,
        array $input,
        User $user,
        int $apiVersion,
    ): ResponseInterface {
        if (!Api4::check_parameter($input, ['id', 'type'], self::ACTION)) {
            return $response;
        }
        $fileid = (int) $input['id'];
        $type   = $input['type'];

        $maxBitRate    = (int) ($input['bitrate'] ?? 0);
        $format        = $input['format'] ?? null; // mp3, flv or raw
        $transcode_to  = $format && $format != 'raw';
        $timeOffset    = $input['offset'] ?? null;
        $contentLength = (int) ($input['length'] ?? 0); // Force content-length guessing if transcode

        $params = '&client=api';
        if ($contentLength == 1) {
            $params .= '&content_length=required';
        }
        if ($transcode_to && $type == 'song') {
            $params .= '&transcode_to=' . $format;
        }
        if ($maxBitRate > 0 && $type == 'song') {
            $params .= '&bitrate=' . $maxBitRate;
        }
        if ($timeOffset) {
            $params .= '&frame=' . $timeOffset;
        }

        $params .= Stream::get_user_session_param($user);

        $url = '';
        if ($type == 'song') {
            $media = new Song($fileid);
            $url   = $this->isMediaVisible($media, $user) ? $media->play_url($params, 'api', false, $user->id, $user->streamtoken) : '';
        }
        if ($type == 'podcast') {
            $media = new Podcast_Episode($fileid);
            $url   = $this->isMediaVisible($media, $user) ? $media->play_url($params, 'api', false, $user->id, $user->streamtoken) : '';
        }
        if (!empty($url)) {
            Session::extend($input['auth'], 'api');
            header('Location: ' . str_replace(':443/play', '/play', $url));

            return $response->withStatus(302);
        }
        Api4::message('error', 'failed to create: ' . $url, '400', $input['api_format']);

        return $response;
    }
}
