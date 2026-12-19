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

use Ampache\DatabaseTestCase;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\RatingRepository;
use Ampache\Repository\UserRepository;
use PDO;
use Psr\Log\NullLogger;

/**
 * `rating_average` holds each object's average, latest date and voters, and every path that changes a rating has to keep it equal to the ratings.
 */
class RatingAverageDatabaseTest extends DatabaseTestCase
{
    public function testAReplacedRatingChangesTheAverage(): void
    {
        $repo = $this->repo();
        $repo->setRating(10, 'song', 5, 1, 100);
        $repo->setRating(10, 'song', 1, 1, 200);

        self::assertSame(['1.00', '200', '1'], $this->row('song', 10));
    }

    public function testASetRatingStoresTheAverageLatestAndVoters(): void
    {
        $repo = $this->repo();
        $repo->setRating(10, 'song', 5, 1, 100);
        $repo->setRating(10, 'song', 2, 2, 300);

        self::assertSame(['3.50', '300', '2'], $this->row('song', 10));
    }

    public function testASweepDropsTheAverageOfObjectsThatNoLongerExist(): void
    {
        $repo = $this->repo();
        $repo->setRating(987654, 'song', 4, 1, 100);

        $repo->collectGarbage();

        self::assertNull($this->row('song', 987654));
    }

    public function testASweepRebuildsTheAverageWithoutEmptyRatings(): void
    {
        $song = self::insert('song', ['file' => '/rated.mp3', 'title' => 'rated']);
        $repo = $this->repo();
        $repo->setRating($song, 'song', 4, 1, 100);
        $repo->setRating($song, 'song', 0, 2, 900);
        self::assertSame(['2.00', '900', '2'], $this->row('song', $song));

        $repo->collectGarbage();

        self::assertSame(['4.00', '100', '1'], $this->row('song', $song));
    }

    public function testDeletingTheLastRatingRemovesTheAverage(): void
    {
        $repo = $this->repo();
        $repo->setRating(10, 'song', 4, 1, 100);
        $repo->setRating(10, 'song', 2, 2, 100);

        $repo->deleteRating(10, 'song', 1);
        self::assertSame(['2.00', '100', '1'], $this->row('song', 10));

        $repo->deleteRating(10, 'song', 2);
        self::assertNull($this->row('song', 10));
    }

    public function testMigratingMovesTheAverageToTheTarget(): void
    {
        $repo = $this->repo();
        $repo->setRating(10, 'album', 5, 1, 100);
        $repo->setRating(11, 'album', 1, 2, 200);

        $repo->migrate('album', 10, 11);

        self::assertNull($this->row('album', 10));
        self::assertSame(['3.00', '200', '2'], $this->row('album', 11));
    }

    public function testRemovedUsersRatingsLeaveTheAveragesOfTheirObjectsRight(): void
    {
        $live = self::insert('user', ['username' => 'rater-live', 'access' => 25]);
        $repo = $this->repo();
        $repo->setRating(10, 'song', 5, $live, 100);
        $repo->setRating(10, 'song', 1, 424242, 200);
        $repo->setRating(11, 'song', 3, 424242, 300);

        (new UserRepository(new DbaDatabaseConnection(), new NullLogger()))->collectGarbage();

        self::assertSame(['5.00', '100', '1'], $this->row('song', 10));
        self::assertNull($this->row('song', 11));
    }

    public function testSweepingANamedObjectDropsItsAverage(): void
    {
        $repo = $this->repo();
        $repo->setRating(10, 'song', 4, 1, 100);

        $repo->collectGarbage('song', 10);

        self::assertNull($this->row('song', 10));
    }

    public function testTheStoredAveragesMatchTheRatings(): void
    {
        $repo = $this->repo();
        foreach ([[1, 'song', 5, 1], [1, 'song', 3, 2], [2, 'album', 4, 1], [1, 'song', 4, 3], [3, 'artist', 2, 1]] as [$id, $type, $rating, $user]) {
            $repo->setRating($id, $type, $rating, $user, 100 + $user);
        }

        $live = self::$pdo->query('SELECT `object_type`, `object_id`, ROUND(AVG(`rating`), 2) AS `average`, MAX(`date`) AS `latest`, COUNT(`user`) AS `voters` FROM `rating` GROUP BY `object_type`, `object_id` ORDER BY 1, 2')->fetchAll(PDO::FETCH_ASSOC);
        $kept = self::$pdo->query('SELECT `object_type`, `object_id`, `average`, `latest`, `voters` FROM `rating_average` ORDER BY 1, 2')->fetchAll(PDO::FETCH_ASSOC);

        self::assertEquals($live, $kept);
    }

    protected function setUp(): void
    {
        self::$pdo->exec('DELETE FROM `rating`');
        self::$pdo->exec('DELETE FROM `rating_average`');
    }

    private function repo(): RatingRepository
    {
        return new RatingRepository(new DbaDatabaseConnection(), new NullLogger());
    }

    /**
     * @return list<string>|null average, latest and voters of one object, null when it has no stored average
     */
    private function row(string $type, int $id): ?array
    {
        $row = self::$pdo->query(sprintf("SELECT `average`, `latest`, `voters` FROM `rating_average` WHERE `object_type` = '%s' AND `object_id` = %d", $type, $id))->fetch(PDO::FETCH_NUM);

        return ($row === false) ? null : array_map('strval', $row);
    }
}
