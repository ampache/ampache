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

namespace Ampache\Module\Wanted;

use Ampache\MockeryTestCase;
use Ampache\Repository\MusicBrainzCacheRepositoryInterface;
use Exception;
use Mockery\MockInterface;
use MusicBrainz\MusicBrainz;

class MusicBrainzLookupTest extends MockeryTestCase
{
    private const string KEY = 'artist:some-mbid:release-groups';

    private MusicBrainz&MockInterface $brainz;
    private MusicBrainzCacheRepositoryInterface&MockInterface $cache;
    private MusicBrainzLookup $subject;

    public function testAFailureWithNothingStoredIsPassedOn(): void
    {
        $this->cache->expects('find')->andReturn(null);
        $this->brainz->expects('lookup')->andThrow(new Exception('503'));
        $this->cache->expects('touch')->with(self::KEY);

        $this->expectException(Exception::class);

        $this->subject->lookup('artist', 'some-mbid', ['release-groups']);
    }

    public function testAFreshStoredAnswerIsUsedWithoutAskingMusicBrainz(): void
    {
        $this->cache->expects('find')->with(self::KEY)->andReturn(['data' => '{"name":"Some Artist"}', 'fetched' => time() - 60, 'attempted' => time() - 60]);
        $this->brainz->shouldNotReceive('lookup');

        $result = $this->subject->lookup('artist', 'some-mbid', ['release-groups']);

        static::assertIsObject($result);
        static::assertSame('Some Artist', $result->name);
    }

    public function testAnAnswerIsStoredWhenMusicBrainzGivesOne(): void
    {
        $this->cache->expects('find')->andReturn(null);
        $this->brainz->expects('lookup')->with('artist', 'some-mbid', ['release-groups'])->andReturn((object) ['name' => 'Some Artist']);
        $this->cache->expects('store')->with(self::KEY, '{"name":"Some Artist"}');

        $result = $this->subject->lookup('artist', 'some-mbid', ['release-groups']);

        static::assertIsObject($result);
        static::assertSame('Some Artist', $result->name);
    }

    public function testAnErrorAnswerIsNotStored(): void
    {
        $this->cache->expects('find')->andReturn(null);
        $this->brainz->expects('lookup')->andReturn((object) ['error' => 'Not Found']);
        $this->cache->expects('touch')->with(self::KEY);
        $this->cache->shouldNotReceive('store');

        $result = $this->subject->lookup('artist', 'some-mbid', ['release-groups']);

        static::assertIsObject($result);
        static::assertSame('Not Found', $result->error);
    }

    public function testAStaleAnswerIsUsedWhenMusicBrainzFails(): void
    {
        $this->cache->expects('find')->andReturn(['data' => '{"name":"Old"}', 'fetched' => time() - 30 * 86400, 'attempted' => time() - 30 * 86400]);
        $this->brainz->expects('lookup')->andThrow(new Exception('503'));
        $this->cache->expects('touch')->with(self::KEY);

        $result = $this->subject->lookup('artist', 'some-mbid', ['release-groups']);

        static::assertIsObject($result);
        static::assertSame('Old', $result->name);
    }

    public function testMusicBrainzIsLeftAloneRightAfterAFailure(): void
    {
        $this->cache->expects('find')->andReturn(['data' => null, 'fetched' => 0, 'attempted' => time() - 60]);
        $this->brainz->shouldNotReceive('lookup');

        $this->expectException(Exception::class);

        $this->subject->lookup('artist', 'some-mbid', ['release-groups']);
    }

    protected function setUp(): void
    {
        $this->cache   = $this->mock(MusicBrainzCacheRepositoryInterface::class);
        $this->brainz  = $this->mock(MusicBrainz::class);
        $this->subject = new MusicBrainzLookup($this->brainz, $this->cache);
    }
}
