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
 */

namespace Ampache\Module\System\Update\Migration\V6;

use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\System\Dba;
use Ampache\Module\System\LegacyLogger;
use Ampache\Module\System\Update\Migration\AbstractMigration;
use Ampache\Repository\Model\Art;
use Psr\Log\LoggerInterface;

/**
 * Migrate multi-disk albums to single album id's
 */
final class Migration600005 extends AbstractMigration
{
    protected array $changelog = ['Migrate multi-disk albums to single album id\'s'];
    protected bool $warning    = true;
    private LoggerInterface $logger;

    public function __construct(
        LoggerInterface $logger,
        DatabaseConnectionInterface $connection,
    ) {
        parent::__construct(
            $connection
        );

        $this->logger = $logger;
    }

    public function migrate(): void
    {
        $sql        = "SELECT MIN(`id`) AS `id` FROM `album` GROUP BY `album`.`prefix`, `album`.`name`, `album`.`album_artist`, `album`.`release_type`, `album`.`release_status`, `album`.`mbid`, `album`.`year`, `album`.`original_year`, `album`.`mbid_group` HAVING COUNT(`id`) > 1;";
        $db_results = Dba::read($sql);
        $album_list = [];
        $migrate    = [];
        // get the base album you will migrate into
        while ($row = Dba::fetch_assoc($db_results)) {
            $album_list[] = $row['id'];
        }
        // get all matching albums that will migrate into the base albums
        foreach ($album_list as $album_id) {
            $album  = (object) Dba::fetch_assoc(Dba::read('SELECT * FROM `album` WHERE `id` = ?;', [$album_id]));
            $f_name = trim(trim($album->prefix ?? '') . ' ' . trim($album->name ?? ''));
            $where  = " WHERE (`album`.`name` = ? OR LTRIM(CONCAT(COALESCE(`album`.`prefix`, ''), ' ', `album`.`name`)) = ?) ";
            $params = [$f_name, $f_name];
            if ($album->mbid) {
                $where .= 'AND `album`.`mbid` = ? ';
                $params[] = $album->mbid;
            } else {
                $where .= 'AND `album`.`mbid` IS NULL ';
            }
            if ($album->mbid_group) {
                $where .= 'AND `album`.`mbid_group` = ? ';
                $params[] = $album->mbid_group;
            } else {
                $where .= 'AND `album`.`mbid_group` IS NULL ';
            }
            if ($album->prefix) {
                $where .= 'AND `album`.`prefix` = ? ';
                $params[] = $album->prefix;
            }
            if ($album->album_artist) {
                $where .= 'AND `album`.`album_artist` = ? ';
                $params[] = $album->album_artist;
            }
            if ($album->original_year) {
                $where .= 'AND `album`.`original_year` = ? ';
                $params[] = $album->original_year;
            }
            if ($album->release_type) {
                $where .= 'AND `album`.`release_type` = ? ';
                $params[] = $album->release_type;
            }
            if ($album->release_status) {
                $where .= 'AND `album`.`release_status` = ? ';
                $params[] = $album->release_status;
            }

            $sql        = "SELECT DISTINCT `album`.`id`, MAX(`album`.`disk`) AS `disk` FROM `album` LEFT JOIN `song` ON `song`.`album`=`album`.`id` $where GROUP BY `album`.`id` ORDER BY `disk` ASC";
            $db_results = Dba::read($sql, $params);

            while ($row = Dba::fetch_assoc($db_results)) {
                if ($row['id'] !== $album_id) {
                    $migrate[] = [
                        'old' => $row['id'],
                        'new' => $album_id
                    ];
                }
            }
        }

        $this->logger->notice(
            'update_600005: migrate {' . count($migrate) . '} albums',
            [LegacyLogger::CONTEXT_TYPE => self::class]
        );

        // get the songs for these id's and migrate to the base id
        foreach ($migrate as $albums) {
            $this->logger->notice(
                'update_600005: migrate album: ' . $albums['old'] . ' => ' . $albums['new'],
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            $this->mergeAlbum((int) $albums['old'], (int) $albums['new']);
        }
        // check that the migration is finished
        $sql        = "SELECT MAX(`id`) AS `id` FROM `album` WHERE `id` IN (SELECT `album` FROM `song`) GROUP BY `album`.`prefix`, `album`.`name`, `album`.`album_artist`, `album`.`release_type`, `album`.`release_status`, `album`.`mbid`, `album`.`year`, `album`.`original_year`, `album`.`mbid_group` HAVING COUNT(`id`) > 1;";
        $db_results = Dba::read($sql);
        if (Dba::fetch_assoc($db_results)) {
            $this->logger->emergency(
                'update_600005: FAIL',
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            return;
        }
        // drop the albums left without songs, along with their maps
        foreach (['album_map' => '`album_id`', 'artist_map' => '`object_id`', 'catalog_map' => '`object_id`'] as $table => $column) {
            $type = ($table === 'album_map') ? '' : "`$table`.`object_type` = 'album' AND ";
            $this->updateDatabase("DELETE FROM `$table` WHERE $type NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album` = `$table`.$column);");
        }

        $this->updateDatabase("DELETE FROM `album` WHERE NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album` = `album`.`id`);");

        $this->logger->debug(
            'update_600005: SUCCESS',
            [LegacyLogger::CONTEXT_TYPE => self::class]
        );
    }

    /**
     * Literal SQL for the schema as it stands here, later columns and tables must not be named
     */
    private function mergeAlbum(int $old, int $new): void
    {
        $move = [$new, $old];
        $this->updateDatabase("UPDATE `song` SET `album` = ? WHERE `album` = ?;", $move);
        $this->updateDatabase("UPDATE IGNORE `object_count` SET `object_id` = ? WHERE `object_type` = 'album' AND `object_id` = ?;", $move);
        $this->updateDatabase("UPDATE `user_activity` SET `object_id` = ? WHERE `object_type` = 'album' AND `object_id` = ?;", $move);
        $this->updateDatabase("UPDATE `share` SET `object_id` = ? WHERE `object_type` = 'album' AND `object_id` = ?;", $move);
        $this->updateDatabase("UPDATE `user_shout` SET `object_id` = ? WHERE `object_type` = 'album' AND `object_id` = ?;", $move);

        $this->updateDatabase("INSERT IGNORE INTO `tag_map` (`tag_id`, `object_id`, `object_type`, `user`) SELECT `old_map`.`tag_id`, ?, `old_map`.`object_type`, `old_map`.`user` FROM `tag_map` AS `old_map` WHERE `old_map`.`object_type` = 'album' AND `old_map`.`object_id` = ?;", $move);
        $this->updateDatabase("INSERT INTO `user_flag` (`object_id`, `object_type`, `user`, `date`) SELECT ?, `old_flag`.`object_type`, `old_flag`.`user`, `old_flag`.`date` FROM `user_flag` AS `old_flag` WHERE `old_flag`.`object_type` = 'album' AND `old_flag`.`object_id` = ? ON DUPLICATE KEY UPDATE `date` = GREATEST(`user_flag`.`date`, VALUES(`date`));", $move);
        $this->updateDatabase("INSERT INTO `rating` (`object_id`, `object_type`, `rating`, `user`) SELECT ?, `old_rating`.`object_type`, `old_rating`.`rating`, `old_rating`.`user` FROM `rating` AS `old_rating` WHERE `old_rating`.`object_type` = 'album' AND `old_rating`.`object_id` = ? ON DUPLICATE KEY UPDATE `rating` = GREATEST(`rating`.`rating`, VALUES(`rating`));", $move);
        $this->updateDatabase("INSERT IGNORE INTO `catalog_map` (`object_id`, `object_type`, `catalog_id`) SELECT ?, `old_map`.`object_type`, `old_map`.`catalog_id` FROM `catalog_map` AS `old_map` WHERE `old_map`.`object_type` = 'album' AND `old_map`.`object_id` = ?;", $move);
        $this->mergeArt($old, $new);

        $this->updateDatabase("UPDATE IGNORE `album_disk` SET `album_id` = ? WHERE `album_id` = ?;", $move);
        $this->updateDatabase("UPDATE IGNORE `album_map` SET `album_id` = ? WHERE `album_id` = ?;", $move);
        $this->updateDatabase("UPDATE IGNORE `artist_map` SET `object_id` = ? WHERE `object_type` = 'album' AND `object_id` = ?;", $move);

        // whatever could not move repeats a row the new album already holds
        foreach (['tag_map', 'user_flag', 'rating', 'image', 'catalog_map', 'artist_map'] as $table) {
            $this->updateDatabase("DELETE FROM `$table` WHERE `object_type` = 'album' AND `object_id` = ?;", [$old]);
        }

        $this->updateDatabase("DELETE FROM `album_disk` WHERE `album_id` = ?;", [$old]);
        $this->updateDatabase("DELETE FROM `album_map` WHERE `album_id` = ?;", [$old]);
    }

    /**
     * The new album keeps its own art and otherwise takes the old one's, whether it sits in the table or on disk
     */
    private function mergeArt(int $old, int $new): void
    {
        $sql = "SELECT `size`, `kind`, `mime` FROM `image` WHERE `object_type` = 'album' AND `object_id` = ?;";
        if (Dba::fetch_assoc(Dba::read(rtrim($sql, ';') . " AND `size` = 'original';", [$new]))) {
            return;
        }

        // without an original the new album's thumbnails are stale
        $this->updateDatabase("DELETE FROM `image` WHERE `object_type` = 'album' AND `object_id` = ?;", [$new]);

        $db_results = Dba::read($sql, [$old]);
        while ($row = Dba::fetch_assoc($db_results)) {
            $source = Art::get_dir_on_disk('album', $old, (string) $row['size'], (string) $row['kind']);
            $file   = 'art-' . $row['size'] . '.' . Art::extension($row['mime']);
            if ($source !== null && is_readable($source . $file)) {
                $target = Art::get_dir_on_disk('album', $new, (string) $row['size'], (string) $row['kind'], true);
                copy($source . $file, $target . $file);
            }
        }

        $this->updateDatabase("INSERT INTO `image` (`image`, `width`, `height`, `mime`, `size`, `object_type`, `object_id`, `kind`) SELECT `image`, `width`, `height`, `mime`, `size`, 'album', ?, `kind` FROM `image` WHERE `object_type` = 'album' AND `object_id` = ?;", [$new, $old]);
    }
}
