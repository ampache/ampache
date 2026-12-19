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

namespace Ampache\Gui\Edit\Renderer;

use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The album artist, catalog and MusicBrainz ids of the album dialog are offered to a content manager only.
 */
class AlbumEditFormRendererTest extends TestCase
{
    private mixed $previousDic;
    private mixed $previousUser;

    /**
     * @return iterable<string, array{?AccessLevelEnum, bool}>
     */
    public static function provideRoles(): iterable
    {
        yield 'nobody' => [null, false];
        yield 'user' => [AccessLevelEnum::USER, false];
        yield 'content manager' => [AccessLevelEnum::CONTENT_MANAGER, true];
    }

    #[DataProvider('provideRoles')]
    public function testOnlyAContentManagerManages(?AccessLevelEnum $role, bool $expected): void
    {
        $this->signIn($role);

        self::assertSame($expected, new AlbumEditFormRenderer()->mayManage());
    }

    protected function setUp(): void
    {
        $this->previousDic  = $GLOBALS['dic'] ?? null;
        $this->previousUser = $GLOBALS['user'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic']  = $this->previousDic;
        $GLOBALS['user'] = $this->previousUser;
    }

    private function signIn(?AccessLevelEnum $role): void
    {
        $privilegeChecker = $this->createStub(PrivilegeCheckerInterface::class);
        $privilegeChecker->method('check')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $role instanceof AccessLevelEnum && $role->value >= $level->value
        );

        $dic = $this->createStub(ContainerInterface::class);
        $dic->method('get')->willReturn($privilegeChecker);

        $GLOBALS['dic'] = $dic;
        unset($GLOBALS['user']);
        if ($role instanceof AccessLevelEnum) {
            $user = $this->createStub(User::class);
            $user->method('getId')->willReturn(42);

            $GLOBALS['user'] = $user;
        }
    }
}
