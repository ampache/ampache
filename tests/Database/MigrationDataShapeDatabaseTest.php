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

namespace Ampache\Database;

use Ampache\Module\Catalog\CatalogCounterInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\System\Dba;
use Ampache\Module\System\Update\Migration\V6\Migration600052;
use Ampache\Module\System\Update\Migration\V7\Migration750006;
use Ampache\Module\System\Update\Migration\V8\Migration800023;
use Ampache\Module\System\Update\Migration\V8\Migration800029;
use Ampache\Module\System\Update\Migration\V8\Migration800039;
use Ampache\Module\System\Update\Migration\V8\Migration800049;
use Ampache\Module\System\Update\Migration\V8\Migration801002;
use Ampache\Module\System\Update\Migration\V8\Migration810007;
use Ampache\Module\System\Update\Migration\V8\Migration851006;
use Ampache\Module\System\Update\Migration\V8\Migration861001;
use Ampache\Repository\PlaylistRepository;
use Ampache\Repository\PlaylistRepositoryInterface;
use Mockery;
use Psr\Container\ContainerInterface;

/**
 * Migrations that rewrite rows are run against the shapes real installs hold: NULLs, orphans, twins and a second run.
 */
class MigrationDataShapeDatabaseTest extends SearchDatabaseTestCase
{
    public function testBeautifulUrlKeepsTheFirstAdminsValueAsTheSystemValue(): void
    {
        foreach (['user_preference', 'preference', 'user'] as $table) {
            self::$pdo->exec('DELETE FROM `' . $table . '`');
        }
        $pref  = self::insert('preference', ['name' => 'stream_beautiful_url', 'value' => '0', 'description' => 'x', 'level' => 25, 'type' => 'boolean', 'category' => 'streaming', 'subcategory' => '']);
        $admin = self::insert('user', ['username' => 'admin', 'password' => 'x', 'access' => 100]);
        $late  = self::insert('user', ['username' => 'late', 'password' => 'x', 'access' => 100]);
        $plain = self::insert('user', ['username' => 'plain', 'password' => 'x', 'access' => 25]);
        foreach ([[-1, '0'], [$admin, '1'], [$late, '0'], [$plain, '0']] as [$user, $value]) {
            self::insert('user_preference', ['user' => $user, 'preference' => $pref, 'name' => 'stream_beautiful_url', 'value' => $value]);
        }

        $this->migrate(Migration801002::class);
        $this->migrate(Migration801002::class);

        self::assertSame(['-1' => '1'], self::$pdo->query('SELECT `user`, `value` FROM `user_preference`')->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function testBrokenFoldersAreRemovedWithTheirMapRowsAndTheOrphanedChildrenAreReset(): void
    {
        foreach (['folder', 'folder_map'] as $table) {
            self::$pdo->exec('DELETE FROM `' . $table . '`');
        }
        $good    = self::insert('folder', ['name' => 'Music', 'path_name' => '/srv/music', 'parent' => null]);
        $windows = self::insert('folder', ['name' => 'Win', 'path_name' => 'C:\\Music\\Rock', 'parent' => $good]);
        $bare    = self::insert('folder', ['name' => 'Rock', 'path_name' => 'Rock', 'parent' => $good]);
        $nulled  = self::insert('folder', ['name' => 'None', 'path_name' => null, 'parent' => $good]);
        $child   = self::insert('folder', ['name' => 'Child', 'path_name' => '/srv/music/Rock/Child', 'path' => 'x', 'parent' => $bare]);
        self::insert('folder_map', ['folder_id' => $bare, 'object_id' => 1, 'object_type' => 'song']);
        self::insert('folder_map', ['folder_id' => $good, 'object_id' => $bare, 'object_type' => 'folder']);
        self::insert('folder_map', ['folder_id' => $good, 'object_id' => 2, 'object_type' => 'song']);

        $this->migrate(Migration800039::class);
        $this->migrate(Migration800039::class);

        self::assertSame([$good, $windows, $child], array_map('intval', self::$pdo->query('SELECT `id` FROM `folder` ORDER BY `id`')->fetchAll(\PDO::FETCH_COLUMN)));
        self::assertNotContains($nulled, [$good, $windows, $child]);
        self::assertSame(1, (int) self::$pdo->query('SELECT COUNT(*) FROM `folder_map`')->fetchColumn());
        self::assertSame([null, null], array_values(self::$pdo->query('SELECT `parent`, `path` FROM `folder` WHERE `id` = ' . $child)->fetch(\PDO::FETCH_ASSOC)));
    }

    public function testDuplicateImagesAreReducedToTheNewestOriginalAndNullsAreTreatedAsEqual(): void
    {
        self::$pdo->exec('DELETE FROM `image`');
        $keepA = 0;
        for ($i = 0; $i < 3; ++$i) {
            $keepA = self::insert('image', ['mime' => 'image/png', 'object_type' => 'album', 'object_id' => 1, 'width' => null, 'height' => null, 'size' => 'original', 'kind' => null]);
        }
        $thumb = self::insert('image', ['mime' => 'image/png', 'object_type' => 'album', 'object_id' => 1, 'width' => 10, 'height' => 10, 'size' => 'thumb', 'kind' => null]);

        $this->migrate(Migration750006::class);

        self::assertSame([$keepA - 2, $thumb], array_map('intval', self::$pdo->query('SELECT `id` FROM `image` ORDER BY `id`')->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function testDuplicatePlaylistTrackNumbersAreRenumberedBeforeTheUniqueKey(): void
    {
        foreach (['playlist', 'playlist_data'] as $table) {
            self::$pdo->exec('DELETE FROM `' . $table . '`');
        }
        $playlist = self::insert('playlist', ['name' => 'dupes', 'date' => 1, 'user' => 1]);
        foreach ([1, 1, 1, 2] as $track) {
            self::insert('playlist_data', ['playlist' => $playlist, 'object_id' => 1, 'object_type' => 'song', 'track' => $track]);
        }
        $ghost = 7777;
        foreach ([1, 1] as $track) {
            self::insert('playlist_data', ['playlist' => $ghost, 'object_id' => 1, 'object_type' => 'song', 'track' => $track]);
        }

        // the migration renumbers through the playlist model, which reaches its repository through the container
        $previous = $GLOBALS['dic'];
        $real     = new PlaylistRepository(new DbaDatabaseConnection(), Mockery::mock(CatalogCounterInterface::class)->shouldIgnoreMissing());
        $dic      = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->andReturnUsing(
            static fn(string $id): mixed => ($id === PlaylistRepositoryInterface::class) ? $real : $previous->get($id)
        );
        $GLOBALS['dic'] = $dic;
        try {
            $this->migrate(Migration600052::class);
        } finally {
            $GLOBALS['dic'] = $previous;
            self::$pdo->exec('ALTER TABLE `playlist_data` DROP KEY `playlist_track_UN`');
        }

        self::assertSame([1, 2, 3, 4], array_map('intval', self::$pdo->query('SELECT `track` FROM `playlist_data` WHERE `playlist` = ' . $playlist . ' ORDER BY `track`')->fetchAll(\PDO::FETCH_COLUMN)));
        self::assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM `playlist_data` WHERE `playlist` = ' . $ghost)->fetchColumn());
    }

    public function testJpgImagesAreRenamedUnlessAJpegTwinExists(): void
    {
        self::$pdo->exec('DELETE FROM `image`');
        $lone  = self::insert('image', ['mime' => 'image/jpg', 'object_type' => 'album', 'object_id' => 1, 'width' => 10, 'height' => 10, 'size' => 'original', 'kind' => 'default']);
        $upper = self::insert('image', ['mime' => 'image/JPG', 'object_type' => 'album', 'object_id' => 2, 'width' => null, 'height' => null, 'size' => null, 'kind' => null]);
        $twinA = self::insert('image', ['mime' => 'image/jpg', 'object_type' => 'album', 'object_id' => 3, 'width' => null, 'height' => 5, 'size' => 'original', 'kind' => null]);
        $twinB = self::insert('image', ['mime' => 'image/jpeg', 'object_type' => 'album', 'object_id' => 3, 'width' => null, 'height' => 5, 'size' => 'original', 'kind' => null]);
        $near  = self::insert('image', ['mime' => 'image/jpg', 'object_type' => 'album', 'object_id' => 4, 'width' => 5, 'height' => 5, 'size' => 'original', 'kind' => 'default']);
        self::insert('image', ['mime' => 'image/jpeg', 'object_type' => 'album', 'object_id' => 4, 'width' => 6, 'height' => 5, 'size' => 'original', 'kind' => 'default']);

        $this->migrate(Migration800023::class);

        $mime = self::$pdo->query('SELECT `id`, `mime` FROM `image`')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame('image/jpeg', $mime[$lone]);
        self::assertSame('image/jpeg', $mime[$upper]);
        self::assertSame('image/jpg', $mime[$twinA]);
        self::assertSame('image/jpeg', $mime[$twinB]);
        self::assertSame('image/jpeg', $mime[$near]);
    }

    public function testLastPlayedTakesTheNewestStreamFromHistoryArchiveAndSummary(): void
    {
        foreach (['song', 'object_count', 'object_count_archive', 'object_count_summary'] as $table) {
            self::$pdo->exec('DELETE FROM `' . $table . '`');
        }
        $live     = self::insert('song', ['file' => '/1.mp3', 'catalog' => 1]);
        $archived = self::insert('song', ['file' => '/2.mp3', 'catalog' => 1]);
        $summed   = self::insert('song', ['file' => '/3.mp3', 'catalog' => 1]);
        $skipped  = self::insert('song', ['file' => '/4.mp3', 'catalog' => 1]);
        $newer    = self::insert('song', ['file' => '/5.mp3', 'catalog' => 1]);
        self::insert('object_count', ['object_type' => 'song', 'object_id' => $live, 'date' => 100, 'user' => 1, 'count_type' => 'stream']);
        self::insert('object_count', ['object_type' => 'song', 'object_id' => $live, 'date' => 300, 'user' => 1, 'count_type' => 'stream']);
        self::insert('object_count', ['object_type' => 'song', 'object_id' => $live, 'date' => 900, 'user' => 1, 'count_type' => 'skip']);
        self::insert('object_count_archive', ['object_type' => 'song', 'object_id' => $archived, 'date' => 50, 'user' => 1, 'count_type' => 'stream']);
        self::insert('object_count_summary', ['object_type' => 'song', 'object_id' => $summed, 'user' => 1, 'count_type' => 'stream', 'count' => 4, 'date_from' => 10, 'date_to' => 70]);
        self::insert('object_count', ['object_type' => 'song', 'object_id' => $skipped, 'date' => 400, 'user' => 1, 'count_type' => 'skip']);
        self::insert('object_count', ['object_type' => 'song', 'object_id' => $newer, 'date' => 10, 'user' => 1, 'count_type' => 'stream']);
        self::$pdo->exec('UPDATE `song` SET `last_played` = 5000 WHERE `id` = ' . $newer);

        $this->migrate(Migration800029::class);
        $this->migrate(Migration800029::class);

        $played = self::$pdo->query('SELECT `id`, `last_played` FROM `song` ORDER BY `id`')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame(300, (int) $played[$live]);
        self::assertSame(50, (int) $played[$archived]);
        self::assertSame(70, (int) $played[$summed]);
        self::assertNull($played[$skipped]);
        // a value already newer than the history is never moved back
        self::assertSame(5000, (int) $played[$newer]);
    }

    public function testObjectCountKeysGoTheArchiveUserKeyComesAndASecondRunChangesNothing(): void
    {
        try {
            $this->migrate(Migration861001::class);
            $this->migrate(Migration861001::class);

            self::assertFalse(Dba::has_index('object_count', 'userid'));
            self::assertFalse(Dba::has_index('object_count', 'object_id'));
            self::assertTrue(Dba::has_index('object_count_archive', 'object_count_archive_user_IDX'));
        } finally {
            self::$pdo->exec('ALTER TABLE `object_count` ADD KEY `userid` (`user`), ADD KEY `object_id` (`object_id`)');
            self::$pdo->exec('ALTER TABLE `object_count_archive` DROP KEY `object_count_archive_user_IDX`');
        }
    }

    public function testPlaylistTotalsAreRebuiltFromTheEntriesStillPresent(): void
    {
        foreach (['playlist', 'playlist_data', 'song', 'video'] as $table) {
            self::$pdo->exec('DELETE FROM `' . $table . '`');
        }
        $song  = self::insert('song', ['file' => '/a.mp3', 'time' => 100, 'catalog' => 1]);
        $other = self::insert('song', ['file' => '/b.mp3', 'time' => 50, 'catalog' => 1]);
        $video = self::insert('video', ['file' => '/c.mkv', 'time' => 30, 'catalog' => 1]);

        $full  = self::insert('playlist', ['name' => 'full', 'date' => 1, 'last_count' => 99, 'last_duration' => 99]);
        $empty = self::insert('playlist', ['name' => 'empty', 'date' => 1, 'last_count' => 99, 'last_duration' => 99]);
        $nulls = self::insert('playlist', ['name' => 'nulls', 'date' => 1, 'last_count' => null, 'last_duration' => 0]);
        foreach ([[$song, 'song'], [$other, 'song'], [$video, 'video'], [9999, 'song'], [8888, 'podcast_episode']] as $track => [$id, $type]) {
            self::insert('playlist_data', ['playlist' => $full, 'object_id' => $id, 'object_type' => $type, 'track' => $track + 1]);
        }

        $this->migrate(Migration810007::class);
        $this->migrate(Migration810007::class);

        // every entry counts, but only entries still in their table add time
        self::assertSame([5, 180], $this->playlistTotals($full));
        self::assertSame([0, 0], $this->playlistTotals($empty));
        self::assertSame([0, 0], $this->playlistTotals($nulls));
    }

    public function testTagAndActivityRowsWithNoTypeAreDeletedAndTypedRowsStay(): void
    {
        foreach (['tag_map', 'user_activity'] as $table) {
            self::$pdo->exec('DELETE FROM `' . $table . '`');
        }
        self::insert('tag_map', ['tag_id' => 1, 'object_id' => 1, 'object_type' => '', 'user' => 1]);
        self::insert('tag_map', ['tag_id' => 1, 'object_id' => 3, 'object_type' => 'song', 'user' => 1]);
        self::insert('user_activity', ['user' => 1, 'action' => 'play', 'object_type' => '', 'object_id' => 1, 'activity_date' => 1]);
        self::insert('user_activity', ['user' => 1, 'action' => 'play', 'object_type' => 'song', 'object_id' => 1, 'activity_date' => 1]);

        $this->migrate(Migration800049::class);

        self::assertSame(1, (int) self::$pdo->query('SELECT COUNT(*) FROM `tag_map`')->fetchColumn());
        self::assertSame(1, (int) self::$pdo->query('SELECT COUNT(*) FROM `user_activity`')->fetchColumn());
    }

    /**
     */
    public function testUserFieldsAreTrimmedAndTheCopiesOfANameFollow(): void
    {
        foreach (['user', 'playlist', 'session'] as $table) {
            self::$pdo->exec('DELETE FROM `' . $table . '`');
        }
        $lead  = self::insert('user', ['username' => ' lead', 'password' => 'x', 'access' => 25, 'email' => ' lead@example.org ', 'website' => 'example.org', 'city' => 'Lyon ']);
        $trail = self::insert('user', ['username' => 'trail ', 'password' => 'x', 'access' => 25, 'website' => 'http://En Construction']);
        $twin  = self::insert('user', ['username' => ' taken', 'password' => 'x', 'access' => 25, 'website' => ' https://ok.example/ ']);
        self::insert('user', ['username' => 'taken', 'password' => 'x', 'access' => 25, 'website' => '']);
        $list = self::insert('playlist', ['name' => 'mine', 'date' => 1, 'user' => $lead, 'username' => ' lead']);
        self::insert('session', ['id' => 'abc', 'username' => 'trail ', 'expire' => 1, 'type' => 'web']);

        $this->migrate(Migration851006::class);
        $this->migrate(Migration851006::class);

        $rows = self::$pdo->query('SELECT `id`, CONCAT(\'[\', `username`, \']\'), `email`, `website`, `city` FROM `user` ORDER BY `id`')->fetchAll(\PDO::FETCH_NUM);
        self::assertSame([$lead, '[lead]', 'lead@example.org', 'http://example.org', 'Lyon'], $rows[0]);
        self::assertSame([$trail, '[trail]', null, null, null], $rows[1]);
        // trimmed, it would take the name of another account
        self::assertSame([$twin, '[ taken]', null, 'https://ok.example/', null], $rows[2]);
        self::assertNull($rows[3][3]);
        self::assertSame('[lead]', self::$pdo->query('SELECT CONCAT(\'[\', `username`, \']\') FROM `playlist` WHERE `id` = ' . $list)->fetchColumn());
        self::assertSame('[trail]', self::$pdo->query('SELECT CONCAT(\'[\', `username`, \']\') FROM `session`')->fetchColumn());
    }

    private function migrate(string $class): void
    {
        (new $class(new DbaDatabaseConnection()))->migrate();
    }

    /**
     * @return array{int, int}
     */
    private function playlistTotals(int $id): array
    {
        $row = self::$pdo->query('SELECT `last_count`, `last_duration` FROM `playlist` WHERE `id` = ' . $id)->fetch(\PDO::FETCH_NUM);

        return [(int) $row[0], (int) $row[1]];
    }
}
