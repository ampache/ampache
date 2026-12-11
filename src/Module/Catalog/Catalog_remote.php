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

use Ahc\Cli\IO\Interactor;
use Ampache\Config\AmpConfig;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Art\Art;
use Ampache\Module\Playback\Stream;
use Ampache\Module\System\AmpError;
use Ampache\Module\System\Core;
use Ampache\Module\Util\Ui;
use Ampache\Module\Util\UrlValidatorInterface;
use Ampache\Module\Util\VaInfo;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\SongFieldEnum;
use Ampache\Repository\Model\Video;
use AmpacheApi\AmpacheApi;
use Exception;
use SimpleXMLElement;

/**
 * This class handles all actual work in regards to remote catalogs.
 */
class Catalog_remote extends Catalog
{
    private const string CMD_ALBUM = 'album';

    private const string CMD_ARTIST = 'artist';

    private const string CMD_ARTISTS = 'artists';

    private const string CMD_DOWNLOAD = 'download';

    private const string CMD_PING = 'ping';

    private const string CMD_SONG = 'song';

    private const string CMD_SONG_TAGS = 'song_tags';

    private const string CMD_SONGS = 'songs';

    private const string CMD_STREAM = 'stream';

    private const string CMD_URL_TO_SONG = 'url_to_song';

    public string $password;
    public string $uri = '';
    public string $username;
    private int $count                 = 0;
    private string $description        = 'Ampache Remote Catalog';
    private ?AmpacheApi $remote_handle = null;

    // new servers support pulling tags from VaInfo
    private bool $song_tags = true;
    private string $type    = 'remote';
    private string $version = '000001';

    /**
     * Constructor
     *
     * Catalog class constructor, pulls catalog information
     */
    public function __construct(?int $catalog_id = null)
    {
        if ($catalog_id) {
            $info                 = $this->get_info($catalog_id, static::DB_TABLENAME);
            $this->id             = (int) ($info['id'] ?? 0);
            $this->name           = $info['name'] ?? null;
            $this->catalog_type   = $info['catalog_type'] ?? null;
            $this->enabled        = (bool) ($info['enabled'] ?? false);
            $this->last_update    = (int) ($info['last_update'] ?? 0);
            $this->last_add       = (int) ($info['last_add'] ?? 0);
            $this->last_clean     = (int) ($info['last_clean'] ?? 0);
            $this->rename_pattern = $info['rename_pattern'] ?? '';
            $this->sort_pattern   = $info['sort_pattern'] ?? '';
            $this->gather_types   = $info['gather_types'] ?? '';

            $this->uri      = (string) ($info['uri'] ?? '');
            $this->username = (string) ($info['username'] ?? '');
            $this->password = (string) ($info['password'] ?? '');
        }
    }

    /**
     * create_type
     *
     * This creates a new catalog type entry for a catalog
     * It checks to make sure its parameters is not already used before creating
     * the catalog.
     * @param array{
     *     uri?: string,
     *     username?: ?string,
     *     password?: ?string,
     * } $data
     */
    public static function create_type(int $catalog_id, array $data): bool
    {
        $uri      = rtrim(trim($data['uri'] ?? ''), '/');
        $username = $data['username'] ?? '';
        $password = $data['password'] ?? '';

        if (!str_starts_with($uri, 'http://') && !str_starts_with($uri, 'https://')) {
            AmpError::add('general', T_('Remote Catalog type was selected, but the path is not a URL'));

            return false;
        }

        // refuses a uri naming the loopback interface, a private network or another address the server must not
        // be made to request on an administrator's behalf; the same check runs again before every connection
        if (!self::getUrlValidator()->isPublicHttpUrl($uri)) {
            AmpError::add('general', T_('Failed to connect to the remote server'));

            return false;
        }

        if (!strlen($username) || !strlen($password)) {
            AmpError::add('general', T_('No username or password was specified'));

            return false;
        }

        $password = hash('sha256', $password);

        // Make sure this uri isn't already in use by an existing catalog
        $catalogRepository = self::getCatalogRepository();
        if ($catalogRepository->subTypeValueExists(CatalogTypeEnum::REMOTE, 'uri', $uri)) {
            debug_event('remote.catalog', 'Cannot add catalog with duplicate uri ' . $uri, 1);
            /* HINT: remote URI */
            AmpError::add('general', sprintf(T_('This path belongs to an existing remote Catalog: %s'), $uri));

            return false;
        }

        return $catalogRepository->insertSubType(
            CatalogTypeEnum::REMOTE,
            ['uri' => $uri, 'username' => $username, 'password' => $password],
            $catalog_id
        );
    }

    /**
     * @deprecated inject dependency
     */
    private static function getUrlValidator(): UrlValidatorInterface
    {
        global $dic;

        return $dic->get(UrlValidatorInterface::class);
    }

    /**
     * add_to_catalog
     * @param null|array<string, string|bool> $options
     * @throws Exception
     */
    public function add_to_catalog(?array $options = null, ?Interactor $interactor = null): int
    {
        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            Ui::show_box_top(T_('Running Remote Update'));
        } elseif (defined('SSE_OUTPUT')) {
            Ui::update_text('', T_('Running Remote Update'));
        }

        $songsadded = $this->_update_remote_catalog();
        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            Ui::show_box_bottom();
        }

        return $songsadded;
    }

    public function cache_catalog_file(string $file_target, string $media_file): bool
    {
        return Catalog::cache_remote_file($file_target, $media_file);
    }

    /**
     * cache_catalog_proc
     */
    public function cache_catalog_proc(): bool
    {
        $this->_connect();

        // If we don't get anything back we failed and should bail now
        if (!$this->remote_handle instanceof AmpacheApi) {
            debug_event('remote.catalog', 'Connection to remote server failed', 1);

            return false;
        }

        try {
            $handshake = $this->remote_handle->info();
        } catch (Exception) {
            return false;
        }

        if (!$handshake instanceof SimpleXMLElement) {
            return false;
        }

        $remote       = AmpConfig::get('cache_remote');
        $cache_path   = (string) AmpConfig::get('cache_path', '');
        $cache_target = (string) AmpConfig::get('cache_target', '');
        // need a destination, source and target format
        if (!is_dir($cache_path) || !$remote || !$cache_target) {
            debug_event('remote.catalog', 'Check your cache_path cache_target and cache_remote settings', 5);

            return false;
        }

        // These preferences are stored in bps; the cache isn't a player so it always takes the default rate
        $max_bitrate   = AmpConfig::get_int('max_bit_rate');
        $user_bit_rate = Stream::get_player_bitrate();

        // If the user's crazy, that's no skin off our back
        if ($user_bit_rate > $max_bitrate) {
            $max_bitrate = $user_bit_rate;
        }

        foreach (self::getSongRepository()->getFilesByCatalog($this->getId()) as $songId => $songFile) {
            // substring_index(file, '.', -1) hands back the whole name when there is no dot in it
            $row = [
                'id' => $songId,
                'file' => $songFile,
                'extension' => (str_contains($songFile, '.')) ? substr($songFile, (int) strrpos($songFile, '.') + 1) : $songFile,
            ];
            $file_target = ($row['id'] && $cache_target === $row['extension'])
                ? Catalog::get_cache_path($row['id'], $this->getId(), $cache_path, $cache_target)
                : null;
            if (in_array($file_target, [null, '', '0'], true)) {
                debug_event('remote.catalog', 'Cache error: no target for ' . $row['id'], 2);
                continue;
            }

            if (!is_file($file_target) || Core::get_filesize($file_target) === 0) {
                $old_target_file = rtrim(trim($cache_path), '/') . '/' . $this->getId() . '/' . $row['id'] . '.' . $row['extension'];
                $old_file_exists = is_file($old_target_file);
                if ($old_file_exists) {
                    // check for the old path first
                    rename($old_target_file, $file_target);
                    debug_event('remote.catalog', 'Moved: ' . $row['id'] . ' from: {' . $old_target_file . '}' . ' to: {' . $file_target . '}', 5);
                } else {
                    $song       = new Song($row['id']);
                    $remote_url = $this->getRemoteStreamingUrl($song, self::CMD_DOWNLOAD);
                    if (
                        !in_array($remote_url, [null, '', '0'], true)
                        && Catalog::cache_remote_file($file_target, $remote_url)
                    ) {
                        debug_event('remote.catalog', 'Saved: ' . $row['id'] . ' to: {' . $file_target . '}', 5);
                    } else {
                        debug_event('remote.catalog', 'Cache error: ' . $row['id'], 2);
                    }
                }

                try {
                    // keep alive just in case
                    $this->remote_handle?->send_command(self::CMD_PING);
                } catch (Exception $error) {
                    debug_event(self::class, 'PING error: ' . $error->getMessage(), 2);

                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return array<
     *     string,
     *     array{description: string, type: string}
     * >
     */
    public function catalog_fields(): array
    {
        return ['uri' => ['description' => T_('URI'), 'type' => 'url'], 'username' => ['description' => T_('Username'), 'type' => 'text'], 'password' => ['description' => T_('Password'), 'type' => 'password']];
    }

    /**
     * @return string[]
     */
    public function check_catalog_proc(?Interactor $interactor = null): array
    {
        return [];
    }

    /**
     * check_remote_song
     *
     * checks to see if a remote song exists in the database or not
     * if it find a song it returns the UID
     * @param string[] $song_urls
     */
    public function check_remote_song(array $song_urls, string $db_file, string $remote_id): ?int
    {
        if ($song_urls === [] || $db_file === '') {
            return null;
        }

        $songRepository = self::getSongRepository();

        // Check by remote id urls first
        if ($remote_id !== '' && $remote_id !== '0') {
            $songId = $songRepository->findIdByFilePattern($this->uri . '/play/index.php?%&type=song%&oid=' . $remote_id . '&%');
            if ($songId !== null) {
                $songRepository->setField($songId, SongFieldEnum::FILE, $db_file);
                Song::update_song_map([$remote_id], 'remote_' . $this->getId(), $songId);

                return $songId;
            }
        }

        // Update old urls to the new format if needed
        foreach ($song_urls as $old_url) {
            // Check for old formats and update the URL to the current version
            $songId = $songRepository->findIdByFile($old_url);
            if ($songId !== null) {
                $songRepository->setField($songId, SongFieldEnum::FILE, $db_file);

                return $songId;
            }
        }

        // Check current format
        return $songRepository->findIdByFile($db_file);
    }

    /**
     * clean_catalog_proc
     *
     * Removes remote songs that no longer exist.
     */
    public function clean_catalog_proc(?Interactor $interactor = null): int
    {
        $this->_connect();
        if (!$this->remote_handle instanceof AmpacheApi) {
            debug_event('remote.catalog', 'Remote login failed', 1);

            return 0;
        }

        $dead           = 0;
        $songRepository = self::getSongRepository();
        foreach ($songRepository->getFilesByCatalog($this->getId()) as $songId => $songFile) {
            $row = ['id' => $songId, 'file' => $songFile];
            debug_event('remote.catalog', 'Starting work on ' . $row['file'] . ' (' . $row['id'] . ')', 5);
            try {
                $song  = null;
                $asked = true;
                if (filter_var($row['file'], FILTER_VALIDATE_URL)) {
                    // lookup by url
                    $song = $this->remote_handle->send_command(self::CMD_URL_TO_SONG, ['url' => $row['file']]);
                } else {
                    // lookup by remote id
                    $remote_id = Song::get_song_map_object_id($row['id'], 'remote_' . $this->getId());
                    $asked     = (bool) $remote_id;
                    if ($asked) {
                        $song = $this->remote_handle->send_command(self::CMD_SONG, ['filter' => $remote_id]);
                    }
                }

                if (
                    $song instanceof SimpleXMLElement
                    && $song->song
                    && ((int) $song->song->attributes()->id) > 0
                ) {
                    debug_event('remote.catalog', 'keeping song', 5);
                    continue;
                }

                // last_error() distinguishes "the server says it no longer has this song" from "we never got a usable answer"
                $api_error = ($asked)
                    ? $this->remote_handle->last_error()
                    : null;

                if ($api_error !== null && $api_error['type'] === 'transport') {
                    debug_event('remote.catalog', 'Remote server stopped answering, abandoning the clean: ' . $api_error['message'], 1);

                    return $dead;
                }

                if ($api_error !== null && $api_error['code'] !== ErrorCodeEnum::NOT_FOUND) {
                    debug_event('remote.catalog', 'Keeping ' . $row['id'] . ', server answered ' . $api_error['code'] . ': ' . $api_error['message'], 3);

                    continue;
                }

                debug_event('remote.catalog', 'removing song', 5);
                $dead++;
                $songRepository->delete((int) $row['id']);
            } catch (Exception $error) {
                // send_command only throws when the client itself refuses to send, which will be just as true for the next song
                debug_event('remote.catalog', 'Abandoning the clean: ' . $error->getMessage(), 1);

                return $dead;
            }
        }

        return $dead;
    }

    /**
     * count_scan_folders
     */
    public function count_scan_folders(?Interactor $interactor = null): void
    {
        // insert object mapping after scanning new folders
        $interactor?->info(
            'remote.catalog: update_folder_map',
            true
        );
        debug_event('remote.catalog', 'update_folder_map', 5);
        self::getFolderRepository()->update_folder_map();

        // update counts after update has finished
        $interactor?->info(
            'remote.catalog: update_folder_counts',
            true
        );
        debug_event('remote.catalog', 'update_folder_counts', 5);
        self::getFolderRepository()->update_folder_counts();

        if ($this->count > 0) {
            $interactor?->info(
                'remote.catalog: collectGarbage',
                true
            );
            debug_event('remote.catalog', 'collectGarbage', 5);
            self::getFolderRepository()->collectGarbage();
        }
    }

    /**
     * get_create_help
     * This returns hints on catalog creation
     */
    public function get_create_help(): string
    {
        return "";
    }

    /**
     * get_description
     * This returns the description of this catalog
     */
    public function get_description(): string
    {
        return $this->description;
    }

    /**
     * get_f_info
     */
    public function get_f_info(): string
    {
        return $this->uri;
    }

    /**
     * get_path
     * This returns the current catalog path/uri
     */
    public function get_path(): string
    {
        return $this->uri;
    }

    /**
     * get_rel_path
     */
    public function get_rel_path(string $file_path): string
    {
        $catalog_path = rtrim($this->uri, "/");

        return (str_replace($catalog_path . "/", "", $file_path));
    }

    /**
     * get_remote_tags
     * @return null|array<string, mixed>
     */
    public function get_remote_tags(Podcast_Episode|Video|Song $media): ?array
    {
        $this->_connect();
        if (!$this->remote_handle instanceof AmpacheApi) {
            debug_event('remote.catalog', 'connection error', 1);

            return null;
        }

        $results   = [];
        $remote_id = ($media->file && filter_var($media->file, FILTER_VALIDATE_URL))
            ? preg_replace('/^.*[?&]oid=([^&]+).*$/', '$1', html_entity_decode($media->file))
            : Song::get_song_map_object_id($media->getId(), 'remote_' . $this->getId());
        if (!$remote_id) {
            return null;
        }

        $song = $this->remote_handle->send_command(self::CMD_SONG, ['filter' => $remote_id]);

        if ($song instanceof SimpleXMLElement
        && $song->song
        && ((int) $song->song->attributes()->id) > 0) {
            return $this->_gather_tags($song->song);
        }

        return $results;
    }

    /**
     * get_type
     * This returns the current catalog type
     */
    public function get_type(): string
    {
        return $this->type;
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
     * Returns the remote streaming-url if supported
     */
    public function getRemoteStreamingUrl(Podcast_Episode|Video|Song $media, ?string $action = null): ?string
    {
        $this->_connect();

        // If we don't get anything back we failed and should bail now
        if (!$this->remote_handle instanceof AmpacheApi) {
            debug_event('remote.catalog', 'Connection to remote server failed', 1);

            return null;
        }

        if (filter_var($media->file, FILTER_VALIDATE_URL)) {
            $handshake = $this->remote_handle->info();
            if (!$handshake instanceof SimpleXMLElement) {
                debug_event('remote.catalog', 'Handshake with remote server failed', 1);

                return null;
            }

            return $media->file . '&ssid=' . $handshake->auth;
        }

        $remote_id = Song::get_song_map_object_id($media->id, 'remote_' . $this->getId());
        if (!$remote_id) {
            debug_event('remote.catalog', 'Unable to identify remote id ' . $media->id . '. Update the catalog.', 1);

            return null;
        }

        $options = [
            'filter' => $remote_id,
            'type' => 'song'
        ];

        return ($action === 'download')
            ? $this->remote_handle->get_command_url(self::CMD_DOWNLOAD, $options)
            : $this->remote_handle->get_command_url(self::CMD_STREAM, $options);
    }

    /**
     * install
     * This function installs the remote catalog
     */
    public function install(): bool
    {
        self::getCatalogRepository()->createSubTypeTable(CatalogTypeEnum::REMOTE, ['uri' => 'VARCHAR(255)', 'username' => 'VARCHAR(255)', 'password' => 'VARCHAR(255)']);

        return true;
    }

    /**
     * is_installed
     * This returns true or false if remote catalog is installed
     */
    public function is_installed(): bool
    {
        return self::getCatalogRepository()->subTypeTableExists(CatalogTypeEnum::REMOTE);
    }

    /**
     * move_catalog_proc
     * This function updates the file path of the catalog to a new location (unsupported)
     */
    public function move_catalog_proc(string $new_path): bool
    {
        return false;
    }

    /**
     * @return null|array{
     *     file_path: string,
     *     file_name: string,
     *     file_size: int,
     *     file_type: string
     * }
     */
    public function prepare_media(Podcast_Episode|Video|Song $media): ?array
    {
        return null;
    }

    /**
     * scan_catalog_folders
     *
     * No directory to walk, so this maps the catalog's existing songs to their folders instead
     */
    public function scan_catalog_folders(?Interactor $interactor = null, bool $skipCounts = false): int
    {
        set_time_limit(0);

        $interactor?->info(
            'Scan starting on ' . $this->name,
            true
        );
        debug_event('remote.catalog', 'Scan starting on ' . $this->name . ' (' . time() . ')', 4);

        $this->count = self::getFolderRepository()->mapObjectsUnderCatalogRoot(
            'song',
            self::getSongRepository()->getFilesByCatalog($this->getId()),
            (string) $this->name,
            $this->getId()
        );

        if (!$skipCounts) {
            $this->count_scan_folders($interactor);
        }

        $interactor?->info(
            sprintf('Scan finished, %d updated in ', $this->count) . $this->name,
            true
        );
        debug_event('remote.catalog', sprintf('Scan finished, %d updated in ', $this->count) . $this->name, 4);

        return $this->count;
    }

    /**
     * verify_catalog_proc
     */
    public function verify_catalog_proc(?int $limit = 0, ?Interactor $interactor = null): int
    {
        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            Ui::show_box_top(T_('Running Remote Update'));
        } elseif (defined('SSE_OUTPUT')) {
            Ui::update_text('', T_('Running Remote Update'));
        }

        $songsupdated = $this->_update_remote_catalog('verify');
        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            Ui::show_box_bottom();
        }

        return $songsupdated;
    }

    /**
     * _connect
     *
     * Connects to the remote catalog that we are.
     */
    private function _connect(): void
    {
        if ($this->remote_handle instanceof AmpacheApi
            && $this->remote_handle->state() === 'CONNECTED'
        ) {
            return;
        }

        // the remote client below has no address policy of its own, so the check that ran at catalog creation
        // runs again here: the uri's dns answer isn't guaranteed to still be a public address at connect time
        if (!self::getUrlValidator()->isPublicHttpUrl($this->uri)) {
            debug_event('remote.catalog', 'Refusing to connect to ' . $this->uri, 1);
            if (defined('CLI')) {
                echo T_('Failed to connect to the remote server') . "\n";
            }

            if (defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
                AmpError::add('general', T_('Failed to connect to the remote server'));
                Ui::update_text(T_('There Was a Problem'), T_('Failed to connect to the remote server'), 10000);
            }

            $this->remote_handle = null;

            return;
        }

        try {
            $this->remote_handle = new AmpacheApi(
                [
                    'username' => $this->username,
                    'password' => $this->password,
                    'server' => $this->uri,
                    'debug' => false,
                    'debug_callback' => 'debug_event',
                    'api_secure' => (str_starts_with($this->uri, 'https://')),
                    'api_format' => 'xml',
                    // the remote server may be older than this one and ApiHandler only rolls a version up, so 6 is the highest all of them answer
                    'server_version' => 6,
                    'url_validator' => static fn(string $url): bool => self::getUrlValidator()->isPublicHttpUrl($url),
                ]
            );
        } catch (Exception $exception) {
            debug_event('remote.catalog', 'Connection error: ' . $exception->getMessage(), 1);
            if (defined('CLI')) {
                echo T_('Failed to connect to the remote server') . "\n";
            }

            if (defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
                AmpError::add('general', $exception->getMessage());
                Ui::update_text(T_('There Was a Problem'), $exception->getMessage(), 10000);
            }

            $this->remote_handle = null;
        }

        if (
            $this->remote_handle instanceof AmpacheApi
            && $this->remote_handle->state() !== 'CONNECTED'
        ) {
            debug_event('remote.catalog', 'API client failed to connect', 1);
            if (defined('CLI')) {
                echo T_('Failed to connect to the remote server') . "\n";
            }

            if (defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
                AmpError::add('general', T_('Failed to connect to the remote server'));
                Ui::update_text(T_('There Was a Problem'), T_('Failed to connect to the remote server'), 10000);
            }

            $this->remote_handle = null;
        }
    }

    /**
     * _gather_tags
     *
     * Gathers tags from a remote song XML element
     * @return null|array<string, mixed>
     */
    private function _gather_tags(SimpleXMLElement $song): ?array
    {
        $this->_connect();
        if (!$this->remote_handle instanceof AmpacheApi) {
            debug_event('remote.catalog', 'connection error', 1);

            return null;
        }

        $remote_id = (int) ($song->attributes()->id ?? 0);
        if ($remote_id === 0) {
            return null;
        }

        $tags = ($this->song_tags)
            ? $this->remote_handle->send_command(self::CMD_SONG_TAGS, ['filter' => $remote_id])
            : null;

        // Iterate over the songs we retrieved and insert them
        if (
            $tags instanceof SimpleXMLElement
            && (property_exists($tags, 'song_tag') && $tags->song_tag !== null)
        ) {
            $song_tags = $tags->song_tag;
            $data      = [];
            foreach ($song_tags->children() as $name => $value) {
                $key = (string) $name;
                if (count($song_tags->$name) > 1) {
                    // Key in XML multiple times so it's an array
                    if (!is_array($data[$key])) {
                        $data[$key] = [];
                    }

                    if ((string) $value !== '' && (string) $value !== '0') {
                        $data[$key][] = (string) $value;
                    }
                } else {
                    // single value
                    $data[$key] = ((string) $value === '' || (string) $value === '0')
                        ? null
                        : (string) $value;
                }
            }

            $data['catalog'] = $this->getId();
            $data['file']    = (string) $song->filename;

            if (is_string($data['artists'])) {
                $data['artists'] = (empty($data['artists']))
                    ? null
                    : [$data['artists']];
            }

            if (is_string($data['genre'])) {
                $data['genre'] = (empty($data['genre']))
                    ? null
                    : [$data['genre']];
            }

            if (is_string($data['mb_albumartistid_array'])) {
                $data['mb_albumartistid_array'] = (empty($data['mb_albumartistid_array']))
                    ? null
                    : [$data['mb_albumartistid_array']];
            }

            if (is_string($data['mb_artistid_array'])) {
                $data['mb_artistid_array'] = (empty($data['mb_artistid_array']))
                    ? null
                    : [$data['mb_artistid_array']];
            }
        } else {
            // Older servers do not have access to song_tags function
            $this->song_tags = false;

            $genres = [];
            foreach ($song->genre as $genre) {
                $genres[] = (string) $genre->name;
            }

            $albumartistids = [];
            $albumartists   = [];
            foreach ($song->albumartist as $albumartist) {
                $albumartistids[] = (string) $albumartist->attributes()->id;
                $albumartists[]   = (string) $albumartist->name;
            }

            $artistids = [];
            $artists   = [];
            foreach ($song->artist as $artist) {
                $artistids[] = (string) $artist->attributes()->id;
                $artists[]   = (string) $artist->name;
            }

            $albumid = (property_exists($song, 'album') && $song->album !== null) ? (int) $song->album->attributes()->id : null;
            $album   = ($albumid) ? $this->remote_handle->send_command(self::CMD_ALBUM, ['filter' => $albumid]) : null;

            $album_data = (object) [];
            if (
                $album instanceof SimpleXMLElement
                && $album->album->count() > 0
            ) {
                $albumartistids = [];
                $album_data     = $album->album;
                foreach ($album_data->albumartist as $albumartist) {
                    $albumartistids[] = (string) $albumartist->attributes()->id;
                    $albumartists[]   = (string) $albumartist->name;
                }
            }

            $mb_artistid       = null;
            $mb_artistid_array = [];
            foreach ($artistids as $artistid) {
                $artist = $this->remote_handle->send_command(self::CMD_ARTIST, ['filter' => $artistid]);
                if (
                    $artist instanceof SimpleXMLElement
                    && $artist->artist->count() > 0
                ) {
                    $artist_data = $artist->artist;
                    $mb_artistid = (isset($artist_data[0])) ? $artist_data[0]->mbid : null;
                    foreach ($artist_data->artist as $artist) {
                        if (!empty($artist->mbid)) {
                            $mb_artistid_array[] = (string) $artist->mbid;
                        }
                    }
                }
            }

            $mb_albumartistid       = null;
            $mb_albumartistid_array = [];
            foreach ($albumartistids as $artistid) {
                $artist = $this->remote_handle->send_command(self::CMD_ARTIST, ['filter' => $artistid]);
                if (
                    $artist instanceof SimpleXMLElement
                    && $artist->artist->count() > 0
                ) {
                    $artist_data      = $artist->artist;
                    $mb_albumartistid = (isset($artist_data[0])) ? $artist_data[0]->mbid : null;
                    foreach ($artist_data->artist as $artist) {
                        if (!empty($artist->mbid)) {
                            $mb_albumartistid_array[] = (string) $artist->mbid;
                        }
                    }
                }
            }

            /** @see VaInfo::DEFAULT_INFO */
            $data = [
                'albumartist' => ($albumartists === []) ? null : $albumartists[0],
                'album' => (property_exists($song, 'album') && $song->album !== null) ? (string) $song->album->name : null,
                'artist' => ($artists === []) ? null : $artists[0],
                'artists' => $artists,
                'art' => null,
                'audio_codec' => null,
                'barcode' => null,
                'bitrate' => (property_exists($song, 'bitrate') && $song->bitrate !== null) ? (string) $song->bitrate : null,
                'bpm' => (property_exists($song, 'bpm') && $song->bpm !== null) ? (string) $song->bpm : null,
                'catalog_number' => null,
                'catalog' => $this->getId(),
                'channels' => (property_exists($song, 'channels') && $song->channels !== null) ? (string) $song->channels : null,
                'comment' => (property_exists($song, 'comment') && $song->comment !== null) ? (string) $song->comment : null,
                'composer' => (property_exists($song, 'composer') && $song->composer !== null) ? (string) $song->composer : null,
                'description' => null,
                'disk' => (property_exists($song, 'disk') && $song->disk !== null) ? (string) $song->disk : null,
                'disksubtitle' => (property_exists($song, 'disksubtitle') && $song->disksubtitle !== null) ? (string) $song->disksubtitle : null,
                'display_x' => null,
                'display_y' => null,
                'encoding' => null,
                'file' => (string) $song->filename,
                'frame_rate' => null,
                'genre' => $genres,
                'isrc' => null,
                'language' => null,
                'lyrics' => null,
                'mb_albumartistid' => $mb_albumartistid,
                'mb_albumartistid_array' => (empty($mb_albumartistid_array)) ? null : $mb_albumartistid_array,
                'mb_albumid_group' => (isset($album_data->mbid_group)) ? (string) $album_data->mbid_group : null,
                'mb_albumid' => (isset($album_data->mbid)) ? (string) $album_data->mbid : null,
                'mb_artistid' => $mb_artistid,
                'mb_artistid_array' => (empty($mb_artistid_array)) ? null : $mb_artistid_array,
                'mb_trackid' => (property_exists($song, 'mbid') && $song->mbid !== null) ? (string) $song->mbid : null,
                'mime' => (property_exists($song, 'mime') && $song->mime !== null) ? (string) $song->mime : null,
                'mode' => (property_exists($song, 'mode') && $song->mode !== null) ? (string) $song->mode : null,
                'original_name' => null,
                'original_year' => null,
                'publisher' => (property_exists($song, 'publisher') && $song->publisher !== null) ? (string) $song->publisher : null,
                'r128_album_gain' => (property_exists($song, 'r128_album_gain') && $song->r128_album_gain !== null) ? (string) $song->r128_album_gain : null,
                'r128_track_gain' => (property_exists($song, 'r128_track_gain') && $song->r128_track_gain !== null) ? (string) $song->r128_track_gain : null,
                'rate' => (property_exists($song, 'rate') && $song->rate !== null) ? (string) $song->rate : null,
                'rating' => null,
                'release_date' => null,
                'release_status' => null,
                'release_type' => null,
                'replaygain_album_gain' => (property_exists($song, 'replaygain_album_gain') && $song->replaygain_album_gain !== null) ? (string) $song->replaygain_album_gain : null,
                'replaygain_album_peak' => (property_exists($song, 'replaygain_album_peak') && $song->replaygain_album_peak !== null) ? (string) $song->replaygain_album_peak : null,
                'replaygain_track_gain' => (property_exists($song, 'replaygain_track_gain') && $song->replaygain_track_gain !== null) ? (string) $song->replaygain_track_gain : null,
                'replaygain_track_peak' => (property_exists($song, 'replaygain_track_peak') && $song->replaygain_track_peak !== null) ? (string) $song->replaygain_track_peak : null,
                'resolution_x' => null,
                'resolution_y' => null,
                'size' => (property_exists($song, 'size') && $song->size !== null) ? (string) $song->size : null,
                'version' => null,
                'summary' => null,
                'time' => (property_exists($song, 'time') && $song->time !== null) ? (string) $song->time : null,
                'title' => (property_exists($song, 'title') && $song->title !== null) ? (string) $song->title : null,
                'totaldisks' => null,
                'totaltracks' => null,
                'track' => (property_exists($song, 'track') && $song->track !== null) ? (string) $song->track : null,
                'video_bitrate' => null,
                'video_codec' => null,
                'year' => (property_exists($song, 'year') && $song->year !== null) ? (string) $song->year : null,
            ];

            // If we don't have an album artist, use the artist
            if (empty($data['albumartist']) && (isset($data['artist']) && ($data['artist'] !== '' && $data['artist'] !== '0'))) {
                $data['albumartist'] = $data['artist'];
            }

            // different name for the mbid
            if (empty($data['mb_trackid']) && (property_exists($song, 'mbid') && $song->mbid !== null) && !empty($song->mbid)) {
                $data['mb_trackid'] = $song->mbid;
            }
        }

        return $data;
    }

    /**
     * _update_remote_catalog
     *
     * Pulls the data from a remote catalog and adds any missing songs to the database.
     */
    private function _update_remote_catalog(string $action = 'add'): int
    {
        set_time_limit(0);

        $this->_connect();
        if (!$this->remote_handle instanceof AmpacheApi) {
            debug_event('remote.catalog', 'connection error', 1);

            return 0;
        }

        // Get the song count, etc.
        $remote_catalog_info = $this->remote_handle->info();
        if (!$remote_catalog_info instanceof SimpleXMLElement) {
            return 0;
        }

        $total = ($remote_catalog_info->songs > 0)
            ? (string) $remote_catalog_info->songs
            : (string) $remote_catalog_info->max_song;
        debug_event('remote.catalog', sprintf(nT_('%s song was found', '%s songs were found', $total), $total), 4);

        Ui::update_text(
            T_("Remote Catalog Updated"),
            /* HINT: count of songs found */
            sprintf(nT_('%s song was found', '%s songs were found', $total), $total)
        );

        $cache_path   = (string) AmpConfig::get('cache_path', '');
        $cache_target = (string) AmpConfig::get('cache_target', '');
        $web_path     = AmpConfig::get_web_path('/client');

        if (($web_path === '' || $web_path === '0') && !empty(AmpConfig::get('fallback_url'))) {
            $web_path = rtrim((string) AmpConfig::get('fallback_url'), '/');
        }

        $date = time();

        // Hardcoded for now
        $step       = 500;
        $current    = 0;
        $songsadded = 0;
        $songsFound = true;

        while (
            $total > $current
            && $songsFound
        ) {
            $start = $current;
            $current += $step;
            try {
                $songs = $this->remote_handle->send_command(self::CMD_SONGS, ['offset' => $start, 'limit' => $step]);
                // Iterate over the songs we retrieved and insert them
                if (
                    $songs instanceof SimpleXMLElement
                    && $songs->song->count() > 0
                ) {
                    foreach ($songs->song as $song) {
                        if (!$song->url) {
                            continue;
                        }

                        $song_id   = 0;
                        $remote_id = (string) $song->attributes()->id;

                        // Update URLS to the current format for remote catalogs
                        $old_url = (string) preg_replace('/ssid=[0-9a-z]*&/', '', (string) $song->url);
                        $db_url  = (string) preg_replace('/ssid=[0-9a-z]*&/', 'client=' . urlencode($web_path) . '&', (string) $song->url);
                        $db_file = (string) $song->filename;

                        if ($db_file === '' || $db_file === '0') {
                            continue;
                        }

                        $existing_song = false;
                        $song_id_check = $this->check_remote_song([$old_url, $db_url], $db_file, $remote_id);
                        if ($song_id_check) {
                            $existing_song = true;
                        }

                        // stop checking everything depending on the action taken
                        if ($action === 'add') {
                            if ($existing_song) {
                                debug_event('remote.catalog', 'Skip existing song: ' . $song_id_check, 5);
                                if (Song::get_song_map_object_id($song_id_check, 'remote_' . $this->getId()) !== $remote_id) {
                                    Song::update_song_map([$remote_id], 'remote_' . $this->getId(), $song_id_check);
                                }

                                continue;
                            }

                            $data = $this->_gather_tags($song) ?? [];

                        }

                        if (
                            $action === 'verify'
                            && !$existing_song
                        ) {
                            continue;
                        }

                        $file_target = ($song_id_check && ($cache_target !== '' && $cache_target !== '0') && $cache_target === (string) $song->stream_format)
                            ? Catalog::get_cache_path($song_id_check, $this->getId(), $cache_path, $cache_target)
                            : null;

                        if ($action === 'verify') {
                            if (
                                $file_target !== null
                                && is_file($file_target)
                                && filemtime($file_target) > ($date - (60 * 60 * 24 * 30)) // 30 day
                            ) {
                                // get file tags directly from the cached file
                                $media = new Song($song_id_check);
                                $data  = $this->get_media_tags($media, ['music'], $this->sort_pattern ?? '', $this->rename_pattern ?? '', $file_target);
                                // don't overwtrite the database path
                                $data['file'] = $db_file;
                            } else {
                                $data = $this->_gather_tags($song) ?? [];
                            }
                        }

                        //debug_event('remote.catalog', 'DATA ' . print_r($data, true), 1);
                        if (empty($data['title']) || empty($data['artist']) || empty($data['album'])) {
                            debug_event('remote.catalog', 'Skipping song with no title, artist or album: ' . $db_file, 3);

                            continue;
                        }

                        $song_id = null;
                        if ($action === 'add') {
                            $song_id = Song::insert($data);
                            if (!$song_id) {
                                debug_event('remote.catalog', 'Insert failed for ' . $old_url, 1);
                                if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
                                    /* HINT: Song Title */
                                    AmpError::add('general', T_(sprintf('Unable to insert song - %s', $old_url)));
                                    echo AmpError::display('general');
                                    flush();
                                }
                            } else {
                                $songsadded++;
                            }
                        } elseif ($action === 'verify' && $existing_song) {
                            // If we already have the song, update it
                            $song_id = Catalog::get_id_from_file($db_file, 'song');
                            if ($song_id !== 0) {
                                $current_song = new Song($song_id);
                                $current_song->fill_ext_info();

                                $info = ($current_song->id !== 0) ? self::update_song_from_tags($data, $current_song) : [];
                                if ($info['change'] ?? false) {
                                    debug_event('remote.catalog', 'Updated existing song ' . $song_id, 5);
                                    $songsadded++;
                                }
                            }
                        }

                        if ($song_id) {
                            // Update the remote id for streaming / lookup
                            if (Song::get_song_map_object_id($song_id, 'remote_' . $this->getId()) !== $remote_id) {
                                Song::update_song_map([$remote_id], 'remote_' . $this->getId(), $song_id);
                            }

                            // update missing art
                            if (
                                (int) $song->has_art === 1
                                && $song->art
                            ) {
                                $current_song = new Song($song_id);
                                $art          = new Art($current_song->album, 'album');
                                if (!$art->has_db_info()) {
                                    $art->insert_url((string) $song->art, false);
                                }
                            }
                        }
                    }
                } else {
                    $songsFound = false;
                }
            } catch (Exception $error) {
                debug_event('remote.catalog', 'Songs parsing error: ' . $error->getMessage(), 1);
                if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
                    AmpError::add('general', $error->getMessage());
                    echo AmpError::display('general');
                    flush();
                }
            }
        }

        $total_artists = ($remote_catalog_info->artists > 0)
            ? $remote_catalog_info->artists
            : $remote_catalog_info->max_artist;

        // Hardcoded for now
        $current      = 0;
        $artistsFound = true;

        while (
            $total_artists > $current
            && $artistsFound
        ) {
            $start = $current;
            $current += $step;
            try {
                $artists = $this->remote_handle->send_command(self::CMD_ARTISTS, ['offset' => $start, 'limit' => $step]);
                // Iterate over the songs we retrieved and insert them
                if (
                    $artists instanceof SimpleXMLElement
                    && $artists->artist->count() > 0
                ) {
                    foreach ($artists->artist as $artist) {
                        if (!$artist->art) {
                            continue;
                        }

                        $artist_id = Artist::check((string) $artist->name, (string) $artist->mbid, null, true);
                        if (
                            $artist_id
                            && (int) $artist->has_art === 1
                            && $artist->art
                        ) {
                            $art = new Art($artist_id, 'artist');
                            if (!$art->has_db_info()) {
                                $art->insert_url((string) $artist->art, false);
                            }
                        }
                    }
                } else {
                    $artistsFound = false;
                }
            } catch (Exception $error) {
                debug_event('remote.catalog', 'Artists parsing error: ' . $error->getMessage(), 1);
            }
        }

        Ui::update_text(T_("Updated"), T_("Completed updating remote Catalog(s)."), 10000);

        // Update the last update value based on the action
        if ($action === 'verify') {
            $this->update_last_update($date);
        } else {
            $this->update_last_add();
        }

        return $songsadded;
    }
}
