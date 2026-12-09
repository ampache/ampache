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
 */

namespace Ampache\Repository\Model;

use Ampache\Config\AmpConfig;
use Ampache\Repository\WantedRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class WantedTest extends TestCase
{
    private ContainerInterface&MockObject $dic;
    private WantedRepositoryInterface&MockObject $wantedRepository;

    public function testBuildCacheSkipsAnEmptyList(): void
    {
        $this->wantedRepository->expects(static::never())
            ->method('getRowsByIds');

        self::assertFalse(Wanted::build_cache([]));
    }

    public function testBuildCacheWarmsTheCacheFromTheRepository(): void
    {
        AmpConfig::set('memory_cache', true, true);

        $this->wantedRepository->expects(static::once())
            ->method('getRowsByIds')
            ->with([666])
            ->willReturn([['id' => 666, 'name' => 'some-album']]);

        self::assertTrue(Wanted::build_cache([666]));
    }

    public function testGetFLinkEscapesTheNameInTheTitleAndTheText(): void
    {
        // name and mbid come from a musicbrainz lookup, and wanted_album_row.phtml prints this output raw
        AmpConfig::set('web_path', 'https://music.example', true);

        $subject = new Wanted();

        $subject->name        = 'a"b';
        $subject->mbid        = 'c"d';
        $subject->artist      = 5;
        $subject->artist_mbid = 'e"f';

        self::assertSame(
            '<a href="https://music.example/albums.php?action=show_missing&mbid=c&quot;d&artist=5&artist_mbid=e&quot;f" title="a&quot;b">a&quot;b</a>',
            $subject->get_f_link()
        );
    }

    public function testGetFStatusNamesWhereTheReleaseStands(): void
    {
        $subject = new Wanted();

        self::assertSame('-', $subject->get_f_status());

        $subject->id       = 5;
        $subject->accepted = 0;
        self::assertSame('Pending', $subject->get_f_status());

        $subject->accepted = Wanted::ACCEPTED;
        self::assertSame('Accepted', $subject->get_f_status());

        $subject->accepted = Wanted::IGNORED;
        self::assertSame('Ignored', $subject->get_f_status());
    }

    public function testGetFUserEscapesTheFullname(): void
    {
        AmpConfig::set('memory_cache', true, true);

        // a user's own public fullname, and wanted_album_row.phtml prints this output raw
        User::add_to_cache('user', 99, [
            'id' => 99,
            'username' => 'attacker',
            'fullname' => '<img src=x onerror=alert(1)>',
            'fullname_public' => 1,
            'email' => '',
            'website' => '',
            'apikey' => '',
            'access' => 25,
            'disabled' => 0,
            'last_seen' => 0,
            'create_date' => 0,
            'validation' => '',
            'state' => '',
            'city' => '',
            'rsstoken' => '',
            'streamtoken' => '',
            'subsonic_secret' => '',
            'catalog_filter_group' => 0,
        ]);

        $subject       = new Wanted();
        $subject->user = 99;

        self::assertSame('&lt;img src=x onerror=alert(1)&gt;', $subject->get_f_user());
    }

    protected function setUp(): void
    {
        $this->wantedRepository  = $this->createMock(WantedRepositoryInterface::class);
        $this->dic               = $this->createMock(ContainerInterface::class);

        $this->dic->method('get')
            ->with(WantedRepositoryInterface::class)
            ->willReturn($this->wantedRepository);

        // the model reaches its repository through the `global $dic` bridge; phpunit.xml sets
        // backupGlobals so the real container is restored after every test
        $GLOBALS['dic'] = $this->dic;
    }

    protected function tearDown(): void
    {
        // AmpConfig is a static store backupGlobals cannot reach, so a web_path set here outlives the test
        AmpConfig::set('web_path', '', true);
    }
}
