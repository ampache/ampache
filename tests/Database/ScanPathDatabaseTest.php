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
use Ampache\Module\Database\RandomIdSampler;
use Ampache\Repository\ArtistRepository;
use Ampache\Repository\RatingRepository;
use Psr\Log\NullLogger;

/**
 * The scan-time lookups and cleanups find what they did before, but only touch the rows they are asked about.
 */
class ScanPathDatabaseTest extends SearchDatabaseTestCase
{
    private static int $plain;
    private static int $prefixed;
    private static int $withMbid;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$plain    = self::insert('artist', ['name' => 'Plain Name']);
        self::$prefixed = self::insert('artist', ['name' => 'Beatles', 'prefix' => 'The']);
        self::$withMbid = self::insert('artist', ['name' => 'Tracked', 'mbid' => 'mbid-1']);
    }

    public function testArtistIsFoundByItsPlainOrPrefixedName(): void
    {
        $artists = $this->artists();

        self::assertSame(self::$plain, $artists->findIdByName('Plain Name', 'Plain Name', false));
        self::assertSame(self::$plain, $artists->findIdByName('plain name', 'plain name', false), 'the match ignores case');
        self::assertSame(self::$prefixed, $artists->findIdByName('Beatles', 'Beatles', false));
        self::assertSame(self::$prefixed, $artists->findIdByName('The Beatles', 'The Beatles', false));
    }

    public function testArtistLookupHonorsTheMbidSide(): void
    {
        $artists = $this->artists();

        self::assertNull($artists->findIdByName('Tracked', 'Tracked', false));
        self::assertSame(self::$withMbid, $artists->findIdByName('Tracked', 'Tracked', true));
        self::assertNull($artists->findIdByName('Plain Name', 'Plain Name', true));
        self::assertNull($artists->findIdByName('Nobody', 'Nobody', false));
        self::assertNull($artists->findIdByName('Beatles The', 'Beatles The', false));
    }

    public function testArtistsWithoutAnMbidAreListedByEitherName(): void
    {
        $artists = $this->artists();

        self::assertSame([self::$prefixed], $artists->findIdsByNameWithoutMbid('The Beatles', 'The Beatles'));
        self::assertSame([], $artists->findIdsByNameWithoutMbid('Tracked', 'Tracked'));
    }

    public function testDeletingOneObjectsRatingsLeavesOtherEmptyRatings(): void
    {
        self::insert('rating', ['user' => 1, 'object_id' => 10, 'object_type' => 'song', 'rating' => 0]);
        self::insert('rating', ['user' => 1, 'object_id' => 11, 'object_type' => 'song', 'rating' => 0]);
        self::insert('rating', ['user' => 1, 'object_id' => 12, 'object_type' => 'song', 'rating' => 4]);

        (new RatingRepository(new DbaDatabaseConnection(), new NullLogger()))->collectGarbage('song', 10);

        self::assertSame(2, (int) self::$pdo->query('SELECT COUNT(*) FROM `rating`')->fetchColumn(), 'only the named song lost its empty rating');
    }

    private function artists(): ArtistRepository
    {
        $connection = new DbaDatabaseConnection();

        return new ArtistRepository($connection, new NullLogger(), new RandomIdSampler($connection));
    }
}
