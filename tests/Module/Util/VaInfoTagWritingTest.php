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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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

    public function testAFlacPictureIsHandedBackUnderTheId3v2Names(): void
    {
        $data = ['fileformat' => 'flac', 'flac' => ['PICTURE' => [['data' => 'raw', 'image_mime' => 'image/png', 'typeid' => 3, 'description' => 'Front']]]];

        $this->assertSame(
            [['data' => 'raw', 'mime' => 'image/png', 'picturetypeid' => 3, 'description' => 'Front', 'encodingid' => 0]],
            VaInfo::existingPictures($data)
        );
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

    public function testAnMp3PictureIsHandedBackInAnEncodingId3v23Takes(): void
    {
        $utf8  = ['data' => 'raw', 'mime' => 'image/jpeg', 'picturetypeid' => 8, 'description' => 'Pochette', 'encodingid' => 3];
        $utf16 = ['data' => 'raw', 'mime' => 'image/jpeg', 'picturetypeid' => 3, 'description' => "\xFF\xFEC\x00", 'encodingid' => 1];

        $this->assertSame(
            [
                ['data' => 'raw', 'mime' => 'image/jpeg', 'picturetypeid' => 8, 'description' => '', 'encodingid' => 0],
                ['data' => 'raw', 'mime' => 'image/jpeg', 'picturetypeid' => 3, 'description' => "\xFF\xFEC\x00", 'encodingid' => 1],
            ],
            VaInfo::existingPictures(['fileformat' => 'mp3', 'id3v2' => ['APIC' => [$utf8, $utf16]]])
        );
        $this->assertSame([], VaInfo::existingPictures(['fileformat' => 'mp3']));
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
