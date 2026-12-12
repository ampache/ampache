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

namespace Ampache\Module\Beets;

use Ahc\Cli\IO\Interactor;
use Ampache\Gui\Catalog\CatalogProgressTypeEnum;
use Ampache\Gui\Catalog\CatalogProgressView;
use Ampache\Module\Metadata\MetadataManagerInterface;
use Ampache\Module\System\AmpError;
use Ampache\Module\Util\Ui;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Video;

/**
 * Catalog parent for local and remote beets catalog
 *
 * @author raziel
 */
abstract class Catalog extends \Ampache\Module\Catalog\Catalog
{
    protected int $addedSongs = 0;
    protected string $description;

    // command which provides the list of all songs
    protected string $listCommand;

    /**
     * Array of all songs
     * @var string[]
     */
    protected array $songs = [];

    protected string $type;
    protected int $verifiedSongs = 0;
    protected string $version;

    /**
     * Counter used for cleaning actions
     */
    private int $cleanCounter = 0;

    /**
     * Constructor
     *
     * Catalog class constructor, pulls catalog information
     */
    public function __construct(?int $catalog_id = null)
    {
        // TODO: Basic constructor should be provided from parent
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
        }
    }

    /**
     * add_to_catalog
     * @param null|array<string, string|bool> $options
     */
    public function add_to_catalog(?array $options = null, ?Interactor $interactor = null): int
    {
        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            echo new CatalogProgressView(CatalogProgressTypeEnum::ADD, $this->getId(), $this->name)->render();
            flush();
        } elseif (defined('SSE_OUTPUT')) {
            /* HINT: Catalog Name */
            Ui::update_text('', sprintf(T_('Starting New Media Search on "%s" Catalog'), $this->name));
        }

        set_time_limit(0);
        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            Ui::show_box_top(T_('Running Beets Update'));
        } elseif (defined('SSE_OUTPUT')) {
            Ui::update_text('', T_('Running Beets Update'));
        }

        $parser = $this->getParser();
        /** @see self::addSong() */
        $parser->setHandler($this, 'addSong');
        $parser->start($parser->getTimedCommand($this->listCommand, 'added', 0));
        $this->updateUi('add', $this->addedSongs, null, true);
        $this->update_last_add();

        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            Ui::show_box_bottom();
        }

        return $this->addedSongs;
    }

    /**
     * Add $song to ampache if it isn't already
     * @param array<string, mixed> $song
     */
    public function addSong(array $song): void
    {
        $song['catalog'] = $this->id;

        if ($this->checkSong($song)) {
            debug_event(self::class, 'Skipping existing song ' . $song['file'], 5);
        } else {
            $song['album_id'] = $this->checkAlbum($song);
            $songId           = $this->insertSong($song);
            if (
                $this->getMetadataManager()->isCustomMetadataEnabled()
            ) {
                $songObj = new Song($songId);
                $this->addMetadata($songObj, $song);
            }

            $this->updateUi('add', ++$this->addedSongs, $song);
        }
    }

    /**
     * cache_catalog_proc
     */
    public function cache_catalog_proc(): bool
    {
        return false;
    }

    /**
     * @return string[]
     */
    public function check_catalog_proc(?Interactor $interactor = null): array
    {
        return [];
    }

    /**
     * Check if a song was added before
     * @param array<string, mixed> $song
     */
    abstract public function checkSong(array $song): bool;

    /**
     * Cleans the Catalog.
     * This way is a little fishy, but if we start beets for every single file, it may take horribly long.
     * So first we get the difference between our and the beets database and then clean up the rest.
     */
    public function clean_catalog_proc(?Interactor $interactor = null): int
    {
        $parser      = $this->getParser();
        $this->songs = $this->getAllSongfiles();
        /** @see self::removeFromDeleteList() */
        $parser->setHandler($this, 'removeFromDeleteList');
        $parser->start($this->listCommand);

        $count = count($this->songs);
        if ($count > 0) {
            $this->deleteSongs($this->songs);
        }

        $metadataManager = $this->getMetadataManager();

        if ($metadataManager->isCustomMetadataEnabled()) {
            $metadataManager->collectGarbage();
        }

        $this->updateUi('clean', $this->cleanCounter, null, true);

        return $count;
    }

    public function count_scan_folders(?Interactor $interactor = null): void {}

    /**
     * get_description
     * This returns the description of this catalog
     */
    public function get_description(): string
    {
        return $this->description;
    }

    /**
     * get_rel_path
     */
    public function get_rel_path(string $file_path): string
    {
        return '';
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
     * Get all songs from the DB into a array
     * @return string[] (id => file)
     */
    public function getAllSongfiles(): array
    {
        return self::getSongRepository()->getFilesByCatalog($this->id);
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
     * prepare_media
     * @return array{
     *   file_path: string,
     *   file_name: string,
     *   file_size: int,
     *   file_type: string
     * }
     */
    public function prepare_media(Podcast_Episode|Video|Song $media): array
    {
        debug_event(self::class, 'Play: Started remote stream - ' . $media->file, 4);

        return [
            'file_path' => (string) $media->file,
            'file_name' => $media->getFileName(),
            'file_size' => $media->size,
            'file_type' => $media->type,
        ];
    }

    /**
     * Remove a song from the "to be deleted"-list if it was found.
     * @param array<string, mixed> $song
     */
    public function removeFromDeleteList(array $song): void
    {
        $key = array_search($song['file'], $this->songs, true);
        $this->updateUi('clean', ++$this->cleanCounter, $song);
        if ($key !== false) {
            unset($this->songs[$key]);
        }
    }

    /**
     * scan_catalog_folders
     */
    public function scan_catalog_folders(?Interactor $interactor = null, bool $skipCounts = false): int
    {
        return 0;
    }

    /**
     * verify_catalog_proc
     */
    public function verify_catalog_proc(?int $limit = 0, ?Interactor $interactor = null): int
    {
        debug_event(self::class, 'Verify: Starting on ' . $this->name, 4);
        set_time_limit(0);

        $date   = time();
        $parser = $this->getParser();
        /** @see self::verifySong() */
        $parser->setHandler($this, 'verifySong');
        $parser->start($parser->getTimedCommand($this->listCommand, 'mtime', $this->last_update));
        $this->updateUi('verify', $this->verifiedSongs, null, true);
        $this->update_last_update($date);

        return $this->verifiedSongs;
    }

    /**
     * Verify and update a song
     * @param array<string, scalar> $beetsSong
     */
    public function verifySong(array $beetsSong): void
    {
        $song                  = new Song($this->getIdFromPath((string) $beetsSong['file']));
        $beetsSong['album_id'] = $song->album;

        if ($song->isNew() === false) {
            // beets sends names where Song::update takes ids, so "10cc" re-filed the song onto artist 10
            $data            = $beetsSong;
            $data['artist']  = (int) Artist::check((string) $beetsSong['artist'], (string) ($beetsSong['mb_artistid'] ?? ''));
            $data['album']   = $this->checkAlbum($beetsSong + ['catalog' => $this->id]);
            $song->update($data);
            if ($this->getMetadataManager()->isCustomMetadataEnabled()) {
                $this->updateMetadata($song, $beetsSong);
            }

            $this->updateUi('verify', ++$this->verifiedSongs, $beetsSong);
        }
    }

    /**
     * Delete Song from DB
     * @param array<int, string> $songs
     */
    protected function deleteSongs(array $songs): void
    {
        self::getSongRepository()->deleteByIds(array_map(intval(...), array_keys($songs)));
    }

    /**
     * getIdFromPath
     */
    protected function getIdFromPath(string $path): int
    {
        return self::getSongRepository()->findIdByFile($path) ?? 0;
    }

    /**
     * Get the parser class like CliHandler or JsonHandler
     */
    abstract protected function getParser(): Handler;

    /**
     * Assembles a virtual Path. Mostly just to looks nice in the UI.
     * @param array<string, mixed> $song
     */
    protected function getVirtualSongPath(array $song): string
    {
        return implode('/', [
            $song['artist'],
            $song['album'],
            $song['title'],
        ]);
    }

    /**
     * Add the song to the DB
     * @param array<string, mixed> $song
     */
    protected function insertSong(array $song): ?int
    {
        $inserted = Song::insert($song);
        if ($inserted) {
            debug_event(self::class, 'Adding song ' . $song['file'], 5);
            flush();

            return $inserted;
        }

        debug_event(self::class, 'Insert failed for ' . $song['file'], 1);
        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            /* HINT: filename (file path) */
            AmpError::add('general', sprintf(T_('Unable to add %s'), $song['file']));
            echo AmpError::display('general');
        }

        return null;
    }

    /**
     * @param string $prefix Prefix like add, updated, verify and clean
     * @param int $count song count
     * @param array<string, mixed>|null $song Song array
     * @param bool $ignoreTicker ignoring the ticker for the last update
     */
    protected function updateUi(string $prefix, int $count, ?array $song = null, bool $ignoreTicker = false): void
    {
        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            return;
        }

        if ($ignoreTicker || Ui::check_ticker()) {
            $label = match ($prefix) {
                'add' => T_('Found'),
                'clean' => T_('Checking'),
                'verify' => T_('Verified'),
                default => T_('Updated'),
            };
            $value = isset($song)
                ? sprintf('%d - %s', $count, scrub_out($this->getVirtualSongPath($song)))
                : $count;

            // ignoreTicker also marks the final, run-closing update, which stays on screen until clicked away
            Ui::update_text($label, $value, $ignoreTicker ? 0 : 5000);
        }
    }

    /**
     * The album a beets song belongs to, found or created the same way whether the song is added or verified
     * @param array<string, mixed> $song
     */
    private function checkAlbum(array $song): int
    {
        $album_artist_id = (isset($song['albumartist']) && $song['albumartist'] !== '')
            ? Artist::check($song['albumartist'], $song['mb_albumartistid'] ?? null)
            : null;
        // the command line handler sends every field as a string, where Album::check takes typed arguments
        $text          = static fn(string $key): ?string => (isset($song[$key])) ? (string) $song[$key] : null;
        $original_year = null;
        if (is_numeric($song['original_year'] ?? null)) {
            $original_year = (int) $song['original_year'];
        }

        return Album::check((int) $song['catalog'], (string) ($song['album'] ?? ''), (int) ($song['year'] ?? 0), $text('mb_albumid'), $text('mb_releasegroupid'), $album_artist_id, $text('release_type'), $text('release_status'), $original_year, $text('barcode'), $text('catalog_number'), $text('version'));
    }

    private function getMetadataManager(): MetadataManagerInterface
    {
        global $dic;

        return $dic->get(MetadataManagerInterface::class);
    }
}
