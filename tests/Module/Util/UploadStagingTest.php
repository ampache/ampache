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

use Ampache\Config\AmpConfig;
use PHPUnit\Framework\TestCase;

class UploadStagingTest extends TestCase
{
    private const string GROUP = 'aaaaaaaaaaaaaaaa';

    private const string ITEM = 'bbbbbbbbbbbbbbbb';

    private const string OTHER = 'cccccccccccccccc';

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private string $dir;
    private string $root;

    public function testACoverIsTakenOnlyWhenItsBytesAreAnImage(): void
    {
        $this->stageFixture();
        $png = (string) base64_decode(self::PNG);

        self::assertFalse($this->staging()->setCover(self::GROUP, '<svg onload="alert(1)"></svg>'));
        self::assertTrue($this->staging()->setCover(self::GROUP, $png));

        self::assertSame(['raw' => $png, 'mime' => 'image/png'], $this->staging()->cover(self::GROUP));
    }

    public function testACoverResetWithoutOneInTheFilesLeavesTheAlbumWithout(): void
    {
        $this->stageFixture();
        $png = (string) base64_decode(self::PNG);
        $this->staging()->setCover(self::GROUP, $png);

        $this->staging()->resetCover(self::GROUP);

        self::assertNull($this->staging()->cover(self::GROUP));
        self::assertFileDoesNotExist($this->dir . '/' . self::GROUP . '.cover');
    }

    public function testAnAlbumSplitOffTakesTheCoverOfTheOneItCameFrom(): void
    {
        $this->stageFixture();
        file_put_contents($this->dir . '/' . self::GROUP . '.cover', 'image');
        $state                                      = $this->state();
        $state['groups'][self::GROUP]['cover']      = 'image/png';
        $state['groups'][self::GROUP]['cover_kept'] = false;
        file_put_contents($this->dir . '/state.json', json_encode($state));

        $this->staging()->save([
            'groups' => [
                ['id' => self::GROUP, 'items' => [['id' => self::ITEM]]],
                ['id' => 'dddddddddddddddd', 'items' => [['id' => self::OTHER]]],
            ],
        ], []);

        self::assertSame('image/png', $this->state()['groups']['dddddddddddddddd']['cover']);
        self::assertFalse($this->state()['groups']['dddddddddddddddd']['cover_kept']);
        self::assertFalse($this->state()['groups'][self::GROUP]['cover_kept']);
        self::assertFileExists($this->dir . '/dddddddddddddddd.cover');
        self::assertFileExists($this->dir . '/' . self::GROUP . '.cover');
    }

    public function testARemovedCoverLeavesTheAlbumWithout(): void
    {
        $this->stageFixture();
        $this->staging()->setCover(self::GROUP, (string) base64_decode(self::PNG));

        $this->staging()->removeCover(self::GROUP);

        self::assertNull($this->staging()->cover(self::GROUP));
        self::assertFileDoesNotExist($this->dir . '/' . self::GROUP . '.cover');
    }

    public function testGarbageCollectionDeletesWhatIsPastTheDelay(): void
    {
        $this->stageFixture();
        $old = time() - (UploadStaging::KEEP_DAYS + 1) * 86400;
        touch($this->dir . '/' . self::ITEM . '.mp3', $old);
        // left by a crash while it was being received: never listed in the state
        file_put_contents($this->dir . '/3333333333333333.mp3', 'audio');
        touch($this->dir . '/3333333333333333.mp3', $old);

        UploadStaging::garbage_collection();

        self::assertFileDoesNotExist($this->dir . '/' . self::ITEM . '.mp3');
        self::assertFileDoesNotExist($this->dir . '/3333333333333333.mp3');
        self::assertSame([self::OTHER], array_keys($this->state()['items']));

        touch($this->dir . '/' . self::OTHER . '.mp3', $old);
        UploadStaging::garbage_collection();

        self::assertFileDoesNotExist($this->dir . '/' . self::OTHER . '.mp3');
        self::assertSame([], $this->state()['groups']);
    }

    public function testRemovingTheLastFilesDropsTheirAlbumAndItsCover(): void
    {
        $this->stageFixture();
        file_put_contents($this->dir . '/' . self::GROUP . '.cover', 'image');

        $this->staging()->remove([self::ITEM, self::OTHER]);

        self::assertSame([], $this->state()['groups']);
        self::assertFileDoesNotExist($this->dir . '/' . self::ITEM . '.mp3');
        self::assertFileDoesNotExist($this->dir . '/' . self::GROUP . '.cover');
    }

    public function testSaveKeepsKnownFilesAndOfferedLicensesOnly(): void
    {
        $this->stageFixture();

        $this->staging()->save([
            'groups' => [[
                'id' => self::GROUP,
                'album' => ' Renamed ',
                'artist' => 'Someone',
                'license' => '9',
                'items' => [
                    ['id' => self::OTHER, 'title' => 'Second', 'track' => 1],
                    ['id' => 'ffffffffffffffff', 'title' => 'Never staged'],
                ],
            ]],
        ], [1, 2]);

        $state = $this->state();
        self::assertSame('Renamed', $state['groups'][self::GROUP]['album']);
        self::assertSame('', $state['groups'][self::GROUP]['license']);
        // the file the page left out keeps its album rather than being lost
        self::assertSame([self::OTHER, self::ITEM], $state['groups'][self::GROUP]['items']);
        self::assertSame('Second', $state['items'][self::OTHER]['title']);
        self::assertSame(1, $state['items'][self::OTHER]['track']);
        self::assertArrayNotHasKey('ffffffffffffffff', $state['items']);
    }

    public function testSaveTakesALicenseOfferedToUploaders(): void
    {
        $this->stageFixture();

        $this->staging()->save(['groups' => [['id' => self::GROUP, 'license' => '2', 'items' => []]]], [1, 2]);

        self::assertSame('2', $this->state()['groups'][self::GROUP]['license']);
    }

    public function testSummaryCountsTheFilesAndWhenTheOldestGoes(): void
    {
        $this->stageFixture();
        touch($this->dir . '/' . self::ITEM . '.mp3', 1000);

        self::assertSame(
            ['files' => 2, 'expires' => 1000 + UploadStaging::KEEP_DAYS * 86400],
            $this->staging()->summary()
        );
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ampache-staging-' . bin2hex(random_bytes(4));
        $this->dir  = $this->root . '/upload-pending/7';
        AmpConfig::set('local_metadata_dir', $this->root, true);
    }

    protected function tearDown(): void
    {
        AmpConfig::set('local_metadata_dir', '', true);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * One album of two files, as stage() leaves them.
     */
    private function stageFixture(): void
    {
        mkdir($this->dir, 0775, true);
        $items = [];
        foreach ([self::ITEM => 1, self::OTHER => 2] as $item_id => $track) {
            file_put_contents($this->dir . '/' . $item_id . '.mp3', 'audio');
            $tags = ['title' => 'Track ' . $track, 'artist' => 'Tag Artist', 'albumartist' => '', 'album' => 'Tag Album', 'track' => $track, 'disk' => 0, 'year' => 2020, 'genre' => ''];

            $items[$item_id] = ['id' => (string) $item_id, 'file' => $item_id . '.mp3', 'filename' => $track . '.mp3', 'size' => 5, 'tags' => $tags, 'title' => $tags['title'], 'artist' => '', 'albumartist' => '', 'year' => 2020, 'genre' => '', 'track' => $track];
        }

        $state = ['groups' => [self::GROUP => ['album' => 'Tag Album', 'artist' => 'Tag Artist', 'license' => '', 'cover' => null, 'items' => [self::ITEM, self::OTHER]]], 'items' => $items];
        file_put_contents($this->dir . '/state.json', json_encode($state));
    }

    private function staging(): UploadStaging
    {
        return new UploadStaging($this->dir);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        return json_decode((string) file_get_contents($this->dir . '/state.json'), true);
    }
}
