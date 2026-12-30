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
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Video;

final class UpdateSingleCatalogFile extends AbstractCatalogUpdater implements UpdateSingleCatalogFileInterface
{
    public function update(
        Interactor       $interactor,
        string           $catname,
        string           $filePath,
        bool             $verificationMode,
        bool             $addMode,
        bool             $cleanupMode,
        bool             $searchArtMode,
        string|bool|null $newFilePath,
        string|bool|null $moveFilePath,
    ): void {
        $sql        = "SELECT `id` FROM `catalog` WHERE `name` = ? AND `catalog_type`='local'";
        $db_results = Dba::read($sql, [$catname]);

        ob_end_clean();
        ob_start();

        if (Dba::num_rows($db_results) === 0) {
            $interactor->error(
                sprintf(T_('Catalog `%s` not found'), $catname),
                true
            );

            return;
        }

        while ($row = Dba::fetch_assoc($db_results)) {
            $catalog = Catalog::create_from_id($row['id']);
            if ($catalog instanceof Catalog && property_exists($catalog, 'path') && !Core::is_readable($catalog->path)) {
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
                    $type    = 'podcast_episode';
                    $file_id = Catalog::get_id_from_file($filePath, $type);
                    $media   = new Podcast_Episode($file_id);
                    break;
                case 'video':
                    $type    = 'video';
                    $file_id = Catalog::get_id_from_file($filePath, $type);
                    $media   = new Video($file_id);
                    break;
                case 'music':
                default:
                    $type    = 'song';
                    $file_id = Catalog::get_id_from_file($filePath, $type);
                    $media   = new Song($file_id);
                    break;
            }

            $file_test = is_file($filePath);
            // not a catalog file yet, and there's nothing on disk to add either
            if ($media->isNew() && ($addMode != 1 || !$file_test)) {
                $interactor->error(
                    T_('Error') . ': ' . $catname . ' ' . T_('File not found') . ' ' . $filePath,
                    true
                );

                return;
            }

            // handle file renaming
            if (is_string($newFilePath)) {
                // rename path doesn't exist
                if (!is_file($newFilePath)) {
                    $interactor->error(
                        T_('Error') . ': ' . T_('File not found') . ' ' . $newFilePath,
                        true
                    );

                    return;
                }

                if ($catalog->set_file($media, $newFilePath, $type)) {
                    $interactor->info(
                        sprintf(T_('Updated: %s'), sprintf('`%s` -> `%s`', $filePath, $newFilePath)),
                        true
                    );
                } else {
                    $interactor->error(
                        T_('Error') . ': ' . $newFilePath,
                        true
                    );
                }

                return;
            }

            // handle file moving
            if (is_string($moveFilePath)) {
                if ($moveFilePath === $filePath) {
                    $interactor->error(
                        T_('Error') . ': ' . T_('File already exists') . ' ' . $moveFilePath,
                        true
                    );

                    return;
                }

                // rename path exists
                if (is_file($moveFilePath)) {
                    $interactor->error(
                        T_('Error') . ': ' . T_('File already exists') . ' ' . $moveFilePath,
                        true
                    );

                    return;
                }

                if ($catalog->move_file($media, $moveFilePath, $type, $interactor)) {
                    $interactor->info(
                        sprintf(T_('Updated: %s'), sprintf('`%s` -> `%s`', $filePath, $moveFilePath)),
                        true
                    );

                    return;
                }

                $interactor->error(
                    T_('Error') . ': ' . $filePath,
                    true
                );

                return;
            }

            // deleted file but it was valid media in the database
            if (
                !$file_test
                && $cleanupMode == 1
            ) {
                // clean_file() refreshes the counts of whatever album/artist it just removed a song from
                $catalog->clean_file($filePath, $type);
                $interactor->info(
                    sprintf(T_('Removing File: "%s"'), $filePath),
                    true
                );

                return;
            }

            // existing files
            if ($file_test && Core::is_readable($filePath)) {
                $interactor->info(
                    sprintf(T_('Reading File: "%s"'), $filePath),
                    true
                );
                if ($media->id && $verificationMode == 1) {
                    // Verify Existing files
                    $info = Catalog::update_media_from_tags($media);
                    if ($info['error'] ?? false) {
                        $interactor->error(
                            T_('Error') . ': ' . $filePath,
                            true
                        );
                    }
                }

                // new files don't have an ID
                if (!$file_id && $addMode == 1) {
                    // Look for new files
                    $catalog->add_file($filePath, []);
                    // get the new id after adding it
                    $file_id = Catalog::get_id_from_file($filePath, $type);
                    // update counts after adding
                    if ($type === 'song' && $file_id) {
                        $new_song = new Song($file_id);
                        Album::update_album_count($new_song->album);
                        if ($new_song->artist) {
                            Artist::update_artist_count($new_song->artist);
                        }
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

        $buffer = ob_get_contents();

        ob_end_clean();

        $interactor->info(
            $this->cleanBuffer((string) $buffer),
            true
        );
    }
}
