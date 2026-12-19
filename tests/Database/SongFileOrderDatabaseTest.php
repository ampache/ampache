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

namespace Ampache\Database;

use Ampache\Module\Database\Query\Search;
use Ampache\Module\System\Dba;
use ReflectionProperty;

/**
 * A song search lists songs by file path, whether it reads the indexed `file_sort` column or falls back to `file`.
 */
class SongFileOrderDatabaseTest extends SearchDatabaseTestCase
{
    /** @var list<string> files in the order they are inserted, which is not the order they sort in */
    private const array FILES = ['/b/two.mp3', '/a/one.mp3', '/c/three.mp3', '/a/zero.mp3'];

    /** @var array<string, int> song ids by file */
    private static array $songs = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $artist  = self::insert('artist', ['name' => 'Artist']);
        $album   = self::insert('album', ['name' => 'Album', 'album_artist' => $artist, 'catalog' => $catalog]);
        foreach (self::FILES as $file) {
            self::$songs[$file] = self::insert('song', ['file' => $file, 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $file, 'enabled' => 1]);
        }
    }

    public function testSongsAreListedByFileThroughTheSortColumn(): void
    {
        if (!Dba::has_column('song', 'file_sort')) {
            Dba::write('ALTER TABLE `song` ADD COLUMN `file_sort` VARCHAR(255) GENERATED ALWAYS AS (LEFT(`file`, 255)) STORED;');
            Dba::write('ALTER TABLE `song` ADD KEY `file_sort_IDX` (`file_sort`, `time`);');
        }

        $this->resetColumnCheck();

        $this->assertSame($this->expectedOrder(), $this->search('song', 'title', 'contain', '.mp3'));
        $this->assertStringContainsString('file_sort', Search::prepare(['type' => 'song', 'rule_1' => 'title', 'rule_1_operator' => 0, 'rule_1_input' => '.mp3'])['sql']);
    }

    public function testSongsAreListedByFileWithoutTheSortColumn(): void
    {
        $this->resetColumnCheck();

        $this->assertSame($this->expectedOrder(), $this->search('song', 'title', 'contain', '.mp3'));
    }

    protected function tearDown(): void
    {
        $this->resetColumnCheck();
        parent::tearDown();
    }

    /**
     * @return list<int>
     */
    private function expectedOrder(): array
    {
        $files = self::FILES;
        sort($files);

        return array_map(static fn(string $file): int => self::$songs[$file], $files);
    }

    private function resetColumnCheck(): void
    {
        (new ReflectionProperty(Search::class, 'hasFileSort'))->setValue(null, null);
    }
}
