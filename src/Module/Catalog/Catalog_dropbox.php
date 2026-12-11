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
use Ampache\Module\System\AmpError;
use Ampache\Module\System\Core;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\Ui;
use Ampache\Module\Util\UtilityFactoryInterface;
use Ampache\Module\Util\VaInfo;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\SongFieldEnum;
use Ampache\Repository\Model\Video;
use Exception;
use Override;
use RuntimeException;
use stdClass;

/**
 * This class handles all actual work in regards to remote Dropbox catalogs.
 */
class Catalog_dropbox extends Catalog
{
    public string $path;
    private string $apikey = '';

    /** the refresh token Dropbox handed over when the catalog was connected */
    private string $authtoken = '';

    private int $count          = 0;
    private string $description = 'Dropbox Remote Catalog';
    private string $secret      = '';
    private string $type        = 'dropbox';
    private string $version     = '000002';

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

            $this->path           = $info['path'] ?? '';
            $this->apikey         = $info['apikey'] ?? '';
            $this->authtoken      = $info['authtoken'] ?? '';
            $this->secret         = $info['secret'] ?? '';
        }
    }

    /**
     * create_type
     *
     * This creates a new catalog type entry for a catalog
     * It checks to make sure its parameters is not already used before creating
     * the catalog.
     * @param array{
     *     apikey?: ?string,
     *     secret?: ?string,
     *     dropbox_code?: ?string,
     *     path?: ?string,
     * } $data
     */
    public static function create_type(int $catalog_id, array $data): bool
    {
        $apikey   = trim($data['apikey'] ?? '');
        $secret   = trim($data['secret'] ?? '');
        $code     = trim($data['dropbox_code'] ?? '');
        // Dropbox wants a leading slash and refuses a trailing one
        $path     = '/' . trim($data['path'] ?? '', '/');

        if ($apikey === '' || $secret === '' || $code === '') {
            AmpError::add('general', T_('Error: App key, App secret and Dropbox code Required for Dropbox Catalogs'));

            return false;
        }

        // Make sure this catalog isn't already in use by an existing catalog
        $catalogRepository = self::getCatalogRepository();
        if ($catalogRepository->subTypeValueExists(CatalogTypeEnum::DROPBOX, 'apikey', $apikey)) {
            debug_event('dropbox.catalog', 'Cannot add catalog with duplicate key ' . $apikey, 1);
            AmpError::add('general', sprintf(T_('Error: Catalog with %s already exists'), $apikey));

            return false;
        }

        $authtoken = self::trade_code($apikey, $secret, $code);
        if ($authtoken === null) {
            return false;
        }

        // the first scan would fail on a folder that does not exist, so it is refused here
        if ($path !== '/') {
            try {
                $folder = new DropboxClient($apikey, $secret, $authtoken)->getMetadata($path);
            } catch (RuntimeException $runtimeException) {
                AmpError::add('general', sprintf(T_('Dropbox did not answer: %s'), $runtimeException->getMessage()));

                return false;
            }

            if (($folder->{'.tag'} ?? '') !== 'folder') {
                AmpError::add('general', sprintf(T_('Your Dropbox app folder has no folder %s'), $path));

                return false;
            }
        }

        return $catalogRepository->insertSubType(
            CatalogTypeEnum::DROPBOX,
            ['apikey' => $apikey, 'secret' => $secret, 'authtoken' => $authtoken, 'path' => $path],
            $catalog_id
        );
    }

    /**
     * The refresh token for the code Dropbox showed, null with the reason to show when Dropbox says no
     */
    private static function trade_code(string $apikey, string $secret, string $code): ?string
    {
        try {
            return DropboxClient::exchangeCode($apikey, $secret, $code);
        } catch (RuntimeException $runtimeException) {
            AmpError::add('general', sprintf(T_('Dropbox did not take the code: %s'), $runtimeException->getMessage()));

            return null;
        }
    }

    public function add_file(DropboxClient $dropbox, stdClass $file): bool
    {
        $path = (string) $file->path_display;
        if ((int) $file->size > 0) {
            if (Catalog::is_audio_file($path)) {
                if ($this->get_gather_types('music') !== [] && $this->insert_song($dropbox, $file)) {
                    return true;
                }

                debug_event('dropbox.catalog', "read " . $path . " ignored, bad media type for this catalog.", 5);
            } elseif ($this->get_gather_types('video') !== []) {
                if (Catalog::is_video_file($path) && $this->insert_video($dropbox, $file)) {
                    return true;
                }

                debug_event('dropbox.catalog', "read " . $path . " ignored, bad media type for this video catalog.", 5);
            }
        } else {
            debug_event('dropbox.catalog', "read " . $path . " ignored, 0 bytes", 5);
        }

        return false;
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
            Ui::show_box_top(T_('Running Dropbox Remote Update') . '. . .');
        } elseif (defined('SSE_OUTPUT')) {
            Ui::update_text('', T_('Running Dropbox Remote Update') . '. . .');
        }

        $songsadded = $this->update_remote_catalog();
        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            Ui::show_box_bottom();
        }

        return $songsadded;
    }

    /**
     * cache_catalog_proc
     */
    public function cache_catalog_proc(): bool
    {
        return false;
    }

    /**
     * @return array<
     *     string,
     *     array{description: string, type: string, value?: scalar}
     * >
     */
    public function catalog_fields(): array
    {
        // the app key, the secret and the code are asked by the steps of get_create_help()
        return ['path' => ['description' => T_('Path'), 'type' => 'text', 'value' => '/']];
    }

    /**
     * @return string[]
     */
    public function check_catalog_proc(?Interactor $interactor = null): array
    {
        return [];
    }

    /**
     * check_remote_file
     *
     * checks to see if a remote song exists in the database or not
     * if it find a song it returns the UID
     */
    public function check_remote_file(string $file): ?int
    {
        return (Catalog::is_audio_file($file))
            ? self::getSongRepository()->findIdByFile($file)
            : self::getVideoRepository()->findIdByFile($file);
    }

    /**
     * clean_catalog_proc
     *
     * Removes songs that no longer exist.
     */
    public function clean_catalog_proc(?Interactor $interactor = null): int
    {
        $dead    = 0;
        $dropbox = $this->connect();
        if (!$dropbox instanceof DropboxClient) {
            return $dead;
        }

        $songRepository = self::getSongRepository();
        try {
            foreach ($songRepository->getFilesByCatalog($this->getId()) as $songId => $songFile) {
                debug_event('dropbox.catalog', 'Starting clean on ' . $songFile . ' (' . $songId . ')', 5);
                if (!$dropbox->getMetadata($songFile) instanceof stdClass) {
                    $dead++;
                    $songRepository->delete((int) $songId);
                }
            }
        } catch (RuntimeException $runtimeException) {
            $this->fail($runtimeException);

            return $dead;
        }

        $this->update_last_clean();

        return $dead;
    }

    public function count_scan_folders(?Interactor $interactor = null): void
    {
        $folderRepository = self::getFolderRepository();
        $folderRepository->update_folder_map();
        $folderRepository->update_folder_counts();
        $folderRepository->collectGarbage();
    }

    /**
     * gather_art
     *
     * This runs through all of the albums and finds art for them
     * This runs through all of the needs art albums and tries
     * to find the art for them from the mp3s
     * @param int[]|null $songs
     * @param int[]|null $videos
     */
    #[Override]
    public function gather_art(?array $songs = null, ?array $videos = null, ?Interactor $interactor = null): bool
    {
        // Make sure they've actually got methods
        $art_order = AmpConfig::get_array('art_order');
        if (count($art_order) === 0) {
            $interactor?->info(
                'art_order not set, Catalog::gather_art aborting',
                true
            );
            debug_event('dropbox.catalog', 'art_order not set, Catalog::gather_art aborting', 3);

            return true;
        }

        $dropbox = $this->connect();
        if (!$dropbox instanceof DropboxClient) {
            return false;
        }

        // Prevent the script from timing out
        set_time_limit(0);

        $search_count   = 0;
        $songRepository = self::getSongRepository();
        try {
            foreach ($this->get_songs() as $song) {
                if ($song->isNew() || empty($song->file)) {
                    continue;
                }

                $outfile = $this->fetch($dropbox, $song->file, true);
                if ($outfile === null) {
                    continue;
                }

                try {
                    // the art gatherer reads the file off disk, so the row points at the download while it runs
                    $songRepository->setField($song->id, SongFieldEnum::FILE, $outfile);
                    parent::gather_art([$song->id]);
                } finally {
                    $songRepository->setField($song->id, SongFieldEnum::FILE, $song->file);
                    $this->remove_tmp_file($outfile);
                }

                $search_count++;
                if (Ui::check_ticker()) {
                    Ui::update_text(T_('Searched'), $search_count);
                }
            }
        } catch (RuntimeException $runtimeException) {
            $this->fail($runtimeException);

            return false;
        }

        // One last time for good measure
        Ui::update_text(T_('Searched'), $search_count, 10000);

        return true;
    }

    /**
     * get_create_help
     * This returns hints on catalog creation
     */
    public function get_create_help(): string
    {
        // steps 4 and 5 stay out of reach until the key and the secret are in, step 5 until Dropbox is opened
        $keys = "var form = this.form, step = this.closest('li').nextElementSibling, ready = form.elements.apikey.value.trim() !== '' && form.elements.secret.value.trim() !== ''; step.inert = !ready; if (!ready) { step.nextElementSibling.inert = true; }";

        return '<ol class="catalog-help-steps"><li>'
            . sprintf(T_('On %s, create an app with %s and %s'), '<a target="_blank" rel="noopener" href="https://www.dropbox.com/developers/apps/create">Dropbox App Console</a>', '<b>Scoped access</b>', '<b>App folder</b>')
            . '<br />' . sprintf(T_('Your music then goes in %s of your Dropbox, and Path below is a folder inside it'), '<code>Apps/&lt;' . T_('app name') . '&gt;</code>')
            . '</li><li>' . sprintf(T_('In its %s tab, tick %s and %s, then %s'), '<b>Permissions</b>', '<code>files.metadata.read</code>', '<code>files.content.read</code>', '<b>Submit</b>')
            . '</li><li>' . sprintf(T_('In its %s tab, copy the App key and the App secret here'), '<b>Settings</b>')
            . '<label>' . T_('App key') . ' <input type="text" name="apikey" autocomplete="off" oninput="' . scrub_out($keys) . '" /></label>'
            . '<label>' . T_('App secret') . ' <input type="password" name="secret" autocomplete="new-password" oninput="' . scrub_out($keys) . '" /></label>'
            . '</li><li inert>' . $this->allow_step('this.closest("form").elements.apikey.value.trim()')
            . '</li><li inert>' . T_('Paste the code Dropbox shows')
            . '<label>' . T_('Dropbox code') . ' <input type="text" name="dropbox_code" autocomplete="off" /></label>'
            . '</li></ol>';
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
        return $this->apikey;
    }

    /**
     * get_path
     * This returns the current catalog path/uri
     */
    public function get_path(): string
    {
        return $this->path;
    }

    /**
     * get_rel_path
     */
    public function get_rel_path(string $file_path): string
    {
        $path = strpos($file_path, "|");

        if ($path === false) {
            return $file_path;
        }

        return substr($file_path, $path + 1);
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
     * get_virtual_path
     */
    public function get_virtual_path(string $file): string
    {
        return $this->apikey . '|' . $file;
    }

    /**
     * insert_video
     * This inserts a video file into the video file table the tag
     * information we can get is super sketchy so it's kind of a crap shoot here
     * @throws Exception
     */
    public function insert_video(DropboxClient $dropbox, stdClass $file): int
    {
        $path = (string) $file->path_display;
        if ($this->check_remote_file($path)) {
            debug_event('dropbox_catalog', 'Skipping existing song ' . $path, 5);

            return 0;
        }

        $outfile = $this->fetch($dropbox, $path);
        if ($outfile === null) {
            debug_event('dropbox.catalog', 'failed to download file', 2);

            return 0;
        }

        try {
            $vainfo = $this->getUtilityFactory()->createVaInfo(
                $outfile,
                $this->get_gather_types('video'),
                '',
                '',
                (string) $this->sort_pattern,
                (string) $this->rename_pattern
            );
            $vainfo->gather_tags();

            $tag_name           = VaInfo::get_tag_type($vainfo->tags, 'metadata_order_video');
            $results            = VaInfo::clean_tag_info($vainfo->tags, $tag_name, $outfile);
            $results['catalog'] = $this->getId();

            $results['file'] = $outfile;
            $video_id        = Video::insert($results);
            if ($results['art']) {
                $art = new Art($video_id, 'video');
                $art->insert_url($results['art']);

                if (AmpConfig::get('generate_video_preview')) {
                    Video::generate_preview($video_id);
                }
            }

            self::getVideoRepository()->setFile($video_id, $path);

            return $video_id;
        } finally {
            $this->remove_tmp_file($outfile);
        }
    }

    /**
     * install
     * This function installs the remote catalog
     */
    public function install(): bool
    {
        self::getCatalogRepository()->createSubTypeTable(CatalogTypeEnum::DROPBOX, ['apikey' => 'VARCHAR(255)', 'secret' => 'VARCHAR(255)', 'path' => 'VARCHAR(255)', 'authtoken' => 'VARCHAR(2048)']);

        return true;
    }

    /**
     * is_installed
     * This returns true or false if remote catalog is installed
     */
    public function is_installed(): bool
    {
        return self::getCatalogRepository()->subTypeTableExists(CatalogTypeEnum::DROPBOX);
    }

    /**
     * isReady
     */
    #[Override]
    public function isReady(): bool
    {
        return $this->authtoken !== '';
    }

    /**
     * move_catalog_proc
     * This function updates the file path of the catalog to a new location (unsupported)
     */
    public function move_catalog_proc(string $new_path): bool
    {
        return false;
    }

    #[Override]
    public function perform_ready(): void
    {
        global $dic;
        if (AmpConfig::get('demo_mode')) {
            return;
        }

        if (!$dic->get(RequestParserInterface::class)->verifyForm('dropbox_connect')) {
            AmpError::add('general', T_('The form expired, start again'));

            return;
        }

        $code = trim((string) ($_POST['dropbox_code'] ?? ''));
        if ($code === '') {
            AmpError::add('general', T_('Paste the code Dropbox shows after you allow Ampache'));

            return;
        }

        $authtoken = self::trade_code($this->apikey, $this->secret, $code);
        if ($authtoken !== null) {
            $this->authtoken = $authtoken;
            self::getCatalogRepository()->updateSubTypeValue(CatalogTypeEnum::DROPBOX, $this->getId(), 'authtoken', $authtoken);
        }
    }

    /**
     * @return array{
     *     file_path: string,
     *     file_name: string,
     *     file_size: int,
     *     file_type: string
     * }|null
     */
    public function prepare_media(Podcast_Episode|Video|Song $media): ?array
    {
        $dropbox = $this->connect();
        if (!$dropbox instanceof DropboxClient) {
            return null;
        }

        set_time_limit(0);
        try {
            $file = $this->fetch($dropbox, (string) $media->file);
        } catch (RuntimeException $runtimeException) {
            $this->fail($runtimeException);

            return null;
        }

        if ($file === null) {
            debug_event('dropbox.catalog', 'File not found on Dropbox: ' . $media->file, 3);

            return null;
        }

        // the copy is only needed while this request streams or reads it
        register_shutdown_function($this->remove_tmp_file(...), $file);

        return [
            'file_path' => $file,
            'file_name' => $media->getFileName(),
            'file_size' => $media->size,
            'file_type' => $media->type,
        ];
    }

    /**
     * scan_catalog_folders
     */
    public function scan_catalog_folders(?Interactor $interactor = null, bool $skipCounts = false): int
    {
        set_time_limit(0);

        $folderRepository = self::getFolderRepository();

        $this->count = $folderRepository->mapObjectsUnderCatalogRoot('song', self::getSongRepository()->getFilesByCatalog($this->getId()), (string) $this->name, $this->getId())
            + $folderRepository->mapObjectsUnderCatalogRoot('video', self::getVideoRepository()->getFilesByCatalog($this->getId()), (string) $this->name, $this->getId());

        if (!$skipCounts) {
            $this->count_scan_folders($interactor);
        }

        $interactor?->info(sprintf('Scan finished, %d updated in ', $this->count) . $this->name, true);

        return $this->count;
    }

    #[Override]
    public function show_ready_process(): void
    {
        $action = AmpConfig::get_web_path('/admin') . '/catalog.php?action=add_to_catalog&catalogs[]=' . $this->getId();

        Ui::show_box_top(sprintf(T_('Connect the Dropbox catalog "%s"'), scrub_out((string) $this->name)));
        echo AmpError::display('general');
        echo '<form method="post" action="' . scrub_out($action) . '"><ol class="catalog-help-steps">';
        echo '<li>' . $this->allow_step((string) json_encode($this->apikey)) . '</li>';
        echo '<li inert>' . T_('Paste the code Dropbox shows') . '<label>' . T_('Dropbox code') . ' <input type="text" name="dropbox_code" autocomplete="off" /></label></li>';
        echo '</ol>' . Core::form_register('dropbox_connect') . '<input type="hidden" name="perform_ready" value="1" /><input type="submit" value="' . T_('Connect') . '" /></form>';
        Ui::show_box_bottom();
    }

    /**
     * update_remote_catalog
     *
     * Pulls the data from a remote catalog and adds any missing songs to the
     * database.
     */
    public function update_remote_catalog(): int
    {
        $this->count = 0;

        $dropbox = $this->connect();
        if (!$dropbox instanceof DropboxClient) {
            return 0;
        }

        $songsadded = 0;
        try {
            debug_event('dropbox.catalog', "List contents for " . $this->path, 5);
            foreach ($dropbox->listFiles($this->path) as $file) {
                if ($this->add_file($dropbox, $file)) {
                    $songsadded++;
                }
            }
        } catch (RuntimeException $runtimeException) {
            $this->fail($runtimeException);

            return $songsadded;
        }

        /* Update the Catalog last_add */
        $this->update_last_add();

        Ui::update_text('', sprintf(T_('Catalog Update Finished.  Total Media: [%s]'), $this->count), 10000);

        return $songsadded;
    }

    public function verify_catalog_proc(?int $limit = 0, ?Interactor $interactor = null): int
    {
        set_time_limit(0);

        $date           = time();
        $updated        = 0;
        $utilityFactory = $this->getUtilityFactory();
        $dropbox        = $this->connect();
        if (!$dropbox instanceof DropboxClient) {
            return 0;
        }

        try {
            $songRepository = self::getSongRepository();
            foreach ($songRepository->getFileRowsByCatalog($this->getId()) as $row) {
                debug_event('dropbox.catalog', 'Starting verify on ' . $row['file'] . ' (' . $row['id'] . ')', 5);
                $path    = $row['file'];
                $meta    = $dropbox->getMetadata($path);
                if (!$meta instanceof stdClass) {
                    debug_event('dropbox.catalog', 'removing song', 5);
                    Ui::update_text('', sprintf(T_('Removing song: "%s"'), $row['title']));
                    $songRepository->delete((int) $row['id']);

                    continue;
                }

                $outfile = $this->fetch($dropbox, $path, true);
                if ($outfile === null) {
                    // Dropbox has the file, so a failed download says nothing about the song
                    continue;
                }

                debug_event('dropbox.catalog', 'updating song', 5);
                $song = new Song($row['id']);
                try {
                    $vainfo = $utilityFactory->createVaInfo(
                        $outfile,
                        $this->get_gather_types('music'),
                        '',
                        '',
                        (string) $this->sort_pattern,
                        (string) $this->rename_pattern
                    );
                    // only the head of the file is here, so lengths are worked out from the real size
                    $vainfo->forceSize((int) $meta->size);
                    $vainfo->gather_tags();
                    $vainfo->tags['general']['size'] = (int) $meta->size;

                    $key     = VaInfo::get_tag_type($vainfo->tags);
                    $results = VaInfo::clean_tag_info($vainfo->tags, $key, $outfile);
                } finally {
                    $this->remove_tmp_file($outfile);
                }

                // Must compare to original path, not temporary location.
                $results['file'] = $path;
                $info            = ($song->id !== 0) ? self::update_song_from_tags($results, $song) : [];
                if ($info['change'] ?? false) {
                    Ui::update_text('', sprintf(T_('Updated song: "%s"'), $row['title']));
                    $updated++;
                } else {
                    Ui::update_text('', sprintf(T_('Song up to date: "%s"'), $row['title']));
                }
            }

            $this->update_last_update($date);
        } catch (RuntimeException $runtimeException) {
            $this->fail($runtimeException);
        }

        return $updated;
    }

    /**
     * The step that opens Dropbox's consent page for the app key the javascript expression gives
     */
    private function allow_step(string $appKeyScript): string
    {
        // the key may still be typed in, so the address is built on click, which also opens the next step
        $open = "var key = " . $appKeyScript . "; if (!key) { return false; } this.href = 'https://www.dropbox.com/oauth2/authorize?response_type=code&token_access_type=offline&client_id=' + encodeURIComponent(key); this.closest('li').nextElementSibling.inert = false;";

        return sprintf(T_('Click %s, sign in if asked, and click %s'), '<a class="catalog-action-button" target="_blank" rel="noopener" href="https://www.dropbox.com/oauth2/authorize" onclick="' . scrub_out($open) . '">' . T_('Allow Ampache on Dropbox') . '</a>', '<b>' . T_('Allow') . '</b>');
    }

    /**
     * The client for this catalog, null with an error to show until the catalog is connected
     */
    private function connect(): ?DropboxClient
    {
        if (!$this->isReady()) {
            AmpError::add('general', T_('This Dropbox catalog is not connected yet, click "Connect to Dropbox" on its row'));

            return null;
        }

        return new DropboxClient($this->apikey, $this->secret, $this->authtoken);
    }

    /**
     * Shows why Dropbox stopped; a refused token is forgotten so the catalog asks to be connected again
     */
    private function fail(RuntimeException $runtimeException): void
    {
        debug_event('dropbox.catalog', 'Dropbox error: ' . $runtimeException->getMessage(), 2);
        if ($runtimeException->getCode() === 401) {
            $this->authtoken = '';
            self::getCatalogRepository()->updateSubTypeValue(CatalogTypeEnum::DROPBOX, $this->getId(), 'authtoken', '');
            AmpError::add('general', sprintf(T_('Dropbox no longer accepts this catalog (%s), click "Connect to Dropbox" on its row to allow Ampache again'), $runtimeException->getMessage()));

            return;
        }

        AmpError::add('general', T_('API Error: cannot connect to Dropbox.') . ' ' . $runtimeException->getMessage());
    }

    /**
     * The file downloaded under its own name, in a folder of its own; null when Dropbox does not send it
     * @throws RuntimeException when Dropbox no longer accepts the catalog
     */
    private function fetch(DropboxClient $dropbox, string $path, bool $partial = false): ?string
    {
        $folder = Core::get_tmp_dir() . DIRECTORY_SEPARATOR . uniqid('dropbox-', true);
        mkdir($folder);
        $file = $folder . DIRECTORY_SEPARATOR . basename($path);
        try {
            if ($dropbox->download($path, $file, $partial)) {
                return $file;
            }
        } catch (RuntimeException $runtimeException) {
            $this->remove_tmp_file($file);

            throw $runtimeException;
        }

        $this->remove_tmp_file($file);

        return null;
    }

    private function getUtilityFactory(): UtilityFactoryInterface
    {
        global $dic;

        return $dic->get(UtilityFactoryInterface::class);
    }

    /**
     * insert_song
     *
     * Insert a song that isn't already in the database.
     * @throws Exception
     */
    private function insert_song(DropboxClient $dropbox, stdClass $file): bool
    {
        $path = (string) $file->path_display;
        if ($this->check_remote_file($path)) {
            debug_event('dropbox_catalog', 'Skipping existing song ' . $path, 5);

            return false;
        }

        $outfile = $this->fetch($dropbox, $path);
        if ($outfile === null) {
            return false;
        }

        try {
            $vainfo = $this->getUtilityFactory()->createVaInfo(
                $outfile,
                $this->get_gather_types('music'),
                '',
                '',
                (string) $this->sort_pattern,
                (string) $this->rename_pattern
            );
            $vainfo->gather_tags();

            $key     = VaInfo::get_tag_type($vainfo->tags);
            $results = VaInfo::clean_tag_info($vainfo->tags, $key, $outfile);
            // Set the remote path
            $results['file']    = $path;
            $results['catalog'] = $this->getId();

            // Set the remote path
            if (isset($results['artist']) && ($results['artist'] !== '' && $results['artist'] !== '0') && (isset($results['album']) && ($results['album'] !== '' && $results['album'] !== '0'))) {
                $this->count++;
                $results['file'] = $outfile;
                $song_id         = Song::insert($results);
                if ($song_id) {
                    parent::gather_art([$song_id]);

                    $results['file'] = $path;
                    self::getSongRepository()->setField($song_id, SongFieldEnum::FILE, $results['file']);
                }
            } else {
                debug_event(
                    'dropbox.catalog',
                    $results['file'] . " ignored because it is an orphan songs. Please check your catalog patterns.",
                    5
                );
            }

            return true;
        } finally {
            $this->remove_tmp_file($outfile);
        }
    }

    /**
     * Removes a file fetch() handed out, with the folder made for it
     */
    private function remove_tmp_file(string $file): void
    {
        if (is_file($file)) {
            unlink($file);
        }

        rmdir(dirname($file));
    }
}
