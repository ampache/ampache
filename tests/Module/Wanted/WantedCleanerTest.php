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
use Ampache\Repository\WantedDownloadRepositoryInterface;
use Ampache\Repository\WantedRepositoryInterface;
use Mockery\MockInterface;

class WantedCleanerTest extends MockeryTestCase
{
    private WantedDownloadRepositoryInterface&MockInterface $downloads;
    private WantedCleaner $subject;
    private WantedRepositoryInterface&MockInterface $wanted;

    public function testCleanKeepsAnAlbumWithADownloadInFlight(): void
    {
        $this->wanted->expects('getRowsByIds')->andReturn([$this->row(1)]);
        $this->downloads->expects('hasActive')->andReturn(true);
        $this->wanted->shouldNotReceive('ignore');

        static::assertSame(0, $this->subject->clean());
    }

    public function testCleanLeavesAnAlbumAlreadySkipped(): void
    {
        $this->wanted->expects('getRowsByIds')->andReturn([$this->row(2)]);
        $this->wanted->shouldNotReceive('ignore');

        static::assertSame(0, $this->subject->clean());
    }

    public function testCleanSkipsAlbumsTheLibraryHoldsUnderOtherPunctuation(): void
    {
        $this->wanted->expects('getRowsByIds')->andReturn([$this->row(1)]);
        $this->downloads->expects('hasActive')->with('mbid-1', 7)->andReturn(false);
        $this->downloads->shouldNotReceive('hasCompleted');
        $this->wanted->expects('isInLibrary')->with('mbid-1', 2, 'Dont Stop')->andReturn(true);
        $this->wanted->expects('ignore')->with('mbid-1');

        static::assertSame(1, $this->subject->clean());
    }

    protected function setUp(): void
    {
        $this->downloads = $this->mock(WantedDownloadRepositoryInterface::class);
        $this->wanted    = $this->mock(WantedRepositoryInterface::class);
        $this->subject   = new WantedCleaner($this->wanted, $this->downloads);

        $this->wanted->allows('findAll')->andReturn([5]);
        $this->wanted->allows('resolveArtists')->andReturn(0);
        $this->wanted->expects('collectGarbage');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $accepted): array
    {
        return ['id' => 5, 'mbid' => 'mbid-1', 'user' => 7, 'artist' => 2, 'name' => 'Dont Stop', 'accepted' => $accepted];
    }
}
