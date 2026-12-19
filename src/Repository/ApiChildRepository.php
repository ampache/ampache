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

namespace Ampache\Repository;

use Ampache\Module\Database\DatabaseConnectionInterface;
use PDO;

final readonly class ApiChildRepository implements ApiChildRepositoryInterface
{
    public function __construct(
        private DatabaseConnectionInterface $connection,
    ) {}

    public function getAlbumIdsOfArtist(int $artistId, ?string $mapType, bool $enabledCatalogsOnly): array
    {
        $sql    = 'SELECT DISTINCT `album_map`.`album_id` FROM `album_map` ';
        $params = [$artistId];
        if ($enabledCatalogsOnly) {
            $sql .= "INNER JOIN `album` ON `album`.`id` = `album_map`.`album_id` INNER JOIN `catalog` ON `catalog`.`id` = `album`.`catalog` AND `catalog`.`enabled` = '1' ";
        }

        $sql .= 'WHERE `album_map`.`object_id` = ?';
        if ($mapType !== null) {
            $sql .= ' AND `album_map`.`object_type` = ?';
            $params[] = $mapType;
        }

        return $this->column($sql, $params);
    }

    public function getEpisodeIdsOfPodcast(int $podcastId): array
    {
        return $this->column('SELECT DISTINCT `podcast_episode`.`id` FROM `podcast_episode` WHERE `podcast_episode`.`podcast` = ?', [$podcastId]);
    }

    public function getPlaylistItems(int $playlistId, bool $songsOnly): array
    {
        $result = $this->connection->query(
            'SELECT `playlist_data`.`object_id`, `playlist_data`.`object_type` FROM `playlist_data` WHERE `playlist_data`.`playlist` = ? '
            . (($songsOnly) ? "AND `playlist_data`.`object_type` = 'song' " : '')
            . 'ORDER BY `playlist_data`.`track`',
            [$playlistId]
        );

        $items = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $items[] = ['object_id' => (int) $row['object_id'], 'object_type' => (string) $row['object_type']];
        }

        return $items;
    }

    public function getSongIdsOfAlbum(int $albumId, bool $playableOnly): array
    {
        return $this->column(
            ($playableOnly)
                ? "SELECT `song`.`id` FROM `song` INNER JOIN `catalog` ON `catalog`.`id` = `song`.`catalog` AND `catalog`.`enabled` = '1' WHERE `song`.`album` = ? AND `song`.`enabled` = 1 ORDER BY `song`.`disk`, `song`.`track`, `song`.`title`"
                : 'SELECT DISTINCT `song`.`id` FROM `song` WHERE `song`.`album` = ?',
            [$albumId]
        );
    }

    public function getSongIdsOfAlbumDisk(int $albumDiskId): array
    {
        return $this->column(
            "SELECT `song`.`id` FROM `song` INNER JOIN `album_disk` ON `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk` INNER JOIN `catalog` ON `catalog`.`id` = `song`.`catalog` AND `catalog`.`enabled` = '1' WHERE `album_disk`.`id` = ? AND `song`.`enabled` = 1 ORDER BY `song`.`track`, `song`.`title`",
            [$albumDiskId]
        );
    }

    /**
     * @param list<int|string> $params
     * @return list<int>
     */
    private function column(string $sql, array $params): array
    {
        $result = $this->connection->query($sql, $params);

        $ids = [];
        while (($id = $result->fetchColumn()) !== false) {
            $ids[] = (int) $id;
        }

        return $ids;
    }
}
