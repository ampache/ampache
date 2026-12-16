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

namespace Ampache\Module\Slskd;

use Ampache\MockeryTestCase;
use Ampache\Module\Wanted\WantedArtistNameResolverInterface;
use Ampache\Module\Wanted\WantedDownloadNotifierInterface;
use Ampache\Module\Wanted\WantedTrackCountResolverInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\WantedDownloadStateEnum;
use Ampache\Repository\UserRepositoryInterface;
use Ampache\Repository\WantedDownloadRepositoryInterface;
use Ampache\Repository\WantedRepositoryInterface;
use Mockery\MockInterface;
use Psr\Log\LoggerInterface;

/**
 * @phpstan-import-type DownloadRow from WantedDownloadRepositoryInterface
 */
class SlskdDownloaderTest extends MockeryTestCase
{
    private const string MBID = '3b5e2e0e-1111-4222-8333-444455556666';

    private SlskdClientInterface&MockInterface $client;
    private SlskdConfigLoaderInterface&MockInterface $configLoader;
    private WantedDownloadRepositoryInterface&MockInterface $downloads;
    private WantedDownloadNotifierInterface&MockInterface $notifier;
    private WantedArtistNameResolverInterface&MockInterface $resolver;
    private SlskdDownloader $subject;
    private WantedTrackCountResolverInterface&MockInterface $trackCounts;
    private User&MockInterface $user;
    private UserRepositoryInterface&MockInterface $users;
    private WantedRepositoryInterface&MockInterface $wanted;

    public function testProcessClearsTheWantedEntryOnceTheLibraryHoldsTheAlbum(): void
    {
        $this->expectActive($this->downloadingRow());
        $this->allSucceeded();
        $this->wanted->allows('isInLibrary')->andReturn(true);
        $this->wanted->expects('deleteByMusicbrainzId')->with(self::MBID, $this->user);
        $this->downloads->allows('setState');
        $this->notifier->expects('downloaded')->with($this->user, 'slskd', \Mockery::type('array'), ['flac'], true, true);

        $this->subject->process();
    }

    public function testProcessDefersPendingAlbumsOnceTheSearchLimitIsUsed(): void
    {
        $this->downloads->expects('findActive')->andReturn([
            $this->row(['id' => 1, 'name' => 'First']),
            $this->row(['id' => 2, 'name' => 'Second']),
        ]);
        $this->users->allows('findById')->with(7)->andReturn($this->user);
        $this->configLoader->allows('forUser')->andReturn(new SlskdConfig('http://slskd', 'key'));
        $this->client->expects('search')->once()->andReturn([]);
        $this->downloads->allows('setState');
        $this->notifier->allows('notFound');

        $summary = $this->subject->process(null, 1);

        static::assertSame(1, $summary['deferred']);
        static::assertSame(1, $summary['checked']);
    }

    public function testProcessFailsWhenAFileDidNotDownload(): void
    {
        $this->expectActive($this->downloadingRow());
        $this->client->allows('downloads')->andReturn([
            ['id' => 'a', 'filename' => 'x\01.flac', 'state' => 'Completed, Succeeded'],
            ['id' => 'b', 'filename' => 'x\02.flac', 'state' => 'Completed, Errored'],
        ]);
        $this->wanted->shouldNotReceive('deleteByMusicbrainzId');
        $this->downloads->expects('setState')->with(1, WantedDownloadStateEnum::FAILED, \Mockery::type('string'));
        $this->notifier->expects('failed');

        static::assertSame(1, $this->subject->process()['failed']);
    }

    public function testProcessFailsWhenSlskdRefusesAFile(): void
    {
        $this->expectActive($this->row(['state' => WantedDownloadStateEnum::PENDING]));
        $this->client->allows('search')->andReturn([
            $this->response('peer', ['Music\Artist\Album\01.flac', 'Music\Artist\Album\02.flac', 'Music\Artist\Album\03.flac', 'Music\Artist\Album\04.flac']),
        ]);
        $this->client->allows('enqueue')->andReturn([
            ['filename' => 'Music\Artist\Album\01.flac', 'size' => 100, 'id' => 'a'],
        ]);
        $this->downloads->shouldNotReceive('markDownloading');
        $this->downloads->expects('setState')->with(1, WantedDownloadStateEnum::FAILED, \Mockery::type('string'));
        $this->notifier->expects('failed');

        static::assertSame(1, $this->subject->process()['failed']);
    }

    public function testProcessFinishesAnAttemptWhoseAlbumWasAddedByACatalogScan(): void
    {
        $row = $this->row(['state' => WantedDownloadStateEnum::PENDING, 'created' => time() - 100]);
        $this->expectActive($row);
        $this->wanted->expects('isInLibrary')->with(self::MBID, 3, 'Album', $row['created'])->andReturn(true);
        $this->wanted->expects('isInLibrary')->with(self::MBID, 3, 'Album')->andReturn(true);
        $this->wanted->expects('deleteByMusicbrainzId')->with(self::MBID, $this->user);
        $this->downloads->expects('setState')->with(1, WantedDownloadStateEnum::COMPLETED, null, \Mockery::any());
        $this->notifier->expects('downloaded')->with($this->user, 'slskd', \Mockery::type('array'), [], true, true);
        $this->client->shouldNotReceive('search');

        static::assertSame(1, $this->subject->process()['completed']);
    }

    public function testProcessGivesUpOnADownloadOlderThanAWeek(): void
    {
        $this->expectActive([...$this->downloadingRow(), 'updated' => time() - 8 * 86400]);
        $this->client->shouldNotReceive('downloads');
        $this->downloads->expects('setState')->with(1, WantedDownloadStateEnum::FAILED, \Mockery::type('string'));
        $this->notifier->expects('failed');

        static::assertSame(1, $this->subject->process()['failed']);
    }

    public function testProcessNeverGivesUpOnAnAlbumThatWasNotSearchedFor(): void
    {
        $this->trackCounts->expects('forRelease')->with(self::MBID)->andReturnNull();
        $this->expectActive([...$this->row(['state' => WantedDownloadStateEnum::PENDING]), 'created' => time() - 30 * 86400, 'updated' => time() - 30 * 86400]);
        $this->downloads->expects('setState')->with(1, WantedDownloadStateEnum::PENDING, \Mockery::type('string'));
        $this->notifier->shouldNotReceive('failed');

        static::assertSame(0, $this->subject->process()['failed']);
    }

    public function testProcessIgnoresTransfersFromAnEarlierAttempt(): void
    {
        $this->expectActive($this->downloadingRow());
        // every file the peer holds reads as done, but none of them is a transfer this attempt queued
        $this->client->allows('downloads')->andReturn([
            ['id' => 'old-a', 'filename' => 'x\01.flac', 'state' => 'Completed, Succeeded'],
            ['id' => 'old-b', 'filename' => 'x\02.flac', 'state' => 'Completed, Succeeded'],
        ]);
        $this->wanted->shouldNotReceive('deleteByMusicbrainzId');
        $this->downloads->shouldNotReceive('setState');
        $this->notifier->shouldNotReceive('downloaded');

        static::assertSame(0, $this->subject->process()['completed']);
    }

    public function testProcessKeepsTheWantedEntryUntilTheLibraryHoldsTheAlbum(): void
    {
        $this->expectActive($this->downloadingRow());
        $this->allSucceeded();
        $this->wanted->expects('isInLibrary')->twice()->andReturn(false);
        $this->wanted->shouldNotReceive('deleteByMusicbrainzId');
        $this->downloads->expects('setState')->with(1, WantedDownloadStateEnum::COMPLETED, null, 'flac');
        $this->notifier->expects('downloaded')->with($this->user, 'slskd', \Mockery::type('array'), ['flac'], true, false);

        $this->subject->process();
    }

    public function testProcessLeavesADownloadAloneWhileSlskdIsUnreachable(): void
    {
        $this->expectActive($this->downloadingRow());
        $this->client->allows('downloads')->andThrow(new SlskdException('down'));
        $this->downloads->shouldNotReceive('setState');
        $this->notifier->shouldNotReceive('failed');

        static::assertSame(0, $this->subject->process()['failed']);
    }

    public function testProcessQueuesAcceptedReleasesThatWereNeverRequested(): void
    {
        $this->downloads->expects('findUnrequested')->andReturn([
            ['id' => 3, 'user' => 7, 'artist' => 2, 'artist_name' => 'Beta Band', 'mbid' => 'mbid-1', 'name' => 'Album'],
        ]);
        $this->users->allows('findById')->with(7)->andReturn($this->user);
        $this->configLoader->allows('forUser')->andReturn(new SlskdConfig('http://slskd', 'key'));
        $this->downloads->expects('hasActive')->with('mbid-1', 7)->andReturn(false);
        $this->downloads->expects('hasCompleted')->with('mbid-1', 7)->andReturn(false);
        $this->wanted->expects('isInLibrary')->andReturn(false);
        $this->downloads->expects('create')->with(7, 3, 2, 'Beta Band', 'mbid-1', 'Album')->andReturn(1);
        $this->downloads->expects('findActive')->andReturn([]);

        $this->subject->process();
    }

    public function testProcessQueuesTheFolderThatMatches(): void
    {
        $this->expectActive($this->row(['state' => WantedDownloadStateEnum::PENDING]));
        $this->client->allows('search')->andReturn([
            $this->response('peer', ['Music\Artist\Album\01.flac', 'Music\Artist\Album\02.flac', 'Music\Artist\Album\03.flac', 'Music\Artist\Album\04.flac']),
        ]);
        $queued = [
            ['filename' => 'Music\Artist\Album\01.flac', 'size' => 100, 'id' => 'a'],
            ['filename' => 'Music\Artist\Album\02.flac', 'size' => 100, 'id' => 'b'],
            ['filename' => 'Music\Artist\Album\03.flac', 'size' => 100, 'id' => 'c'],
            ['filename' => 'Music\Artist\Album\04.flac', 'size' => 100, 'id' => 'd'],
        ];
        $this->client->expects('enqueue')->with('peer', \Mockery::type('array'))->andReturn($queued);
        $this->downloads->expects('markDownloading')->with(1, 'peer', 'Music\Artist\Album', $queued);
        $this->downloads->expects('setState')->with(1, WantedDownloadStateEnum::DOWNLOADING, \Mockery::type('string'));

        $this->subject->process();
    }

    public function testProcessReportsNotFoundWhenNoFolderNamesTheAlbum(): void
    {
        $this->expectActive($this->row(['state' => WantedDownloadStateEnum::PENDING]));
        $this->client->expects('search')->with('Artist Album')->andReturn([
            $this->response('peer', ['Music\Other Thing\01.flac']),
        ]);
        $this->downloads->expects('setState')->with(1, WantedDownloadStateEnum::NOT_FOUND, \Mockery::type('string'));
        $this->notifier->expects('notFound');

        static::assertSame(1, $this->subject->process()['not_found']);
    }

    public function testProcessRetriesTheSearchWithPlainerWordingBeforeGivingUp(): void
    {
        $this->downloads->expects('findActive')->andReturn([$this->row(['name' => "Don't Stop (Deluxe)", 'artist_name' => 'The Band'])]);
        $this->users->allows('findById')->with(7)->andReturn($this->user);
        $this->configLoader->allows('forUser')->andReturn(new SlskdConfig('http://slskd', 'key'));
        $this->client->expects('search')->times(4)->andReturn([]);
        $this->downloads->expects('setState')->withArgs(
            static fn(int $id, WantedDownloadStateEnum $state, ?string $detail): bool => $state === WantedDownloadStateEnum::NOT_FOUND
                && str_contains((string) $detail, '"the band don t stop deluxe"')
                && str_contains((string) $detail, '0 responses')
        );
        $this->notifier->expects('notFound');

        static::assertSame(1, $this->subject->process()['not_found']);
    }

    public function testProcessSearchesUnderTheResolvedNameWhenTheArtistWasMissing(): void
    {
        $row = $this->row(['state' => WantedDownloadStateEnum::PENDING, 'artist_name' => '']);
        $this->expectActive($row);
        $this->resolver->expects('resolve')->andReturn('Blind Melon');
        $this->downloads->expects('setArtistName')->with(1, 'Blind Melon');
        $this->client->expects('search')->with('Blind Melon Album')->andReturn([]);
        $this->downloads->expects('setState')->with(1, WantedDownloadStateEnum::NOT_FOUND, \Mockery::type('string'));
        $this->notifier->expects('notFound')->withArgs(
            static fn(User $user, string $source, array $download): bool => $download['artist_name'] === 'Blind Melon'
        );

        $this->subject->process();
    }

    public function testProcessSkipsUnrequestedReleasesOfAUserWithNoSlskdConfig(): void
    {
        $this->downloads->expects('findUnrequested')->andReturn([
            ['id' => 3, 'user' => 7, 'artist' => 2, 'artist_name' => 'Beta Band', 'mbid' => 'mbid-1', 'name' => 'Album'],
        ]);
        $this->users->allows('findById')->with(7)->andReturn($this->user);
        $this->configLoader->allows('forUser')->andReturn(null);
        $this->downloads->shouldNotReceive('create');
        $this->downloads->expects('findActive')->andReturn([]);

        $this->subject->process();
    }

    public function testProcessWaitsUntilEveryFileHasSucceeded(): void
    {
        $this->expectActive($this->downloadingRow());
        $this->client->allows('downloads')->andReturn([
            ['id' => 'a', 'filename' => 'x\01.flac', 'state' => 'Completed, Succeeded'],
            ['id' => 'b', 'filename' => 'x\02.flac', 'state' => 'InProgress'],
        ]);
        $this->wanted->shouldNotReceive('deleteByMusicbrainzId');
        $this->downloads->shouldNotReceive('setState');
        $this->notifier->shouldNotReceive('downloaded');

        static::assertSame(0, $this->subject->process()['completed']);
    }

    public function testProcessWaitsWhenTheTrackCountIsNotKnown(): void
    {
        $this->trackCounts->expects('forRelease')->with(self::MBID)->andReturnNull();
        $this->expectActive($this->row(['state' => WantedDownloadStateEnum::PENDING]));
        $this->client->shouldNotReceive('search');
        $this->downloads->expects('setState')->with(1, WantedDownloadStateEnum::PENDING, 'Waiting for MusicBrainz to give the number of tracks');

        static::assertSame(0, $this->subject->process()['not_found']);
    }

    public function testProcessWarnsWhenTheFormatsAreMixed(): void
    {
        $this->expectActive($this->downloadingRow(['x\01.flac', 'x\02.mp3']));
        $this->allSucceeded();
        $this->wanted->allows('deleteByMusicbrainzId');
        $this->downloads->expects('setState')->with(1, WantedDownloadStateEnum::COMPLETED, null, 'mixed');
        $this->notifier->expects('downloaded')->with($this->user, 'slskd', \Mockery::type('array'), ['flac', 'mp3'], false, false);

        $this->subject->process();
    }

    public function testRequestFetchesAgainAfterACompletedDownloadEvenThoughTheLibraryHoldsTheAlbum(): void
    {
        $this->downloads->allows('hasActive')->andReturn(false);
        $this->downloads->allows('hasCompleted')->andReturn(true);
        $this->wanted->shouldNotReceive('isInLibrary');
        $this->wanted->shouldNotReceive('deleteByMusicbrainzId');
        $this->downloads->expects('create')->with(7, 1, 3, 'Artist', self::MBID, 'Album')->andReturn(9);

        static::assertTrue($this->subject->request($this->user, 1, self::MBID, 3, 'Artist', 'Album'));
    }

    public function testRequestIgnoresAReleaseThatIsAlreadyBeingFetched(): void
    {
        $this->downloads->expects('hasActive')->with(self::MBID, 7)->andReturn(true);
        $this->downloads->shouldNotReceive('create');

        static::assertTrue($this->subject->request($this->user, 1, self::MBID, 3, 'Artist', 'Album'));
    }

    public function testRequestRecordsAMissingRelease(): void
    {
        $this->downloads->allows('hasActive')->andReturn(false);
        $this->downloads->allows('hasCompleted')->andReturn(false);
        $this->wanted->allows('isInLibrary')->andReturn(false);
        $this->downloads->expects('create')->with(7, null, null, 'Artist', self::MBID, 'Album')->andReturn(9);

        static::assertTrue($this->subject->request($this->user, null, self::MBID, null, 'Artist', 'Album'));
    }

    public function testRequestSkipsAReleaseTheLibraryAlreadyHolds(): void
    {
        $this->downloads->allows('hasActive')->andReturn(false);
        $this->downloads->allows('hasCompleted')->andReturn(false);
        $this->wanted->expects('isInLibrary')->with(self::MBID, 3, 'Album')->andReturn(true);
        $this->wanted->expects('ignore')->with(self::MBID);
        $this->downloads->shouldNotReceive('create');

        static::assertTrue($this->subject->request($this->user, 1, self::MBID, 3, 'Artist', 'Album'));
    }

    protected function setUp(): void
    {
        $this->downloads    = $this->mock(WantedDownloadRepositoryInterface::class);
        $this->wanted       = $this->mock(WantedRepositoryInterface::class);
        $this->users        = $this->mock(UserRepositoryInterface::class);
        $this->configLoader = $this->mock(SlskdConfigLoaderInterface::class);
        $this->client       = $this->mock(SlskdClientInterface::class);
        $this->notifier     = $this->mock(WantedDownloadNotifierInterface::class);
        $this->user         = $this->mock(User::class);

        $this->user->allows('getId')->andReturn(7);
        $this->downloads->allows('findUnrequested')->andReturn([])->byDefault();
        $this->wanted->allows('isInLibrary')->andReturn(false)->byDefault();

        $logger = $this->mock(LoggerInterface::class);
        $logger->allows('warning');
        $logger->allows('info');

        $resolver = $this->mock(WantedArtistNameResolverInterface::class);
        $resolver->allows('resolve')->andReturn(null)->byDefault();
        $this->resolver = $resolver;

        $this->trackCounts = $trackCounts = $this->mock(WantedTrackCountResolverInterface::class);
        $trackCounts->allows('forRelease')->andReturn(['min' => 4, 'max' => 4])->byDefault();

        $factory = $this->mock(SlskdClientFactoryInterface::class);
        $factory->allows('create')->andReturn($this->client);

        $this->subject = new SlskdDownloader(
            $this->downloads,
            $this->wanted,
            $this->users,
            $this->configLoader,
            $factory,
            new SlskdFolderSelector(),
            $this->notifier,
            $resolver,
            $trackCounts,
            $logger,
        );
    }

    private function allSucceeded(): void
    {
        $this->client->allows('downloads')->andReturn([
            ['id' => 'a', 'filename' => 'x\01.flac', 'state' => 'Completed, Succeeded'],
            ['id' => 'b', 'filename' => 'x\02.flac', 'state' => 'Completed, Succeeded'],
        ]);
    }

    /**
     * @param null|list<string> $names
     * @return DownloadRow
     */
    private function downloadingRow(?array $names = null, ?int $created = null): array
    {
        $names ??= ['x\01.flac', 'x\02.flac'];
        $files   = [];
        foreach ($names as $index => $name) {
            $files[] = ['filename' => $name, 'size' => 100, 'id' => ($index === 0) ? 'a' : 'b'];
        }

        return $this->row([
            'state' => WantedDownloadStateEnum::DOWNLOADING,
            'peer' => 'peer',
            'directory' => 'x',
            'files' => $files,
            'expected' => count($files),
            'created' => $created ?? time(),
        ]);
    }

    /**
     * @param DownloadRow $row
     */
    private function expectActive(array $row): void
    {
        $this->downloads->expects('findActive')->andReturn([$row]);
        $this->users->allows('findById')->with(7)->andReturn($this->user);
        $this->configLoader->allows('forUser')->andReturn(new SlskdConfig('http://slskd', 'key'));
    }

    /**
     * @param list<string> $filenames
     * @return array{username: string, hasFreeUploadSlot: bool, uploadSpeed: int, queueLength: int, files: list<array{filename: string, size: int}>}
     */
    private function response(string $username, array $filenames): array
    {
        return [
            'username' => $username,
            'hasFreeUploadSlot' => true,
            'uploadSpeed' => 1000,
            'queueLength' => 0,
            'files' => array_map(static fn(string $name): array => ['filename' => $name, 'size' => 100], $filenames),
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return DownloadRow
     */
    private function row(array $overrides = []): array
    {
        /** @var DownloadRow $row */
        $row = $overrides + [
            'id' => 1,
            'user' => 7,
            'wanted' => 2,
            'artist' => 3,
            'artist_name' => 'Artist',
            'mbid' => self::MBID,
            'name' => 'Album',
            'state' => WantedDownloadStateEnum::PENDING,
            'peer' => null,
            'directory' => null,
            'files' => [],
            'expected' => 0,
            'format' => null,
            'detail' => null,
            'created' => time(),
            'updated' => time(),
        ];

        return $row;
    }
}
