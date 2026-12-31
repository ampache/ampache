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
use Ampache\Module\Art\Art;
use Ampache\Module\Playback\Stream;
use Ampache\Module\System\AmpError;
use Ampache\Module\System\Core;
use Ampache\Module\Util\Ui;
use Ampache\Module\Util\VaInfo;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\SongFieldEnum;
use Ampache\Repository\Model\Video;
use Ampache\Repository\UpdateInfoRepositoryInterface;
use Exception;

/**
 * This class handles all actual work in regards to remote Subsonic catalogs.
 */
class Catalog_subsonic extends Catalog
{
    /** @var string The `update_info` key, before the catalog id, of the login the server accepted */
    public const string AUTH_KEY = 'subsonic_auth_';

    public string $password;
    public string $uri = '';
    public string $username;
    private int $count                = 0;
    private ?SubsonicClient $subsonic = null;
    private string $type              = 'subsonic';
    private string $version           = '000002';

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

            $this->uri      = $info['uri'] ?? '';
            $this->username = $info['username'] ?? '';
            $this->password = $info['password'] ?? '';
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

        // the password may be an api key, which needs no user name
        if (!strlen($password)) {
            AmpError::add('general', T_('No username or password was specified'));

            return false;
        }

        // Make sure this uri isn't already in use by an existing catalog
        $catalogRepository = self::getCatalogRepository();
        if ($catalogRepository->subTypeValueExists(CatalogTypeEnum::SUBSONIC, 'uri', $uri)) {
            debug_event('subsonic.catalog', 'Cannot add catalog with duplicate uri ' . $uri, 1);
            /* HINT: subsonic catalog URI */
            AmpError::add('general', sprintf(T_('This path belongs to an existing Subsonic Catalog: %s'), $uri));

            return false;
        }

        return $catalogRepository->insertSubType(
            CatalogTypeEnum::SUBSONIC,
            ['uri' => $uri, 'username' => $username, 'password' => $password],
            $catalog_id
        );
    }

    /**
     * add_to_catalog
     * @param null|array<string, string|bool> $options
     */
    public function add_to_catalog(?array $options = null, ?Interactor $interactor = null): int
    {
        // Prevent the script from timing out
        set_time_limit(0);

        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            Ui::show_box_top(T_('Running Subsonic Remote Update'));
        } elseif (defined('SSE_OUTPUT')) {
            Ui::update_text('', T_('Running Subsonic Remote Update'));
        }

        $songsadded = $this->_update_remote_catalog();
        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            Ui::show_box_bottom();
        }

        return $songsadded;
    }

    public function cache_catalog_file(string $file_target, string $media_file): bool
    {
        return Catalog::cache_remote_file($file_target, $media_file, $this->getAuthHeaders());
    }

    /**
     * cache_catalog_proc
     */
    public function cache_catalog_proc(): bool
    {
        $this->_createClient();

        $remote       = AmpConfig::get('cache_remote');
        $cache_path   = (string) AmpConfig::get('cache_path', '');
        $cache_target = (string) AmpConfig::get('cache_target', '');
        // need a destination, source and target format
        if (!$remote || !is_dir($cache_path) || !$cache_target) {
            debug_event('subsonic.catalog', 'Check your cache_path cache_target and cache_remote settings', 5);

            return false;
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
                debug_event('subsonic.catalog', 'Cache error: no target for ' . $row['id'], 2);
                continue;
            }

            $file_exists = is_file($file_target);
            if (!$file_exists || Core::get_filesize($file_target) === 0) {
                $old_target_file = rtrim(trim($cache_path), '/') . '/' . $this->getId() . '/' . $row['id'] . '.' . $cache_target;
                $old_file_exists = is_file($old_target_file);
                if ($old_file_exists) {
                    // check for the old path first
                    rename($old_target_file, $file_target);
                    debug_event('subsonic.catalog', 'Moved: ' . $row['id'] . ' from: {' . $old_target_file . '}' . ' to: {' . $file_target . '}', 5);
                } else {
                    // These preferences are stored in bps; the cache isn't a player so it always takes the default rate
                    $max_bitrate   = AmpConfig::get_int('max_bit_rate');
                    $user_bit_rate = Stream::get_player_bitrate();

                    // If the user's crazy, that's no skin off our back
                    if ($user_bit_rate > $max_bitrate) {
                        $max_bitrate = $user_bit_rate;
                    }

                    $options = [
                        'format' => $cache_target,
                        // Subsonic maxBitRate is expressed in kbps
                        'maxBitRate' => (int) ($max_bitrate / 1000),
                    ];

                    $remote_url = $this->subsonic->parameterize($row['file'] . '&', $options);
                    if (
                        $remote_url
                        && Catalog::cache_remote_file($file_target, $remote_url, $this->getAuthHeaders())
                    ) {
                        debug_event('subsonic.catalog', 'Saved: ' . $row['id'] . ' to: {' . $file_target . '}', 5);
                    } else {
                        debug_event('subsonic.catalog', 'Cache error: ' . $row['id'], 2);
                    }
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
     */
    public function check_remote_song(string $db_file, string $remote_id): ?int
    {
        $songRepository = self::getSongRepository();

        // Check by urls first
        if ($remote_id !== '' && $remote_id !== '0') {
            $songId = $songRepository->findIdByFilePattern($this->uri . '/rest/stream.view?id=' . $remote_id . '&filename=' . urlencode($db_file));
            if ($songId !== null) {
                $songRepository->setField($songId, SongFieldEnum::FILE, $db_file);
                Song::update_song_map([$remote_id], 'subsonic_' . $this->getId(), $songId);

                return $songId;
            }
        }

        return $songRepository->findIdByFile($db_file);
    }

    /**
     * clean_catalog_proc
     *
     * Removes subsonic songs that no longer exist.
     */
    public function clean_catalog_proc(?Interactor $interactor = null): int
    {
        $this->_createClient();

        $dead = 0;

        $songRepository = self::getSongRepository();
        foreach ($songRepository->getFilesByCatalog($this->getId()) as $songId => $songFile) {
            $row = ['id' => $songId, 'file' => $songFile];
            debug_event('subsonic.catalog', 'Starting work on ' . $row['file'] . ' (' . $row['id'] . ')', 5);
            $remove = false;
            try {
                $songid = $this->url_to_songid($row['file']);
                $song   = $this->subsonic->querySubsonic('getSong', ['id' => $songid]);
                if (!is_array($song) || !$song['success']) {
                    $remove = true;
                }
            } catch (Exception $error) {
                debug_event('subsonic.catalog', 'Clean error: ' . $error->getMessage(), 2);
            }

            if (!$remove) {
                debug_event('subsonic.catalog', 'keeping song', 5);
            } else {
                debug_event('subsonic.catalog', 'removing song', 5);
                $dead++;
                $songRepository->delete((int) $row['id']);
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
            'subsonic.catalog: update_folder_map',
            true
        );
        debug_event('subsonic.catalog', 'update_folder_map', 5);
        self::getFolderRepository()->update_folder_map();

        // update counts after update has finished
        $interactor?->info(
            'subsonic.catalog: update_folder_counts',
            true
        );
        debug_event('subsonic.catalog', 'update_folder_counts', 5);
        self::getFolderRepository()->update_folder_counts();

        if ($this->count > 0) {
            $interactor?->info(
                'subsonic.catalog: collectGarbage',
                true
            );
            debug_event('subsonic.catalog', 'collectGarbage', 5);
            self::getFolderRepository()->collectGarbage();
        }
    }

    /**
     * Drops the remembered login after a failed stream
     */
    public function forgetAuth(): void
    {
        $this->_createClient();

        $this->subsonic->forget();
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
        return T_('Subsonic Remote Catalog');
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
        $this->_createClient();

        $remote_id = ($media->file && filter_var($media->file, FILTER_VALIDATE_URL))
            ? preg_replace('/^.*[?&]id=([^&]+).*$/', '$1', html_entity_decode($media->file))
            : Song::get_song_map_object_id($media->getId(), 'remote_' . $this->getId());
        if (!$remote_id) {
            return null;
        }

        $song = $this->subsonic->querySubsonic(
            'getSong',
            ['id' => $remote_id]
        );

        if (is_array($song) && $song['success']) {
            return $this->_gather_tags($song['data']['song']);
        }

        return null;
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
     * The headers a url from getRemoteStreamingUrl() has to be fetched with
     *
     * @return list<string>
     */
    public function getAuthHeaders(): array
    {
        $this->_createClient();

        return $this->subsonic->getHeaders();
    }

    /**
     * Returns the remote streaming-url if supported
     */
    public function getRemoteStreamingUrl(Podcast_Episode|Video|Song $media, ?string $action = null): ?string
    {
        $this->_createClient();

        if (filter_var($media->file, FILTER_VALIDATE_URL)) {
            return $this->subsonic->parameterize($media->file . '&');
        }

        $remote_id = Song::get_song_map_object_id($media->id, 'subsonic_' . $this->getId());
        if (!in_array($remote_id, [null, '', '0'], true) && $media->file !== null) {
            $action = ($action === 'download')
                ? 'download'
                : 'stream';

            return $this->subsonic->parameterize($this->uri . '/rest/' . $action . '.view?id=' . $remote_id . '&filename=' . urlencode($media->file) . '&');
        }

        debug_event('subsonic.catalog', 'Unable to find external url for ' . $media->id, 1);

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insertArt(array $data, ?int $song_Id = null): bool
    {
        $this->_createClient();

        $song = new Song($song_Id);
        $art  = new Art($song->album, 'album');
        if (AmpConfig::get('album_art_max_height') && AmpConfig::get('album_art_max_width')) {
            $size = (int) max(AmpConfig::get('album_art_max_width'), AmpConfig::get('album_art_max_height'));
        } else {
            $size = 275;
        }

        $image = $this->subsonic->querySubsonic('getCoverArt', ['id' => (string) $data['coverArt'], 'size' => $size], true);

        return (
            is_string($image)
            && $art->insert($image, '', false) === true
        );
    }

    /**
     * install
     * This function installs the remote catalog
     */
    public function install(): bool
    {
        self::getCatalogRepository()->createSubTypeTable(CatalogTypeEnum::SUBSONIC, ['uri' => 'VARCHAR(255)', 'username' => 'VARCHAR(255)', 'password' => 'VARCHAR(255)']);

        return true;
    }

    /**
     * is_installed
     * This returns true or false if remote catalog is installed
     */
    public function is_installed(): bool
    {
        return self::getCatalogRepository()->subTypeTableExists(CatalogTypeEnum::SUBSONIC);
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
        debug_event('subsonic.catalog', 'Scan starting on ' . $this->name . ' (' . time() . ')', 4);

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
        debug_event('subsonic.catalog', sprintf('Scan finished, %d updated in ', $this->count) . $this->name, 4);

        return $this->count;
    }

    public function url_to_songid(string $url): int
    {
        $song_id = 0;
        preg_match('/\?id=(\d*)&/', $url, $matches);
        if ($matches !== []) {
            $song_id = $matches[1];
        }

        return (int) $song_id;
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
     * _createClient
     */
    private function _createClient(): void
    {
        if (!$this->subsonic instanceof SubsonicClient) {
            global $dic;

            $this->subsonic = new SubsonicClient($this->username, $this->password, $this->uri);
            $this->subsonic->remember($dic->get(UpdateInfoRepositoryInterface::class), self::AUTH_KEY . $this->getId());
        }
    }

    /**
     * _gather_tags
     *
     * Gathers tags from a remote song JSON element
     * @param array<string, mixed> $song
     * @return array<string, mixed>|null
     */
    private function _gather_tags(array $song): ?array
    {
        if (!$this->subsonic instanceof SubsonicClient) {
            return null;
        }

        $album       = $this->subsonic->querySubsonic('getAlbum', ['id' => $song['parent']]);
        $albumartist = (is_array($album) && isset($album['data']['album']['parent']))
            ? $this->subsonic->querySubsonic('getArtist', ['id' => $album['data']['album']['parent']])
            : null;

        $data = VaInfo::get_default_info();
        // album_artist isn't included in the song response
        if (is_array($albumartist) && $albumartist['success']) {
            $data['albumartist'] = html_entity_decode((string) $albumartist['data']['artist']['name']);
        }

        $data['artist'] = html_entity_decode((string) $song['artist']);
        $data['album']  = html_entity_decode((string) $song['album']);
        $data['title']  = html_entity_decode((string) $song['title']);

        $data['year']     = $song['year'];
        $data['bitrate']  = $song['bitRate'] * 1000;
        $data['size']     = $song['size'];
        $data['time']     = $song['duration'];
        $data['track']    = $song['track'];
        $data['disk']     = $song['discNumber'];
        $data['coverArt'] = $song['coverArt'];
        $data['mode']     = 'vbr';
        if (isset($song['genres'])) {
            $data['genre'] = [];
            foreach ($song['genres'] as $genre) {
                $data['genre'][] = html_entity_decode((string) $genre);
            }
        } elseif (isset($song['genre'])) {
            $data['genre'] = explode(',', html_entity_decode((string) $song['genre']));
        }

        $data['file']    = $song['path'];
        $data['catalog'] = $this->getId();

        return $data;
    }

    /**
     * _update_remote_catalog
     *
     * Pulls the data from a remote catalog and adds any missing songs to the database.
     */
    private function _update_remote_catalog(string $action = 'add'): int
    {
        debug_event('subsonic.catalog', 'Updating remote catalog...', 5);

        $this->_createClient();

        $date       = time();
        $songsadded = 0;
        $offset     = 0;
        // Get all albums
        while (true) {
            $albumList = $this->subsonic->querySubsonic(
                'getAlbumList',
                [
                    'type' => 'alphabeticalByName',
                    'size' => 500,
                    'offset' => $offset
                ]
            );
            if (!is_array($albumList)) {
                break;
            }

            $offset += 500;
            if ($albumList['success']) {
                if (count($albumList['data']['albumList']) === 0) {
                    break;
                }

                foreach ($albumList['data']['albumList']['album'] as $anAlbum) {
                    $album = $this->subsonic->querySubsonic('getMusicDirectory', ['id' => $anAlbum['id']]);
                    if (is_array($album) && $album['success']) {
                        foreach ($album['data']['directory']['child'] as $child) {
                            // Use getSong to get more details
                            $getSong = $this->subsonic->querySubsonic(
                                'getSong',
                                ['id' => $child['id']]
                            );

                            if (!is_array($getSong) || !$getSong['success']) {
                                continue;
                            }

                            $song = $getSong['data']['song'];
                            if (Catalog::is_audio_file($song['path'])) {
                                $song_id   = 0;
                                $remote_id = $song['id'];
                                $db_file   = $song['path'];

                                $existing_song = false;
                                $song_id_check = $this->check_remote_song($db_file, $remote_id);
                                if ($song_id_check) {
                                    $existing_song = true;
                                }

                                if (
                                    $action === 'add'
                                    && $existing_song
                                ) {
                                    debug_event('subsonic.catalog', 'Skipping existing song ' . $song_id_check, 5);
                                    if (Song::get_song_map_object_id($song_id_check, 'subsonic_' . $this->getId()) !== $remote_id) {
                                        Song::update_song_map([$remote_id], 'subsonic_' . $this->getId(), $song_id_check);
                                    }

                                    continue;
                                }

                                if (
                                    $action === 'verify'
                                    && !$existing_song
                                ) {
                                    continue;
                                }

                                $data = $this->_gather_tags($song);
                                if (!$data) {
                                    debug_event('subsonic.catalog', 'Unable to gather song data ' . $child['id'], 3);
                                    continue;
                                }

                                if ($action === 'add') {
                                    debug_event('subsonic.catalog', 'Adding song ' . $data['path'], 5);
                                    $song_id = Song::insert($data);
                                    if (!$song_id) {
                                        debug_event('subsonic.catalog', 'Insert failed for ' . $data['path'], 1);
                                        /* HINT: filename (file path) */
                                        AmpError::add('general', sprintf(T_('Unable to insert song - %s'), $data['path']));
                                        continue;
                                    }

                                    if ($data['coverArt']) {
                                        $this->insertArt($data, $song_id);
                                    }

                                    $songsadded++;
                                } elseif ($action === 'verify' && $existing_song) {
                                    // If we already have the song, update it
                                    $song_id = (int) $song_id_check;
                                    if ($song_id > 0) {
                                        $current_song = new Song($song_id);
                                        $current_song->fill_ext_info();

                                        $info = ($current_song->id !== 0) ? self::update_song_from_tags($data, $current_song) : [];
                                        if ($info['change'] ?? false) {
                                            debug_event('subsonic.catalog', 'Updated existing song ' . $song_id, 5);
                                            $songsadded++;
                                        }
                                    }
                                }

                                // Update the remote id for streaming / lookup
                                if ($song_id !== 0 && Song::get_song_map_object_id($song_id, 'subsonic_' . $this->getId()) !== $remote_id) {
                                    Song::update_song_map([$remote_id], 'subsonic_' . $this->getId(), $song_id);
                                }
                            }
                        }
                    }
                }
            } else {
                break;
            }
        }

        Ui::update_text(
            T_("Updated"),
            T_('Completed updating Subsonic Catalog(s)') . " " . /* HINT: Number of songs */ sprintf(nT_(
                '%s Song added',
                '%s Songs added',
                $songsadded
            ), $songsadded),
            0
        );

        debug_event('subsonic.catalog', 'Catalog updated.', 4);

        // Update the last update value based on the action
        if ($action === 'verify') {
            $this->update_last_update($date);
        } else {
            $this->update_last_add();
        }

        return $songsadded;
    }
}
