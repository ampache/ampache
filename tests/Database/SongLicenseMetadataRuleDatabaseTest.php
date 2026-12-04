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

use Ampache\Config\AmpConfig;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The song `license`, `no_license`, `metadata` and `recent_updated` rules: a negative operator lists the songs
 * with no value and leaves out every song that has a matching one.
 */
class SongLicenseMetadataRuleDatabaseTest extends SearchDatabaseTestCase
{
    private static int $field;

    /** @var array<string, int> */
    private static array $songs = [];

    private mixed $metadataSetting = null;

    /**
     * @return array<string, array{string, string, string, list<string>}> rule, operator, input, expected labels
     */
    public static function cases(): array
    {
        return [
            'no_license' => ['no_license', 'true', '1', ['bare']],
            'metadata equal' => ['metadata', 'equal', 'happy', ['first', 'both']],
            'metadata not equal' => ['metadata', 'not equal', 'happy', ['second', 'bare']],
            'metadata contain' => ['metadata', 'contain', 'ha', ['first', 'both']],
            'metadata not contain' => ['metadata', 'notcontain', 'ha', ['second', 'bare']],
            'metadata equal empty' => ['metadata', 'equal', '', ['bare']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog     = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $first       = self::insert('license', ['name' => 'First']);
        $second      = self::insert('license', ['name' => 'Second']);
        self::$field = self::insert('metadata_field', ['name' => 'Mood', 'public' => 1]);
        $now         = time();
        // label => license, metadata values, days since update
        $songs = [
            'first' => [$first, ['happy'], 40],
            'second' => [$second, ['sad'], 30],
            'both' => [$first, ['happy', 'sad'], 20],
            'bare' => [null, [], 10],
        ];
        foreach ($songs as $label => [$license, $values, $days]) {
            $song                = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'title' => $label, 'enabled' => 1, 'license' => $license, 'update_time' => $now - ($days * 86400)]);
            self::$songs[$label] = $song;
            foreach ($values as $value) {
                self::insert('metadata', ['object_id' => $song, 'field' => self::$field, 'data' => $value]);
            }
        }
    }

    public function testLicenseIsAndIsNotListTheSongsWithNoLicenseForTheNegativeForm(): void
    {
        $first = (int) self::$pdo->query("SELECT `id` FROM `license` WHERE `name` = 'First'")->fetchColumn();

        $this->assertEqualsCanonicalizing([self::$songs['first'], self::$songs['both']], $this->search('song', 'license', 'equal', (string) $first));
        $this->assertEqualsCanonicalizing([self::$songs['second'], self::$songs['bare']], $this->search('song', 'license', 'ne', (string) $first));
    }

    public function testRecentUpdatedListsTheNewestUpdatedSongs(): void
    {
        $this->assertEqualsCanonicalizing([self::$songs['bare'], self::$songs['both']], $this->search('song', 'recent_updated', 'upd', '2'));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testTheRule(string $rule, string $operator, string $input, array $expected): void
    {
        $got = $this->searchRules('song', [[$rule, $operator, $input, null, (string) self::$field]]);

        self::assertSame(count($got), count(array_unique($got)), 'a song is listed once');
        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$songs[$label], $expected), $got);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->metadataSetting = AmpConfig::get('enable_custom_metadata');
        AmpConfig::set('enable_custom_metadata', true, true);
    }

    protected function tearDown(): void
    {
        AmpConfig::set('enable_custom_metadata', $this->metadataSetting, true);

        parent::tearDown();
    }
}
