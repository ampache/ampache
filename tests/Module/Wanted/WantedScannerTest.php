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
use Ampache\Module\System\Plugin\PluginRetrieverInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Wanted;
use Ampache\Repository\UserflagRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use Ampache\Repository\WantedRepositoryInterface;
use Mockery\MockInterface;

class WantedScannerTest extends MockeryTestCase
{
    private ArtistRepositoryInterface&MockInterface $artistRepository;
    private MissingAlbumFinderInterface&MockInterface $finder;
    private WantedScanNotifierInterface&MockInterface $notifier;
    private PluginRetrieverInterface&MockInterface $pluginRetriever;
    private WantedScanner $subject;
    private UserflagRepositoryInterface&MockInterface $userflagRepository;
    private UserRepositoryInterface&MockInterface $userRepository;
    private WantedRepositoryInterface&MockInterface $wantedRepository;

    public function testAnAlbumFiledForAnotherUserOrAlreadyKnownIsNotAccepted(): void
    {
        $user   = $this->mock(User::class);
        $artist = $this->artist('Some Artist', 'artist-mbid');

        $user->allows('getId')->andReturn(3);
        $this->pluginRetriever->allows('retrieveByType')->andReturn($this->noPlugins());
        $this->userflagRepository->expects('findLatestIds')->andReturn([7]);
        $this->artistRepository->expects('findById')->andReturn($artist);

        $known        = new Wanted();
        $known->id    = 9;
        $known->mbid  = 'known';
        $known->year  = 2020;
        $other        = new Wanted();
        $other->mbid  = 'other';
        $other->year  = 2020;
        $stored       = new Wanted();
        $stored->user = 4;

        $this->finder->expects('find')->andReturn([$known, $other]);
        $this->wantedRepository->expects('findByMusicBrainzId')->with('other')->andReturn($stored);
        $this->wantedRepository->shouldNotReceive('accept');
        $this->notifier->shouldNotReceive('scanned');

        static::assertSame(['artists' => 1, 'added' => 0], $this->subject->scan($user));
    }

    public function testAnArtistWithoutAMusicBrainzIdIsLeftAlone(): void
    {
        $user = $this->mock(User::class);

        $this->pluginRetriever->allows('retrieveByType')->andReturn($this->noPlugins());
        $this->userflagRepository->expects('findLatestIds')->andReturn([7, 8]);
        $this->artistRepository->expects('findById')->with(7)->andReturn($this->artist('No Id', null));
        $this->artistRepository->expects('findById')->with(8)->andReturn(null);
        $this->finder->shouldNotReceive('find');
        $this->notifier->shouldNotReceive('scanned');

        static::assertSame(['artists' => 0, 'added' => 0], $this->subject->scan($user));
    }

    public function testANewAlbumOfAFavoriteArtistIsAcceptedAndTheUserTold(): void
    {
        $user   = $this->mock(User::class);
        $artist = $this->artist('Some Artist', 'artist-mbid');

        $user->allows('getId')->andReturn(3);
        $this->pluginRetriever->allows('retrieveByType')->andReturn($this->noPlugins());
        $this->userflagRepository->expects('findLatestIds')->with('artist', $user, 0, 0, 0, 0, true, 0)->andReturn([7]);
        $this->artistRepository->expects('findById')->with(7)->andReturn($artist);

        $album        = new Wanted();
        $album->mbid  = 'album-mbid';
        $album->name  = 'Some Album';
        $album->year  = 2020;
        $stored       = new Wanted();
        $stored->user = 3;

        $this->finder->expects('find')->with($artist, '', false, $user)->andReturn([$album]);
        $this->wantedRepository->expects('findByMusicBrainzId')->with('album-mbid')->andReturn($stored);
        $this->wantedRepository->expects('accept')->with('album-mbid');
        $this->notifier->expects('scanned')->with($user, ['Some Artist - Some Album']);

        $names  = [];
        $result = $this->subject->scan($user, static function (string $name) use (&$names): void {
            $names[] = $name;
        });

        static::assertSame(['artists' => 1, 'added' => 1], $result);
        static::assertSame(['Some Artist'], $names);
        static::assertSame(Wanted::ACCEPTED, $stored->accepted);
    }

    protected function setUp(): void
    {
        $this->userRepository     = $this->mock(UserRepositoryInterface::class);
        $this->userflagRepository = $this->mock(UserflagRepositoryInterface::class);
        $this->artistRepository   = $this->mock(ArtistRepositoryInterface::class);
        $this->finder             = $this->mock(MissingAlbumFinderInterface::class);
        $this->wantedRepository   = $this->mock(WantedRepositoryInterface::class);
        $this->pluginRetriever    = $this->mock(PluginRetrieverInterface::class);
        $this->notifier           = $this->mock(WantedScanNotifierInterface::class);

        $this->subject = new WantedScanner(
            $this->userRepository,
            $this->userflagRepository,
            $this->artistRepository,
            $this->finder,
            $this->wantedRepository,
            $this->pluginRetriever,
            $this->notifier,
        );
    }

    private function artist(string $name, ?string $mbid): Artist&MockInterface
    {
        $artist       = $this->mock(Artist::class);
        $artist->mbid = $mbid;
        $artist->allows('get_fullname')->andReturn($name);

        return $artist;
    }

    private function noPlugins(): \Generator
    {
        yield from [];
    }
}
