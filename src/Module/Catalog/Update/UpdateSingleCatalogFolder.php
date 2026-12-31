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

namespace Ampache\Module\Catalog\Update;

use Ahc\Cli\IO\Interactor;
use Ampache\Config\AmpConfig;
use Ampache\Module\Art\Art;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Catalog\Catalog_local;
use Ampache\Module\System\Core;
use Ampache\Module\System\Dba;
use Ampache\Repository\CatalogFilterRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Video;
use Ampache\Repository\UserRepositoryInterface;

define('API', true);
final class UpdateSingleCatalogFolder extends AbstractCatalogUpdater implements UpdateSingleCatalogFolderInterface
{
    public function __construct(
        private readonly CatalogFilterRepositoryInterface $catalogFilterRepository,
        private readonly UserRepositoryInterface $userRepository,
    ) {}

    public function update(
        Interactor $interactor,
        string $catname,
        string $folderPath,
        bool $verificationMode,
        bool $addMode,
        bool $cleanupMode,
        bool $searchArtMode,
        bool $scanMode,
        string|bool|null $moveDirPath,
        bool $skipGarbage = false,
    ): void {
        $sql        = "SELECT `id` FROM `catalog` WHERE `name` = ? AND `catalog_type`='local'";
        $db_results = Dba::read($sql, [$catname]);

        ob_end_clean();
        ob_start();

        $changed = 0;
        while ($row = Dba::fetch_assoc($db_results)) {
            $catalog = Catalog::create_from_id($row['id']);
            if (!$catalog instanceof Catalog) {
                $interactor->error(
                    sprintf(T_('Catalog `%s` not found'), $catname),
                    true
                );

                return;
            }

            if (property_exists($catalog, 'path') && $catalog->path && !Core::is_readable($catalog->path)) {
                $interactor->error(
                    T_('Catalog root unreadable, stopping check'),
                    true
                );

                return;
            }

            ob_flush();
            // Identify the catalog and file (if it exists in the DB)
            /** @var Catalog_local $catalog */
            switch ($catalog->gather_types) {
                case 'podcast':
                    $type      = 'podcast_episode';
                    $tables    = ['podcast_episode', 'podcast'];
                    $className = Podcast_Episode::class;
                    break;
                case 'video':
                    $type      = 'video';
                    $tables    = ['video'];
                    $className = Video::class;
                    break;
                case 'music':
                default:
                    $type      = 'song';
                    $tables    = ['album', 'artist', 'song'];
                    $className = Song::class;
                    break;
            }

            // Only query existing media IDs when needed
            $file_ids = [];
            if (
                is_string($moveDirPath)
                || $cleanupMode == 1
                || $verificationMode == 1
                || $searchArtMode == 1
            ) {
                $file_ids = Catalog::get_ids_from_folder($folderPath, $type);

                $interactor->info(
                    sprintf(T_('File count: %d'), count($file_ids)),
                    true
                );
            }

            // every album/artist a processed song belonged to, before or after; scopes the end-of-run count
            // refresh to these instead of the whole-catalog recompute a real full catalog update needs
            $touchedAlbumIds  = [];
            $touchedArtistIds = [];

            foreach ($file_ids as $file_id) {
                $media     = new $className($file_id);
                $file_path = $media->file;

                if ($media instanceof Song) {
                    $touchedAlbumIds[$media->album]         = true;
                    $touchedArtistIds[(int) $media->artist] = true;
                }

                if (in_array($file_path, [null, '', '0'], true)) {
                    break;
                }

                $file_test = is_file($file_path);

                // handle file moving
                if (is_string($moveDirPath)) {
                    $info     = pathinfo($file_path);
                    $file     = $info['basename'];
                    $new_path = rtrim($moveDirPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $file;

                    // rename path exist
                    if (is_file($new_path)) {
                        $interactor->error(
                            T_('Error') . ': ' . T_('File already exists') . ' ' . $new_path,
                            true
                        );

                        continue;
                    }

                    if ($catalog->move_file($media, $new_path, $type, $interactor)) {
                        $interactor->info(
                            sprintf(T_('Updated: %s'), sprintf('`%s` -> `%s`', $file_path, $new_path)),
                            true
                        );
                    } else {
                        $interactor->error(
                            T_('Error') . ': ' . $file_path,
                            true
                        );
                    }

                    continue;
                }

                // deleted file
                if (
                    $media->isNew() === false
                    && !$file_test
                    && $cleanupMode == 1
                ) {
                    if ($catalog->clean_file($file_path, $type)) {
                        $changed++;
                    }

                    $interactor->info(
                        sprintf(T_('Removing File: "%s"'), $file_path),
                        true
                    );
                }

                // existing files
                if ($file_test && Core::is_readable($file_path)) {
                    $interactor->info(
                        sprintf(T_('Reading File: "%s"'), $file_path),
                        true
                    );
                    if ($media->id && $verificationMode == 1) {
                        // Verify Existing files
                        $info = Catalog::update_media_from_tags($media);
                        if ($info['error'] ?? false) {
                            $interactor->error(
                                T_('Error') . ': ' . $file_path,
                                true
                            );
                        }

                        if ($info['has_garbage'] ?? false) {
                            $changed++;
                        }
                    }

                    if ($searchArtMode == 1 && $file_id) {
                        // Look for media art after adding new files
                        $gather_song_art = (AmpConfig::get('gather_song_art', false));
                        if ($type === 'song') {
                            $media    = new Song($file_id);
                            $art      = ($gather_song_art) ? new Art($file_id, $type) : new Art($media->album, $type);
                            $art_id   = ($gather_song_art) ? $file_id : $media->album;
                            $art_type = ($gather_song_art) ? 'song' : 'album';
                            $artist   = new Art($media->artist, $type);
                            if (!$art->has_db_info()) {
                                Catalog::gather_art_item($art_type, $art_id, true);
                            }

                            if ($media->artist && !$artist->has_db_info()) {
                                Catalog::gather_art_item('artist', $media->artist, true);
                            }
                        }

                        if ($type === 'video') {
                            $art = new Art($file_id, $type);
                            if (!$art->has_db_info()) {
                                Catalog::gather_art_item($type, $file_id, true);
                            }
                        }
                    }
                }
            }

            if ($scanMode) {
                ob_start();

                // Look for new files
                $interactor->info(
                    T_('Start scanning folders'),
                    true
                );
                $changed += $catalog->scan_catalog_folder($folderPath, $interactor);

                $buffer = ob_get_contents();

                ob_end_clean();

                $interactor->info(
                    $this->cleanBuffer((string) $buffer),
                    true
                );
                $interactor->info(
                    '------------------',
                    true
                );
            }

            // new files don't have an ID
            if ($addMode == 1) {
                $options = ['gather_art' => ($searchArtMode == 1)];
                // Look for new files
                $changed += $catalog->add_files($folderPath, $options);
            }

            if ($changed > 0 && $skipGarbage) {
                $interactor->warn(
                    sprintf(T_('%d items changed but garbage collection was skipped, run `run:updateCatalog -t` to update table mapping, counts and delete garbage data'), $changed),
                    true
                );
            }

            if ($changed > 0) {
                if (!$skipGarbage) {
                    $interactor->info(
                        T_('Update table mapping, counts and delete garbage data'),
                        true
                    );
                }

                // update counts after adding/verifying
                if ($type === 'song') {
                    // a scan/add doesn't hand back which songs it created, so re-read the folder now it holds them
                    foreach (Catalog::get_ids_from_folder($folderPath, 'song') as $file_id) {
                        $song                                   = new Song($file_id);
                        $touchedAlbumIds[$song->album]          = true;
                        $touchedArtistIds[(int) $song->artist]  = true;
                    }

                    Catalog::clean_empty_albums();

                    foreach (array_keys($touchedAlbumIds) as $albumId) {
                        if ($albumId > 0) {
                            Album::update_album_artist($albumId);
                            Album::update_album_count($albumId);
                        }
                    }

                    foreach (array_keys($touchedArtistIds) as $artistId) {
                        if ($artistId > 0) {
                            Artist::update_artist_count($artistId);
                        }
                    }
                }

                // clean up after the action
                if (!$skipGarbage) {
                    Catalog::update_catalog_map($catalog->gather_types);
                    Catalog::garbage_collect_mapping($tables);
                    $this->catalogFilterRepository->collectGarbage();
                    $this->userRepository->resetMissingCatalogFilterGroups();
                }
            }
        }

        $buffer = ob_get_contents();

        ob_end_clean();

        $interactor->info(
            $this->cleanBuffer((string) $buffer),
            true
        );
    }
}
