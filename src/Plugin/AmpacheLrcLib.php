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

namespace Ampache\Plugin;

use Ampache\Config\AmpConfig;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Playback\Stream;
use Ampache\Module\System\Core;
use Ampache\Module\System\Preference;
use Ampache\Module\Util\UrlValidatorInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Collator;
use Override;
use Throwable;
use WpOrg\Requests\Requests;

class AmpacheLrcLib extends AmpachePlugin implements PluginGetLyricsInterface
{
    private const int CONNECT_TIMEOUT = 3;

    private const int REQUEST_TIMEOUT = 7;

    #[Override]
    public string $categories = 'lyrics';

    #[Override]
    public string $description = 'Get lyrics from an LrcLib compatible server';

    #[Override]
    public string $max_ampache = '999999';

    #[Override]
    public string $min_ampache = '360022';

    #[Override]
    public string $name = 'LrcLib';

    public string $site_url = 'https://lrclib.net';

    #[Override]
    public string $url = 'https://lrclib.net/';

    public string $user_agent = 'Ampache-LrcLib-Plugin/1.0';

    #[Override]
    public string $version = '000001';

    /**
     * Constructor
     */
    public function __construct(
        private readonly UrlValidatorInterface $urlValidator,
    ) {
        $this->description = T_('Get lyrics from an LrcLib compatible server');
    }

    /**
     * get_lyrics
     * This will look web services for a song lyrics, a matching timed (LRC) version before a plain one.
     * @return null|array{'text': string, 'url': string}
     */
    public function get_lyrics(Song $song): ?array
    {
        debug_event(self::class, 'get_lyrics', 3);
        $response = $this->_query_server(
            '/api/search',
            'track_name=' . urlencode((string) $song->title) . '&artist_name=' . urlencode($song->get_parent_fullname()) . '&album_name=' . urlencode($song->get_album_fullname())
        );
        if (!is_array($response)) {
            return null;
        }

        $collator = new Collator('root');
        $collator->setStrength(Collator::PRIMARY);

        $plain = null;
        foreach ($response as $item) {
            $synced = trim((string) ($item['syncedLyrics'] ?? ''));
            $text   = trim((string) ($item['plainLyrics'] ?? ''));
            $checks = [
                'duration matches' => !$item['duration'] || !$song->time || abs((int) $item['duration'] - $song->time) < 5,
                'song title matches' => $collator->compare($item['trackName'], (string) $song->title) === 0,
                'artist matches' => $collator->compare($item['artistName'], $song->get_parent_fullname()) === 0,
                'album matches' => $collator->compare($item['albumName'], $song->get_album_fullname()) === 0,
                'has lyrics' => $synced !== '' || $text !== '',
            ];

            if (array_all($checks, fn(bool $value) => $value)) {
                $found = [
                    'text' => ($synced !== '') ? $synced : $text,
                    'url' => $this->site_url . '/api/get/' . $item['id'],
                ];
                // a timed match wins outright; the first plain one is kept in case nothing better follows
                if ($synced !== '') {
                    return $found;
                }

                $plain ??= $found;

                continue;
            }

            $checks_values = [
                'durations' => ((int) $item['duration']) . " /vs/ " . $song->time,
                'song title' => $item['trackName'] . ' /vs/ ' . $song->title,
                'artist' => $item['artistName'] . ' /vs/ ' . $song->get_parent_fullname(),
                'album' => $item['albumName'] . ' /vs/ ' . $song->get_album_fullname(),
                'has lyrics' => $synced !== '' || $text !== '',
            ];

            debug_event(self::class, 'get_lyrics check failed: ' . var_export($checks, true) . '\n' . var_export($checks_values, true), 3);
        }

        return $plain;
    }

    /**
     * install
     * This is a required plugin function
     */
    public function install(): bool
    {
        return Preference::insert('lrclib_site_url', 'LrcLib site URL', '', AccessLevelEnum::MANAGER->value, 'string', 'plugins', $this->name);
    }

    /**
     * load
     * This is a required plugin function; here it populates the prefs we
     * need for this object.
     */
    public function load(User $user): bool
    {
        $user->set_preferences();
        $data = $user->prefs;
        // load system when nothing is given
        if (trim((string) $data['lrclib_site_url']) === '') {
            $data                    = [];
            $data['lrclib_site_url'] = Preference::get_by_user(-1, 'lrclib_site_url');
        }

        if (strlen(trim((string) $data['lrclib_site_url'])) !== 0) {
            $site_url = trim((string) $data['lrclib_site_url']);
        } else {
            debug_event(self::class, 'No LrcLib site URL, metadata plugin skipped', 3);

            return false;
        }

        $this->site_url   = rtrim($site_url, '/');
        $this->user_agent = 'Ampache/' . AmpConfig::get('version') . ' (' . Stream::get_base_url() . ')';

        return true;
    }

    /**
     * uninstall
     * This is a required plugin function
     */
    public function uninstall(): bool
    {
        return Preference::delete('lrclib_site_url');
    }

    /**
     * upgrade
     * This is a recommended plugin function
     */
    public function upgrade(): bool
    {
        return true;
    }

    /**
     * @return null|array<int, array{
     *     id: int,
     *     name: string,
     *     trackName: string,
     *     artistName: string,
     *     albumName: string,
     *     duration: float,
     *     plainLyrics: string|null,
     *     syncedLyrics: string|null,
     * }>
     */
    protected function _query_server(string $path_str, string $query_str = ''): ?array
    {
        $url = ($query_str === '' || $query_str === '0')
            ? $this->site_url . $path_str
            : $this->site_url . $path_str . '?' . $query_str;

        // lrclib_site_url is an admin-configured preference, validated like any other outbound fetch
        if (!$this->urlValidator->isPublicHttpUrl($url)) {
            debug_event(self::class, 'Refusing to fetch lyrics from ' . $url, 3);

            return null;
        }

        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $this->user_agent
        ];

        debug_event(self::class, 'Searching for lyrics: ' . $url, 5);
        $options = Core::requests_options([
            'timeout' => self::REQUEST_TIMEOUT,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            // a redirect could point the request at an internal host the check above refused
            'follow_redirects' => false,
        ]);

        try {
            $request = Requests::get($url, $headers, $options);
        } catch (Throwable $throwable) {
            debug_event(self::class, 'Request error: ' . $throwable->getMessage(), 1);

            return null;
        }

        // sleep for 0.5s
        usleep(500000);

        $response = json_decode($request->body, true);

        return ($request->success && is_array($response))
            ? $response
            : null;
    }
}
