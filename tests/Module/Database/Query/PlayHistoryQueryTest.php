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

namespace Ampache\Module\Database\Query;

use Ampache\Config\AmpConfig;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\CatalogRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class PlayHistoryQueryTest extends TestCase
{
    public function testAHugeLeftOutListFallsBackToMatching(): void
    {
        $sql = PlayHistoryQuery::userCondition(range(1, 600), range(1, 30000));

        self::assertStringStartsWith('`object_count`.`user` IN (1, 2, 3', $sql);
    }

    public function testALongUserListIsTurnedIntoTheUsersLeftOut(): void
    {
        $allowed  = range(1, 600);
        $everyone = range(1, 800);

        self::assertSame(
            '`object_count`.`user` > 0 AND `object_count`.`user` NOT IN (' . implode(', ', range(601, 800)) . ') AND ',
            PlayHistoryQuery::userCondition($allowed, $everyone)
        );
    }

    public function testAnAdminSeesThePlaysOfUsersWhoKeepThemPrivate(): void
    {
        $privilegeChecker = $this->createMock(PrivilegeCheckerInterface::class);
        $privilegeChecker->method('check')->willReturn(true);

        $dic = $this->createMock(ContainerInterface::class);
        $dic->method('get')->willReturn($privilegeChecker);
        $GLOBALS['dic'] = $dic;

        self::assertStringNotContainsString('`object_count`.`user`', PlayHistoryQuery::viewerCondition(7));
    }

    public function testAShortUserListIsMatched(): void
    {
        self::assertSame('`object_count`.`user` IN (3, 5) AND ', PlayHistoryQuery::userCondition([3, 5], []));
    }

    public function testEveryoneAllowedNeedsNoUserList(): void
    {
        self::assertSame('`object_count`.`user` > 0 AND ', PlayHistoryQuery::userCondition(range(1, 600), range(1, 600)));
    }

    public function testFiltersAreExactMatches(): void
    {
        $query  = new PlayHistoryQuery();
        $query2 = $this->createMock(Query::class);

        self::assertSame(' `object_count`.`user` = 5 AND ', $query->get_sql_filter($query2, 'user', '5'));
        self::assertSame('', $query->get_sql_filter($query2, 'nothing', 1));
    }

    // the Played tab and its refresh: the reader 7 may not open every catalog the listeners play from
    public function testPlaysFollowTheCatalogsOfTheReader(): void
    {
        $privilegeChecker = $this->createMock(PrivilegeCheckerInterface::class);
        $privilegeChecker->method('check')->willReturn(false);

        $catalogRepository = $this->createMock(CatalogRepositoryInterface::class);
        $catalogRepository->expects(self::once())
            ->method('getIds')
            ->with('', false, 7)
            ->willReturn([]);

        $dic = $this->createMock(ContainerInterface::class);
        $dic->method('get')->willReturnCallback(fn(string $id): object => match ($id) {
            CatalogRepositoryInterface::class => $catalogRepository,
            PrivilegeCheckerInterface::class => $privilegeChecker,
            default => $this->createMock(LoggerInterface::class),
        });
        $GLOBALS['dic'] = $dic;
        AmpConfig::set('catalog_filter', true, true);

        try {
            PlayHistoryQuery::viewerCondition(7);
        } finally {
            AmpConfig::set('catalog_filter', false, true);
        }
    }

    public function testSortsAreWhitelisted(): void
    {
        $query  = new PlayHistoryQuery();
        $query2 = $this->createMock(Query::class);

        self::assertSame('`object_count`.`date` DESC,', $query->get_sql_sort($query2, 'date', 'DESC'));
        self::assertSame('', $query->get_sql_sort($query2, 'date; DROP', 'DESC'));
    }

    public function testThreeThousandSharersOfTenThousandUsersAreStillTurnedAround(): void
    {
        self::assertStringStartsWith('`object_count`.`user` > 0 AND `object_count`.`user` NOT IN (3001, ', PlayHistoryQuery::userCondition(range(1, 3000), range(1, 10000)));
    }

    public function testWithdrawnChecksAreScalarProbesSoTheyAreNeverMaterialized(): void
    {
        $privilegeChecker = $this->createMock(PrivilegeCheckerInterface::class);
        $privilegeChecker->method('check')->willReturn(false);

        $dic = $this->createMock(ContainerInterface::class);
        $dic->method('get')->willReturnCallback(fn(string $id): object => match ($id) {
            PrivilegeCheckerInterface::class => $privilegeChecker,
            default => $this->createMock(LoggerInterface::class),
        });
        $GLOBALS['dic'] = $dic;

        $sql = PlayHistoryQuery::viewerCondition(7);

        self::assertStringNotContainsString('EXISTS', $sql);
        self::assertStringContainsString("`object_count`.`object_type` <> 'song' OR IFNULL((SELECT 1 FROM `song` AS `song_wd` WHERE `song_wd`.`id` = `object_count`.`object_id` AND `song_wd`.`enabled` = 1), 0) = 1)", $sql);
        self::assertStringContainsString('IFNULL((SELECT 1 FROM `album_disk` AS `disk_wd` JOIN `album` AS `album_wd`', $sql);
    }
}
