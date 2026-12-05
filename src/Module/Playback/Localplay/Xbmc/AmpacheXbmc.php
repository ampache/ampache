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

namespace Ampache\Module\Playback\Localplay\Xbmc;

use Ampache\Config\AmpConfig;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Playback\Localplay\localplay_controller;
use Ampache\Module\Playback\Stream_Url;
use Ampache\Module\System\Core;
use Ampache\Module\System\Dba;
use Ampache\Module\System\Preference;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use RuntimeException;
use WpOrg\Requests\Exception as RequestsException;
use WpOrg\Requests\Requests;

/**
 * This is the class for the XBMC Localplay method to remote control
 * a XBMC Instance
 */
class AmpacheXbmc extends localplay_controller
{
    protected const string ACTIVE_PREF = 'xbmc_active';

    /** @var string[] */
    private array $_auth        = [];

    private int $_playerId      = 0;
    private int $_playlistId    = 0;
    private string $_uri        = '';
    private string $description = 'Controls a XBMC instance';
    private string $version     = '000001';

    /**
     * add_instance
     * This takes key'd data and inserts a new xbmc instance
     * @param array{
     *     name?: string,
     *     host?: string,
     *     port?: string,
     *     user?: string,
     *     pass?: string,
     * } $data
     */
    public function add_instance(array $data): void
    {
        $sql     = "INSERT INTO `localplay_xbmc` (`name`, `host`, `port`, `user`, `pass`, `owner`) VALUES (?, ?, ?, ?, ?, ?)";
        $user_id = (Core::get_global('user') instanceof User)
            ? Core::get_global('user')->id
            : -1;

        Dba::query($sql, [$data['name'] ?? null, $data['host'] ?? null, $data['port'] ?? null, $data['user'] ?? null, $data['pass'] ?? null, $user_id]);
    }

    /**
     * add_url
     */
    public function add_url(Stream_Url $url): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->sendCommand(
                'Playlist.Add',
                [
                    'playlistid' => $this->_playlistId,
                    'item' => ['file' => $url->url]
                ]
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'add_url failed: ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * clear_playlist
     * This deletes the entire xbmc playlist.
     */
    public function clear_playlist(): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->stop();

            $this->sendCommand(
                'Playlist.Clear',
                ['playlistid' => $this->_playlistId]
            );

            //we have a delay between the stop/clear playlist in kodi and kodi notify it in the status, so, we add a mininal sleep
            sleep(1);

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'clear_playlist failed: ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * connect
     * This functions creates the connection to XBMC and returns
     * a boolean value for the status, to save time this handle
     * is stored in this class
     */
    public function connect(): bool
    {
        $options     = self::get_instance();
        $this->_uri  = 'http://' . ($options['host'] ?? '') . ':' . ($options['port'] ?? '') . '/jsonrpc';
        $this->_auth = [];
        if (!empty($options['user'])) {
            $this->_auth = [$options['user'], $options['pass'] ?? ''];
        }

        try {
            debug_event(self::class, 'Trying to connect xbmc instance ' . ($options['host'] ?? '') . ':' . ($options['port'] ?? '') . '.', 5);
            $this->sendCommand('JSONRPC.Ping');
            debug_event(self::class, 'Connected.', 5);

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'xbmc connection failed: ' . $runtimeException->getMessage(), 1);
            $this->_uri = '';

            return false;
        }
    }

    /**
     * delete_instance
     * This takes a UID and deletes the instance in question
     */
    public function delete_instance(int $uid): void
    {
        $sql = "DELETE FROM `localplay_xbmc` WHERE `id` = ?";
        Dba::query($sql, [$uid]);
    }

    /**
     * delete_track
     * Delete a track from the xbmc playlist
     */
    public function delete_track(int $object_id): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->sendCommand(
                'Playlist.Remove',
                [
                    'playlistid' => $this->_playlistId,
                    'position' => $object_id
                ]
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'delete_track failed: ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * get
     * This functions returns an array containing information about
     * The songs that XBMC currently has in it's playlist. This must be
     * done in a standardized fashion
     * @return array<int, array{
     *     link: string,
     *     id: int,
     *     oid?: int,
     *     name: string,
     *     track: int,
     * }>
     */
    public function get(): array
    {
        $results = [];
        if ($this->_uri === '') {
            return $results;
        }

        try {
            $playlist = $this->sendCommand(
                'Playlist.GetItems',
                [
                    'playlistid' => $this->_playlistId,
                    'properties' => ['file']
                ]
            );

            for ($i = $playlist['limits']['start']; $i < $playlist['limits']['end']; ++$i) {
                $item = $playlist['items'][$i];

                $data          = [];
                $data['link']  = $item['file'];
                $data['raw']   = $item['file'];
                $data['id']    = $i;
                $data['track'] = $i + 1;

                $url_data = $this->parse_url(rawurldecode((string) $data['link']));
                if (isset($url_data['oid'])) {
                    $data['oid'] = $url_data['oid'];
                    $song        = new Song($data['oid']);
                    if ($song->isNew() === false) {
                        $data['name'] = $song->get_parent_fullname() . ' - ' . $song->title;
                    }
                }

                $data['name'] ??= $item['label'];

                $results[] = $data;
            }
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'get failed: ' . $runtimeException->getMessage(), 1);
        }

        return $results;
    }

    /**
     * get_active_instance
     * This returns the UID of the current active instance
     * null if none are active
     */
    public function get_active_instance(): ?int
    {
        if (AmpConfig::get(self::ACTIVE_PREF)) {
            return (int) AmpConfig::get(self::ACTIVE_PREF);
        }

        return null;
    }

    /**
     * get_description
     * This returns the description of this Localplay method
     */
    public function get_description(): string
    {
        return $this->description;
    }

    /**
     * get_instance
     * This returns a single instance and all it's variables
     * @return array{
     *     id?: int,
     *     name?: string,
     *     owner?: int,
     *     host?: string,
     *     port?: int,
     *     user?: string,
     *     pass?: string
     * }
     */
    public function get_instance(?string $instance = ''): array
    {
        $instance   = (is_numeric($instance)) ? (int) $instance : (int) AmpConfig::get(self::ACTIVE_PREF, 0);
        $sql        = ($instance > 0) ? "SELECT * FROM `localplay_xbmc` WHERE `id` = ?" : "SELECT * FROM `localplay_xbmc`";
        $db_results = ($instance > 0) ? Dba::query($sql, [$instance]) : Dba::query($sql);

        if ($row = Dba::fetch_assoc($db_results)) {
            return [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'owner' => (int) $row['owner'],
                'host' => $row['host'],
                'port' => (int) $row['port'],
                'user' => $row['user'],
                'pass' => $row['pass'],
            ];
        }

        return [];
    }

    /**
     * get_instances
     * This returns a key'd array of the instance information with
     * [UID]=>[NAME]
     * @return string[]
     */
    public function get_instances(): array
    {
        $sql        = "SELECT * FROM `localplay_xbmc` ORDER BY `name`";
        $db_results = Dba::query($sql);
        $results    = [];

        while ($row = Dba::fetch_assoc($db_results)) {
            $results[$row['id']] = $row['name'];
        }

        return $results;
    }

    /**
     * get_version
     * This returns the current version
     */
    public function get_version(): string
    {
        return $this->version;
    }

    /**
     * install
     * This function installs the XBMC Localplay controller
     */
    public function install(): bool
    {
        $collation = (AmpConfig::get('database_collation', 'utf8mb4_unicode_ci'));
        $charset   = (AmpConfig::get('database_charset', 'utf8mb4'));
        $engine    = (AmpConfig::get('database_engine', 'InnoDB'));

        $sql = <<<SQL
            CREATE TABLE `localplay_xbmc` (
                `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `name` VARCHAR(128) COLLATE {$collation} NOT NULL,
                `owner` INT(11) NOT NULL,
                `host` VARCHAR(255) COLLATE {$collation} NOT NULL,
                `port` INT(11) UNSIGNED NOT NULL,
                `user` VARCHAR(255) COLLATE {$collation} NOT NULL,
                `pass` VARCHAR(255) COLLATE {$collation} NOT NULL
            ) ENGINE = {$engine} DEFAULT CHARSET={$charset} COLLATE={$collation};
            SQL;
        Dba::query($sql);

        // Add an internal preference for the users current active instance
        Preference::insert(self::ACTIVE_PREF, T_('XBMC Active Instance'), 0, AccessLevelEnum::USER->value, 'integer', 'internal', 'xbmc');

        return true;
    }

    /**
     * instance_fields
     * This returns a key'd array of [NAME]=>array([DESCRIPTION]=>VALUE,[TYPE]=>VALUE) for the
     * fields so that we can on-the-fly generate a form
     * @return array<
     *     string,
     *     array{description: string, type: string}
     * >
     */
    public function instance_fields(): array
    {
        return ['name' => ['description' => T_('Instance Name'), 'type' => 'text'], 'host' => ['description' => T_('Hostname'), 'type' => 'text'], 'port' => ['description' => T_('Port'), 'type' => 'number'], 'user' => ['description' => T_('Username'), 'type' => 'text'], 'pass' => ['description' => T_('Password'), 'type' => 'password']];
    }

    /**
     * is_installed
     * This returns true or false if xbmc controller is installed
     */
    public function is_installed(): bool
    {
        $sql        = "SHOW TABLES LIKE 'localplay_xbmc'";
        $db_results = Dba::query($sql);

        return (Dba::num_rows($db_results) > 0);
    }

    /**
     * next
     * This just tells xbmc to skip to the next song
     */
    public function next(): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->sendCommand(
                'Player.GoTo',
                [
                    'playerid' => $this->_playerId,
                    'to' => 'next'
                ]
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'next failed, is the player started? ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * pause
     * This tells XBMC to pause the current song
     */
    public function pause(): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        $play = false;

        $status = $this->status();
        // stop if is playing, restart if pausing
        if ($status['state'] == 'pause') {
            $play = true;
        }

        try {
            $this->sendCommand(
                'Player.PlayPause',
                [
                    'playerid' => $this->_playerId,
                    'play' => $play
                ]
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'pause failed, is the player started? ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * play
     * This just tells xbmc to start playing, it does not
     * take any arguments
     */
    public function play(): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            // XBMC requires to load a playlist to play. We don't know if this play is after a new playlist or after pause
            // So we get current status
            $status = $this->status();

            if ($status['state'] == 'pause') {
                $this->sendCommand(
                    'Player.PlayPause',
                    [
                        'playerid' => $this->_playerId,
                        'play' => true
                    ]
                );
            } elseif ($status['state'] == 'stop') {
                $this->sendCommand('Player.Open', ['item' => ['playlistid' => $this->_playlistId]]);
            }

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'play failed: ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * prev
     * This just tells xbmc to skip to the prev song
     */
    public function prev(): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->sendCommand(
                'Player.GoTo',
                [
                    'playerid' => $this->_playerId,
                    'to' => 'previous'
                ]
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'prev failed, is the player started? ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * random
     * This tells XBMC to turn on or off the playing of songs from the playlist in random order
     */
    public function random(bool $state): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->sendCommand(
                'Player.SetShuffle',
                [
                    'playerid' => $this->_playerId,
                    'shuffle' => $state
                ]
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'random failed, is the player started? ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * repeat
     * This tells XBMC to set the repeating the playlist (i.e. loop) to either on or off
     */
    public function repeat(bool $state): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->sendCommand(
                'Player.SetRepeat',
                [
                    'playerid' => $this->_playerId,
                    'repeat' => (($state) ? 'all' : 'off')
                ]
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'repeat failed, is the player started? ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * set_active_instance
     * This sets the specified instance as the 'active' one
     */
    public function set_active_instance(int $uid): bool
    {
        $user = Core::get_global('user');
        if (!$user instanceof User) {
            return false;
        }

        Preference::update(self::ACTIVE_PREF, $user->id, $uid);
        AmpConfig::set(self::ACTIVE_PREF, $uid, true);
        debug_event(self::class, 'set_active_instance: ' . $uid . ' ' . $user->id, 5);

        return true;
    }

    /**
     * skip
     * This tells XBMC to skip to the specified song
     */
    public function skip(int $track_id): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->sendCommand(
                'Player.GoTo',
                [
                    'playerid' => $this->_playerId,
                    'to' => $track_id
                ]
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'skip failed, is the player started?: ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * status
     * This returns bool/int values for features, loop, repeat and any other features that this Localplay method supports.
     * This works as in requesting the xbmc properties
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $array = [];
        if ($this->_uri === '') {
            return $array;
        }

        try {
            $appprop = $this->sendCommand(
                'Application.GetProperties',
                ['properties' => ['volume']]
            );
            $array['volume']       = (int) ($appprop['volume']);
            $array['track_title']  = '';
            $array['track_artist'] = '';
            $array['track_album']  = '';

            try {
                // We assume it's playing. Pause detection with player speed
                $array['state'] = 'play';

                $speed = $this->sendCommand(
                    'Player.GetProperties',
                    [
                        'playerid' => $this->_playerId,
                        'properties' => ['speed']
                    ]
                );

                //speed == 0, pause
                if ($speed['speed'] == 0) {
                    $array['state'] = 'pause';
                }

                // So we get active players, if no exists active player, set the status to stop and return
                // stop has to check afret pause, cause in stop status speed = 0
                $xbmc_players = $this->sendCommand('Player.GetActivePlayers');
                if (empty($xbmc_players)) {
                    $array['state'] = 'stop';
                }

                $currentplay = $this->sendCommand(
                    'Player.GetItem',
                    [
                        'playerid' => $this->_playerId,
                        'properties' => ['file']
                    ]
                );

                $playprop = $this->sendCommand(
                    'Player.GetProperties',
                    [
                        'playerid' => $this->_playerId,
                        'properties' => ['repeat', 'shuffled']
                    ]
                );
                $array['repeat'] = ($playprop['repeat'] != "off");
                $array['random'] = (strtolower((string) $playprop['shuffled']) == 1);

                $playposition = $this->sendCommand(
                    'Player.GetProperties',
                    [
                        'playerid' => $this->_playerId,
                        'properties' => ['position']
                    ]
                );

                $array['track'] = $playposition['position'] + 1;

                $playlist_item = rawurldecode((string) $currentplay['item']['file']);

                $url_data = $this->parse_url($playlist_item);
                $oid      = (array_key_exists('oid', $url_data)) ? $url_data['oid'] : '';
                if (!empty($oid)) {
                    $song = new Song($oid);
                    if ($song->isNew() === false) {
                        $array['track_title']  = $song->title;
                        $array['track_artist'] = $song->get_parent_fullname();
                        $array['track_album']  = $song->get_album_fullname();
                    }
                }
            } catch (RuntimeException $error) {
                debug_event(self::class, 'get current item failed, player probably stopped. ' . $error->getMessage(), 1);
                $array['state'] = 'stop';
            }
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'status failed: ' . $runtimeException->getMessage(), 1);
        }

        return $array;
    }

    /**
     * stop
     * This just tells XBMC to stop playing, it does not take
     * any arguments
     */
    public function stop(): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->sendCommand(
                'Player.Stop',
                ['playerid' => $this->_playerId]
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'stop failed, is the player started? ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * uninstall
     * This removes the Localplay controller
     */
    public function uninstall(): bool
    {
        $sql = "DROP TABLE `localplay_xbmc`";
        Dba::query($sql);

        // Remove the pref we added for this
        Preference::delete(self::ACTIVE_PREF);

        return true;
    }

    /**
     * update_instance
     * This takes an ID and an array of data and updates the instance specified
     * @param array{
     *     host: string,
     *     port: string,
     *     name: string,
     *     user: string,
     *     pass: string,
     * } $data
     */
    public function update_instance(int $uid, array $data): void
    {
        $sql = "UPDATE `localplay_xbmc` SET `host` = ?, `port` = ?, `name` = ?, `user` = ?, `pass` = ? WHERE `id` = ?";
        Dba::query($sql, [$data['host'], $data['port'], $data['name'], $data['user'], $data['pass'], $uid]);
    }

    /**
     * volume
     * This tells XBMC to set the volume to the specified amount
     */
    public function volume(int $volume): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->sendCommand(
                'Application.SetVolume',
                ['volume' => $volume]
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'volume failed: ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * This tells XBMC to decrease the volume
     */
    public function volume_down(): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->sendCommand(
                'Application.SetVolume',
                ['volume' => 'decrement']
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'volume_down failed: ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * This tells XBMC to increase the volume
     */
    public function volume_up(): bool
    {
        if ($this->_uri === '') {
            return false;
        }

        try {
            $this->sendCommand(
                'Application.SetVolume',
                ['volume' => 'increment']
            );

            return true;
        } catch (RuntimeException $runtimeException) {
            debug_event(self::class, 'volume_up failed: ' . $runtimeException->getMessage(), 1);

            return false;
        }
    }

    /**
     * Sends one JSON-RPC call to Kodi; an error answer or an unreachable host throws
     * @param array<string, mixed> $params
     * @throws RuntimeException
     */
    private function sendCommand(string $method, array $params = []): mixed
    {
        $body    = json_encode(['jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => 1]);
        $options = [];
        if ($this->_auth !== []) {
            $options['auth'] = $this->_auth;
        }

        try {
            $response = Requests::post($this->_uri, ['Content-Type' => 'application/json'], (string) $body, $options);
        } catch (RequestsException $requestsException) {
            throw new RuntimeException($requestsException->getMessage(), 0, $requestsException);
        }

        $answer = json_decode($response->body, true);
        if (!is_array($answer) || !array_key_exists('result', $answer)) {
            throw new RuntimeException($method . ': ' . ($answer['error']['message'] ?? 'HTTP ' . $response->status_code));
        }

        return $answer['result'];
    }
}
