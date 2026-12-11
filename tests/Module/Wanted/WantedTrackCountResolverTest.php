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
use Ampache\Repository\WantedRepositoryInterface;
use Mockery\MockInterface;

class WantedTrackCountResolverTest extends MockeryTestCase
{
    private MusicBrainzLookupInterface&MockInterface $brainz;
    private WantedTrackCountResolver $subject;
    private WantedRepositoryInterface&MockInterface $wanted;

    public function testAFailedLookupStoresNothing(): void
    {
        $this->wanted->expects('getTrackCounts')->andReturn(null);
        $this->brainz->expects('lookup')->andThrow(new \RuntimeException('down'));
        $this->wanted->shouldNotReceive('setTrackCounts');

        static::assertNull($this->subject->forRelease('rg'));
    }

    public function testAStoredCountIsReturnedWithoutAskingMusicBrainz(): void
    {
        $this->wanted->expects('getTrackCounts')->with('rg')->andReturn(['min' => 12, 'max' => 14]);
        $this->brainz->shouldNotReceive('lookup');

        static::assertSame(['min' => 12, 'max' => 14], $this->subject->forRelease('rg'));
    }

    public function testTheCountsOfTheReleasesAreLookedUpOnceAndKept(): void
    {
        $this->wanted->expects('getTrackCounts')->with('rg')->andReturn(null);
        $this->brainz->expects('lookup')->with('release-group', 'rg', ['releases'])->andReturn((object) ['releases' => [(object) ['id' => 'a'], (object) ['id' => 'b']]]);
        $this->brainz->expects('lookup')->with('release', 'a', ['recordings'])->andReturn((object) ['media' => [(object) ['track-count' => 13]]]);
        $this->brainz->expects('lookup')->with('release', 'b', ['recordings'])->andReturn((object) ['media' => [(object) ['track-count' => 10], (object) ['track-count' => 5]]]);
        $this->wanted->expects('setTrackCounts')->with('rg', 13, 15);

        static::assertSame(['min' => 13, 'max' => 15], $this->subject->forRelease('rg'));
    }

    protected function setUp(): void
    {
        $this->wanted  = $this->mock(WantedRepositoryInterface::class);
        $this->brainz  = $this->mock(MusicBrainzLookupInterface::class);
        $this->subject = new WantedTrackCountResolver($this->wanted, $this->brainz);
    }
}
