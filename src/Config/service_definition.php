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

namespace Ampache\Config;

use Ampache\Config\Init\Init;
use Ampache\Config\Init\InitializationHandlerAuth;
use Ampache\Config\Init\InitializationHandlerConfig;
use Ampache\Config\Init\InitializationHandlerDatabaseUpdate;
use Ampache\Config\Init\InitializationHandlerEnvironment;
use Ampache\Config\Init\InitializationHandlerGetText;
use Ampache\Config\Init\InitializationHandlerGlobals;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Playback\Stream;
use Ampache\Module\System\Cache\ArrayCacheDriver;
use Ampache\Module\Util\EnvironmentInterface;
use Ampache\Module\Util\MusicBrainz\MusicBrainzStatus;
use Ampache\Module\Util\MusicBrainz\ThrottledHttpAdapter;

use function DI\autowire;
use function DI\factory;

use getID3;
use MusicBrainz\MusicBrainz;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Nyholm\Psr7Server\ServerRequestCreatorInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\SimpleCache\CacheInterface;
use Slim\ResponseEmitter;
use SpotifyWebAPI\SpotifyWebAPI;

/**
 * These list contains the crucial services for init as well as all external ones
 */
return [
    ConfigContainerInterface::class => factory(static function (): ConfigContainerInterface {
        return new ConfigContainer(AmpConfig::get_all());
    }),
    getID3::class => autowire(getID3::class),
    MusicBrainz::class => factory(static function (ContainerInterface $c): MusicBrainz {
        // retries can take a minute, so only use them where nobody waits for a page to load.
        $retries = (PHP_SAPI === 'cli' || defined('SSE_OUTPUT')) ? 3 : 0;
        // the one place the server and its throttle are read, so no caller can reach musicbrainz.org by accident
        $brainz = new MusicBrainz(
            new ThrottledHttpAdapter(
                AmpConfig::get('musicbrainz_server'),
                AmpConfig::get_int('musicbrainz_throttle', 100),
                $c->get(MusicBrainzStatus::class),
                $retries,
                // a web server closes a connection that is silent for too long.
                (PHP_SAPI === 'cli') ? 60 : 15
            ),
            AmpConfig::get('musicbrainz_username'),
            AmpConfig::get('musicbrainz_password')
        );
        // the library refuses a version holding a '-', and this factory now runs for every plugin listing
        // the part after the ? can hold a session id, which must not be sent.
        $brainz->setUserAgent('Ampache', explode('-', (string) AmpConfig::get('version', ''))[0], explode('?', Stream::get_base_url())[0]);

        return $brainz;
    }),
    SpotifyWebAPI::class => factory(static function (): SpotifyWebAPI {
        return new SpotifyWebAPI();
    }),
    Init::class => factory(static function (ContainerInterface $c): Init {
        return new Init(
            $c->get(EnvironmentInterface::class),
            [
                $c->get(InitializationHandlerConfig::class),
                $c->get(InitializationHandlerEnvironment::class),
                $c->get(InitializationHandlerDatabaseUpdate::class),
                $c->get(InitializationHandlerAuth::class),
                $c->get(InitializationHandlerGetText::class),
                $c->get(InitializationHandlerGlobals::class),
            ]
        );
    }),
    CacheInterface::class => autowire(ArrayCacheDriver::class),
    Psr17Factory::class => autowire(),
    ResponseFactoryInterface::class => autowire(Psr17Factory::class),
    StreamFactoryInterface::class => autowire(Psr17Factory::class),
    UriFactoryInterface::class => autowire(Psr17Factory::class),
    UploadedFileFactoryInterface::class => autowire(Psr17Factory::class),
    ResponseEmitter::class => autowire(ResponseEmitter::class),
    ServerRequestCreatorInterface::class => autowire(ServerRequestCreator::class),
    ServerRequestFactoryInterface::class => autowire(Psr17Factory::class),
    DatabaseConnectionInterface::class => autowire(DbaDatabaseConnection::class),
];
