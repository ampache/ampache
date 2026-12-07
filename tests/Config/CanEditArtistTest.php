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

namespace Ampache\Config;

use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\Artist;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * canEditArtist() puts the edit button on an artist row and page.
 */
class CanEditArtistTest extends TestCase
{
    private mixed $previousDic;

    /**
     * @return iterable<string, array{?int, bool, bool, bool}>
     */
    public static function provideEditors(): iterable
    {
        // owner of the artist, upload_allow_edit, content manager, expected
        yield 'the owner while upload_allow_edit is on' => [42, true, false, true];
        yield 'the owner while upload_allow_edit is off' => [42, false, false, false];
        yield 'another user while upload_allow_edit is on' => [7, true, false, false];
        yield 'an artist nobody owns' => [null, true, false, false];
        yield 'a content manager while upload_allow_edit is off' => [7, false, true, true];
    }

    #[DataProvider('provideEditors')]
    public function testOnlyAContentManagerOrTheOwnerWithUploadAllowEditMayEdit(?int $ownerId, bool $uploadAllowEdit, bool $contentManager, bool $expected): void
    {
        AmpConfig::set('upload_allow_edit', $uploadAllowEdit, true);

        $privilegeChecker = $this->createStub(PrivilegeCheckerInterface::class);
        $privilegeChecker->method('check')->willReturn($contentManager);
        $dic = $this->createStub(ContainerInterface::class);
        $dic->method('get')->willReturn($privilegeChecker);
        $GLOBALS['dic'] = $dic;

        $artist       = $this->createStub(Artist::class);
        $artist->user = $ownerId;

        self::assertSame($expected, canEditArtist($artist, 42));
    }

    protected function setUp(): void
    {
        $this->previousDic = $GLOBALS['dic'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;

        AmpConfig::set('upload_allow_edit', false, true);
    }
}
