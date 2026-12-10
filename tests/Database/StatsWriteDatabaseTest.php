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

use Ampache\Module\Statistics\Stats;

/**
 * Play history writes: the per-object counters, row deletion, consolidation and the sweep of rows whose object is gone.
 */
class StatsWriteDatabaseTest extends SearchDatabaseTestCase
{
    public function testABatchSmallerThanTheHistoryConsolidatesEveryRowExactlyOnce(): void
    {
        $first  = self::insert('song', ['file' => '/tmp/s7.mp3', 'catalog' => 1]);
        $second = self::insert('song', ['file' => '/tmp/s8.mp3', 'catalog' => 1]);
        $old    = time() - 90 * 86400;
        // three plays share one second, so a batch of two has to take all of them
        foreach ([[$first, 0, 'a'], [$first, 0, 'b'], [$first, 0, 'c'], [$second, 0, 'a'], [$first, 10, 'a'], [$second, 10, 'a'], [$first, 20, 'a']] as [$song, $offset, $agent]) {
            self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => $old + $offset, 'user' => 1, 'agent' => $agent, 'count_type' => 'stream']);
        }

        self::insert('object_count', ['object_type' => 'song', 'object_id' => $first, 'date' => time() - 86400, 'user' => 1, 'agent' => 'a', 'count_type' => 'stream']);

        self::assertSame(['rows' => 7, 'groups' => 2, 'executed' => true], Stats::consolidate(30, null, false, 2));

        self::assertSame(1, $this->history($first), 'the recent play stays as a detail row');
        self::assertSame(0, $this->history($second));
        $summary = self::$pdo->query("SELECT `object_id`, `count`, `date_from`, `date_to` FROM `object_count_summary` WHERE `object_id` IN ($first, $second) ORDER BY `object_id`")->fetchAll(\PDO::FETCH_NUM);
        self::assertSame([[$first, 5, $old, $old + 20], [$second, 2, $old, $old + 10]], array_map(static fn(array $row): array => array_map(intval(...), $row), $summary));
        self::assertSame(7, (int) self::$pdo->query("SELECT COUNT(*) FROM `object_count_archive` WHERE `object_id` IN ($first, $second)")->fetchColumn());
    }

    public function testAPlayAddsToTheCountersAndATakenBackPlayNeverGoesBelowZero(): void
    {
        $song = self::insert('song', ['file' => '/tmp/s1.mp3', 'catalog' => 1]);

        Stats::count('song', $song, 'up', 1000);
        self::assertSame(['total_count' => 1, 'weight' => 1, 'played' => 0, 'last_played' => 1000], $this->song($song));

        Stats::count('song', $song, 'remove');
        Stats::count('song', $song, 'remove');
        $row = $this->song($song);
        self::assertSame(0, $row['total_count']);
        self::assertGreaterThanOrEqual(0, $row['weight'], 'taking back more plays than were made leaves a negative weight');
    }

    public function testASkipIsCountedAndTakenBackWithoutGoingNegative(): void
    {
        $song = self::insert('song', ['file' => '/tmp/s2.mp3', 'catalog' => 1, 'total_count' => 1, 'weight' => 1]);

        Stats::count('song', $song, 'down');
        self::assertSame(1, (int) self::$pdo->query('SELECT `total_skip` FROM `song` WHERE `id` = ' . $song)->fetchColumn());

        Stats::count('song', $song, 'skip_remove');
        Stats::count('song', $song, 'skip_remove');
        self::assertSame(0, (int) self::$pdo->query('SELECT `total_skip` FROM `song` WHERE `id` = ' . $song)->fetchColumn());
    }

    public function testConsolidateRollsUpOldRowsAndKeepsRecentOnes(): void
    {
        self::$pdo->exec('DELETE FROM `object_count`; DELETE FROM `object_count_summary`; DELETE FROM `object_count_archive`');
        $song = self::insert('song', ['file' => '/tmp/s5.mp3', 'catalog' => 1]);
        $old  = time() - 40 * 86400;
        foreach ([$old, $old + 10, $old + 20] as $date) {
            self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => $date, 'user' => 1, 'agent' => 'a', 'count_type' => 'stream']);
        }

        self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => time() - 86400, 'user' => 1, 'agent' => 'a', 'count_type' => 'stream']);

        self::assertSame(['rows' => 3, 'groups' => 1, 'executed' => false], Stats::consolidate(30));
        self::assertSame(['rows' => 3, 'groups' => 1, 'executed' => true], Stats::consolidate(30, null, false));

        self::assertSame(1, $this->history($song), 'the recent play stays as a detail row');
        $summary = self::$pdo->query("SELECT `count`, `date_from`, `date_to` FROM `object_count_summary` WHERE `object_type` = 'song' AND `object_id` = " . $song)->fetch(\PDO::FETCH_ASSOC);
        self::assertSame([3, $old, $old + 20], array_map(intval(...), array_values($summary)));
        self::assertSame(3, (int) self::$pdo->query("SELECT COUNT(*) FROM `object_count_archive` WHERE `object_id` = " . $song)->fetchColumn());
    }

    public function testConsolidatingAgainAddsToTheSummaryInsteadOfReplacingIt(): void
    {
        $song = self::insert('song', ['file' => '/tmp/s6.mp3', 'catalog' => 1]);
        $old  = time() - 90 * 86400;
        self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => $old, 'user' => 1, 'agent' => 'a', 'count_type' => 'stream']);
        Stats::consolidate(30, null, false);
        self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => $old + 5, 'user' => 1, 'agent' => 'a', 'count_type' => 'stream']);
        Stats::consolidate(30, null, false);

        self::assertSame(2, (int) self::$pdo->query("SELECT `count` FROM `object_count_summary` WHERE `object_type` = 'song' AND `object_id` = " . $song)->fetchColumn());
        self::assertSame(1, (int) self::$pdo->query("SELECT COUNT(*) FROM `object_count_summary` WHERE `object_type` = 'song' AND `object_id` = " . $song)->fetchColumn());
    }

    public function testDeletingADownloadLeavesTheCountersAlone(): void
    {
        $song = self::insert('song', ['file' => '/tmp/s4.mp3', 'catalog' => 1, 'total_count' => 3, 'weight' => 3]);
        $row  = self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => 7000, 'user' => 1, 'agent' => 'web', 'count_type' => 'download']);

        Stats::delete($row);

        self::assertSame(0, $this->history($song));
        self::assertSame(3, $this->song($song)['total_count']);
    }

    public function testDeletingAStreamRemovesEveryRowOfThatPlayEvenWithNoAgent(): void
    {
        $song  = self::insert('song', ['file' => '/tmp/s3.mp3', 'catalog' => 1, 'total_count' => 1, 'weight' => 1]);
        $named = self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => 5000, 'user' => 1, 'agent' => 'web', 'count_type' => 'stream']);
        $bare  = self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => 6000, 'user' => 1, 'agent' => null, 'count_type' => 'stream']);

        Stats::delete($named);
        Stats::delete($bare);

        self::assertSame(0, $this->history($song), 'a play recorded with no agent is deleted too');
        self::assertSame(0, $this->song($song)['total_count']);
    }

    public function testDuplicateAndDeleteMapCopyAndRemoveTheSameRowsWhenAgentIsNull(): void
    {
        self::insert('object_count', ['object_type' => 'song', 'object_id' => 3001, 'date' => 8000, 'user' => 1, 'agent' => null, 'count_type' => 'stream']);

        Stats::duplicate_map('song', 3001, 'artist', 3002);
        self::assertSame(1, $this->history(3002, 'artist'));

        Stats::delete_map('song', 3001, 'artist', 3002);
        self::assertSame(0, $this->history(3002, 'artist'));
        self::assertSame(1, $this->history(3001), 'the source row is left alone');
    }

    public function testGarbageCollectionKeepsHistoryOfObjectsThatExist(): void
    {
        $song = self::insert('song', ['file' => '/tmp/s8.mp3', 'catalog' => 1]);
        self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => 100, 'user' => 1, 'agent' => 'a', 'count_type' => 'stream']);

        Stats::garbage_collection();

        self::assertSame(1, $this->history($song));
    }

    public function testGarbageCollectionSweepsEveryTypeThatRecordsPlays(): void
    {
        $types = ['album', 'album_disk', 'artist', 'song', 'video', 'podcast', 'podcast_episode', 'playlist', 'tag', 'live_stream'];
        foreach ($types as $type) {
            self::insert('object_count', ['object_type' => $type, 'object_id' => 990010, 'date' => 100, 'user' => 1, 'agent' => 'a', 'count_type' => 'stream']);
            self::$pdo->exec(sprintf("INSERT INTO `object_count_summary` (`object_type`, `object_id`, `user`, `count_type`, `count`, `date_from`, `date_to`) VALUES ('%s', 990010, 1, 'stream', 1, 1, 1)", $type));
        }

        Stats::garbage_collection();

        self::assertSame([], self::$pdo->query('SELECT `object_type` FROM `object_count` WHERE `object_id` = 990010')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([], self::$pdo->query('SELECT `object_type` FROM `object_count_summary` WHERE `object_id` = 990010')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testMigrateMovesHistoryAndMergesTheSummaryOfTheOldObject(): void
    {
        foreach ([[2001, 10, 5, 2000, 4000], [2002, 20, 7, 1000, 3000]] as [$id, , $count, $from, $to]) {
            self::insert('object_count_summary', ['object_type' => 'song', 'object_id' => $id, 'user' => 1, 'count_type' => 'stream', 'count' => $count, 'date_from' => $from, 'date_to' => $to]);
        }

        self::insert('object_count', ['object_type' => 'song', 'object_id' => 2001, 'date' => 9000, 'user' => 1, 'agent' => 'a', 'count_type' => 'stream']);

        Stats::migrate('song', 2001, 2002, 0);

        self::assertSame(1, $this->history(2002));
        self::assertSame(0, $this->history(2001));
        $row = self::$pdo->query("SELECT `count`, `date_from`, `date_to` FROM `object_count_summary` WHERE `object_type` = 'song' AND `object_id` = 2002")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame([12, 1000, 4000], array_map(intval(...), array_values($row)));
        self::assertSame(0, (int) self::$pdo->query("SELECT COUNT(*) FROM `object_count_summary` WHERE `object_id` = 2001")->fetchColumn());
    }

    public function testRestorePutsConsolidatedRowsBackAndEmptiesTheSummary(): void
    {
        $song = self::insert('song', ['file' => '/tmp/s7.mp3', 'catalog' => 1]);
        $old  = time() - 60 * 86400;
        foreach ([$old, $old + 1] as $date) {
            self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => $date, 'user' => 1, 'agent' => 'a', 'count_type' => 'stream']);
        }

        Stats::consolidate(30, null, false);
        self::assertSame(0, $this->history($song));

        Stats::restore(false);

        self::assertSame(2, $this->history($song));
        self::assertSame(0, (int) self::$pdo->query("SELECT COUNT(*) FROM `object_count_summary` WHERE `object_id` = " . $song . " AND `object_type` = 'song'")->fetchColumn());
        self::assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM `object_count_archive`')->fetchColumn());
    }

    private function history(int $objectId, string $type = 'song'): int
    {
        return (int) self::$pdo->query(sprintf("SELECT COUNT(*) FROM `object_count` WHERE `object_type` = '%s' AND `object_id` = %d", $type, $objectId))->fetchColumn();
    }

    /**
     * @return array{total_count: int, weight: int, played: int, last_played: int}
     */
    private function song(int $id): array
    {
        $row = self::$pdo->query('SELECT `total_count`, `weight`, `played`, `last_played` FROM `song` WHERE `id` = ' . $id)->fetch(\PDO::FETCH_ASSOC);

        return ['total_count' => (int) $row['total_count'], 'weight' => (int) $row['weight'], 'played' => (int) $row['played'], 'last_played' => (int) $row['last_played']];
    }
}
