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

namespace Ampache\Module\Wanted;

use Ampache\Config\AmpConfig;
use Ampache\Module\System\LegacyLogger;
use Ampache\Repository\WantedDownloadRepositoryInterface;
use Ampache\Repository\WantedRepositoryInterface;
use Exception;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

#[RunTestsInSeparateProcesses]
class MissingArtistFromMusicBrainzRetrieverTest extends TestCase
{
    private CacheInterface&MockObject $cache;
    private WantedDownloadRepositoryInterface&MockObject $downloads;
    private LoggerInterface&MockObject $logger;
    private string $mbid = '12345-foobar';
    private MusicBrainzLookupInterface&MockObject $musicBrainz;
    private MissingArtistFromMusicBrainzRetriever $subject;
    private WantedRepositoryInterface&MockObject $wanted;

    public function testRetrieveCatchesServiceErrorAndReturnsDefaultResult(): void
    {
        $errorMessage = 'some baz error';

        $this->cache->expects(static::once())
            ->method('get')
            ->with(sprintf('wanted:artist:%s', $this->mbid))
            ->willReturn(null);

        $this->musicBrainz->expects(static::once())
            ->method('lookup')
            ->with('artist', $this->mbid)
            ->willThrowException(new Exception($errorMessage));

        $this->logger->expects(static::once())
            ->method('debug')
            ->with(
                sprintf(
                    'Error retrieving MusicBrainz info for artist `%s`: %s',
                    $this->mbid,
                    $errorMessage
                ),
                [LegacyLogger::CONTEXT_TYPE => $this->subject::class]
            );

        self::assertSame(
            [
                'mbid' => $this->mbid,
                'name' => 'Unknown Artist',
                'link' => '',
            ],
            $this->subject->retrieve($this->mbid)
        );
    }

    public function testRetrieveNamesTheArtistFromAStoredDownloadIfLookupFails(): void
    {
        $this->cache->method('get')->willReturn(null);
        $this->cache->expects(static::never())->method('set');
        $this->musicBrainz->method('lookup')->willReturn((object) ['error' => 'busy']);
        $this->downloads->expects(static::once())
            ->method('findArtistName')
            ->with($this->mbid)
            ->willReturn('Stored Name');

        self::assertSame('Stored Name', $this->subject->retrieve($this->mbid)['name'] ?? null);
    }

    public function testRetrieveReturnsCachedItem(): void
    {
        $item = ['some-item'];

        $this->cache->expects(static::once())
            ->method('get')
            ->with(sprintf('wanted:artist:%s', $this->mbid))
            ->willReturn($item);

        self::assertSame(
            $item,
            $this->subject->retrieve($this->mbid)
        );
    }

    public function testRetrieveReturnsDefaultResultWithoutCachingIfMbidIsNotKnown(): void
    {
        $defaultItem = [
            'mbid' => $this->mbid,
            'name' => 'Unknown Artist',
            'link' => '',
        ];

        $this->cache->expects(static::once())
            ->method('get')
            ->with(sprintf('wanted:artist:%s', $this->mbid))
            ->willReturn(null);
        $this->cache->expects(static::never())->method('set');

        $this->musicBrainz->expects(static::once())
            ->method('lookup')
            ->with('artist', $this->mbid)
            ->willReturn((object) ['error' => 'some-error']);

        self::assertSame(
            $defaultItem,
            $this->subject->retrieve($this->mbid)
        );
    }

    public function testRetrieveReturnsNullIfMbidIsInvalid(): void
    {
        self::assertNull(
            $this->subject->retrieve(' ')
        );
    }

    public function testRetrieveReturnsResult(): void
    {
        $artistName  = 'some-name';
        $defaultItem = [
            'mbid' => $this->mbid,
            'name' => $artistName,
            'link' => sprintf(
                '<a href="%s/artists.php?action=show_missing&mbid=%s" title="%s">%s</a>',
                AmpConfig::get_web_path(),
                $this->mbid,
                $artistName,
                $artistName
            ),
        ];

        $this->cache->expects(static::once())
            ->method('get')
            ->with(sprintf('wanted:artist:%s', $this->mbid))
            ->willReturn(null);
        $this->cache->expects(static::once())
            ->method('set')
            ->with(sprintf('wanted:artist:%s', $this->mbid), $defaultItem);

        $this->musicBrainz->expects(static::once())
            ->method('lookup')
            ->with('artist', $this->mbid)
            ->willReturn((object) ['name' => $artistName]);

        self::assertSame(
            $defaultItem,
            $this->subject->retrieve($this->mbid)
        );
    }

    public function testRetrieveStoresTheNameItLooksUp(): void
    {
        $this->cache->method('get')->willReturn(null);
        $this->musicBrainz->method('lookup')->willReturn((object) ['name' => 'Fresh Name']);
        $this->wanted->expects(static::once())->method('setArtistName')->with($this->mbid, 'Fresh Name');

        $this->subject->retrieve($this->mbid);
    }

    public function testRetrieveUsesTheStoredNameWithoutALookup(): void
    {
        $this->cache->method('get')->willReturn(null);
        $this->wanted->method('findArtistName')->with($this->mbid)->willReturn('Kept Name');
        $this->musicBrainz->expects(static::never())->method('lookup');

        self::assertSame('Kept Name', $this->subject->retrieve($this->mbid)['name'] ?? null);
    }

    protected function setup(): void
    {
        $this->musicBrainz = $this->createMock(MusicBrainzLookupInterface::class);
        $this->cache       = $this->createMock(CacheInterface::class);
        $this->logger      = $this->createMock(LoggerInterface::class);
        $this->downloads   = $this->createMock(WantedDownloadRepositoryInterface::class);
        $this->wanted      = $this->createMock(WantedRepositoryInterface::class);

        $this->subject = new MissingArtistFromMusicBrainzRetriever(
            $this->musicBrainz,
            $this->cache,
            $this->logger,
            $this->downloads,
            $this->wanted,
        );
    }
}
