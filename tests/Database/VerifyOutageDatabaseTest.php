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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Catalog\Catalog_local;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Util\MusicBrainz\MusicBrainzStatus;
use Ampache\Module\Util\UtilityFactoryInterface;
use Ampache\Module\Util\VaInfo;
use Ampache\PluginFactoryMockTrait;
use Ampache\Repository\CatalogRepository;
use Ampache\Repository\CatalogRepositoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\UserRepositoryInterface;
use Override;
use Psr\Log\NullLogger;

/**
 * A verify during a MusicBrainz outage leaves the songs alone, stops, and can continue later.
 */
class VerifyOutageDatabaseTest extends SongLibraryDatabaseTestCase
{
    use PluginFactoryMockTrait;

    private const int LAST_UPDATE = 2000;

    private string $folder;
    private bool $isServerDown = true;
    private int $reads         = 0;
    private MusicBrainzStatus $status;

    public function testASongIsNotUpdatedWhenALookupFailed(): void
    {
        $id = (int) $this->value('SELECT MIN(`id`) FROM `song`');

        self::assertTrue(Catalog::update_media_from_tags(new Song($id))['error'] ?? false);
        self::assertSame(1, $this->status->getSkippedFiles());
        self::assertSame(1000, (int) $this->value('SELECT `update_time` FROM `song` WHERE `id` = ' . $id));
    }

    public function testVerifyStopsWhenTheServerIsDownAndContinuesLater(): void
    {
        new Catalog_local(1)->verify_catalog_proc();

        self::assertSame(MusicBrainzStatus::MAX_FAILURES, $this->reads);
        self::assertSame(self::LAST_UPDATE, (int) $this->value('SELECT `last_update` FROM `catalog` WHERE `id` = 1'));
        self::assertSame(8, (int) $this->value('SELECT COUNT(*) FROM `song` WHERE `update_time` = 1000'));

        $this->isServerDown = false;
        $this->reads        = 0;
        new Catalog_local(1)->verify_catalog_proc();

        self::assertSame(8, $this->reads);
        self::assertGreaterThan(self::LAST_UPDATE, (int) $this->value('SELECT `last_update` FROM `catalog` WHERE `id` = 1'));
    }

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->status = new MusicBrainzStatus();
        $this->folder = sys_get_temp_dir() . '/ampache_' . uniqid();
        mkdir($this->folder);

        $utility = $this->createStub(UtilityFactoryInterface::class);
        $utility->method('createVaInfo')->willReturnCallback(function (string $file): VaInfo {
            $this->reads++;
            if ($this->isServerDown) {
                $this->status->recordFailure();
            } else {
                $this->status->recordSuccess();
            }

            $info = new VaInfo(
                $this->createStub(UserRepositoryInterface::class),
                $this->createStub(ConfigContainerInterface::class),
                new NullLogger(),
                $file
            );
            $info->tags = ['getid3' => ['title' => basename($file), 'artist' => 'Artist', 'album' => 'Album', 'disk' => 1, 'disksubtitle' => null, 'file' => $file]];

            return $info;
        });
        $GLOBALS['dic']->shouldReceive('make')->andReturnUsing($this->buildWithMockedDependencies(...));
        $this->provide(MusicBrainzStatus::class, $this->status);
        $this->provide(UtilityFactoryInterface::class, $utility);
        $this->provide(CatalogRepositoryInterface::class, new CatalogRepository(new DbaDatabaseConnection(), $this->createStub(ConfigContainerInterface::class)));

        self::$pdo->exec('DELETE FROM `catalog_local`');
        self::insert('catalog', ['id' => 1, 'name' => 'Music', 'catalog_type' => 'local', 'gather_types' => 'music', 'enabled' => 1, 'last_update' => self::LAST_UPDATE]);
        self::insert('catalog_local', ['path' => $this->folder, 'catalog_id' => 1]);

        $artist = self::insert('artist', ['name' => 'Artist']);
        $album  = $this->album('Album', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        for ($number = 1; $number <= 8; $number++) {
            $file = $this->folder . '/' . $number . '.mp3';
            file_put_contents($file, 'not empty');
            self::$pdo->prepare('UPDATE `song` SET `file` = ?, `update_time` = 1000 WHERE `id` = ?')->execute([$file, $this->song($artist, $album, $disk)]);
        }
    }

    #[Override]
    protected function tearDown(): void
    {
        array_map(unlink(...), (array) glob($this->folder . '/*.mp3'));
        rmdir($this->folder);

        parent::tearDown();
    }
}
