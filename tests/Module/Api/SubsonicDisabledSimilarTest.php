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

namespace Ampache\Module\Api;

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\OpenSubsonic\Handler\BrowsingHandler as OpenSubsonicBrowsingHandler;
use Ampache\Module\Api\OpenSubsonic\MusicFolderResolverInterface as OpenSubsonicMusicFolderResolverInterface;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic\SonicAnalysisPluginResolverInterface;
use Ampache\Module\Api\Subsonic\Handler\BrowsingHandler;
use Ampache\Module\Api\Subsonic\MusicFolderResolverInterface;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Database\Query\Random;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\FolderRepositoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\SongRepositoryInterface;

/**
 * With `show_similar` off, `getSimilarSongs` answers code 30 (feature not supported) rather than generic code 0, which reads as a crash.
 */
class SubsonicDisabledSimilarTest extends MockeryTestCase
{
    public function testOpenSubsonicAnswersFeatureNotSupportedWhenSimilarIsOff(): void
    {
        $responseHandler = $this->mock(OpenSubsonicResponseHandlerInterface::class);
        $responseHandler->shouldReceive('errorOutput')->once()->with([], OpenSubsonic_Api::SSERROR_APIVERSION_SERVER, 'getsimilarsongs');

        $subject = new OpenSubsonicBrowsingHandler(
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(ArtistRepositoryInterface::class),
            $this->mock(FolderRepositoryInterface::class),
            $this->mock(OpenSubsonicMusicFolderResolverInterface::class),
            $this->mock(OpenSubsonic_Json_Data::class),
            $this->mock(OpenSubsonic_Xml_Data::class),
            $this->mock(Random::class),
            $responseHandler,
            $this->mock(SongRepositoryInterface::class),
            $this->mock(SonicAnalysisPluginResolverInterface::class),
            $this->createStub(StatsListBuilderInterface::class),
        );

        $this->withSimilarOff(fn() => $subject->getsimilarsongs([], $this->mock(User::class)));
    }

    public function testSubsonicAnswersFeatureNotSupportedWhenSimilarIsOff(): void
    {
        $responseHandler = $this->mock(SubsonicResponseHandlerInterface::class);
        $responseHandler->shouldReceive('errorOutput')->once()->with([], Subsonic_Api::SSERROR_APIVERSION_SERVER, 'getsimilarsongs');

        $subject = new BrowsingHandler(
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(ArtistRepositoryInterface::class),
            $this->mock(FolderRepositoryInterface::class),
            $this->mock(MusicFolderResolverInterface::class),
            $this->mock(Random::class),
            $responseHandler,
            $this->mock(SongRepositoryInterface::class),
            $this->mock(Subsonic_Json_Data::class),
            $this->mock(Subsonic_Xml_Data::class),
            $this->createStub(StatsListBuilderInterface::class),
        );

        $this->withSimilarOff(fn() => $subject->getsimilarsongs([], $this->mock(User::class)));
    }

    private function withSimilarOff(callable $call): void
    {
        $previous = AmpConfig::get('show_similar');
        AmpConfig::set('show_similar', false, true);

        try {
            $call();
        } finally {
            AmpConfig::set('show_similar', $previous, true);
        }
    }
}
