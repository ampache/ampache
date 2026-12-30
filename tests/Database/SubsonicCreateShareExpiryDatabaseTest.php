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
use Ampache\DatabaseTestCase;
use Ampache\Module\Api\OpenSubsonic\Handler\ShareHandler as OpenSubsonicShareHandler;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Api\Subsonic\Handler\ShareHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Database\database_object;
use Ampache\Module\Share\ShareCreatorInterface;
use Ampache\Module\User\PasswordGeneratorInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShareRepositoryInterface;
use Mockery;
use Mockery\MockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * createShare with an expiry of 0 gets the default duration, as without one.
 */
class SubsonicCreateShareExpiryDatabaseTest extends DatabaseTestCase
{
    /** @var int[] the expiry each share was created with */
    private array $expiries = [];

    public function testAZeroExpiryGetsTheDefaultDuration(): void
    {
        $playlist = self::insert('playlist', ['name' => 'Mix', 'user' => 1, 'type' => 'public', 'date' => 1, 'last_update' => 1]);

        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(LoggerInterface::class)->andReturn(new NullLogger());
        $dic->shouldReceive('get')->with(FunctionCheckerInterface::class)->andReturn(Mockery::mock(FunctionCheckerInterface::class, ['check' => false]));
        $GLOBALS['dic'] = $dic;
        AmpConfig::set('share', true, true);
        AmpConfig::set('share_expire', 7, true);

        $input = ['id' => 'pl-' . $playlist, 'expires' => '0', 'f' => 'json'];
        $user  = Mockery::mock(User::class);

        $subsonic = Mockery::mock(SubsonicResponseHandlerInterface::class);
        $subsonic->shouldReceive('checkParameter')->andReturnUsing(static fn(array $input, string $key) => $input[$key]);
        $subsonic->shouldReceive('errorOutput');
        (new ShareHandler($this->generator(), $subsonic, $this->creator(), Mockery::mock(ShareRepositoryInterface::class), Mockery::mock(Subsonic_Json_Data::class), Mockery::mock(Subsonic_Xml_Data::class)))
            ->createshare($input, $user);

        $openSubsonic = Mockery::mock(OpenSubsonicResponseHandlerInterface::class);
        $openSubsonic->shouldReceive('checkParameter')->andReturnUsing(static fn(array $input, string $key) => $input[$key]);
        $openSubsonic->shouldReceive('errorOutput');
        (new OpenSubsonicShareHandler($this->generator(), $openSubsonic, $this->creator(), Mockery::mock(ShareRepositoryInterface::class), Mockery::mock(OpenSubsonic_Json_Data::class), Mockery::mock(OpenSubsonic_Xml_Data::class)))
            ->createshare($input, $user);

        self::assertSame([7, 7], $this->expiries);
    }

    // the next class gets a new database, where a row cached by this one would stand in for another object
    protected function tearDown(): void
    {
        database_object::clear_cache();
        parent::tearDown();
    }

    private function creator(): ShareCreatorInterface&MockInterface
    {
        $creator = Mockery::mock(ShareCreatorInterface::class);
        $creator->shouldReceive('create')->andReturnUsing(function (...$args) {
            $this->expiries[] = $args[5];

            return null;
        });

        return $creator;
    }

    private function generator(): PasswordGeneratorInterface&MockInterface
    {
        return Mockery::mock(PasswordGeneratorInterface::class, ['generate_token' => 'secret']);
    }
}
