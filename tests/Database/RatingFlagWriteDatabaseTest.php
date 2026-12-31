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

use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\RatingRepository;
use Ampache\Repository\UserflagRepository;
use Psr\Log\NullLogger;

/**
 * Ratings and flags are one row per user and object; migrating, averaging and sweeping must respect that.
 */
class RatingFlagWriteDatabaseTest extends SearchDatabaseTestCase
{
    public function testAverageNeedsMoreThanOneVoter(): void
    {
        $repo = $this->ratings();
        $repo->setRating(502, 'album', 5, 1, 100);
        self::assertNull($repo->getAverageRating(502, 'album'));
        self::assertSame([], $repo->getAverageRatings('album', [502]));

        $repo->setRating(502, 'album', 2, 2, 100);
        self::assertSame([3.5, 2], $repo->getAverageRating(502, 'album'));
        self::assertSame([502 => [3.5, 2]], $repo->getAverageRatings('album', [502, 503]));
    }

    public function testAZeroRatingReadsAsNoRating(): void
    {
        $repo = $this->ratings();
        $repo->setRating(501, 'song', 0, 1, 100);

        self::assertNull($repo->getUserRating(501, 'song', 1));
    }

    public function testFlagFeedsLatestIdsNewestFirstWithoutDuplicates(): void
    {
        $repo = $this->flags();
        $repo->setFlag(620, 'song', 1, 100);
        $repo->setFlag(621, 'song', 1, 300);
        $repo->setFlag(620, 'song', 2, 200);

        self::assertSame([621, 620], $repo->findLatestIds('song', null, 0, 0, 0, 0, false, 0));
    }

    public function testFlagGarbageCollectionSweepsEveryTypeAFlagCanHold(): void
    {
        $enum = (string) self::$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_flag' AND COLUMN_NAME = 'object_type'")->fetchColumn();
        preg_match_all("/'([a-z_]+)'/", $enum, $types);
        foreach ($types[1] as $type) {
            self::$pdo->exec(sprintf("REPLACE INTO `user_flag` (`user`, `object_type`, `object_id`, `date`) VALUES (1, '%s', 990003, 1)", $type));
        }

        $this->flags()->collectGarbage();

        self::assertSame([], self::$pdo->query('SELECT `object_type` FROM `user_flag` WHERE `object_id` = 990003')->fetchAll(\PDO::FETCH_COLUMN), 'a type left out of the sweep keeps its orphans');
    }

    public function testFlagMigrateKeepsTheNewerDate(): void
    {
        $repo = $this->flags();
        $repo->setFlag(610, 'song', 1, 500);
        $repo->setFlag(611, 'song', 1, 100);
        $repo->setFlag(610, 'song', 2, 50);

        $repo->migrate('song', 610, 611);

        self::assertSame(500, $repo->getFlagDate(611, 'song', 1));
        self::assertSame(50, $repo->getFlagDate(611, 'song', 2));
        self::assertSame(0, $this->rows('user_flag', 610, 'song'));
    }

    public function testFullGarbageCollectionDropsOrphansAndEmptyRatingsOnly(): void
    {
        $song = self::insert('song', ['file' => '/tmp/rate.mp3', 'catalog' => 1]);
        $repo = $this->ratings();
        $repo->setRating($song, 'song', 4, 1, 100);
        $repo->setRating($song, 'song', 0, 2, 100);
        $repo->setRating(990001, 'song', 4, 1, 100);

        $repo->collectGarbage();

        self::assertSame(1, $this->rows('rating', $song, 'song'));
        self::assertSame(0, $this->rows('rating', 990001, 'song'));
    }

    public function testFullGarbageCollectionSweepsEveryTypeARatingCanHold(): void
    {
        $enum = (string) self::$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rating' AND COLUMN_NAME = 'object_type'")->fetchColumn();
        preg_match_all("/'([a-z_]+)'/", $enum, $types);
        foreach ($types[1] as $type) {
            self::$pdo->exec(sprintf("REPLACE INTO `rating` (`user`, `object_type`, `object_id`, `rating`, `date`) VALUES (1, '%s', 990002, 3, 1)", $type));
        }

        $this->ratings()->collectGarbage();

        self::assertSame([], self::$pdo->query('SELECT `object_type` FROM `rating` WHERE `object_id` = 990002')->fetchAll(\PDO::FETCH_COLUMN), 'a type left out of the sweep keeps its orphans');
    }

    public function testMigrateDoesNotTouchOtherTypes(): void
    {
        $repo = $this->ratings();
        $repo->setRating(520, 'album', 3, 1, 100);
        $repo->setRating(520, 'song', 3, 1, 100);

        $repo->migrate('song', 520, 521);

        self::assertSame(1, $this->rows('rating', 520, 'album'));
        self::assertSame(0, $this->rows('rating', 520, 'song'));
    }

    public function testMigrateKeepsTheHigherRatingAndLeavesNothingBehind(): void
    {
        $repo = $this->ratings();
        $repo->setRating(510, 'song', 2, 1, 100);
        $repo->setRating(511, 'song', 5, 1, 50);
        $repo->setRating(510, 'song', 4, 2, 100);

        $repo->migrate('song', 510, 511);

        self::assertSame(5, $repo->getUserRating(511, 'song', 1), 'the higher rating wins');
        self::assertSame(4, $repo->getUserRating(511, 'song', 2), 'a user with no rating on the target gets the old one');
        self::assertSame(0, $this->rows('rating', 510, 'song'));
        self::assertSame(2, $this->rows('rating', 511, 'song'));
    }

    public function testNamedGarbageCollectionOnlyClearsThatObject(): void
    {
        $repo = $this->ratings();
        $repo->setRating(530, 'song', 3, 1, 100);
        $repo->setRating(531, 'song', 3, 1, 100);

        $repo->collectGarbage('song', 530);

        self::assertSame(0, $this->rows('rating', 530, 'song'));
        self::assertSame(1, $this->rows('rating', 531, 'song'));
    }

    public function testRatingsOfOtherTypesWithTheSameIdAreNotMixed(): void
    {
        $repo = $this->ratings();
        $repo->setRating(504, 'album', 5, 1, 100);
        $repo->setRating(504, 'song', 1, 2, 100);

        self::assertNull($repo->getAverageRating(504, 'album'));
        self::assertSame([504 => 5], $repo->getUserRatings('album', [504], 1));
        self::assertSame([], $repo->getUserRatings('album', [504], 2));
    }

    public function testSetFlagIsOneRowPerUserAndObject(): void
    {
        $repo = $this->flags();
        $repo->setFlag(600, 'song', 1, 100);
        $repo->setFlag(600, 'song', 1, 300);
        $repo->setFlag(600, 'song', 2, 200);

        self::assertSame(300, $repo->getFlagDate(600, 'song', 1));
        self::assertSame(2, $this->rows('user_flag', 600, 'song'));
        self::assertNull($repo->getFlagDate(600, 'album', 1));
        self::assertSame([600 => 200], $repo->getFlagDates('song', [600, 601], 2));
    }

    public function testSetRatingReplacesTheUsersRowAndKeepsOthers(): void
    {
        $repo = $this->ratings();
        $repo->setRating(500, 'song', 3, 1, 100);
        $repo->setRating(500, 'song', 5, 2, 100);
        $repo->setRating(500, 'song', 4, 1, 200);

        self::assertSame(4, $repo->getUserRating(500, 'song', 1));
        self::assertSame(5, $repo->getUserRating(500, 'song', 2));
        self::assertSame(2, $this->rows('rating', 500, 'song'));
    }

    private function flags(): UserflagRepository
    {
        return new UserflagRepository(new DbaDatabaseConnection(), new NullLogger());
    }

    private function ratings(): RatingRepository
    {
        return new RatingRepository(new DbaDatabaseConnection(), new NullLogger());
    }

    private function rows(string $table, int $objectId, string $type): int
    {
        return (int) self::$pdo->query(sprintf("SELECT COUNT(*) FROM `%s` WHERE `object_id` = %d AND `object_type` = '%s'", $table, $objectId, $type))->fetchColumn();
    }
}
