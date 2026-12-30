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

namespace Ampache\Module\Art\Generated;

use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\ModelFactoryInterface;

/**
 * Turns a library item into the handful of values a template needs.
 *
 * This is the only part that touches models, which is what keeps the templates testable: they take a
 * recipe and give back a string, with no database anywhere near them.
 */
final readonly class RecipeBuilder implements RecipeBuilderInterface
{
    /** Tracks read from the top of a playlist for its artists, so a huge list costs what a short one does. */
    private const int VOICE_WINDOW = 3000;
    /** How many artists color a playlist tile. Five rows is what the drawing has room for. */
    private const int VOICES = 5;

    public function __construct(
        private ModelFactoryInterface $modelFactory,
        private DatabaseConnectionInterface $connection,
    ) {}

    public function build(string $objectType, int $objectId): ?Recipe
    {
        return match ($objectType) {
            'album', 'album_disk' => $this->fromAlbum($objectId),
            'artist' => $this->fromArtist($objectId),
            'song' => $this->fromSong($objectId),
            'playlist' => $this->fromPlaylist($objectId),
            default => null,
        };
    }

    private function artistName(Album $album): string
    {
        if ($album->album_artist !== null && $album->album_artist > 0) {
            $artist = $this->modelFactory->createArtist($album->album_artist);
            $name   = trim((string) $artist->get_fullname());
            if ($name !== '') {
                return $name;
            }
        }

        return trim($album->get_fullname(true));
    }

    private function fromAlbum(int $albumId): ?Recipe
    {
        $album = $this->modelFactory->createAlbum($albumId);
        if ($album->isNew()) {
            return null;
        }

        $name = trim($album->get_fullname(true));
        if ($name === '') {
            return null;
        }

        $artist = $this->artistName($album);

        return new Recipe(
            label: mb_strtoupper(T_('Album')),
            name: $name,
            subtitle: mb_strtoupper($artist),
            motif: 'record',
            // the artist seeds the color, so every release of theirs shares one family
            seed: $artist,
            palette: Palette::forSeed($artist),
        );
    }

    private function fromArtist(int $artistId): ?Recipe
    {
        $artist = $this->modelFactory->createArtist($artistId);
        if ($artist->isNew()) {
            return null;
        }

        $name = trim((string) $artist->get_fullname());
        if ($name === '') {
            return null;
        }

        return new Recipe(
            label: mb_strtoupper(T_('Artist')),
            name: $name,
            subtitle: '',
            motif: 'medallion',
            seed: $name,
            palette: Palette::forSeed($name),
        );
    }

    private function fromPlaylist(int $playlistId): ?Recipe
    {
        $playlist = $this->modelFactory->createPlaylist($playlistId);
        if ($playlist->isNew()) {
            return null;
        }

        $name = trim((string) $playlist->get_fullname());
        if ($name === '') {
            return null;
        }

        $voices = $this->voices($playlistId);
        $count  = (int) $playlist->last_count;
        $owner  = $playlist->username ?? '';

        $subtitle = sprintf(nT_('%d track', '%d tracks', $count), $count);
        if ($owner !== '') {
            $subtitle .= ' · ' . $owner;
        }

        return new Recipe(
            label: mb_strtoupper(T_('Playlist')),
            name: $name,
            subtitle: $subtitle,
            motif: 'tracklist',
            seed: $name,
            palette: Palette::forSeed($name),
            voices: $voices,
        );
    }

    /**
     * Only songs with nowhere to inherit from. A song normally shows its album's cover, and giving every
     * track its own tile would break that link for no gain.
     */
    private function fromSong(int $songId): ?Recipe
    {
        $song = $this->modelFactory->createSong($songId);
        if ($song->isNew()) {
            return null;
        }

        $album = trim($song->get_album_fullname(0, true));
        if ($album !== '' && $album !== T_('Unknown (Orphaned)')) {
            return null;
        }

        $name = trim((string) $song->get_fullname());
        if ($name === '') {
            return null;
        }

        $artist = trim($song->get_parent_fullname());
        $seed   = ($artist !== '') ? $artist : $name;

        return new Recipe(
            label: mb_strtoupper(T_('Song')),
            name: $name,
            subtitle: $artist,
            motif: 'waveform',
            seed: $seed,
            palette: Palette::forSeed($seed),
        );
    }

    /**
     * The first few artists on the list. They color one row each, so a playlist wears the colors of
     * what is actually inside it rather than a shade drawn from its own name.
     *
     * @return list<string>
     */
    private function voices(int $playlistId): array
    {
        $rows = $this->connection->query(
            'SELECT `artist`.`name` FROM ('
            . "SELECT `object_id`, `track` FROM `playlist_data` WHERE `playlist` = ? AND `object_type` = 'song' "
            . 'ORDER BY `track` LIMIT ' . self::VOICE_WINDOW
            . ') AS `playlist_data` '
            . 'INNER JOIN `song` ON `song`.`id` = `playlist_data`.`object_id` '
            . 'INNER JOIN `artist` ON `artist`.`id` = `song`.`artist` '
            . "WHERE `artist`.`name` <> '' "
            // group + order by MIN(track) instead of DISTINCT + ORDER BY a non-selected column, which MySQL rejects
            . 'GROUP BY `artist`.`name` ORDER BY MIN(`playlist_data`.`track`) LIMIT ' . self::VOICES,
            [$playlistId]
        );

        $out = [];
        while ($name = $rows->fetchColumn()) {
            $out[] = (string) $name;
        }

        return $out;
    }
}
