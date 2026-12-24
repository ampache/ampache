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
use Ampache\DatabaseTestCase;
use Ampache\Module\Api\OpenSubsonic\Handler\BrowsingHandler as OpenSubsonicBrowsingHandler;
use Ampache\Module\Api\OpenSubsonic\MusicFolderResolverInterface as OpenSubsonicMusicFolderResolverInterface;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\SonicAnalysisPluginResolverInterface;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Api\Subsonic\Handler\BrowsingHandler;
use Ampache\Module\Api\Subsonic\MusicFolderResolverInterface;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Database\Query\Random;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\CatalogRepository;
use Ampache\Repository\CatalogRepositoryInterface;
use Ampache\Repository\FolderRepositoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\SongRepositoryInterface;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * `ifModifiedSince` asks for the whole index once any catalog changed, and for no index when none did:
 * a client caching the index replaces it with what it gets, and keeps it when it gets nothing.
 */
class SubsonicIndexModifiedSinceDatabaseTest extends DatabaseTestCase
{
    /** whether an index element was sent */
    private bool $emitted = false;

    /** @var int[] the catalogs the index was read from */
    private array $indexed = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // catalog 3 last changed at 100 s, catalog 4 at 300 s
        self::insert('catalog', ['id' => 3, 'name' => 'three', 'catalog_type' => 'local', 'enabled' => 1, 'last_add' => 100]);
        self::insert('catalog', ['id' => 4, 'name' => 'four', 'catalog_type' => 'local', 'enabled' => 1, 'last_update' => 300]);
    }

    /**
     * @return array<string, array{string, int[], bool}> ifModifiedSince, catalogs indexed, index sent
     */
    public static function since(): array
    {
        return [
            'one catalog changed' => ['200000', [3, 4], true],
            'nothing changed' => ['400000', [], false],
            'no date' => ['0', [3, 4], true],
        ];
    }

    /**
     * @param int[] $expected
     */
    #[DataProvider('since')]
    public function testTheSubsonicApiAnswersTheSame(string $since, array $expected, bool $emitted): void
    {
        $this->stubCatalogs();
        $folders = $this->folders();
        $output  = Mockery::mock(SubsonicResponseHandlerInterface::class);
        $output->shouldReceive('addJsonResponse')->andReturn([]);
        $output->shouldReceive('responseOutput');
        $json = Mockery::mock(Subsonic_Json_Data::class);
        $json->shouldReceive('addFolderIndexes')->andReturnUsing($this->emit(...));

        $subject = new BrowsingHandler(
            Mockery::mock(AlbumRepositoryInterface::class),
            Mockery::mock(ArtistRepositoryInterface::class),
            $folders,
            $this->resolver(MusicFolderResolverInterface::class),
            Mockery::mock(Random::class),
            $output,
            Mockery::mock(SongRepositoryInterface::class),
            $json,
            Mockery::mock(Subsonic_Xml_Data::class),
            Mockery::mock(StatsListBuilderInterface::class),
        );
        $subject->getindexes(['f' => 'json', 'ifModifiedSince' => $since], $this->user());

        $this->assertSame($expected, $this->indexed);
        $this->assertSame($emitted, $this->emitted);
    }

    /**
     * @param int[] $expected
     */
    #[DataProvider('since')]
    public function testTheWholeIndexOrNothing(string $since, array $expected, bool $emitted): void
    {
        $this->stubCatalogs();
        $folders = $this->folders();
        $output  = Mockery::mock(OpenSubsonicResponseHandlerInterface::class);
        $output->shouldReceive('addJsonResponse')->andReturn([]);
        $output->shouldReceive('responseOutput');
        $json = Mockery::mock(OpenSubsonic_Json_Data::class);
        $json->shouldReceive('addFolderIndexes')->andReturnUsing($this->emit(...));

        $subject = new OpenSubsonicBrowsingHandler(
            Mockery::mock(AlbumRepositoryInterface::class),
            Mockery::mock(ArtistRepositoryInterface::class),
            $folders,
            $this->resolver(OpenSubsonicMusicFolderResolverInterface::class),
            $json,
            Mockery::mock(OpenSubsonic_Xml_Data::class),
            Mockery::mock(Random::class),
            $output,
            Mockery::mock(SongRepositoryInterface::class),
            Mockery::mock(SonicAnalysisPluginResolverInterface::class),
            Mockery::mock(StatsListBuilderInterface::class),
        );
        $subject->getindexes(['f' => 'json', 'ifModifiedSince' => $since], $this->user());

        $this->assertSame($expected, $this->indexed);
        $this->assertSame($emitted, $this->emitted);
    }

    // the next class gets a new database, where a row cached by this one would stand in for another object
    protected function tearDown(): void
    {
        database_object::clear_cache();
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function emit(): array
    {
        $this->emitted = true;

        return [];
    }

    private function folders(): FolderRepositoryInterface&MockInterface
    {
        $this->indexed = [];
        $this->emitted = false;
        $folders       = Mockery::mock(FolderRepositoryInterface::class);
        $folders->shouldReceive('getCatalogIdsWithFolderMap')->andReturnUsing(function (array $catalogs): array {
            $this->indexed = $catalogs;

            return $catalogs;
        });
        $folders->shouldReceive('getCatalogRootChildren')->andReturn([]);

        return $folders;
    }

    /**
     * @param class-string $interface
     */
    private function resolver(string $interface): MockInterface
    {
        $resolver = Mockery::mock($interface);
        $resolver->shouldReceive('musicFolders')->andReturn([3, 4]);

        return $resolver;
    }

    private function stubCatalogs(): void
    {
        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(CatalogRepositoryInterface::class)->andReturn(new CatalogRepository(new DbaDatabaseConnection(), Mockery::mock(ConfigContainerInterface::class)));
        $dic->shouldReceive('get')->with(LoggerInterface::class)->andReturn(new NullLogger());
        $GLOBALS['dic'] = $dic;
    }

    private function user(): User
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn(42);

        return $user;
    }
}
