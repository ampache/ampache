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

namespace Ampache\Module\Api\Subsonic\Handler;

use Ampache\Config\AmpConfig;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Api;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Api\SubsonicApiApplication;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Playback\Localplay\LocalPlay;
use Ampache\Module\Playback\Stream;
use Ampache\Module\Playback\Stream_Url;
use Ampache\Module\Playback\User_Playlist;
use Ampache\Module\Statistics\Stats;
use Ampache\Repository\Model\Media;
use Ampache\Repository\Model\ShownItemInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;

final class PlaybackStateHandler implements PlaybackStateHandlerInterface
{
    public function __construct(
        private readonly SubsonicResponseHandlerInterface $responseHandler,
        private readonly Subsonic_Json_Data $subsonicJsonData,
        private readonly Subsonic_Xml_Data $subsonicXmlData,
    ) {}

    /**
     * Whether the client reports a finished stream rather than a now playing notification.
     *
     * The parameter is optional, and its absence means a submission: `docs/openapi-opensubsonic.json` gives it
     * `"default": true`, so a client that never sends it would otherwise never scrobble anything.
     *
     * @param array<string, mixed> $input
     */
    private static function isSubmission(array $input): bool
    {
        if (!array_key_exists('submission', $input)) {
            return true;
        }

        return strtolower((string) $input['submission']) === 'true' || (string) $input['submission'] === '1';
    }

    /**
     * getNowPlaying
     *
     * Returns what is currently being played by all users.
     * https://www.subsonic.org/pages/api.jsp#getnowplaying
     * @param array<string, mixed> $input
     */
    public function getnowplaying(array $input, User $user): void
    {
        unset($user);
        $data   = Stream::get_now_playing();
        $format = (string) ($input['f'] ?? 'xml');
        if ($format === 'xml') {
            $response = $this->responseHandler->addXmlResponse(__FUNCTION__);
            $response = $this->subsonicXmlData->addNowPlaying($response, $data);
        } else {
            $response = $this->responseHandler->addJsonResponse(__FUNCTION__);
            $response = $this->subsonicJsonData->addNowPlaying($response, $data);
        }
        $this->responseHandler->responseOutput($input, __FUNCTION__, $response);
    }

    /**
     * getPlayQueue
     *
     * Returns the state of the play queue for this user.
     * https://www.subsonic.org/pages/api.jsp#getplayqueue
     * @param array<string, mixed> $input
     */
    public function getplayqueue(array $input, User $user): void
    {
        $client    = scrub_in((string) ($input['c'] ?? 'Subsonic'));
        $playQueue = new User_Playlist($user->id, $client);
        // the queue belongs to the user, so a client with nothing saved is given the latest one, which changedBy names
        if ($playQueue->get_items() === []) {
            $playQueue = new User_Playlist($user->id);
        }

        $format = (string) ($input['f'] ?? 'xml');
        if ($format === 'xml') {
            $response = $this->responseHandler->addXmlResponse(__FUNCTION__);
            $response = $this->subsonicXmlData->addPlayQueue($response, $playQueue, (string) $user->username);
        } else {
            $response = $this->responseHandler->addJsonResponse(__FUNCTION__);
            $response = $this->subsonicJsonData->addPlayQueue($response, $playQueue, (string) $user->username);
        }
        $this->responseHandler->responseOutput($input, __FUNCTION__, $response);
    }

    /**
     * getPlayQueueByIndex [OS] REMOVED
     * @param array<string, mixed> $input
     */
    public function getplayqueuebyindex(array $input, User $user): void
    {
        unset($user);

        $this->responseHandler->errorOutput($input, Subsonic_Api::SSERROR_APIVERSION_SERVER, __FUNCTION__);
    }

    /**
     * jukeboxControl
     *
     * Controls the jukebox, i.e., playback directly on the server’s audio hardware.
     * https://www.subsonic.org/pages/api.jsp#jukeboxcontrol
     * @param array<string, mixed> $input
     */
    public function jukeboxcontrol(array $input, User $user): void
    {
        $action = $this->responseHandler->checkParameter($input, 'action', __FUNCTION__);
        if ($action === false) {
            return;
        }

        // driving the server's own playback is gated like the native localplay method, nothing checked it here
        if (
            !AmpConfig::get('allow_localplay_playback')
            || $user->access < (int) (AmpConfig::get('localplay_level') ?? AccessLevelEnum::ADMIN->value)
        ) {
            $this->responseHandler->errorOutput($input, Subsonic_Api::SSERROR_UNAUTHORIZED, __FUNCTION__);

            return;
        }

        $object_id  = $input['id'] ?? [];
        $controller = AmpConfig::get('localplay_controller', '');
        $localplay  = ($controller) ? new LocalPlay($controller) : null;
        $return     = false;
        if (empty($controller) || empty($localplay->type) || !$localplay->connect()) {
            debug_event(self::class, 'Error Localplay controller: ' . (empty($controller) ? 'Is not set' : $controller), 3);
            $this->responseHandler->errorOutput($input, Subsonic_Api::SSERROR_DATA_NOTFOUND, __FUNCTION__);

            return;
        }

        debug_event(self::class, 'Using Localplay controller: ' . $controller, 5);
        switch ($action) {
            case 'get':
            case 'status':
                $return = true;
                break;
            case 'start':
                $return = $localplay->play();
                break;
            case 'stop':
                $return = $localplay->stop();
                break;
            case 'skip':
                if (isset($input['index'])) {
                    if ($localplay->skip((int) $input['index'])) {
                        $return = $localplay->play();
                    }
                } elseif (isset($input['offset'])) {
                    debug_event(self::class, 'Skip with offset is not supported on JukeboxControl.', 5);
                } else {
                    $this->responseHandler->errorOutput($input, Subsonic_Api::SSERROR_MISSINGPARAM, __FUNCTION__);

                    return;
                }
                break;
            case 'set':
                $localplay->delete_all();
                // Intentional break fall-through
            case 'add':
                if ($object_id) {
                    if (!is_array($object_id)) {
                        $rid       = [];
                        $rid[]     = $object_id;
                        $object_id = $rid;
                    }

                    foreach ($object_id as $sub_id) {
                        $song_id = Subsonic_Api::getAmpacheId($sub_id);
                        if (!$song_id) {
                            continue;
                        }

                        $url = null;
                        if (Subsonic_Api::getAmpacheType($sub_id) === 'song') {
                            $media = new Song($song_id);
                            $url   = ($media->isNew() === false)
                                ? $media->play_url('&client=' . $localplay->type, 'api', function_exists('curl_version'), $user->id, $user->streamtoken)
                                : null;
                        }

                        if ($url !== null) {
                            debug_event(self::class, 'Adding ' . $url, 5);
                            $stream        = [];
                            $stream['url'] = $url;
                            $return        = $localplay->add_url(new Stream_Url($stream));
                        }
                    }
                }
                break;
            case 'clear':
                $return = $localplay->delete_all();
                break;
            case 'remove':
                if (isset($input['index'])) {
                    $return = $localplay->delete_track((int) $input['index']);
                } else {
                    $this->responseHandler->errorOutput($input, Subsonic_Api::SSERROR_MISSINGPARAM, __FUNCTION__);
                }
                break;
            case 'shuffle':
                $return = $localplay->random(true);
                break;
            case 'setGain':
                $return = $localplay->volume_set(((float) $input['gain']) * 100);
                break;
        }

        if ($return) {
            $format = (string) ($input['f'] ?? 'xml');
            if ($format === 'xml') {
                $response = $this->responseHandler->addXmlResponse(__FUNCTION__);
                if ($action == 'get') {
                    $response = $this->subsonicXmlData->addJukeboxPlaylist($response, $localplay);
                } else {
                    $response = $this->subsonicXmlData->addJukeboxStatus($response, $localplay);
                }
            } else {
                $response = $this->responseHandler->addJsonResponse(__FUNCTION__);
                if ($action == 'get') {
                    $response = $this->subsonicJsonData->addJukeboxPlaylist($response, $localplay);
                } else {
                    $response = $this->subsonicJsonData->addJukeboxStatus($response, $localplay);
                }
            }
            $this->responseHandler->responseOutput($input, __FUNCTION__, $response);
        }
    }

    /**
     * savePlayQueue
     *
     * Saves the state of the play queue for this user.
     * https://www.subsonic.org/pages/api.jsp#saveplayqueue
     * @param array<string, mixed> $input
     */
    public function saveplayqueue(array $input, User $user): void
    {
        // current required by Subsonic https://opensubsonic.github.io/docs/endpoints/saveplayqueue/
        if (isset($input['current'])) {
            $current = (string) $input['current'];
        } else {
            $this->responseHandler->errorOutput($input, Subsonic_Api::SSERROR_MISSINGPARAM, __FUNCTION__);

            return;
        }
        $id_list   = $input['id'] ?? '';
        $position  = (int) (((int) ($input['position'] ?? 0)) / 1000);
        $client    = scrub_in((string) ($input['c'] ?? 'Subsonic'));
        $user_id   = $user->id;
        $time      = time();
        $playQueue = new User_Playlist($user_id, $client);
        if (empty($id_list)) {
            $playQueue->clear();
        } else {
            $media = null;
            if (!empty($current)) {
                $media = Subsonic_Api::getAmpacheObject($current);
            }
            if (
                $media instanceof Media
                && $media->isNew() === false
                && isset($media->time)
            ) {
                // a client can send an out-of-range resume position; keep the now_playing row garbage-collectable
                $position       = max(0, min($position, (int) $media->time));
                $type           = Subsonic_Api::getAmpacheType($current);
                $playqueue_time = (int) User::get_user_data($user->id, 'playqueue_time', 0)['playqueue_time'];
                // wait a few seconds before smashing out play times
                if ($playqueue_time < ($time - 2) && $media instanceof ShownItemInterface && $media->isShownTo($user)) {
                    $previous = Stats::get_last_play($user_id, $client);
                    // long pauses might cause your now_playing to hide
                    Stream::garbage_collection();
                    Stream::insert_now_playing($media->getId(), $user_id, ($media->time - $position), (string) $user->username, $type, ($time - $position));

                    if ($previous['object_id'] && $previous['object_id'] == $media->getId()) {
                        $time_diff = $time - $previous['date'];
                        $old_play  = $time_diff > $media->time * 5;
                        // shift the start time if it's an old play or has been pause/played
                        if ($position >= 1 || $old_play) {
                            Stats::shift_last_play($user_id, $client, $previous['date'], ($time - $position));
                        }
                        // track has just started. repeated plays aren't called by scrobble so make sure we call this too
                        if (($position < 1 && $time_diff > 5) && !$old_play) {
                            $media->set_played($user_id, $client, [], $time);
                        }
                    }
                }
            } else {
                $this->responseHandler->errorOutput($input, Subsonic_Api::SSERROR_DATA_NOTFOUND, __FUNCTION__);

                return;
            }

            $sub_ids = $id_list;
            if (!is_array($sub_ids)) {
                $sub_ids = [$sub_ids];
            }
            $playlist = $this->getAmpacheIdArrays($sub_ids);

            // clear the old list
            $playQueue->clear();
            // set the new items
            $playQueue->add_items($playlist, $time);

            // by place, not id, so a song queued twice resumes at the first one, as in OpenSubsonic
            $track = 0;
            $index = array_search($current, $sub_ids, true);
            if ($index !== false) {
                $track = $playlist[$index]['track'] ?? 0;
            }
            $playQueue->set_current_id($type, $track, $position);

            // subsonic cares about queue dates so set them (and set them together)
            User::set_user_data($user_id, 'playqueue_time', $time);
            User::set_user_data($user_id, 'playqueue_client', $client);
        }

        $this->responseHandler->responseOutput($input, __FUNCTION__);
    }

    /**
     * savePlayQueueByIndex [OS] REMOVED
     * @param array<string, mixed> $input
     */
    public function saveplayqueuebyindex(array $input, User $user): void
    {
        unset($user);

        $this->responseHandler->errorOutput($input, Subsonic_Api::SSERROR_APIVERSION_SERVER, __FUNCTION__);
    }

    /**
     * scrobble
     *
     * Registers the local playback of one or more media files.
     * https://www.subsonic.org/pages/api.jsp#scrobble
     * @param array<string, mixed> $input
     */
    public function scrobble(array $input, User $user): void
    {
        $sub_ids = $this->responseHandler->checkParameter($input, 'id', __FUNCTION__);
        if ($sub_ids === false) {
            return;
        }

        $submission = self::isSubmission($input);
        $client     = scrub_in((string) ($input['c'] ?? 'Subsonic'));

        if (!is_array($sub_ids)) {
            $rid     = [];
            $rid[]   = $sub_ids;
            $sub_ids = $rid;
        }
        $valid_media = [];
        $durations   = [];
        foreach (array_values($sub_ids) as $index => $sub_id) {
            $durations[$index] = 0;
            $media             = Subsonic_Api::getAmpacheObject((string) $sub_id);
            if (!$media instanceof Media || !$media instanceof ShownItemInterface || !$media->isShownTo($user) || !isset($media->time) || !isset($media->id)) {
                continue;
            }

            $durations[$index]   = (int) $media->time;
            $valid_media[$index] = [$media, Subsonic_Api::getAmpacheType($sub_id)];
        }

        $playqueue_time = (int) User::get_user_data($user->id, 'playqueue_time', 0)['playqueue_time'];
        $now_time       = time();
        // don't scrobble after setting the play queue too quickly
        if ($playqueue_time < ($now_time - 2)) {
            // long pauses might cause your now_playing to hide, and the sweep is the same for every id
            Stream::garbage_collection();
            $times = SubsonicApiApplication::scrobbleTimes($input['time'] ?? null, $durations, $now_time);
            foreach ($valid_media as $index => [$media, $type]) {
                $time      = $times[$index];
                $previous  = Stats::get_last_play($user->id, $client, $time);
                $prev_obj  = $previous['object_id'] ?: 0;
                $prev_date = $previous['date'];

                Stream::insert_now_playing((int) $media->id, $user->id, $media->time, (string) $user->username, $type, $time);
                // submission is true: stream finished. Record the play locally
                // (set_played is dedup-guarded) and notify scrobble plugins.
                if ($submission && $media->id && ($prev_obj != $media->id) && (($time - $prev_date) > 5)) {
                    debug_event(self::class, $user->username . ' scrobbled: {' . $media->id . '} at ' . $time, 5);
                    if ($media->set_played($user->id, $client, [], $time) && get_class($media) == Song::class) {
                        User::save_mediaplay($user, $media);
                    }
                }
            }
        }

        $this->responseHandler->responseOutput($input, __FUNCTION__);
    }

    /**
     * Keyed by the place of each id in `$sub_ids`, an id that resolves to nothing being left out.
     *
     * @param string[] $sub_ids
     * @return array<int, array{
     *     object_id: int,
     *     object_type: string,
     *     track: int
     * }>
     */
    private function getAmpacheIdArrays(array $sub_ids): array
    {
        $ampidarrays = [];
        $track       = 1;
        foreach ($sub_ids as $key => $sub_id) {
            $ampacheId   = Subsonic_Api::getAmpacheId($sub_id);
            $ampacheType = Subsonic_Api::getAmpacheType($sub_id);
            if ($ampacheId) {
                $ampidarrays[$key] = [
                    'object_id' => $ampacheId,
                    'object_type' => $ampacheType,
                    'track' => $track
                ];
                $track++;
            }
        }

        return $ampidarrays;
    }
}
