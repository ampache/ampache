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

namespace Ampache\Gui\Edit;

use Ampache\Gui\Edit\Renderer\AlbumEditFormRenderer;
use Ampache\Gui\Edit\Renderer\ArtistEditFormRenderer;
use Ampache\Gui\Edit\Renderer\SongEditFormRenderer;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Which controls of the song, album and artist dialogs each role is offered.
 *
 * The save refuses what a role may not post either way; these keep the form from offering it.
 */
class EditFormRendererRoleTest extends TestCase
{
    private mixed $previousDic;
    private mixed $previousUser;

    /**
     * @return iterable<string, array{?AccessLevelEnum, ?int, bool, bool, bool}>
     */
    public static function provideRoles(): iterable
    {
        // role, the owner the artist and album lists are narrowed to, song mbid, song owner menu, album and artist manage
        yield 'nobody' => [null, null, false, false, false];
        yield 'user' => [AccessLevelEnum::USER, 42, false, false, false];
        yield 'content manager' => [AccessLevelEnum::CONTENT_MANAGER, null, true, false, true];
        yield 'manager' => [AccessLevelEnum::MANAGER, null, true, true, true];
        yield 'admin' => [AccessLevelEnum::ADMIN, null, true, true, true];
    }

    #[DataProvider('provideRoles')]
    public function testEachRoleIsOfferedOnlyItsOwnControls(
        ?AccessLevelEnum $role,
        ?int $parentOwnerId,
        bool $songMbid,
        bool $songOwnerMenu,
        bool $manage,
    ): void {
        $this->signIn($role);

        $song = new SongEditFormRenderer();

        self::assertSame(
            [
                'song lists narrowed to' => $parentOwnerId,
                'song mbid' => $songMbid,
                'song owner menu' => $songOwnerMenu,
                'album artist, catalog and mbids' => $manage,
                'artist owner menu and mbid' => $manage,
            ],
            [
                'song lists narrowed to' => $song->getParentOwnerId(),
                'song mbid' => $song->mayEditMbid(),
                'song owner menu' => $song->mayEdit(),
                'album artist, catalog and mbids' => new AlbumEditFormRenderer()->mayManage(),
                'artist owner menu and mbid' => new ArtistEditFormRenderer()->mayManage(),
            ]
        );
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
