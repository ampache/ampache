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

namespace Ampache\Module\Api\OpenSubsonic\Handler;

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\OpenSubsonic\MusicFolderResolverInterface;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\SonicAnalysisPluginResolverInterface;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\Query\Random;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\System\Preference;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\FolderRepositoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\SongRepositoryInterface;
use Mockery;
use Mockery\ExpectationInterface;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SimpleXMLElement;

class BrowsingHandlerTest extends MockeryTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function listsOfEveryone(): array
    {
        return ['highest' => ['highest'], 'frequent' => ['frequent'], 'recent' => ['recent'], 'starred' => ['starred']];
    }

    // without single user data the list is everyone's, read as the caller so a page is never cut short afterwards
    #[DataProvider('listsOfEveryone')]
    public function testAListOfEveryoneIsReadAsTheCaller(string $type): void
    {
        $user     = $this->mock(User::class);
        $resolver = $this->mock(MusicFolderResolverInterface::class);
        $handler  = $this->mock(OpenSubsonicResponseHandlerInterface::class);
        $xmlData  = $this->mock(OpenSubsonic_Xml_Data::class);
        $builder  = $this->mock(StatsListBuilderInterface::class);
        $xml      = new SimpleXMLElement('<subsonic-response/>');

        $user->id = 1;
        AmpConfig::set('memory_cache', true, true);
        new ReflectionProperty(database_object::class, '_enabled')->setValue(null, null);
        Preference::add_to_cache('get_by_user-subsonic_single_user_data', 1, [0]);
        $user->shouldReceive('get_catalogs')->andReturn([1]);

        $resolver->shouldReceive('musicFolderId')->andReturn(0);
        $handler->shouldReceive('checkParameter')->with(Mockery::any(), 'type', 'getalbumlist')->andReturn($type);
        $this->expectList($builder, $type, $user)->once()->andReturn([3]);
        $handler->shouldReceive('addXmlResponse')->andReturn($xml);
        $xmlData->shouldReceive('addAlbumList')->with($xml, [3])->once()->andReturn($xml);
        $handler->shouldReceive('responseOutput')->once();

        new BrowsingHandler(
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(ArtistRepositoryInterface::class),
            $this->mock(FolderRepositoryInterface::class),
            $resolver,
            $this->mock(OpenSubsonic_Json_Data::class),
            $xmlData,
            $this->mock(Random::class),
            $handler,
            $this->mock(SongRepositoryInterface::class),
            $this->mock(SonicAnalysisPluginResolverInterface::class),
            $builder
        )->getalbumlist(['type' => $type, 'size' => 5, 'offset' => 10, 'f' => 'xml'], $user);
    }

    private function expectList(MockInterface $builder, string $type, User $user): ExpectationInterface
    {
        return match ($type) {
            'highest' => $builder->shouldReceive('highest')->with('album', 5, 10, 1, false, 0),
            'frequent' => $builder->shouldReceive('top')->with('album', 5, 0, 10, null, false, 0, 0, false, 0, $user),
            'recent' => $builder->shouldReceive('recent')->with('album', 5, 10, null, true, 0, $user),
            default => $builder->shouldReceive('flagged')->with('album', $user, 5, 10, 0, 0, false, 0),
        };
    }
}
