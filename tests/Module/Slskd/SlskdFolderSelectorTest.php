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

use PHPUnit\Framework\TestCase;

class SlskdFolderSelectorTest extends TestCase
{
    private SlskdFolderSelector $subject;

    public function testAFolderWithTheRightNumberOfTracksIsChosenWhateverItsFilesAreCalled(): void
    {
        $folder = $this->subject->select(
            [$this->response('peer', $this->tracks('Artist@@Some Album', 13, 'zzz track %02d.flac'))],
            'Some Album',
            true,
            'Artist',
            ['min' => 13, 'max' => 13]
        );

        static::assertSame('peer', $folder['username'] ?? null);
        static::assertStringContainsString('as many as the release has', $folder['note'] ?? '');
    }

    public function testAFolderWithTheWrongNumberOfTracksIsRejected(): void
    {
        static::assertNull($this->subject->select(
            [$this->response('peer', $this->tracks('Artist@@Some Album', 5, '%02d.flac'))],
            'Some Album',
            true,
            'Artist',
            ['min' => 13, 'max' => 13]
        ));
    }

    public function testAHalfNamedFolderIsAcceptedWhenTheArtistAndTheTrackCountFit(): void
    {
        $folder = $this->subject->select(
            [$this->response('peer', $this->tracks('Artist@@Some', 10, '%02d.flac'))],
            'Some Album',
            true,
            'Artist',
            ['min' => 10, 'max' => 10]
        );

        static::assertSame('peer', $folder['username'] ?? null);
    }

    public function testAnEditionWordTheFolderLeavesOutDoesNotStopAMatch(): void
    {
        $folder = $this->subject->select(
            [$this->response('peer', $this->tracks('Artist@@Some Album', 10, '%02d.flac'))],
            'Some Album (Deluxe Edition)'
        );

        static::assertSame('peer', $folder['username'] ?? null);
    }

    public function testAnEmptyAlbumTitleMatchesNothing(): void
    {
        static::assertNull($this->subject->select([$this->response('peer', ['A\B\01.flac'])], ''));
    }

    public function testAShortTitleNeedsTheArtistInThePath(): void
    {
        $responses = [$this->response('peer', $this->tracks('Other Band@@Do', 10, '%02d.flac'))];

        static::assertNull($this->subject->select($responses, 'Do', true, 'Psychostick'));
        static::assertNotNull($this->subject->select($responses, 'Do', true, 'Other Band'));
    }

    public function testAWordIsOnlyFoundWhole(): void
    {
        static::assertNull($this->subject->select(
            [$this->response('peer', $this->tracks('Artist@@Doctor Who', 10, '%02d.flac'))],
            'Doc',
            true,
            'Artist'
        ));
    }

    public function testExplainSaysWhyAFolderWasSkipped(): void
    {
        $responses = [[
            'username' => 'peer', 'hasFreeUploadSlot' => true, 'uploadSpeed' => 1, 'queueLength' => 0,
            'files' => [
                ['filename' => 'M\Other Thing\01.flac', 'size' => 1],
            ],
        ]];

        $why = (new SlskdFolderSelector())->explain($responses, 'Album');

        static::assertStringContainsString('1 responses, 1 audio folders', $why);
        static::assertStringContainsString('e.g. Other Thing (1)', $why);
        static::assertStringContainsString('1 not naming "Album"', $why);
    }

    public function testItIgnoresAFolderThatDoesNotNameTheAlbum(): void
    {
        static::assertNull($this->subject->select([
            $this->response('peer', ['Artist\Another Record\01.flac']),
        ], 'Some Album'));
    }

    public function testItIgnoresFoldersWithoutAudio(): void
    {
        static::assertNull($this->subject->select([
            $this->response('peer', ['Artist\Some Album\cover.jpg']),
        ], 'Some Album'));
    }

    public function testItPrefersACleanFolderOverAMixedOne(): void
    {
        $folder = $this->subject->select([
            $this->response('mixed', ['Music\Artist\Some Album\01.flac', 'Music\Artist\Some Album\02.mp3', 'Music\Artist\Some Album\03.mp3', 'Music\Artist\Some Album\04.mp3']),
            $this->response('clean', ['Music\Artist\Some Album\01.mp3', 'Music\Artist\Some Album\02.mp3', 'Music\Artist\Some Album\03.mp3', 'Music\Artist\Some Album\04.mp3']),
        ], 'Some Album');

        static::assertSame('clean', $folder['username'] ?? null);
    }

    public function testItPrefersFlacOverMp3(): void
    {
        $folder = $this->subject->select([
            $this->response('mp3', $this->tracks('Artist@@Some Album', 4, '%02d.mp3')),
            $this->response('flac', $this->tracks('Artist@@Some Album', 4, '%02d.flac')),
        ], 'Some Album');

        static::assertSame('flac', $folder['username'] ?? null);
    }

    public function testItPrefersMp3WhenToldTo(): void
    {
        $folder = $this->subject->select([
            $this->response('flac', $this->tracks('Artist@@Some Album', 4, '%02d.flac')),
            $this->response('mp3', $this->tracks('Artist@@Some Album', 4, '%02d.mp3')),
        ], 'Some Album', false);

        static::assertSame('mp3', $folder['username'] ?? null);
    }

    public function testItReturnsOnlyTheAudioOfTheChosenFolder(): void
    {
        $folder = $this->subject->select([
            $this->response('peer', [...$this->tracks('Artist@@Some Album', 4, '%02d.flac'), 'Artist\Some Album\cover.jpg', 'Artist\Some Album\Extras\bonus.flac']),
        ], 'Some Album');

        static::assertSame('Artist\Some Album', $folder['directory'] ?? null);
        static::assertCount(4, $folder['files'] ?? []);
    }

    public function testReviewListsEveryFolderWithItsVerdictBestFirst(): void
    {
        $rows = $this->subject->review(
            [
                $this->response('wrong', $this->tracks('Artist@@Some Album', 5, '%02d.flac')),
                $this->response('right', $this->tracks('Artist@@Some Album', 13, '%02d.flac')),
                $this->response('other', $this->tracks('Artist@@Another Record', 13, '%02d.flac')),
            ],
            'Some Album',
            'Artist',
            ['min' => 13, 'max' => 13]
        );

        static::assertSame(['right', 'wrong', 'other'], array_column($rows, 'username'));
        static::assertSame([true, false, false], array_column($rows, 'accepted'));
        static::assertSame('Wrong track count', $rows[1]['verdict']);
        static::assertSame('Name does not match', $rows[2]['verdict']);
    }

    public function testTheDiscFoldersOfOneAlbumAreCountedTogether(): void
    {
        $files  = array_merge($this->tracks('Artist@@Some Album@@CD1', 6, '%02d.flac'), $this->tracks('Artist@@Some Album@@CD2', 6, '%02d.flac'));
        $folder = $this->subject->select([$this->response('peer', $files)], 'Some Album', true, 'Artist', ['min' => 12, 'max' => 12]);

        static::assertCount(12, $folder['files'] ?? []);
    }

    public function testTheFolderWithTheExpectedCountBeatsOneWithBonusTracks(): void
    {
        $folder = $this->subject->select([
            $this->response('bonus', $this->tracks('Artist@@Some Album (Deluxe)', 15, '%02d.flac')),
            $this->response('exact', $this->tracks('Artist@@Some Album', 13, '%02d.flac')),
        ], 'Some Album', true, 'Artist', ['min' => 13, 'max' => 13]);

        static::assertSame('exact', $folder['username'] ?? null);
    }

    public function testWithoutATrackCountAFolderNeedsTheArtistAndEnoughFiles(): void
    {
        $responses = [
            $this->response('single', $this->tracks('Artist@@Some Album - Single', 2, '%02d.flac')),
            $this->response('stranger', $this->tracks('Various@@Some Album', 12, '%02d.flac')),
            $this->response('album', $this->tracks('Artist@@Some Album', 12, '%02d.flac')),
        ];

        $folder = $this->subject->select($responses, 'Some Album', true, 'Artist', null);

        static::assertSame('album', $folder['username'] ?? null);
        static::assertSame(
            ['album' => true, 'single' => false, 'stranger' => false],
            array_column(array_map(static fn(array $row): array => ['u' => $row['username'], 'a' => $row['accepted']], $this->subject->review($responses, 'Some Album', 'Artist', null)), 'a', 'u')
        );
    }

    protected function setUp(): void
    {
        $this->subject = new SlskdFolderSelector();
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
            'uploadSpeed' => 100,
            'queueLength' => 0,
            'files' => array_map(static fn(string $name): array => ['filename' => $name, 'size' => 1], $filenames),
        ];
    }

    /**
     * @return list<string>
     */
    private function tracks(string $folder, int $count, string $pattern): array
    {
        $names = [];
        for ($i = 1; $i <= $count; ++$i) {
            $names[] = str_replace('@@', '\\', $folder) . '\\' . sprintf($pattern, $i);
        }

        return $names;
    }
}
