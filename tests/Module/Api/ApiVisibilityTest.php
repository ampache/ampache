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

namespace Ampache\Module\Api;

use Ampache\MockeryTestCase;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;

class ApiVisibilityTest extends MockeryTestCase
{
    private mixed $previousDic = null;

    /**
     * @return array<string, array{0: bool, 1: bool, 2: bool}>
     */
    public static function songProvider(): array
    {
        return [
            'enabled song, listener' => [true, false, true],
            'disabled song, listener' => [false, false, false],
            'disabled song, manager' => [false, true, true],
        ];
    }

    #[DataProvider('songProvider')]
    public function testIsSongVisible(bool $enabled, bool $manager, bool $expected): void
    {
        $checker = $this->mock(PrivilegeCheckerInterface::class);
        $checker->shouldReceive('check')->andReturn($manager);
        $container = $this->mock(ContainerInterface::class);
        $container->shouldReceive('get')->andReturn($checker);
        $GLOBALS['dic'] = $container;

        $song          = $this->mock(Song::class);
        $song->enabled = $enabled;
        $song->shouldReceive('isNew')->andReturnFalse();
        $song->shouldReceive('getCatalogId')->andReturn(1);
        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(5);

        self::assertSame($expected, ApiVisibility::isSongVisible($song, $user));
    }

    public function testAMissingSongPassesSoTheMethodAnswersAsItDoesForAnyMissingId(): void
    {
        $song = $this->mock(Song::class);
        $song->shouldReceive('isNew')->andReturnTrue();

        self::assertTrue(ApiVisibility::isSongVisible($song, $this->mock(User::class)));
    }

    protected function setUp(): void
    {
        $this->previousDic = $GLOBALS['dic'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;

        parent::tearDown();
    }
}
