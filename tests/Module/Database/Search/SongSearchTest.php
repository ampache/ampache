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

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Database\Query\Search;
use Ampache\Repository\Model\User;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class SongSearchTest extends MockeryTestCase
{
    /**
     * a grouped album is rated as `album`, so the disk table is never read and joining it only multiplied rows
     */
    public function testAlbumRatingLeavesTheDiskTableOutWhenAlbumsAreGrouped(): void
    {
        $result = $this->albumRatingSql(true);

        $this->assertStringNotContainsString('LEFT JOIN `album_disk`', $result['table_sql']);
        $this->assertStringContainsString("`object_type`='album'", $result['table_sql']);
        $this->assertStringContainsString('`object_id` = `song`.`album`', $result['table_sql']);
    }

    /**
     * an `album_disk` rating is keyed by the disk row, so joining `album_id` matched a different album entirely
     */
    public function testAlbumRatingMatchesTheDiskRowWhenAlbumsAreNotGrouped(): void
    {
        $result = $this->albumRatingSql(false);

        $this->assertStringContainsString('LEFT JOIN `album_disk`', $result['table_sql']);
        $this->assertStringContainsString("`object_type`='album_disk'", $result['table_sql']);
        $this->assertStringContainsString('`object_id` = `album_disk`.`id`', $result['table_sql']);
        $this->assertStringNotContainsString('`object_id` = `album_disk`.`album_id`', $result['table_sql']);
    }

    /**
     * grouped albums read the matching album ratings first; ungrouped ones keep the `album_disk` join
     */
    public function testAlbumRatingReadsRatingFirstOnlyWhenAlbumsAreGrouped(): void
    {
        $grouped   = $this->ruleSql([['albumrating', 'gte', '4']], true);
        $ungrouped = $this->ruleSql([['albumrating', 'gte', '4']], false);

        $this->assertStringContainsString("(`song`.`album` IN (SELECT `object_id` FROM `rating` WHERE `user` = 2 AND `object_type` = 'album' AND `rating` >= ?)) IS TRUE", $grouped['where_sql']);
        $this->assertStringNotContainsString('LEFT JOIN', $grouped['table_sql']);
        $this->assertStringContainsString('IFNULL(`rating_album_2`.`rating`, 0) >= ?', $ungrouped['where_sql']);
        $this->assertStringContainsString('LEFT JOIN `album_disk`', $ungrouped['table_sql']);
    }

    /**
     * a lone top-level group (the shape every web-UI search now produces, via its always-present
     * "group 0") has no sibling fragment to combine with, so wrapping it in parens protects no
     * precedence -- it must read exactly like the equivalent flat rule list, not gain a redundant pair
     */
    public function testALoneGroupWithNoSiblingsAddsNoRedundantParens(): void
    {
        $result = $this->ruleSql([
            [
                'group_id' => 0,
                'group_operator' => 'or',
                'rules' => [
                    ['title', 'contain', 'Rock'],
                    ['title', 'contain', 'Pop'],
                ],
            ],
        ]);

        $this->assertSame('(`song`.`title` LIKE ? OR `song`.`title` LIKE ?) AND `song`.`enabled` = 1', $result['where_sql']);
        $this->assertSame(['%Rock%', '%Pop%'], $result['parameters']);
    }

    /** API clients pick the operator by number, so the older ones keep theirs */
    public function testAnotherUserOperatorNumbersAreUnchanged(): void
    {
        $user    = $this->mock(User::class);
        $numbers = array_column(new Search(0, 'song', $user)->get_basetypes()['user_numeric'], 'name');

        $this->assertSame(['love', '5star', '4star', '3star', '2star', '1star', 'unrated'], array_slice($numbers, 0, 7));
    }

    /** Another user's 3 star picks left out their 4 and 5 star ones (#2676) */
    public function testAnotherUserRatedAtLeastKeepsTheHigherRatings(): void
    {
        $result = $this->ruleSql([['other_user', '3starplus', 7]]);

        $this->assertStringContainsString('`rating_song_7`.`rating` >= 3 AND `rating_song_7`.`user` = 7', $result['where_sql']);
    }

    /** a rule inside a group is checked as well, or its missing operator reached MySQL the same way */
    public function testAnUnknownOperatorInAGroupMatchesNothing(): void
    {
        $result = $this->ruleSql([['group_id' => 1, 'group_operator' => 'and', 'rules' => [['year', 'bogus', '2020']]]]);

        $this->assertSame('FALSE', $result['where_sql']);
    }

    /** an operator the rule does not have used to be written as nothing, which MySQL refused (error 1064) */
    public function testAnUnknownOperatorMatchesNothingInsteadOfWritingInvalidSql(): void
    {
        $result = $this->ruleSql([['license', 'equal', '48'], ['year', '', '2020']]);

        $this->assertSame('FALSE', $result['where_sql']);
        $this->assertSame([], $result['parameters']);
    }

    /**
     * "anywhere ... does not contain" excludes the songs the positive match finds, and binds one value per placeholder
     */
    public function testAnywhereNegationExcludesTheSongsThePositiveMatchFinds(): void
    {
        $result = $this->ruleSql([['anywhere', 'notcontain', 'rock']]);

        $this->assertStringContainsString('(`song`.`id` IN (SELECT `anywhere`.`id` FROM (', $result['where_sql']);
        $this->assertStringContainsString(') IS NOT TRUE', $result['where_sql']);
        $this->assertStringNotContainsString('NOT LIKE', $result['where_sql']);
        $this->assertSame(substr_count($result['where_sql'], '?'), count($result['parameters']));
    }

    /**
     * a positive comment match reads `song_data` first and leaves the join out; a negative one still joins
     */
    public function testCommentMatchReadsSongDataFirst(): void
    {
        $positive = $this->ruleSql([['comment', 'contain', 'studio']]);
        $negative = $this->ruleSql([['comment', 'notcontain', 'studio']]);

        $this->assertStringContainsString('(`song`.`id` IN (SELECT `song_id` FROM `song_data` WHERE `comment` LIKE ?)) IS TRUE', $positive['where_sql']);
        $this->assertStringNotContainsString('`song_data`', $positive['table_sql']);
        $this->assertStringContainsString("COALESCE(`song_data`.`comment`, '') NOT LIKE ?", $negative['where_sql']);
        $this->assertStringContainsString('LEFT JOIN `song_data`', $negative['table_sql']);
    }

    /**
     * `addition_time` is never NULL, so "not added before" is a plain operator swap with no OR branch
     */
    public function testDaysAddedNotBeforeSwapsTheOperator(): void
    {
        $result = $this->ruleSql([['days_added', 'notlt', 14]]);

        $this->assertStringContainsString('`song`.`addition_time` >= (UNIX_TIMESTAMP() - (14 * 86400))', $result['where_sql']);
        $this->assertStringNotContainsString('IS NULL', $result['where_sql']);
    }

    /**
     * the genre count, no genre and mood rules reach the same tag subquery as the genre rule
     */
    public function testGenreCountNoGenreAndMoodRules(): void
    {
        $this->assertStringContainsString("`album`.`id` IN (SELECT `tag_map`.`object_id` FROM `tag_map` JOIN `tag` ON `tag_map`.`tag_id` = `tag`.`id` AND `tag`.`is_hidden` = 0 WHERE `tag_map`.`object_type` = 'album' AND `tag`.`album` > ?)", $this->ruleSql([['genre_count_album', 'gt', 5]])['where_sql']);
        $this->assertStringContainsString("`song`.`id` NOT IN (SELECT `mood_map`.`object_id` FROM `mood_map` JOIN `mood` ON `mood_map`.`mood_id` = `mood`.`id` WHERE `mood_map`.`object_type` = 'song' AND `mood`.`name` = ?)", $this->ruleSql([['mood', 'not equal', 'calm']])['where_sql']);
        $this->assertStringContainsString("`song`.`id` NOT IN (SELECT `tag_map`.`object_id` FROM `tag_map` JOIN `tag` ON `tag_map`.`tag_id` = `tag`.`id` AND `tag`.`is_hidden` = 0 WHERE `tag_map`.`object_type` = 'song')", $this->ruleSql([['no_genre', 'true', '']])['where_sql']);
    }

    /**
     * "is not" excludes every object that has the genre (#4602)
     */
    public function testGenreIsNotExcludesTheObjectsThatHaveIt(): void
    {
        $this->assertStringContainsString('`album`.`id` NOT IN', $this->ruleSql([['album_genre', 'not equal', 'Rock']])['where_sql']);
        $this->assertStringContainsString(') IS NOT TRUE', $this->ruleSql([['artist_genre', 'not equal', 'Rock']])['where_sql']);
    }

    /**
     * an album is dated by its own stream rows, matched through the song's album column
     */
    public function testLastPlayAlbumComparesTheAlbumsOwnPlayDate(): void
    {
        $result = $this->ruleSql([['last_play_album', 'gt', 7]]);

        $this->assertStringContainsString("WHERE `object_count`.`object_type` = 'album' AND `object_count`.`count_type` = 'stream'", $result['table_sql']);
        $this->assertStringContainsString('ON `song`.`album` = `last_play_album_2`.`object_id`', $result['table_sql']);
        $this->assertStringContainsString('`last_play_album_2`.`date` > (UNIX_TIMESTAMP() - (7 * 86400))', $result['where_sql']);
    }

    /**
     * album and artist rows never record a skip, so a skip is rolled up from the songs the artist holds
     */
    public function testLastSkipArtistRollsSongSkipsUpToTheArtist(): void
    {
        $result = $this->ruleSql([['last_skip_artist', 'lt', 30]]);

        $this->assertStringContainsString("WHERE `object_count`.`object_type` = 'song' AND `object_count`.`count_type` = 'skip'", $result['table_sql']);
        $this->assertStringContainsString('GROUP BY `parent_song`.`artist`', $result['table_sql']);
        $this->assertStringContainsString('ON `song`.`artist` = `last_skip_artist_2`.`object_id`', $result['table_sql']);
        $this->assertStringContainsString('`last_skip_artist_2`.`date` < (UNIX_TIMESTAMP() - (30 * 86400))', $result['where_sql']);
    }

    /**
     * a song that was never skipped has no row in the LEFT JOIN subquery, so "not skipped after"
     * must also match a NULL date or a smartlist built to exclude recent skips would drop every
     * song that was never skipped at all
     */
    public function testLastSkipNotAfterAlsoMatchesASongNeverSkipped(): void
    {
        $result = $this->ruleSql([['last_skip', 'notgt', 7]]);

        $this->assertStringContainsString(
            '(`last_skip_song_2`.`date` IS NULL OR `last_skip_song_2`.`date` <= (UNIX_TIMESTAMP() - (7 * 86400)))',
            $result['where_sql']
        );
    }

    /** Text metadata never matched: the bound value was wrapped in quotes the stored data doesn't have (#4258) */
    public function testMetadataContainsBindsTheBareValue(): void
    {
        $result = $this->ruleSql([['metadata', 'contain', 'Bach', 5]]);

        $this->assertSame(['%Bach%'], $result['parameters']);
    }

    /**
     * `$metadata` is shared across every group call in one `getSql()`, so two `metadata` rules on
     * the same field split across two groups still combine into a single `EXISTS` clause
     */
    public function testMetadataRuleCombinesAcrossGroupsIntoOneExistsClause(): void
    {
        $result = $this->ruleSql([
            [
                'group_operator' => 'or',
                'rules' => [['metadata', 'equal', 'Pop', 5]],
            ],
            [
                'group_operator' => 'or',
                'rules' => [['metadata', 'equal', 'Rock', 5]],
            ],
        ]);

        $this->assertSame(1, substr_count($result['where_sql'], 'EXISTS ('));
        $this->assertStringContainsString(
            "`metadata`.`field` = 5 AND (`metadata`.`data` = ? AND `metadata`.`data` = ?)",
            $result['where_sql']
        );
        $this->assertSame(['Pop', 'Rock'], $result['parameters']);
    }

    /** a metadata rule lands at the end of the WHERE, so its value must follow the values of the rules after it (#3437) */
    public function testMetadataValueFollowsTheValuesOfLaterRules(): void
    {
        $result = $this->ruleSql([['metadata', 'contain', 'Bach', 5], ['title', 'contain', 'Air']]);

        $this->assertLessThan(strpos($result['where_sql'], '`metadata`.`data`'), strpos($result['where_sql'], '`song`.`title`'));
        $this->assertSame(['%Air%', '%Bach%'], $result['parameters']);
    }

    /**
     * a rating that an unrated song cannot satisfy reads `rating` first; one it can satisfy keeps the join so the unrated still match
     */
    public function testMyRatingReadsRatingFirstOnlyWhenUnratedCannotMatch(): void
    {
        $atLeast = $this->ruleSql([['myrating', 'gte', '4']]);
        $atMost  = $this->ruleSql([['myrating', 'lte', '4']]);

        $this->assertStringContainsString("(`song`.`id` IN (SELECT `object_id` FROM `rating` WHERE `user` = 2 AND `object_type` = 'song' AND `rating` >= ?)) IS TRUE", $atLeast['where_sql']);
        $this->assertStringNotContainsString('LEFT JOIN', $atLeast['table_sql']);
        $this->assertStringContainsString('IFNULL(`rating_song_2`.`rating`, 0) <= ?', $atMost['where_sql']);
        $this->assertStringContainsString('LEFT JOIN', $atMost['table_sql']);
    }

    /**
     * "album is not" negates the name and the prefixed name together, so a prefixed album does not slip through the second half
     */
    public function testNegativeAlbumOperatorNegatesTheNameAndThePrefixedNameTogether(): void
    {
        $where = $this->ruleSql([['album', 'not equal', 'The Quiet']])['where_sql'];

        $this->assertStringContainsString("NOT (`album`.`name` = ? OR LTRIM(CONCAT(COALESCE(`album`.`prefix`, ''), ' ', `album`.`name`)) = ?)", $where);
    }

    /**
     * a song with several artists or playlists is excluded when any of them matches, so the rule tests the song's ids as a set
     */
    public function testNegativeOperatorsOnArtistAndPlaylistNameNegateTheSet(): void
    {
        $artist   = $this->ruleSql([['song_artist', 'notcontain', 'rock']]);
        $playlist = $this->ruleSql([['playlist_name', 'not equal', 'Favorites']]);

        $this->assertStringContainsString('(`song`.`id` IN (SELECT `artist_map`.`object_id` FROM `artist_map` JOIN `artist`', $artist['where_sql']);
        $this->assertStringContainsString(') IS NOT TRUE', $artist['where_sql']);
        $this->assertStringNotContainsString('NOT LIKE', $artist['where_sql']);
        $this->assertStringContainsString('`playlist`.`name` = ?', $playlist['where_sql']);
        $this->assertStringContainsString(') IS NOT TRUE', $playlist['where_sql']);
        $this->assertStringNotContainsString('`artist_map`', $artist['table_sql']);
    }

    /**
     * `?` placeholder order must match parameter order across two groups, not rule-definition order
     */
    public function testParameterOrderMatchesAcrossGroups(): void
    {
        $result = $this->ruleSql([
            [
                'group_operator' => 'or',
                'rules' => [
                    ['title', 'contain', 'Rock'],
                    ['title', 'contain', 'Pop'],
                ],
            ],
            ['time', 'gt', 3],
        ]);

        $this->assertSame(['%Rock%', '%Pop%', 180], $result['parameters']);
    }

    public function testTitleMatchesThePlainColumn(): void
    {
        $result = $this->ruleSql([['title', 'start', 'Rock'], ['title', 'contain', 'Pop']]);

        $this->assertStringContainsString('`song`.`title` LIKE ? AND `song`.`title` LIKE ?', $result['where_sql']);
        $this->assertSame(['Rock%', '%Pop%'], $result['parameters']);
    }

    /**
     * an OR'd group combined with an ungrouped rule parenthesizes only the group
     */
    public function testTwoGroupsCombineWithParensAndOuterOperator(): void
    {
        $result = $this->ruleSql([
            [
                'group_operator' => 'or',
                'rules' => [
                    ['title', 'contain', 'Rock'],
                    ['title', 'contain', 'Pop'],
                ],
            ],
            ['time', 'gt', 3],
        ]);

        $this->assertSame(
            '((`song`.`title` LIKE ? OR `song`.`title` LIKE ?) AND `song`.`time` > ?) AND `song`.`enabled` = 1',
            $result['where_sql']
        );
    }

    /**
     * two independent groups plus an ungrouped rule each parenthesize and operate separately, and
     * parameter order still follows definition order across all three fragments
     */
    public function testTwoIndependentGroupsCoexistWithAnUngroupedRule(): void
    {
        $result = $this->ruleSql([
            [
                'group_operator' => 'or',
                'rules' => [
                    ['title', 'contain', 'Rock'],
                    ['title', 'contain', 'Pop'],
                ],
            ],
            ['time', 'gt', 3],
            [
                'group_operator' => 'and',
                'rules' => [
                    ['title', 'contain', 'Foo'],
                    ['title', 'contain', 'Bar'],
                ],
            ],
        ]);

        $this->assertSame(
            '((`song`.`title` LIKE ? OR `song`.`title` LIKE ?) AND `song`.`time` > ? AND (`song`.`title` LIKE ? AND `song`.`title` LIKE ?)) AND `song`.`enabled` = 1',
            $result['where_sql']
        );
        $this->assertSame(['%Rock%', '%Pop%', 180, '%Foo%', '%Bar%'], $result['parameters']);
    }

    /**
     * an ungrouped rule list must produce today's exact flat implode, with no parens added anywhere
     */
    public function testUngroupedRulesProduceAFlatImplode(): void
    {
        $result = $this->ruleSql([
            ['title', 'contain', 'Rock'],
            ['time', 'gt', 3],
        ]);

        // the outer parens come from `WithdrawnFilter::apply()`, not from grouping -- no inner paren is added
        $this->assertSame('(`song`.`title` LIKE ? AND `song`.`time` > ?) AND `song`.`enabled` = 1', $result['where_sql']);
        $this->assertSame(['%Rock%', 180], $result['parameters']);
    }

    /**
     * @return array{table_sql: string, where_sql: string, join: array<string, bool>, parameters: array<int, mixed>}
     */
    private function albumRatingSql(bool $albumGroup): array
    {
        return $this->ruleSql([['albumrating', 'lte', 4]], $albumGroup);
    }

    /**
     * @param list<array<int, mixed>|array{group_operator: string, rules: list<array<int, mixed>>}> $rules
     * @return array{table_sql: string, where_sql: string, join: array<string, bool>, parameters: array<int, mixed>}
     */
    private function ruleSql(array $rules, bool $albumGroup = true): array
    {
        AmpConfig::set('album_group', $albumGroup, true);
        AmpConfig::set('catalog_disable', false, true);
        AmpConfig::set('catalog_filter', false, true);

        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(2);

        // the smartlist asks whether the caller may see withdrawn tracks, so a checker has to be reachable
        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldReceive('check')->andReturnFalse();

        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privilegeChecker);
        $dic->shouldReceive('get')->with(LoggerInterface::class)->andReturn($this->mock(LoggerInterface::class)->shouldIgnoreMissing());

        $GLOBALS['dic'] = $dic;

        $search              = new Search(0, 'song', $user);
        $search->search_user = $user;
        // set_rules() reaches an access check, so the rules are given in the shape it would have produced
        $search->rules = $rules;

        $result = $search->to_sql();

        return [
            'table_sql' => $result['table_sql'],
            'where_sql' => $result['where_sql'],
            'join' => $result['join'],
            'parameters' => $result['parameters'],
        ];
    }
}
