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

namespace Ampache\Module\Util;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Repository\UserRepositoryInterface;
use getID3;
use getid3_lib;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Covers the formats tags can be written back into.
 *
 * Embedding a cover reads a file, builds its new tag block and hands it to the writer. The writer only knows four
 * extensions and silently ignores the rest, so a caller that does not ask first spends a full read on a file it
 * cannot tag — and, on a container that keeps its tags anywhere but id3v2, hands the writer nothing at all.
 */
class VaInfoTagWritingTest extends TestCase
{
    /**
     * @return list<array{0: string}>
     */
    public static function unwritableFiles(): array
    {
        return [
            ['/music/track.m4a'],
            ['/music/track.mp4'],
            ['/music/track.wma'],
            ['/music/track.ape'],
            ['/music/track.opus'],
            ['/music/track'],
        ];
    }

    /**
     * @return list<array{0: string}>
     */
    public static function writableFiles(): array
    {
        return [
            ['/music/track.mp3'],
            ['/music/track.flac'],
            ['/music/track.oga'],
            ['/music/track.ogg'],
        ];
    }

    public function testAFileKeepingItsTagsInAnotherBlockOffersNoneToTheWriter(): void
    {
        $this->assertSame(
            [],
            VaInfo::existingTags(['fileformat' => 'mp4', 'tags' => ['quicktime' => ['title' => ['Hello']]]]),
            'a quicktime block cannot be written back as id3v2'
        );
    }

    public function testAFileWithNoTagAtAllOffersNoneToTheWriter(): void
    {
        $this->assertSame([], VaInfo::existingTags(['fileformat' => 'mp3']));
        $this->assertSame([], VaInfo::existingTags(['fileformat' => 'mp3', 'tags' => []]));
        $this->assertSame([], VaInfo::existingTags([]), 'an unreadable file reports no format either');
    }

    #[DataProvider('unwritableFiles')]
    public function testAFormatTheWriterIgnoresIsRefused(string $filename): void
    {
        $this->assertFalse(VaInfo::canWriteTags($filename));
    }

    #[DataProvider('writableFiles')]
    public function testAFormatTheWriterKnowsIsAccepted(string $filename): void
    {
        $this->assertTrue(VaInfo::canWriteTags($filename));
    }

    public function testMergeId3v2TotalsCombinesTrackAndDiskIntoNOfTotal(): void
    {
        $ndata = [
            'track_number' => ['1'],
            'part_of_a_set' => ['2'],
        ];
        $id3v2Data = [
            'totaltracks' => ['15'],
            'part_of_a_set' => ['2/3'],
        ];

        VaInfo::mergeId3v2Totals($ndata, $id3v2Data, 1, 2);

        $this->assertSame(['1/15'], $ndata['track_number']);
        $this->assertSame(['2/3'], $ndata['part_of_a_set']);
        $this->assertArrayNotHasKey('totaltracks', $ndata);
    }

    public function testMergeId3v2TotalsDoesNotIntroduceFramesThatWerentAlreadyPresent(): void
    {
        $ndata     = [];
        $id3v2Data = [
            'totaltracks' => ['15'],
            'part_of_a_set' => ['2/3'],
        ];

        VaInfo::mergeId3v2Totals($ndata, $id3v2Data, 1, 2);

        $this->assertArrayNotHasKey('track_number', $ndata);
        $this->assertArrayNotHasKey('part_of_a_set', $ndata);
    }

    public function testMergeId3v2TotalsFallsBackToBareNumberWhenNoTotalExists(): void
    {
        $ndata = [
            'track_number' => ['1'],
            'part_of_a_set' => ['2'],
        ];
        $id3v2Data = [];

        VaInfo::mergeId3v2Totals($ndata, $id3v2Data, 1, 2);

        $this->assertSame(['1'], $ndata['track_number']);
        $this->assertSame(['2'], $ndata['part_of_a_set']);
    }

    public function testTagsAreWrittenIntoAnOggFile(): void
    {
        foreach (['ffmpeg', 'metaflac', 'vorbiscomment'] as $tool) {
            exec('command -v ' . $tool, $output, $status);
            if ($status !== 0) {
                $this->markTestSkipped($tool . ' is not installed');
            }
        }

        $file = sys_get_temp_dir() . '/ampache-ogg-' . bin2hex(random_bytes(6)) . '.ogg';
        exec('ffmpeg -loglevel error -f lavfi -i sine=d=1 -metadata title=Old -c:a libvorbis ' . escapeshellarg($file));
        if (!is_file($file)) {
            $this->markTestSkipped('ffmpeg could not encode vorbis');
        }

        $previousDic = $GLOBALS['dic'] ?? null;
        $config      = $this->createStub(ConfigContainerInterface::class);
        $dic         = $this->createStub(ContainerInterface::class);
        $dic->method('get')->willReturn($config);
        try {
            $GLOBALS['dic'] = $dic;
            // the tag writer refuses to load before getID3 itself, which the app always reads first
            $reader = new getID3();
            $vainfo = new VaInfo($this->createStub(UserRepositoryInterface::class), $config, $this->createStub(LoggerInterface::class), $file);
            $vainfo->write_id3(['title' => ['New']]);

            $info = $reader->analyze($file);
            getid3_lib::CopyTagsToComments($info);
        } finally {
            $GLOBALS['dic'] = $previousDic;
            unlink($file);
        }

        $this->assertSame('New', $info['comments']['title'][0] ?? null);
    }

    public function testTheExtensionIsReadWithoutRegardToCase(): void
    {
        $this->assertTrue(VaInfo::canWriteTags('/music/TRACK.MP3'));
        $this->assertTrue(VaInfo::canWriteTags('/music/Track.Flac'));
    }

    public function testTheTagsAlreadyOnTheFileAreTheOnesHandedBack(): void
    {
        $id3v2 = ['title' => ['Hello'], 'artist' => ['Someone']];
        $this->assertSame($id3v2, VaInfo::existingTags(['fileformat' => 'mp3', 'tags' => ['id3v2' => $id3v2]]));

        $vorbis = ['title' => ['Hello']];
        foreach (['flac', 'ogg'] as $fileformat) {
            $this->assertSame(
                $vorbis,
                VaInfo::existingTags(['fileformat' => $fileformat, 'tags' => ['vorbiscomment' => $vorbis]]),
                sprintf('%s keeps its tags in a vorbis comment', $fileformat)
            );
        }
    }
}
