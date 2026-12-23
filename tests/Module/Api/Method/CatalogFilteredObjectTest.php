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

namespace Ampache\Module\Api\Method;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Repository\CatalogFilterRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;

class CatalogFilteredObjectTest extends MockeryTestCase
{
    private ModelFactoryInterface&MockInterface $modelFactory;
    private mixed $previousDic    = null;
    private mixed $previousFilter = null;

    /**
     * @return array<string, array{0: string, 1: string, 2: class-string, 3: array<string, string>}>
     */
    public static function methodProvider(): array
    {
        return [
            'album_songs' => [AlbumSongsMethod::class, 'createAlbum', Album::class, []],
            'video' => [VideoMethod::class, 'createVideo', Video::class, []],
            'podcast_episode' => [PodcastEpisodeMethod::class, 'createPodcastEpisode', Podcast_Episode::class, []],
            'bookmark_create' => [BookmarkCreateMethod::class, 'createSong', Song::class, ['type' => 'song', 'position' => '1']],
        ];
    }

    /**
     * @param class-string $className
     * @param array<string, string> $input
     */
    #[DataProvider(methodName: 'methodProvider')]
    public function testHandleRefusesAnObjectInAFilteredCatalog(string $method, string $factory, string $className, array $input): void
    {
        $config = $this->mock(ConfigContainerInterface::class);
        $config->shouldReceive('get')->andReturnTrue();
        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(42);
        $item = $this->mock($className);
        $item->shouldReceive('isNew')->andReturnFalse();
        $item->shouldReceive('isVisible')->andReturnTrue();
        $item->shouldReceive('isShownTo')->andReturnFalse();
        $item->shouldReceive('getCatalogId')->andReturn(3);
        $this->modelFactory->shouldReceive($factory)->with(666)->once()->andReturn($item);

        $subject = match ($method) {
            AlbumSongsMethod::class => new AlbumSongsMethod($this->modelFactory, $this->mock(BrowseFactoryInterface::class)),
            default => new $method($config, $this->modelFactory),
        };

        $this->expectException(ResultEmptyException::class);

        $subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['filter' => '666', 'api_format' => 'json', 'auth' => 'some-auth'] + $input,
            $user,
            8
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->modelFactory   = $this->mock(ModelFactoryInterface::class);
        $this->previousDic    = $GLOBALS['dic'] ?? null;
        $this->previousFilter = AmpConfig::get('catalog_filter');

        $repository = $this->mock(CatalogFilterRepositoryInterface::class);
        $repository->shouldReceive('hasAccess')->with(3, 42)->andReturnFalse();
        $container = $this->mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(CatalogFilterRepositoryInterface::class)->andReturn($repository);

        $GLOBALS['dic'] = $container;
        AmpConfig::set('catalog_filter', true, true);
    }

    #[Override]
    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;
        AmpConfig::set('catalog_filter', $this->previousFilter, true);

        parent::tearDown();
    }
}
