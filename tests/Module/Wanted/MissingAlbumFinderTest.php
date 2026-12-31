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

use Ampache\Config\ConfigContainerInterface;
use Ampache\MockeryTestCase;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Wanted;
use Ampache\Repository\WantedRepositoryInterface;
use Exception;
use Mockery;
use Mockery\MockInterface;
use Psr\Log\LoggerInterface;

class MissingAlbumFinderTest extends MockeryTestCase
{
    private AlbumRepositoryInterface&MockInterface $albumRepository;
    private ConfigContainerInterface&MockInterface $config;
    private LoggerInterface&MockInterface $logger;
    private MusicBrainzLookupInterface&MockInterface $musicBrainz;
    private MissingAlbumFinder $subject;
    private WantedManagerInterface&MockInterface $wantedManager;
    private WantedRepositoryInterface&MockInterface $wantedRepository;

    public function testAReleaseTheLibraryLacksIsFiledForTheUser(): void
    {
        $user = $this->mock(User::class);
        $user->allows('getId')->andReturn(3);

        $this->config->allows('getArray')->andReturn(['album']);
        $this->config->allows('getWebPath')->andReturn('https://music.example');
        $this->musicBrainz->expects('lookup')->andReturn((object) [
            'name' => 'Some Artist',
            'release-groups' => [
                (object) ['id' => 'wanted-1', 'title' => 'Missing', 'primary-type' => 'Album', 'secondary-types' => [], 'first-release-date' => '2019-05-01'],
                (object) ['id' => 'owned-1', 'title' => 'Owned', 'primary-type' => 'Album', 'secondary-types' => [], 'first-release-date' => '2018'],
                (object) ['id' => 'live-1', 'title' => 'Live', 'primary-type' => 'Album', 'secondary-types' => ['Live'], 'first-release-date' => '2017'],
                (object) ['id' => 'single-1', 'title' => 'Single', 'primary-type' => 'Single', 'secondary-types' => [], 'first-release-date' => '2016'],
            ],
        ]);
        $this->albumRepository->allows('getByMbidGroup')->with('wanted-1')->andReturn([]);
        $this->albumRepository->allows('getByMbidGroup')->with('owned-1')->andReturn([1]);
        $this->wantedRepository->expects('findByMusicBrainzId')->with('wanted-1')->andReturnNull();
        $this->wantedRepository->expects('prototype')->andReturn(new Wanted());
        $this->wantedManager->expects('add')->with($user, 'wanted-1', null, 'artist-mbid', 'Missing', 2019, 'Some Artist', 'Album');

        $result = $this->subject->find(null, 'artist-mbid', false, $user);

        static::assertCount(1, $result);
        static::assertSame('wanted-1', $result[0]->mbid);
        static::assertSame(2019, $result[0]->year);
        static::assertSame(3, $result[0]->user);
        static::assertSame('Album', $result[0]->release_type);
    }

    public function testASearchForAllTypesListsEveryReleaseWithItsType(): void
    {
        $this->config->allows('getArray')->andReturn(['album']);
        $this->config->allows('getWebPath')->andReturn('https://music.example');
        $this->musicBrainz->expects('lookup')->andReturn((object) [
            'name' => 'Some Artist',
            'release-groups' => [
                (object) ['id' => 'album-1', 'title' => 'Studio', 'primary-type' => 'Album', 'secondary-types' => [], 'first-release-date' => '2019'],
                (object) ['id' => 'live-1', 'title' => 'Live', 'primary-type' => 'Album', 'secondary-types' => ['Live'], 'first-release-date' => '2017'],
                (object) ['id' => 'single-1', 'title' => 'Single', 'primary-type' => 'Single', 'secondary-types' => [], 'first-release-date' => '2016'],
                (object) ['id' => 'stored-1', 'title' => 'Stored', 'primary-type' => 'EP', 'secondary-types' => [], 'first-release-date' => '2015'],
            ],
        ]);
        $this->albumRepository->allows('getByMbidGroup')->andReturn([]);
        $this->wantedRepository->allows('prototype')->andReturnUsing(static fn(): Wanted => new Wanted());
        $stored = new Wanted();
        $this->wantedRepository->allows('findByMusicBrainzId')->with('stored-1')->andReturn($stored);
        $this->wantedRepository->allows('findByMusicBrainzId')->with(Mockery::not('stored-1'))->andReturnNull();
        $this->wantedRepository->expects('setReleaseType')->with('stored-1', 'EP');

        $result = $this->subject->find(null, 'artist-mbid', true, null);

        static::assertSame(['Album', 'Album + Live', 'Single', 'EP'], array_map(static fn(Wanted $wanted): ?string => $wanted->release_type, $result));
    }

    public function testTheStoredAlbumsAreReturnedWhenMusicBrainzFails(): void
    {
        $stored = new Wanted();

        $this->config->allows('getArray')->andReturn(['album']);
        $this->musicBrainz->expects('lookup')->andThrow(new Exception('503'));
        $this->logger->expects('warning');
        $this->wantedRepository->expects('findByArtistMusicBrainzId')->with('artist-mbid')->andReturn([$stored]);

        static::assertSame([$stored], $this->subject->find(null, 'artist-mbid', false, null));
    }

    protected function setUp(): void
    {
        $this->musicBrainz      = $this->mock(MusicBrainzLookupInterface::class);
        $this->albumRepository  = $this->mock(AlbumRepositoryInterface::class);
        $this->wantedRepository = $this->mock(WantedRepositoryInterface::class);
        $this->wantedManager    = $this->mock(WantedManagerInterface::class);
        $this->config           = $this->mock(ConfigContainerInterface::class);
        $this->logger           = $this->mock(LoggerInterface::class);

        $this->subject = new MissingAlbumFinder(
            $this->musicBrainz,
            $this->albumRepository,
            $this->wantedRepository,
            $this->wantedManager,
            $this->config,
            $this->logger,
        );
    }
}
