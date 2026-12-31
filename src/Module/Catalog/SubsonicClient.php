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

namespace Ampache\Module\Catalog;

use Ampache\Config\AmpConfig;
use Ampache\Repository\UpdateInfoRepositoryInterface;

/**
 * SubsonicClient inspired from https://github.com/webeight/SubExt
 */
class SubsonicClient
{
    protected string $_client;

    /** @var string[] $_commands */
    protected array $_commands = [
        'addChatMessage',
        'changePassword',
        'createPlaylist',
        'createShare',
        'createUser',
        'deletePlaylist',
        'deleteShare',
        'deleteUser',
        'download',
        'getAlbum',
        'getAlbumList',
        'getArtist',
        'getArtistInfo',
        'getChatMessages',
        'getCoverArt',
        'getIndexes',
        'getLicense',
        'getLyrics',
        'getMusicDirectory',
        'getMusicFolders',
        'getNowPlaying',
        'getOpenSubsonicExtensions',
        'getPlaylist',
        'getPlaylists',
        'getPordcasts',
        'getRandomSongs',
        'getSong',
        'getUser',
        'jukeboxControl',
        'ping',
        'scrobble',
        'search',
        'search2',
        'setRating',
        'stream',
        'updateShare',
    ];

    protected string $_password;
    protected string $_serverPort;
    protected string $_serverUrl;
    protected string $_username;
    private ?SubsonicAuthEnum $auth                    = null;
    private bool $isForgotten                          = false;
    private bool $isRemembered                         = false;
    private ?UpdateInfoRepositoryInterface $updateInfo = null;
    private string $updateInfoKey                      = '';

    /**
     * SubsonicClient constructor.
     */
    public function __construct(
        string $username,
        string $password,
        string $serverUrl,
        ?string $port = null,
        string $client = "Ampache",
    ) {
        $this->setServer($serverUrl, $port);

        $this->_username = $username;
        $this->_password = $password;
        $this->_client   = $client;
    }

    /**
     * Drops a remembered login after a failure, so the next request asks the server again
     */
    public function forget(): void
    {
        $this->updateInfo?->removeByKey($this->updateInfoKey);
        $this->auth         = null;
        $this->isForgotten  = true;
        $this->isRemembered = false;
    }

    /**
     * The headers a request to a url from parameterize() has to carry
     *
     * @return list<string>
     */
    public function getHeaders(): array
    {
        return ($this->auth() === SubsonicAuthEnum::HEADER)
            ? ['Authorization: Bearer ' . $this->_password]
            : [];
    }

    /**
     * getServer
     */
    public function getServer(): string
    {
        return $this->_serverUrl . ":" . $this->_serverPort;
    }

    public function isCommand(string $command): bool
    {
        return in_array($command, $this->_commands);
    }

    /**
     * @param array<string, int|string>|null $object
     */
    public function parameterize(string $url, ?array $object = []): string
    {
        $params = array_merge($this->credentials($this->auth()), $object ?? []);

        return $url . http_build_query($params);
    }

    /**
     * @param array<string, int|string> $object
     * @return array{success: bool, data: mixed}|object|bool|string
     */
    public function querySubsonic(string $action, array $object = [], ?bool $rawAnswer = false): object|bool|array|string
    {
        return $this->_querySubsonic($action, $object, $rawAnswer);
    }

    /**
     * Keeps the accepted login in `update_info` until the server refuses it, so later requests do not ping
     */
    public function remember(UpdateInfoRepositoryInterface $updateInfo, string $key): void
    {
        $this->updateInfo    = $updateInfo;
        $this->updateInfoKey = $key;
    }

    public function setServer(string $server, ?string $port = null): void
    {
        $protocol = "";
        if (preg_match("/^https\:\/\//", $server)) {
            $protocol = "https://";
        }

        if ($protocol === '') {
            if (!preg_match("/^http\:\/\//", $server)) {
                $server = "http://" . $server;
            }

            $protocol = "http://";
        }

        preg_match("/\:\d{1,6}$/", $server, $matches);
        if ($matches !== []) {
            // If there's a port on the url, remove it and save it for later use.
            $server = str_replace($matches[0], "", $server);
            $_port  = str_replace(":", "", $matches[0]);
        }

        if (in_array($port, [null, '', '0'], true) && isset($_port)) {
            // If port parameter not set but there was one on the url, use the one from the url.
            $port = $_port;
        } elseif (in_array($port, [null, '', '0'], true)) {
            $port = ($protocol === "https://") ? '443' : '80';
        } else {
            $port = '4040';
        }

        $this->_serverUrl  = $server;
        $this->_serverPort = $port;
    }

    /**
     * @param array<string, int|string>|null $object
     * @return array{success: bool, data: mixed}|object|bool|string
     */
    protected function _querySubsonic(string $action, ?array $object = [], ?bool $rawAnswer = false): object|bool|array|string
    {
        // Make sure the command is in the list of commands
        if ($this->isCommand($action)) {
            $url    = $this->parameterize($this->getServer() . "/rest/" . $action . ".view?", $object);
            $answer = $this->send($url, $this->getHeaders());
            if ($rawAnswer) {
                return $answer;
            }

            // a remembered login the server now refuses is detected again, once
            $data = is_string($answer) ? json_decode($answer, true) : null;
            $code = is_array($data) ? (int) ($data['subsonic-response']['error']['code'] ?? 0) : 0;
            if ($this->isRemembered && in_array($code, [10, 30, 40, 41, 42, 43, 44], true)) {
                $this->forget();

                return $this->_querySubsonic($action, $object, $rawAnswer);
            }

            return $this->parseResponse($answer);
        }

        return $this->error("Error: Invalid subsonic command: " . $action, $object);

    }

    /**
     * @param array<string, int|string>|null $data
     */
    protected function error(string $error, ?array $data = null): object
    {
        error_log($error . "\n" . print_r($data, true));

        return (object) [
            'success' => false,
            'error' => $error,
            'data' => $data
        ];
    }

    /**
     * @return array{success: bool, data: mixed}|object
     */
    protected function parseResponse(bool|string $response): object|array
    {
        $arr = (is_string($response))
            ? json_decode($response, true)
            : false;
        if (is_array($arr) && $arr['subsonic-response']) {
            $response = (array) $arr['subsonic-response'];
            $data     = $response;

            return [
                "success" => ($response['status'] == "ok"),
                "data" => $data
            ];
        }

        debug_event(self::class, 'parseResponse ERROR: ' . print_r($response, true), 1);

        return $this->error("Invalid response from server!");
    }

    /**
     * Fetches one url from the server, false when the request failed
     *
     * @param list<string> $headers
     */
    protected function send(string $url, array $headers = []): bool|string
    {
        $curl = curl_init($url);
        if (!$curl) {
            return false;
        }

        $verify = !AmpConfig::get_bool('subsonic_disable_ssl_verify');
        curl_setopt_array(
            $curl,
            [
                CURLOPT_HEADER => false,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_PORT => (int) ($this->_serverPort)
            ]
        );

        $answer = curl_exec($curl);
        if ($answer === false) {
            debug_event(self::class, 'Subsonic request failed: ' . curl_error($curl), 2);
        }

        return $answer;
    }

    /**
     * Pings for the first login the server accepts, an unreachable server never moves on to a weaker one
     */
    private function auth(): SubsonicAuthEnum
    {
        if ($this->auth instanceof SubsonicAuthEnum) {
            return $this->auth;
        }

        $remembered = ($this->isForgotten)
            ? null
            : SubsonicAuthEnum::tryFrom((int) $this->updateInfo?->getCountByKey($this->updateInfoKey));

        // a catalog without a user name holds an api key
        $logins = ($this->_username === '')
            ? [SubsonicAuthEnum::HEADER, SubsonicAuthEnum::API_KEY]
            : [SubsonicAuthEnum::TOKEN, SubsonicAuthEnum::HEADER, SubsonicAuthEnum::API_KEY, SubsonicAuthEnum::PASSWORD];

        if (in_array($remembered, $logins, true)) {
            $this->isRemembered = true;

            return $this->auth = $remembered;
        }

        foreach ($logins as $login) {
            $headers = ($login === SubsonicAuthEnum::HEADER) ? ['Authorization: Bearer ' . $this->_password] : [];
            $answer  = $this->send($this->getServer() . '/rest/ping.view?' . http_build_query($this->credentials($login)), $headers);
            $data    = is_string($answer) ? json_decode($answer, true) : null;
            if (!is_array($data) || !isset($data['subsonic-response']['status'])) {
                return $logins[0];
            }

            if ($data['subsonic-response']['status'] === 'ok') {
                $this->updateInfo?->setCountByKey($this->updateInfoKey, $login->value);

                return $this->auth = $login;
            }
        }

        return $this->auth = $logins[0];
    }

    /**
     * The login parameters, the key and the password are both the catalog's password field
     *
     * @return array<string, string>
     */
    private function credentials(SubsonicAuthEnum $auth): array
    {
        $salt  = bin2hex(random_bytes(8));
        $login = match ($auth) {
            SubsonicAuthEnum::TOKEN => ['u' => $this->_username, 't' => hash('md5', $this->_password . $salt), 's' => $salt, 'v' => '1.13.0'],
            SubsonicAuthEnum::HEADER => ['v' => '1.16.1'],
            SubsonicAuthEnum::API_KEY => ['apiKey' => $this->_password, 'v' => '1.16.1'],
            SubsonicAuthEnum::PASSWORD => ['u' => $this->_username, 'p' => $this->_password, 'v' => '1.8.0'],
        };

        return $login + ['c' => $this->_client, 'f' => 'json'];
    }

    /**
     * @param array<string, int|string>|null $object
     * @return array{success: bool, data: mixed}|bool|object|string
     */
    public function __call(string $action, ?array $object = null)
    {
        return $this->_querySubsonic($action, $object ?? []);
    }
}
