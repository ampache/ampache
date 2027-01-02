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

namespace Ampache\Module\System;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Api\Api;
use Ampache\Module\Authentication\AuthenticationManagerInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Database\Query\Query;
use Ampache\Module\Playback\Stream_Playlist;
use Ampache\Module\Playback\Tmp_Playlist;
use Ampache\Module\QuickConnect\QuickConnectService;
use Ampache\Module\Util\Horde_Browser;
use Ampache\Module\Util\UploadStaging;
use Ampache\Repository\Model\Song_Preview;
use Ampache\Repository\Model\User;
use Ampache\Repository\StreamControlIpActivityRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use PDOStatement;

/**
 * This class handles all of the session related stuff in Ampache
 */
final readonly class Session implements SessionInterface
{
    public function __construct(
        private ConfigContainerInterface $configContainer,
        private AuthenticationManagerInterface $authenticationManager,
        private UserRepositoryInterface $userRepository,
    ) {}

    /**
     * agent
     *
     * This returns the agent associated with a session ID, if any
     */
    public static function agent(string $key): string
    {
        return self::_read($key, 'agent');
    }

    /**
     * auth_remember
     */
    public static function auth_remember(): bool
    {
        $auth  = false;
        $cname = AmpConfig::get('session_name', 'ampache') . '_remember';
        if (isset($_COOKIE[$cname])) {
            $parts = explode(':', (string) $_COOKIE[$cname]);
            // a cookie without its three parts (another instance on this host) goes to login, not test.php
            if (count($parts) !== 3) {
                return false;
            }

            [$username, $token, $mac] = $parts;
            if (hash_equals(hash_hmac('sha256', $username . ':' . $token, (string) AmpConfig::get('secret_key')), $mac)) {
                $sql        = "SELECT * FROM `session_remember` WHERE `username` = ? AND `token` = ? AND `expire` >= ?";
                $db_results = Dba::read($sql, [$username, $token, time()]);
                // a disabled account keeps its remember-me row until it expires, so the disabled flag
                // still has to be checked here rather than trusting the row alone
                $rememberedUser = User::get_from_username($username);
                if (Dba::num_rows($db_results) > 0 && $rememberedUser instanceof User && !$rememberedUser->disabled) {
                    self::create_cookie();
                    self::create(
                        [
                            'type' => 'mysql',
                            'username' => $username
                        ]
                    );
                    $_SESSION['userdata']['username'] = $username;
                    $auth                             = true;
                }
            }

            // make sure the global is set too
            self::createGlobalUser(
                isset($_SESSION['userdata']['username'])
                    ? User::get_from_username($_SESSION['userdata']['username'])
                    : null
            );
            // make sure the prefs are set too
            Preference::init();
        }

        return $auth;
    }

    /**
     * check
     *
     * This checks for an existing session. If it's still valid we go ahead and start it and return true.
     */
    public static function check(): bool
    {
        $session_name = AmpConfig::get('session_name', 'ampache');

        // No cookie no go!
        if (!isset($_COOKIE[$session_name])) {
            if (!self::auth_remember()) {
                debug_event(self::class, 'Existing session NOT found', 3);

                return false;
            }

            debug_event(self::class, 'auth_remember session found', 5);
        }

        // Can't do cookie is the session is already started
        if (session_status() === PHP_SESSION_ACTIVE) {
            return true;
        }

        $cookie_params = [
            'lifetime' => AmpConfig::get_int('cookie_life'),
            'path' => (string) AmpConfig::get('cookie_path'),
            'domain' => (string) AmpConfig::get('cookie_domain'),
            'secure' => AmpConfig::get_bool('cookie_secure'),
            'httponly' => true,
            'samesite' => 'Lax',
        ];

        // Set up the cookie params before we start the session.
        // This is vital
        session_set_cookie_params($cookie_params);
        session_write_close();

        // Set name
        session_name($session_name);

        // Ungimp IE and go
        self::ungimp_ie();
        session_start();

        return true;
    }

    /**
     * create
     * This is called when you want to create a new session
     * it takes care of setting the initial cookie, and inserting the first
     * chunk of data, nifty ain't it!
     * @param array{
     *     type?: string,
     *     apikey?: string,
     *     username?: ?string,
     *     value?: scalar,
     *     geo_latitude?: float,
     *     geo_longitude?: float,
     *     geo_name?: string,
     *     agent?: string,
     *     sid?: string,
     * } $data
     */
    public static function create(array $data): string
    {
        $type = $data['type'] ?? '';
        // Regenerate the session ID to prevent fixation
        switch ($type) {
            case 'header':
                $type = 'api';
                $key  = $data['apikey'] ?? false;
                break;
            case 'api':
                $key = (isset($data['apikey'])) ? md5(($data['apikey'] . Core::generate_random_key())) : Core::generate_random_key();
                break;
            case 'stream':
                $key = $data['sid'] ?? Core::generate_random_key();
                break;
            case 'mysql':
            default:
                session_regenerate_id();

                // Before refresh we don't have the cookie so we have to use session ID
                $key = session_id();
                break;
        }

        if (!$key) {
            debug_event(self::class, 'Session creation failed', 1);

            return '';
        }

        if (self::exists($type, $key)) {
            debug_event(self::class, $type . ' session already exists.', 3);

            return $key;
        }

        $username = '';
        if (isset($data['username'])) {
            $username = $data['username'];
        }

        $s_ip  = (string) (isset($_SERVER['REMOTE_ADDR']) ? filter_var($_SERVER['REMOTE_ADDR'], FILTER_VALIDATE_IP) : '0');
        $value = '';
        if (isset($data['value'])) {
            $value = $data['value'];
        }

        $agent = (empty($data['agent'])) ? substr(Core::get_server('HTTP_USER_AGENT'), 0, 254) : $data['agent'];

        $expire = time() + AmpConfig::get('session_length', 3600);
        if ($type == 'stream') {
            $expire = time() + AmpConfig::get('stream_length', 7200);
        }

        // this is risky but allow it
        if ($type == 'api' && AmpConfig::get('perpetual_api_session')) {
            $expire = 0;
        }

        $latitude = null;
        if (isset($data['geo_latitude'])) {
            $latitude = $data['geo_latitude'];
        }

        $longitude = null;
        if (isset($data['geo_longitude'])) {
            $longitude = $data['geo_longitude'];
        }

        $geoname = null;
        if (isset($data['geo_name'])) {
            $geoname = $data['geo_name'];
        }

        if ((string) $value === '') {
            $value = ' ';
        }

        /* Insert the row */
        $sql        = 'INSERT INTO `session` (`id`, `username`, `ip`, `type`, `agent`, `value`, `expire`, `geo_latitude`, `geo_longitude`, `geo_name`) ' . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
        $db_results = Dba::write($sql, [$key, $username, $s_ip, $type, $agent, $value, $expire, $latitude, $longitude, $geoname], ($type === 'stream'));

        if (!$db_results instanceof PDOStatement) {
            debug_event(self::class, 'Session creation failed', 1);

            return '';
        }

        debug_event(self::class, 'Session created', 5);

        return $key;
    }

    /**
     * create_cookie
     *
     * This is separated into its own function because of some flaws in
     * specific webservers *cough* IIS *cough* which prevent us from setting
     * a cookie at the same time as a header redirect. As such on view of a
     * login a cookie is set with the proper name.
     */
    public static function create_cookie(): void
    {
        $cookie_params = [
            'lifetime' => AmpConfig::get_int('cookie_life'),
            'path' => (string) AmpConfig::get('cookie_path'),
            'domain' => (string) AmpConfig::get('cookie_domain'),
            'secure' => AmpConfig::get_bool('cookie_secure'),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
        if (isset($_SESSION)) {
            $cookie_options = [
                'expires' => AmpConfig::get_int('cookie_life'),
                'path' => (string) AmpConfig::get('cookie_path'),
                'domain' => (string) AmpConfig::get('cookie_domain'),
                'secure' => AmpConfig::get_bool('cookie_secure'),
                'httponly' => true,
                'samesite' => 'Lax'
            ];
            setcookie((string) session_name(), (string) session_id(), $cookie_options);
        } else {
            session_set_cookie_params($cookie_params);
        }

        session_write_close();
        session_name(AmpConfig::get('session_name', 'ampache'));
        session_set_cookie_params($cookie_params);

        /* Start the session */
        self::ungimp_ie();
        session_start();
    }

    /**
     * create_preference_cookies
     *
     * Store default cookie for preferences on login
     */
    public static function create_preference_cookies(User $user): void
    {
        $cookie_options = [
            'expires' => AmpConfig::get_int('cookie_life'),
            'path' => (string) AmpConfig::get('cookie_path'),
            'domain' => (string) AmpConfig::get('cookie_domain'),
            'secure' => AmpConfig::get_bool('cookie_secure'),
            'httponly' => true,
            'samesite' => 'Strict',
        ];

        if ((Preference::get_by_user($user->id, 'browse_song_grid_view'))) {
            setcookie('browse_song_grid_view', 'true', $cookie_options);
        }

        if ((Preference::get_by_user($user->id, 'browse_album_grid_view'))) {
            setcookie('browse_album_grid_view', 'true', $cookie_options);
        }

        if ((Preference::get_by_user($user->id, 'browse_album_disk_grid_view'))) {
            setcookie('browse_album_disk_grid_view', 'true', $cookie_options);
        }

        if ((Preference::get_by_user($user->id, 'browse_artist_grid_view'))) {
            setcookie('browse_artist_grid_view', 'true', $cookie_options);
        }

        if ((Preference::get_by_user($user->id, 'browse_live_stream_grid_view'))) {
            setcookie('browse_live_stream_grid_view', 'true', $cookie_options);
        }

        if ((Preference::get_by_user($user->id, 'browse_playlist_grid_view'))) {
            setcookie('browse_playlist_grid_view', 'true', $cookie_options);
        }

        if ((Preference::get_by_user($user->id, 'browse_video_grid_view'))) {
            setcookie('browse_video_grid_view', 'true', $cookie_options);
        }

        if ((Preference::get_by_user($user->id, 'browse_podcast_grid_view'))) {
            setcookie('browse_podcast_grid_view', 'true', $cookie_options);
        }

        if ((Preference::get_by_user($user->id, 'browse_podcast_episode_grid_view'))) {
            setcookie('browse_podcast_episode_grid_view', 'true', $cookie_options);
        }
    }

    /**
     * create_remember_cookie
     *
     * This function just creates the remember me cookie, nothing special.
     */
    public static function create_remember_cookie(string $username): void
    {
        $session_name    = AmpConfig::get('session_name', 'ampache');
        $remember_length = (int) (time() + AmpConfig::get('remember_length', 604800));
        $cookie_options  = [
            'expires' => $remember_length,
            'path' => (string) AmpConfig::get('cookie_path'),
            'domain' => (string) AmpConfig::get('cookie_domain'),
            'secure' => AmpConfig::get_bool('cookie_secure'),
            'httponly' => true,
            'samesite' => 'Strict',
        ];

        $token = self::generateRandomToken(); // generate a token, should be 128 - 256 bit
        self::storeTokenForUser($username, $token, $remember_length);
        $cookie = $username . ':' . $token;
        $mac    = hash_hmac('sha256', $cookie, (string) AmpConfig::get('secret_key'));
        $cookie .= ':' . $mac;

        setcookie($session_name . '_remember', $cookie, $cookie_options);
    }

    /**
     * create_user_cookie
     *
     * This function just creates the user cookie wich contains current username.
     * It must be used for information only.
     *
     * It also creates a cookie to store used language.
     */
    public static function create_user_cookie(string $username): void
    {
        $session_name   = AmpConfig::get('session_name', 'ampache');
        $cookie_options = [
            'expires' => AmpConfig::get_int('cookie_life'),
            'path' => (string) AmpConfig::get('cookie_path'),
            'domain' => (string) AmpConfig::get('cookie_domain'),
            'secure' => AmpConfig::get_bool('cookie_secure'),
            'httponly' => true,
            'samesite' => 'Strict',
        ];

        setcookie($session_name . '_user', $username, $cookie_options);
        setcookie($session_name . '_lang', (string) AmpConfig::get('lang', 'en_US'), $cookie_options);
    }

    /**
     * createGlobalUser
     * Set up the global user
     */
    public static function createGlobalUser(?User $user): void
    {
        if (!Core::get_global('user') instanceof User) {
            if ($user instanceof User && $user->id > 0) {
                $GLOBALS['user'] = $user;
            } elseif (isset($_SESSION) && array_key_exists('userdata', $_SESSION) && array_key_exists('username', $_SESSION['userdata'])) {
                $GLOBALS['user'] = User::get_from_username($_SESSION['userdata']['username']);
            }
        }
    }

    /**
     * destroy
     *
     * This removes the specified session from the database.
     */
    public static function destroy(string $key): bool
    {
        if ($key === '') {
            return false;
        }

        $sql = 'DELETE FROM `session` WHERE `id` = ?';
        Dba::write($sql, [$key]);

        debug_event(self::class, 'Deleting Session', 6);

        $session_name   = AmpConfig::get('session_name', 'ampache');
        $cookie_options = [
            'expires' => -1,
            'path' => (string) AmpConfig::get('cookie_path'),
            'domain' => (string) AmpConfig::get('cookie_domain'),
            'secure' => AmpConfig::get_bool('cookie_secure'),
            'httponly' => true,
            'samesite' => 'Strict',
        ];

        // Destroy our cookie!
        setcookie($session_name, '', $cookie_options);
        setcookie($session_name, '', ['expires' => -1]);
        setcookie($session_name . '_user', '', $cookie_options);
        setcookie($session_name . '_lang', '', $cookie_options);

        return true;
    }

    /**
     * Removes an API session by its key, leaving any other kind of session alone
     */
    public static function destroy_api(string $key): void
    {
        Dba::write("DELETE FROM `session` WHERE `id` = ? AND (`type` = ? OR `type` = ?);", [$key, AccessTypeEnum::API->value, 'api']);
    }

    /**
     * destroy_perpetual
     *
     * Remove all perpetual API sessions
     */
    public static function destroy_perpetual(): void
    {
        $sql = "DELETE FROM `session` WHERE `expire` = 0 AND `type` = ?;";
        Dba::write($sql, ['api']);
    }

    /**
     * exists
     *
     * This checks to see if the specified session of the specified type
     * exists based on the type.
     */
    public static function exists(string $type, string $key): bool
    {
        // didn't pass an auth key so don't let them in!
        if ($key === '' || $key === '0') {
            return false;
        }

        // Switch on the type they pass
        switch ($type) {
            case 'api':
            case 'rpc':
            case 'stream':
                // a stream key outlives its expiry so a url already handed to a player keeps working
                $sql = (AmpConfig::get('perpetual_api_session'))
                    ? "SELECT * FROM `session` WHERE `id` = ? AND (`expire` = 0 OR `expire` > ? OR `type` = 'stream') AND `type` in ('api', 'stream');"
                    : "SELECT * FROM `session` WHERE `id` = ? AND (`expire` > ? OR `type` = 'stream') AND `type` in ('api', 'stream');"; // TODO why are these together?
                $db_results = Dba::read($sql, [$key, time()]);

                if (Dba::num_rows($db_results) !== 0) {
                    return true;
                }

                break;
            case 'interface':
                $sql = 'SELECT * FROM `session` WHERE `id` = ? AND `expire` > ?';
                if (AmpConfig::get('use_auth')) {
                    // Build a list of enabled authentication types
                    $types         = AmpConfig::get_array('auth_methods');
                    $enabled_types = implode("', '", $types);
                    $sql .= sprintf(" AND `type` IN('%s')", $enabled_types);
                }

                $db_results = Dba::read($sql, [$key, time()]);

                if (Dba::num_rows($db_results) !== 0) {
                    $results = Dba::fetch_assoc($db_results);
                    if ($results !== []) {
                        self::createGlobalUser(User::get_from_username($results['username']));
                    }

                    return true;
                }

                break;
            default:
                return false;
        }

        // Default to false
        return false;
    }

    /**
     * extend
     *
     * This takes a SID and extends its expiration.
     */
    public static function extend(string $sid, ?string $type = null): void
    {
        $time = time();
        // this is risky but allow it
        if ($type == 'api' && AmpConfig::get('perpetual_api_session')) {
            $expire = 0;
        } elseif ($type == 'stream') {
            $expire = $time + AmpConfig::get_int('stream_length', 7200);
        } else {
            $expire = $time + AmpConfig::get_int('session_length', 3600);
        }

        $sql    = 'UPDATE `session` SET `expire` = ? WHERE `id` = ?';
        $params = [$expire, $sid];
        if ($expire > 0) {
            // every request would rewrite the row for a few seconds of drift
            $sql .= ' AND `expire` < ?';
            $params[] = $expire - 60;
        } else {
            // a perpetual session only needs the write that makes it perpetual
            $sql .= ' AND `expire` != 0';
        }

        if (($db_results = Dba::write($sql, $params)) instanceof PDOStatement) {
            if ($expire !== 0) {
                debug_event(self::class, 'Session has been extended to ' . @date('r', $expire) . ' extension length ' . ($expire - $time), 5);
            }

            $results = Dba::fetch_assoc($db_results);
            if ($results !== []) {
                self::createGlobalUser(User::get_from_username($results['username']));
            }
        }
    }

    /**
     * garbage_collection
     *
     * This function is randomly called and it cleans up the expired sessions
     */
    public static function garbage_collection(): void
    {
        $sql = (AmpConfig::get('perpetual_api_session'))
            ? "DELETE FROM `session` WHERE NOT (`expire` = 0 AND `type` = 'api') AND `expire` < ?;"
            : "DELETE FROM `session` WHERE `expire` < ?;";
        Dba::write($sql, [time()]);

        $sql = 'DELETE FROM `session_remember` WHERE `expire` < ?;';
        Dba::write($sql, [time()]);

        // Also clean up things that use sessions as keys
        Query::garbage_collection();
        Tmp_Playlist::garbage_collection();
        Stream_Playlist::garbage_collection();
        Song_Preview::garbage_collection();
        QuickConnectService::garbageCollection();
        UploadStaging::garbage_collection();
        self::getStreamControlIpActivityRepository()->collectGarbage();
    }

    /**
     * generateRandomToken
     * Generate a random token.
     */
    public static function generateRandomToken(): string
    {
        return md5(uniqid(bin2hex(random_bytes(20)), true));
    }

    /**
     * get
     *
     * This checks for an existing session cookie and returns the value.
     */
    public static function get(): string
    {
        $session_name = AmpConfig::get('session_name', 'ampache');

        if (array_key_exists((string) $session_name, $_COOKIE)) {
            return $_COOKIE[$session_name];
        }

        return '';
    }

    /**
     * get_api_version
     * Get session geolocation.
     */
    public static function get_api_version(string $sid): int
    {
        $api_version = Api::DEFAULT_VERSION;

        if ($sid !== '' && $sid !== '0') {
            $sql        = "SELECT `value` FROM `session` WHERE `type` = 'api' AND `id` = ?;";
            $db_results = Dba::read($sql, [$sid]);
            $row        = Dba::fetch_assoc($db_results);
            if ($row !== []) {
                $api_version = (int) $row['value'];
            }
        }

        return $api_version;
    }

    /**
     * get_geolocation
     * Get session geolocation.
     * @return array{
     *     latitude?: float,
     *     longitude?: float,
     *     name?: string
     * }
     */
    public static function get_geolocation(string $sid): array
    {
        $location = [];

        if ($sid !== '' && $sid !== '0') {
            $sql        = "SELECT `geo_latitude`, `geo_longitude`, `geo_name` FROM `session` WHERE `id` = ?";
            $db_results = Dba::read($sql, [$sid]);
            if ($row = Dba::fetch_assoc($db_results)) {
                $location['latitude']  = (float) $row['geo_latitude'];
                $location['longitude'] = (float) $row['geo_longitude'];
                $location['name']      = $row['geo_name'];
            }
        }

        return $location;
    }

    /**
     * Reads the share id a stream session was minted for, or 0 when it carries none
     *
     * A stream session never expires (see exists()), so this ignores `expire` the same way that does
     */
    public static function getShareId(string $key): int
    {
        if ($key === '' || $key === '0') {
            return 0;
        }

        $db_results = Dba::read("SELECT `value` FROM `session` WHERE `id` = ? AND `type` = 'stream';", [$key]);
        $row        = Dba::fetch_assoc($db_results);
        $value      = (string) ($row['value'] ?? '');

        return (str_starts_with($value, 'share:'))
            ? (int) substr($value, 6)
            : 0;
    }

    /**
     * read
     *
     * This takes a key and returns the data from the database.
     */
    public static function read(string $key): string
    {
        return self::_read($key, 'value');
    }

    /**
     * remove_remember_token
     *
     * Invalidate a user's persistent "remember me" tokens server-side.
     */
    public static function remove_remember_token(string $username): void
    {
        if ($username === '') {
            return;
        }

        $sql = 'DELETE FROM `session_remember` WHERE `username` = ?';
        Dba::write($sql, [$username]);
    }

    /**
     * storeTokenForUser
     */
    public static function storeTokenForUser(string $username, string $token, int $remember_length): void
    {
        $sql = "INSERT INTO session_remember (`username`, `token`, `expire`) VALUES (?, ?, ?)";

        Dba::write($sql, [$username, $token, $remember_length]);
    }

    /**
     * ungimp_ie
     *
     * This function sets the cache limiting to public if you are running
     * some flavor of IE and not using HTTPS.
     *
     * @todo check if we still need to do this today
     */
    public static function ungimp_ie(): bool
    {
        // If no https, no ungimpage required
        if (isset($_SERVER['HTTPS']) && Core::get_server('HTTPS') !== 'on') {
            return true;
        }

        $browser = new Horde_Browser();
        if ($browser->isBrowser('msie')) {
            session_cache_limiter('public');
        }

        return true;
    }

    /**
     * update_agent
     *
     * This takes a SID and update associated agent.
     */
    public static function update_agent(string $sid, string $agent): void
    {
        $sql = 'UPDATE `session` SET `agent` = ? WHERE `id` = ?';

        Dba::write($sql, [$agent, $sid]);
    }

    /**
     * update_geolocation
     * Update session geolocation.
     */
    public static function update_geolocation(string $sid, float $latitude, float $longitude, string $name): void
    {
        if ($sid !== '' && $sid !== '0') {
            $sql = "UPDATE `session` SET `geo_latitude` = ?, `geo_longitude` = ?, `geo_name` = ? WHERE `id` = ?";
            Dba::write($sql, [$latitude, $longitude, $name, $sid]);
        }
    }

    /**
     * update_username
     *
     * This takes a SID and update associated username.
     */
    public static function update_username(string $sid, string $username): void
    {
        $sql = 'UPDATE `session` SET `username` = ? WHERE `id` = ?';

        Dba::write($sql, [$username, $sid]);
    }

    /**
     * username
     *
     * This returns the username associated with a session ID, if any
     */
    public static function username(string $key): string
    {
        return self::_read($key, 'username');
    }

    /**
     * write
     *
     * This saves the session information into the database.
     */
    public static function write(string $key, float|bool|int|string $value, bool $perpetual = false): bool
    {
        if (defined('NO_SESSION_UPDATE')) {
            return true;
        }

        $expire = ($perpetual)
            ? 0
            : time() + AmpConfig::get('session_length', 3600);
        $sql = 'UPDATE `session` SET `value` = ?, `expire` = ? WHERE `id` = ?';
        Dba::write($sql, [$value, $expire, $key]);

        debug_event(self::class, 'Writing session with expiration ' . $expire, 5);

        return true;
    }

    /**
     * _read
     *
     * This returns the specified column from the session row.
     */
    private static function _read(string $key, string $column): string
    {
        $sql = (AmpConfig::get('perpetual_api_session'))
            ? "SELECT * FROM `session` WHERE `id` = ? AND ((`expire` = 0 AND `type` = 'api') OR `expire` > ?);"
            : "SELECT * FROM `session` WHERE `id` = ? AND `expire` > ?;";
        $db_results = Dba::read($sql, [$key, time()]);

        if ($results = Dba::fetch_assoc($db_results)) {
            //debug_event(self::class, 'Read session from key ' . $key . ' ' . $results[$column], 3);

            return (string) ($results[$column] ?? '');
        }

        debug_event(self::class, 'Unable to read ' . $column . ' from session, no data found', 3);

        return '';
    }

    /**
     * @deprecated inject dependency
     */
    private static function getStreamControlIpActivityRepository(): StreamControlIpActivityRepositoryInterface
    {
        global $dic;

        return $dic->get(StreamControlIpActivityRepositoryInterface::class);
    }

    public function auth(): bool
    {
        $useAuth          = $this->configContainer->isAuthenticationEnabled();
        $sessionName      = $this->configContainer->get('session_name');
        $isDemoMode       = $this->configContainer->get('demo_mode');
        $defaultAuthLevel = $this->configContainer->get('default_auth_level');

        // If we want a session
        if (!defined('NO_SESSION') && $useAuth) {
            $sessionData = $_COOKIE[$sessionName] ?? '';
            // Verify their session
            if (!self::exists('interface', $sessionData) && !self::auth_remember()) {
                $this->authenticationManager->logout((string) $sessionData);

                return false;
            }

            // This actually is starting the session
            self::check();

            // Create the new user
            $GLOBALS['user'] = (array_key_exists('userdata', $_SESSION) && array_key_exists('username', $_SESSION['userdata']))
                ? User::get_from_username($_SESSION['userdata']['username'])
                : null;

            // If the user ID doesn't exist deny them
            $user_id = Core::get_global('user')?->getId();
            if (!$user_id && !$isDemoMode) {
                $this->authenticationManager->logout((string) session_id());

                return false;
            }

            $this->userRepository->updateLastSeen((int) Core::get_global('user')?->getId());
        } elseif (!$useAuth) {
            $auth                 = [];
            $auth['success']      = 1;
            $auth['username']     = '-1';
            $auth['fullname']     = "Ampache User";
            $auth['id']           = -1;
            $auth['offset_limit'] = 50;
            $auth['access']       = ($defaultAuthLevel) ? AccessLevelEnum::fromTextual($defaultAuthLevel)->value : AccessLevelEnum::GUEST->value;
            $hasSession           = array_key_exists((string) $sessionName, $_COOKIE)
                && self::exists('interface', $_COOKIE[$sessionName]);
            if (!$hasSession && defined('NO_SESSION_UPDATE')) {
                // a request forbidden from touching session state has no business minting one either:
                // otherwise every cover fetched without a cookie, by a crawler or a link preview,
                // leaves a session row behind
                $GLOBALS['user'] = null;
            } elseif (!$hasSession) {
                self::create_cookie();
                self::create($auth);
                self::check();
                $GLOBALS['user']           = new User(-1);
                $GLOBALS['user']->username = $auth['username'];
                $GLOBALS['user']->fullname = $auth['fullname'];
                $GLOBALS['user']->access   = $auth['access'];
            } else {
                self::check();
                if (array_key_exists('userdata', $_SESSION) && array_key_exists('username', $_SESSION['userdata'])) {
                    self::createGlobalUser(User::get_from_username($_SESSION['userdata']['username']));
                } else {
                    $GLOBALS['user']           = new User(-1);
                    $GLOBALS['user']->id       = -1;
                    $GLOBALS['user']->username = $auth['username'];
                    $GLOBALS['user']->fullname = $auth['fullname'];
                    $GLOBALS['user']->access   = $auth['access'];
                }

                $user_id = Core::get_global('user')?->getId();
                if (!$user_id && !$isDemoMode) {
                    $this->authenticationManager->logout((string) session_id());

                    return false;
                }

                $this->userRepository->updateLastSeen((int) Core::get_global('user')?->getId());
            }
        } elseif (array_key_exists('sid', $_REQUEST) && array_key_exists('userdata', $_SESSION) && array_key_exists('username', $_SESSION['userdata'])) {
            // If Auth, but no session is set
            session_name($sessionName);
            session_id(scrub_in((string) $_REQUEST['sid']));
            session_start();
            self::createGlobalUser(new User($_SESSION['userdata']['uid']));
        } else {
            $GLOBALS['user'] = null;
        }

        return true;
    }

    public function setup(): void
    {
        // enforce strict cookies. you don't need these elsewhere
        ini_set('session.cookie_samesite', 'Lax');

        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '1000');

        $handler = new AmpacheSessionHandler();
        session_set_save_handler($handler, true);

        // Make sure session_write_close is called during the early part of
        // shutdown, to avoid issues with object destruction.
        register_shutdown_function(session_write_close(...));
    }
}
