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
use Mockery;
use Mockery\MockInterface;
use MusicBrainz\Entities\Artist;
use MusicBrainz\Filters\ArtistFilter;
use MusicBrainz\MusicBrainz;
use Override;

class MissingArtistFinderTest extends MockeryTestCase
{
    private MockInterface|MusicBrainz|null $musicBrainz;
    private ?MissingArtistFinder $subject;

    public function testFindReturnsFinds(): void
    {
        $artistName    = 'some-artist-name';
        $musicBrainzId = '0ac6ba2d-3e5d-4e2b-a2b8-6b6fd0c0b5c6';
        $name          = 'Ghost';

        $this->musicBrainz->shouldReceive('setFilterByString')
            ->with('artist', ['artist' => $artistName])
            ->once();

        $this->musicBrainz->shouldReceive('getFilter')
            ->withNoArgs()
            ->once()
            ->andReturn(Mockery::mock(ArtistFilter::class));

        $this->musicBrainz->shouldReceive('search')
            ->with(Mockery::type(ArtistFilter::class))
            ->once()
            ->andReturn([
                new Artist(['id' => $musicBrainzId, 'name' => $name, 'disambiguation' => 'Swedish metal band'], $this->musicBrainz),
                new Artist(['id' => '1ac6ba2d-3e5d-4e2b-a2b8-6b6fd0c0b5c6', 'name' => $name], $this->musicBrainz),
            ]);

        $this->assertSame(
            [
                ['mbid' => $musicBrainzId, 'name' => $name, 'disambiguation' => 'Swedish metal band'],
                ['mbid' => '1ac6ba2d-3e5d-4e2b-a2b8-6b6fd0c0b5c6', 'name' => $name, 'disambiguation' => ''],
            ],
            $this->subject->find($artistName)
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->musicBrainz = $this->mock(MusicBrainz::class);

        $this->subject = new MissingArtistFinder(
            $this->musicBrainz
        );
    }
}
