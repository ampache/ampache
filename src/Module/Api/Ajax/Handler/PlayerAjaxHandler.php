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

namespace Ampache\Module\Api\Ajax\Handler;

use Ampache\Config\AmpConfig;
use Ampache\Gui\Broadcast\BroadcastActionView;
use Ampache\Gui\Broadcast\BroadcastListenersView;
use Ampache\Gui\Broadcast\BroadcastsDialogView;
use Ampache\Module\Art\Art;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Playback\Stream;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\System\Core;
use Ampache\Module\System\Session;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\Ui;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Broadcast;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Ampache\Repository\UserPlaylistRepositoryInterface;

final readonly class PlayerAjaxHandler implements AjaxHandlerInterface
{
    public const string WEB_QUEUE_CLIENT = 'Ampache Web';

    public function __construct(
        private UserPlaylistRepositoryInterface $userPlaylistRepository,
        private RequestParserInterface $requestParser,
        private AjaxUriRetrieverInterface $ajaxUriRetriever,
    ) {}

    public function handle(User $user): void
    {
        $results = [];
        $action  = $this->requestParser->getFromRequest('action');

        // Switch on the actions
        switch ($action) {
            case 'now_playing':
                // Resolve the real internal song a random/democratic stream is
                // playing (the client playlist only holds a placeholder for those).
                // Match by the streaming session keys this client would register
                // under: the interface session (public / -1 users) and the user's
                // streamtoken (authenticated users) — not the user id, which is
                // shared by all -1 public users.
                $data       = ['found' => false];
                $sessionIds = array_values(array_filter(
                    [(string) session_id(), $user->streamtoken ?? ''],
                    static fn(string $sid): bool => $sid !== ''
                ));
                $current = Stream::get_latest_now_playing($sessionIds);
                if ($current !== null) {
                    $className = ObjectTypeToClassNameMapper::map($current['object_type']);
                    /** @var Song|Video $media */
                    $media = new $className($current['object_id']);
                    if (!$media->isNew() && $media instanceof Song) {
                        $web_path   = AmpConfig::get_web_path('/client');
                        $artistId   = (int) $media->artist;
                        $albumId    = (int) $media->album;
                        $titleText  = scrub_out((string) $media->get_fullname());
                        $artistText = scrub_out(Artist::get_fullname_by_id($artistId));
                        $grouped    = AmpConfig::get_bool('album_group');
                        $diskId     = (int) $media->album_disk;
                        $albumText  = scrub_out($grouped ? (string) $media->get_album_fullname() : $media->get_album_disk_fullname());
                        $albumLink  = ($grouped)
                            ? ($albumId > 0 ? $web_path . '/albums.php?action=show&album=' . $albumId : '')
                            : ($diskId > 0 ? $web_path . '/albums.php?action=show_disk&album_disk=' . $diskId : '');

                        // per-song action row (album, add to playlist, rating/flag) that random/democratic streams skip in web_player.phtml
                        $showAlbum = T_('Show Album');
                        $actions   = ($albumLink !== '')
                            ? '<a href="javascript:NavigateTo(\'' . $albumLink . '\')" title="' . $showAlbum . '">' . Ui::get_material_symbol('album', $showAlbum) . '</a> | '
                            : '';
                        if ($user->has_access(AccessLevelEnum::USER)) {
                            $addLabel = Ui::get_add_to_list_label();
                            $actions .= '<a href="javascript:void(0);" onclick="showPlaylistDialog(event, \'song\', \'' . $media->id . '\')" title="' . $addLabel . '">' . Ui::get_material_symbol('playlist_add', $addLabel) . '</a> | ';
                        }

                        $actions .= "<div id='action_buttons_" . $current['object_id'] . '_' . $current['object_type'] . "'></div>";

                        $media->fill_ext_info(Song::PARTIAL_FILTER);

                        $data = [
                            'found' => true,
                            'object_type' => $current['object_type'],
                            'object_id' => $current['object_id'],
                            'insertion' => $current['insertion'],
                            'duration' => $media->time,
                            'title' => '<a href="javascript:NavigateTo(\'' . $web_path . '/song.php?action=show_song&song_id=' . $media->id . '\')" title="' . $titleText . '">' . $titleText . '</a>',
                            'artist' => ($artistId > 0)
                                ? '<a href="javascript:NavigateTo(\'' . $web_path . '/artists.php?action=show&artist=' . $artistId . '\')">' . $artistText . '</a>'
                                : $artistText,
                            'album' => ($albumLink !== '')
                                ? '<a href="javascript:NavigateTo(\'' . $albumLink . '\')">' . $albumText . '</a>'
                                : $albumText,
                            'art' => Art::url($albumId, 'album') ?? '',
                            'actions' => $actions,
                            // the player greys its lyrics button for a song without stored lyrics
                            'has_lyrics' => $media->lyrics_source !== null,
                        ];
                    }
                }

                header('Content-Type: application/json');
                echo json_encode($data);

                return;
            case 'scrobble':
                if (check_http_referer() === false) {
                    return;
                }

                // the web player calls this once a song passes the skip timer; only this client's latest unscrobbled play is sent
                $scrobbled = false;
                $current   = ($user->getId() > 0)
                    ? Stream::get_latest_now_playing([(string) session_id(), $user->streamtoken ?? ''])
                    : null;
                $lastPlay = ($current !== null && $current['object_type'] === 'song')
                    ? Stats::get_last_play($user->getId())
                    : null;
                if (
                    $current !== null
                    && $lastPlay !== null
                    && $lastPlay['object_type'] === 'song'
                    && $lastPlay['count_type'] === 'stream'
                    && (int) $lastPlay['object_id'] === $current['object_id']
                    && ($_SESSION['webplayer_scrobble'] ?? 0) !== (int) $lastPlay['id']
                ) {
                    $song = new Song($current['object_id']);
                    if (!$song->isNew()) {
                        $_SESSION['webplayer_scrobble'] = (int) $lastPlay['id'];
                        User::save_mediaplay($user, $song, (int) $lastPlay['date']);
                        $scrobbled = true;
                    }
                }

                header('Content-Type: application/json');
                echo json_encode(['scrobbled' => $scrobbled]);

                return;
            case 'save_queue':
                if (check_http_referer() === false || $user->getId() < 1 || !AmpConfig::get_bool('webplayer_save_queue', true)) {
                    return;
                }

                // the player is playing now, so there is no longer a saved queue waiting to be continued
                unset($_SESSION['resume_queue']);

                // tokens are `type:id`, `democratic:id` or `random:random_type:id`; anything else is dropped rather than stored
                $items = [];
                foreach (explode(',', (string) $this->requestParser->getFromRequest('items')) as $token) {
                    $parts = explode(':', trim($token));
                    $type  = $parts[0];
                    if ($type === 'random' && count($parts) === 3 && preg_match('/^[a-z_]{1,32}$/', $parts[1]) === 1 && ctype_digit($parts[2])) {
                        $items[] = ['object_type' => 'random', 'object_id' => (int) $parts[2], 'track' => count($items) + 1, 'random_type' => $parts[1]];
                    } elseif (
                        count($parts) === 2
                        && ctype_digit($parts[1])
                        && (int) $parts[1] > 0
                        && in_array($type, [...UserPlaylistRepositoryInterface::VALID_TYPES, 'democratic'], true)
                    ) {
                        $items[] = ['object_type' => $type, 'object_id' => (int) $parts[1], 'track' => count($items) + 1];
                    }
                }

                $client = self::WEB_QUEUE_CLIENT;
                $name   = $this->userPlaylistRepository->getName($user->getId(), $client);
                $this->userPlaylistRepository->clear($user->getId(), $client);
                if ($items !== []) {
                    $this->userPlaylistRepository->addItems($user->getId(), $client, time(), $items);
                    $this->userPlaylistRepository->setName($user->getId(), $client, $name);

                    $current = (int) $this->requestParser->getFromRequest('current');
                    if ($current >= 1 && $current <= count($items)) {
                        $position = max(0, min((int) $this->requestParser->getFromRequest('time'), 65535));
                        $this->userPlaylistRepository->setCurrentByTrack($user->getId(), $client, $items[$current - 1]['object_type'], $current, $position);
                    }
                }

                header('Content-Type: application/json');
                echo json_encode(['saved' => count($items)]);

                return;
            case 'pause':
            case 'play':
            case 'stop':
                if (check_http_referer() === false) {
                    return;
                }

                // trusted the same way PlayerMethod trusts filter/type: only ever touches the caller's own state
                $objectId = (int) $this->requestParser->getFromRequest('oid');
                $type     = strtolower($this->requestParser->getFromRequest('type') ?: 'song');
                $success  = false;

                if ($objectId > 0 && in_array($type, ['song', 'video'], true)) {
                    $className = ObjectTypeToClassNameMapper::map($type);
                    /** @var Song|Video $media */
                    $media = new $className($objectId);

                    if (!$media->isNew()) {
                        $sid      = (string) ($user->streamtoken ?: session_id());
                        $time     = time();
                        // the stream already recorded this play under its own session, so report into that row
                        $nowId    = Stream::find_now_playing_id($objectId, $type, $user->getId()) ?? $sid;
                        $position = max(0, (int) $this->requestParser->getFromRequest('time'));

                        if ($action === 'play') {
                            // resuming shifts the last play's recorded history back to when it actually started (now - position)
                            if ($media instanceof Song) {
                                $agent    = Session::agent($sid);
                                $previous = Stats::get_last_play($user->getId(), $agent);
                                if ((int) $previous['object_id'] === $media->id && $previous['object_type'] === $type) {
                                    $time_diff = $time - (int) $previous['date'];
                                    $old_play  = $time_diff > $media->time * 5;
                                    if ($position >= 1 || $old_play) {
                                        Stats::shift_last_play($user->getId(), $agent, (int) $previous['date'], $time - $position);
                                    }
                                }
                            }

                            // resume is a fresh now_playing row, same as a first play: no partial-length math to get wrong
                            Stream::garbage_collection();
                            Stream::insert_now_playing($objectId, $user->getId(), $media->time, $nowId, $type, null, null, null, 'playing');
                        } else {
                            // pause and stop are both "not playing": clear now_playing until play resumes
                            Stream::delete_now_playing($nowId, $objectId, $type, $user->getId());
                        }

                        $success = true;
                    }
                }

                header('Content-Type: application/json');
                echo json_encode(['success' => $success]);

                return;
            case 'stream_session':
                // the broadcast listener asks for this when it connects, so a
                // plain page view no longer creates a stream session row
                header('Content-Type: application/json');
                echo json_encode(['session' => Stream::get_session()]);

                return;
            case 'show_broadcasts':
                $broadcasts = [];
                foreach (Broadcast::get_broadcasts(Core::get_global('user')?->getId() ?? 0) as $broadcastId) {
                    $broadcasts[] = new Broadcast($broadcastId);
                }

                $results = new BroadcastsDialogView(
                    $this->ajaxUriRetriever->getAjaxUri(),
                    $broadcasts
                )->render();
                header('Content-Type: text/html; charset=' . AmpConfig::get('site_charset', 'UTF-8'));
                header_remove('Content-Disposition');
                echo $results;

                return;
            case 'broadcast':
                $broadcast_id = Core::get_get('broadcast_id');
                if ($broadcast_id === '' || $broadcast_id === '0') {
                    $broadcast_id = Broadcast::create(T_('My Broadcast'));
                }

                $broadcast = new Broadcast((int) $broadcast_id);
                if (
                    $broadcast->isNew() === false
                    && ($broadcast->get_user_owner() === $user->getId() || $user->has_access(AccessLevelEnum::CONTENT_MANAGER))
                ) {
                    $key = Core::generate_random_key();
                    $broadcast->update_state(1, $key);
                    $results['broadcast']                = new BroadcastActionView((int) $broadcast_id)->render() . "<script>startBroadcast('" . $key . "');</script>";
                    $results['broadcast_listeners_wrap'] = new BroadcastListenersView()->render();
                }

                break;
            case 'unbroadcast':
                $broadcast_id = Core::get_get('broadcast_id');
                $broadcast    = new Broadcast((int) $broadcast_id);
                if (
                    $broadcast->isNew() === false
                    && ($broadcast->get_user_owner() === $user->getId() || $user->has_access(AccessLevelEnum::CONTENT_MANAGER))
                ) {
                    $broadcast->update_state(0);
                    $results['broadcast']                = new BroadcastActionView()->render() . '<script>stopBroadcast();</script>';
                    $results['broadcast_listeners_wrap'] = '';
                }
        } // switch on action;

        // We always do this
        echo xoutput_from_array($results);
    }
}
