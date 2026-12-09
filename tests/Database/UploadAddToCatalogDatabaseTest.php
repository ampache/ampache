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
use Ampache\Module\Catalog\Catalog_local;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Util\Upload;
use Ampache\Repository\UserRepository;
use Ampache\Repository\UserRepositoryInterface;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * What an upload hands the catalog once its file is in place, and what makes it give the file back instead.
 */
class UploadAddToCatalogDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const int OTHER    = 3;
    private const int UPLOADER = 2;

    /** @var list<array<string, mixed>> */
    private array $added = [];

    private int $mine;

    /**
     * @return iterable<string, array{array<string, string>, int, array<string, bool|int|string>}>
     */
    public static function provideRefusedUploads(): iterable
    {
        yield 'an account that does not exist' => [[], 99, []];
        yield 'no license while licensing is on' => [[], self::UPLOADER, ['licensing' => true]];
        yield 'an empty license while licensing is on' => [['license' => ''], self::UPLOADER, ['licensing' => true]];
        yield 'the artist name of another account' => [['artist_name' => 'Theirs'], self::UPLOADER, []];
        yield 'the album name of another account under their artist' => [['artist_id' => 'theirs', 'album_name' => 'Their Album'], self::UPLOADER, []];
        yield 'the artist id of another account' => [['artist_id' => 'theirs'], self::UPLOADER, []];
        yield 'an artist id that does not exist' => [['artist_id' => '987654'], self::UPLOADER, []];
        yield 'the album id of another account' => [['album_id' => 'theirs'], self::UPLOADER, []];
        yield 'an album id that does not exist' => [['album_id' => '987654'], self::UPLOADER, []];
        yield 'a new album while no upload catalog is set' => [['album_name' => 'New Album'], self::UPLOADER, ['upload_catalog' => 0]];
    }

    public function testACatalogThatRefusesOrFailsOnTheFileGivesItBack(): void
    {
        $refusing = $this->createStub(Catalog_local::class);
        $refusing->method('add_file')->willReturn(false);
        $failing = $this->createStub(Catalog_local::class);
        $failing->method('add_file')->willThrowException(new RuntimeException('unreadable tags'));

        self::assertFalse(Upload::add_to_catalog($refusing, '/tmp', '/tmp/song.mp3', [], self::UPLOADER));
        self::assertFalse(Upload::add_to_catalog($failing, '/tmp', '/tmp/song.mp3', [], self::UPLOADER));
    }

    public function testANewArtistAndAlbumNameAreCreatedForTheUploader(): void
    {
        self::assertTrue(Upload::add_to_catalog(
            $this->catalog(),
            '/tmp',
            '/tmp/song.mp3',
            ['artist_name' => 'Brand New', 'album_name' => 'First Album'],
            self::UPLOADER
        ));

        $artist = self::$pdo->query("SELECT `id`, `user` FROM `artist` WHERE `name` = 'Brand New'")->fetch(PDO::FETCH_ASSOC);
        $album  = self::$pdo->query("SELECT `id`, `album_artist`, `catalog` FROM `album` WHERE `name` = 'First Album'")->fetch(PDO::FETCH_ASSOC);

        self::assertSame(self::UPLOADER, $artist['user']);
        self::assertSame(['album_artist' => $artist['id'], 'catalog' => 1], ['album_artist' => $album['album_artist'], 'catalog' => $album['catalog']]);
        self::assertSame($artist['id'], $this->added[0]['artist_id']);
        self::assertSame($album['id'], $this->added[0]['album_id']);
    }

    /**
     * @param array<string, string> $request
     * @param array<string, bool|int|string> $config
     */
    #[DataProvider('provideRefusedUploads')]
    public function testARefusedUploadNeverReachesTheCatalog(array $request, int $userId, array $config): void
    {
        foreach ($config as $key => $value) {
            AmpConfig::set($key, $value, true);
        }
        if (($request['artist_id'] ?? '') === 'theirs') {
            $request['artist_id'] = (string) $this->value("SELECT `id` FROM `artist` WHERE `name` = 'Theirs'");
        }
        if (($request['album_id'] ?? '') === 'theirs') {
            $request['album_id'] = (string) $this->value("SELECT `id` FROM `album` WHERE `name` = 'Their Album'");
        }
        $artists = (int) $this->value('SELECT COUNT(*) FROM `artist`');

        self::assertFalse(Upload::add_to_catalog($this->catalog(), '/tmp', '/tmp/song.mp3', $request, $userId));
        self::assertSame([], $this->added);
        self::assertSame($artists, (int) $this->value('SELECT COUNT(*) FROM `artist`'));
    }

    public function testTheCatalogGetsTheUploaderTheLicenseAndTheirOwnArtistByNameOrId(): void
    {
        AmpConfig::set('licensing', true, true);

        self::assertTrue(Upload::add_to_catalog($this->catalog(), '/tmp', '/tmp/one.mp3', ['license' => '4', 'artist_name' => 'Mine'], self::UPLOADER));
        self::assertTrue(Upload::add_to_catalog($this->catalog(), '/tmp', '/tmp/two.mp3', ['license' => '4', 'artist_id' => (string) $this->mine], self::UPLOADER));

        self::assertSame(
            [
                ['user_upload' => self::UPLOADER, 'license' => '4', 'artist_id' => $this->mine],
                ['user_upload' => self::UPLOADER, 'license' => '4', 'artist_id' => $this->mine],
            ],
            $this->added
        );
    }

    public function testTheFileIsOnlyMovedToThePatternWhenOneIsSet(): void
    {
        self::assertTrue(Upload::add_to_catalog($this->catalog(), '/tmp', '/tmp/one.mp3', [], self::UPLOADER));
        AmpConfig::set('upload_catalog_pattern', true, true);
        self::assertTrue(Upload::add_to_catalog($this->catalog(), '/tmp', '/tmp/two.mp3', [], self::UPLOADER));

        self::assertSame(
            [
                ['user_upload' => self::UPLOADER, 'license' => ''],
                ['user_upload' => self::UPLOADER, 'license' => '', 'move_match_pattern' => true],
            ],
            $this->added
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->provide(UserRepositoryInterface::class, new UserRepository(new DbaDatabaseConnection(), new NullLogger()));
        self::$pdo->exec('DELETE FROM `user`');
        self::insert('user', ['id' => self::UPLOADER, 'username' => 'alice', 'access' => 25]);
        self::insert('user', ['id' => self::OTHER, 'username' => 'bob', 'access' => 25]);

        $this->mine       = self::insert('artist', ['name' => 'Mine', 'user' => self::UPLOADER]);
        $this->album('Their Album', self::insert('artist', ['name' => 'Theirs', 'user' => self::OTHER]));

        AmpConfig::set('upload_catalog', 1, true);
    }

    protected function tearDown(): void
    {
        foreach (['licensing', 'upload_catalog_pattern'] as $key) {
            AmpConfig::set($key, false, true);
        }
        AmpConfig::set('upload_catalog', 0, true);

        parent::tearDown();
    }

    private function catalog(): Catalog_local&Stub
    {
        $catalog = $this->createStub(Catalog_local::class);
        $catalog->method('add_file')->willReturnCallback(function (string $file, array $options): bool {
            $this->added[] = $options;

            return true;
        });

        return $catalog;
    }
}
