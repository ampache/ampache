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

namespace Ampache\Module\Api\Subsonic\Handler;

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Subsonic\MusicFolderResolverInterface;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Database\database_object;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\System\Preference;
use Ampache\Repository\Model\User;
use ReflectionProperty;
use SimpleXMLElement;

class RatingHandlerTest extends MockeryTestCase
{
    // without single user data, flags read for no one would name what the caller's catalogs refuse
    public function testStarredIsReadAsTheCaller(): void
    {
        $user     = $this->mock(User::class);
        $resolver = $this->mock(MusicFolderResolverInterface::class);
        $handler  = $this->mock(SubsonicResponseHandlerInterface::class);
        $xmlData  = $this->mock(Subsonic_Xml_Data::class);
        $builder  = $this->mock(StatsListBuilderInterface::class);
        $xml      = new SimpleXMLElement('<subsonic-response/>');

        $user->id = 1;
        AmpConfig::set('memory_cache', true, true);
        new ReflectionProperty(database_object::class, '_enabled')->setValue(null, null);
        Preference::add_to_cache('get_by_user-subsonic_single_user_data', 1, [0]);

        $resolver->shouldReceive('musicFolderId')->andReturn(0);
        $builder->shouldReceive('flagged')->with('artist', $user, 10000, 0, 0, 0, false, 0)->once()->andReturn([1]);
        $builder->shouldReceive('flagged')->with('album', $user, 10000, 0, 0, 0, false, 0)->once()->andReturn([2]);
        $builder->shouldReceive('flagged')->with('song', $user, 10000, 0, 0, 0, false, 0)->once()->andReturn([]);
        $handler->shouldReceive('addXmlResponse')->andReturn($xml);
        $xmlData->shouldReceive('addStarred')->with($xml, [1], [2], [])->once()->andReturn($xml);
        $handler->shouldReceive('responseOutput')->once();

        new RatingHandler($resolver, $handler, $this->mock(Subsonic_Json_Data::class), $xmlData, $builder)
            ->getstarred(['f' => 'xml'], $user);
    }
}
