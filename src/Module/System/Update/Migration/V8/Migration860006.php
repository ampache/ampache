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

namespace Ampache\Module\System\Update\Migration\V8;

use Ampache\Config\AmpConfig;
use Ampache\Module\System\Dba;
use Ampache\Module\System\Update\Migration\AbstractMigration;
use Generator;
use Traversable;

/**
 * Index `rating`, `user_flag`, `total_count` and `object_count` by type and date, and keep every object's average rating in `rating_average`, so the highest rated, flagged and most played lists read from an index
 */
final class Migration860006 extends AbstractMigration
{
    protected array $changelog = ['Add `rating`, `user_flag`, `total_count` and `object_count` indexes and the `rating_average` table, so the stats and play history lists load faster'];

    public function getSchemaMigrations(int $build): Traversable
    {
        if ($build < 860006) {
            return;
        }

        yield 'index rating.rating_object_type_id_IDX' => 'ALTER TABLE `rating` ADD KEY `rating_object_type_id_IDX` (`object_type`, `object_id`, `rating`, `date`, `user`);';
        yield 'index user_flag.user_flag_object_type_id_IDX' => 'ALTER TABLE `user_flag` ADD KEY `user_flag_object_type_id_IDX` (`object_type`, `object_id`, `date`);';
        yield 'index object_count.object_count_count_type_date_IDX' => 'ALTER TABLE `object_count` ADD KEY `object_count_count_type_date_IDX` (`count_type`, `date`);';
        yield 'index object_count.object_count_user_date_IDX' => 'ALTER TABLE `object_count` ADD KEY `object_count_user_date_IDX` (`user`, `count_type`, `object_type`, `date`, `object_id`);';
        yield 'index song.song_catalog_time_size_IDX' => 'ALTER TABLE `song` ADD KEY `song_catalog_time_size_IDX` (`catalog`, `time`, `size`);';
        yield 'index song.song_total_count_IDX' => 'ALTER TABLE `song` ADD KEY `song_total_count_IDX` (`total_count`);';
        yield 'index album.album_total_count_IDX' => 'ALTER TABLE `album` ADD KEY `album_total_count_IDX` (`total_count`);';
        yield 'index artist.artist_total_count_IDX' => 'ALTER TABLE `artist` ADD KEY `artist_total_count_IDX` (`total_count`);';

        if (Dba::supports_generated_columns()) {
            yield 'index song.song_weight_file_sort_IDX' => 'ALTER TABLE `song` ADD KEY `song_weight_file_sort_IDX` (`weight` DESC, `file_sort`);';
        }
    }

    public function getTableMigrations(
        string $collation,
        string $charset,
        string $engine,
        int $build,
    ): Generator {
        yield from parent::getTableMigrations($collation, $charset, $engine, $build);

        if ($build >= 860006) {
            yield 'rating_average' => $this->tableSql($engine, $charset, $collation);
        }
    }

    public function migrate(): void
    {
        $collation = (AmpConfig::get('database_collation', 'utf8mb4_unicode_ci'));
        $charset   = (AmpConfig::get('database_charset', 'utf8mb4'));
        $engine    = (AmpConfig::get('database_engine', 'InnoDB'));

        if (!Dba::has_index('rating', 'rating_object_type_id_IDX')) {
            $this->updateDatabase('ALTER TABLE `rating` ADD KEY `rating_object_type_id_IDX` (`object_type`, `object_id`, `rating`, `date`, `user`);');
        }

        if (!Dba::has_index('user_flag', 'user_flag_object_type_id_IDX')) {
            $this->updateDatabase('ALTER TABLE `user_flag` ADD KEY `user_flag_object_type_id_IDX` (`object_type`, `object_id`, `date`);');
        }

        if (!Dba::has_index('object_count', 'object_count_count_type_date_IDX')) {
            $this->updateDatabase('ALTER TABLE `object_count` ADD KEY `object_count_count_type_date_IDX` (`count_type`, `date`);');
        }

        if (!Dba::has_index('object_count', 'object_count_user_date_IDX')) {
            $this->updateDatabase('ALTER TABLE `object_count` ADD KEY `object_count_user_date_IDX` (`user`, `count_type`, `object_type`, `date`, `object_id`);');
        }

        // `file_sort` only exists on a server with generated columns
        if (Dba::has_column('song', 'file_sort') && !Dba::has_index('song', 'song_weight_file_sort_IDX')) {
            $this->updateDatabase('ALTER TABLE `song` ADD KEY `song_weight_file_sort_IDX` (`weight` DESC, `file_sort`);');
        }

        if (!Dba::has_index('song', 'song_catalog_time_size_IDX')) {
            $this->updateDatabase('ALTER TABLE `song` ADD KEY `song_catalog_time_size_IDX` (`catalog`, `time`, `size`);');
        }

        foreach (['song', 'album', 'artist'] as $table) {
            if (!Dba::has_index($table, $table . '_total_count_IDX')) {
                $this->updateDatabase(sprintf('ALTER TABLE `%1$s` ADD KEY `%1$s_total_count_IDX` (`total_count`);', $table));
            }
        }

        $this->updateDatabase($this->tableSql($engine, $charset, $collation));
        $this->updateDatabase('REPLACE INTO `rating_average` (`object_type`, `object_id`, `average`, `latest`, `voters`) SELECT `object_type`, `object_id`, ROUND(AVG(`rating`), 2), MAX(`date`), COUNT(`user`) FROM `rating` GROUP BY `object_type`, `object_id`;');
    }

    private function tableSql(string $engine, string $charset, string $collation): string
    {
        return "CREATE TABLE IF NOT EXISTS `rating_average` (`object_type` varchar(32) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL, `object_id` int(11) UNSIGNED NOT NULL, `average` decimal(4,2) NOT NULL DEFAULT 0, `latest` int(11) UNSIGNED NOT NULL DEFAULT 0, `voters` int(11) UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (`object_type`, `object_id`), KEY `rating_average_rank` (`object_type`, `average`, `latest`, `voters`)) ENGINE=$engine DEFAULT CHARSET=$charset COLLATE=$collation;";
    }
}
