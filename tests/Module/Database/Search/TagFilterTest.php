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

namespace Ampache\Module\Database\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TagFilterTest extends TestCase
{
    public static function negativeOperators(): array
    {
        return [
            'is not' => ['!=', '='],
            'does not contain' => ['NOT LIKE', 'LIKE'],
            'does not sound like' => ['NOT SOUNDS LIKE', 'SOUNDS LIKE'],
            'does not match regexp' => ['NOT REGEXP', 'REGEXP'],
        ];
    }

    // a Rock + Pop album must not come back from "is not Rock": the match is negated, not the tag
    #[DataProvider('negativeOperators')]
    public function testANegativeOperatorExcludesEveryObjectThatHasAMatch(string $operator, string $positive): void
    {
        self::assertSame(
            "`album`.`id` NOT IN (SELECT `tag_map`.`object_id` FROM `tag_map` JOIN `tag` ON `tag_map`.`tag_id` = `tag`.`id` AND `tag`.`is_hidden` = 0 WHERE `tag_map`.`object_type` = 'album' AND `tag`.`name` " . $positive . ' ?)',
            TagFilter::condition('album', $operator)
        );
    }

    public function testAPositiveOperatorKeepsEveryObjectThatHasAMatch(): void
    {
        self::assertSame(
            "`song`.`id` IN (SELECT `tag_map`.`object_id` FROM `tag_map` JOIN `tag` ON `tag_map`.`tag_id` = `tag`.`id` AND `tag`.`is_hidden` = 0 WHERE `tag_map`.`object_type` = 'song' AND `tag`.`name` LIKE ?)",
            TagFilter::condition('song', 'LIKE')
        );
    }

    public function testGenreCountComparesTheCountOfTheItemsOwnKind(): void
    {
        self::assertSame(
            "`artist`.`id` IN (SELECT `tag_map`.`object_id` FROM `tag_map` JOIN `tag` ON `tag_map`.`tag_id` = `tag`.`id` AND `tag`.`is_hidden` = 0 WHERE `tag_map`.`object_type` = 'artist' AND `tag`.`artist` >= ?)",
            TagFilter::countCondition('artist', '>=')
        );
    }

    public function testMoodReadsTheMoodTablesWithoutTheHiddenFlag(): void
    {
        self::assertSame(
            "`artist`.`id` NOT IN (SELECT `mood_map`.`object_id` FROM `mood_map` JOIN `mood` ON `mood_map`.`mood_id` = `mood`.`id` WHERE `mood_map`.`object_type` = 'artist' AND `mood`.`name` = ?)",
            TagFilter::condition('artist', '!=', 'mood')
        );
    }

    #[DataProvider('negativeOperators')]
    public function testSplitGivesThePositiveOperatorOfANegativeOne(string $operator, string $positive): void
    {
        self::assertSame([true, $positive], TagFilter::split($operator));
        self::assertSame([false, $positive], TagFilter::split($positive));
    }

    public function testSubqueryWithoutAMatchListsEveryItemWithAVisibleGenre(): void
    {
        self::assertSame(
            "SELECT `tag_map`.`object_id` FROM `tag_map` JOIN `tag` ON `tag_map`.`tag_id` = `tag`.`id` AND `tag`.`is_hidden` = 0 WHERE `tag_map`.`object_type` = 'album'",
            TagFilter::subquery('album')
        );
    }

    public function testTheSearchedTableIsTestedWithIsTrueButOnlyForAPositiveOperator(): void
    {
        self::assertStringStartsWith('(`song`.`id` IN (', TagFilter::condition('song', 'LIKE', searched: true));
        self::assertStringEndsWith(') IS TRUE', TagFilter::condition('song', 'LIKE', searched: true));
        self::assertStringStartsWith('`song`.`id` NOT IN (', TagFilter::condition('song', 'NOT LIKE', searched: true));
        self::assertStringEndsWith(') IS TRUE', TagFilter::countCondition('song', '>=', true));
    }
}
