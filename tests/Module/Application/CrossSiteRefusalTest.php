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

namespace Ampache\Module\Application;

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;

/**
 * Actions that change something do nothing when another site sends the request.
 */
class CrossSiteRefusalTest extends MockeryTestCase
{
    private mixed $referer = null;
    private mixed $webPath = null;

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function actions(): iterable
    {
        foreach ([
            Admin\Mail\SendMailAction::class,
            Admin\License\EditAction::class,
            Admin\Modules\UpgradePluginAction::class,
            Admin\System\WriteConfigAction::class,
            Admin\Shout\EditShoutAction::class,
            Album\UpdateDiskFromTagsAction::class,
            Album\UpdateFromTagsAction::class,
            Art\ClearArtAction::class,
            Art\SelectArtAction::class,
            Art\UploadArtAction::class,
            Artist\UpdateFromMusicBrainzAction::class,
            Artist\UpdateFromTagsAction::class,
            DemocraticPlayback\DeleteAction::class,
            LocalPlay\AddInstanceAction::class,
            LocalPlay\UpdateInstanceAction::class,
            Playlist\RefreshPlaylistAction::class,
            PlaylistFolder\SetSortOrderAction::class,
            Podcast\UpdateFromFeedAction::class,
            Search\SaveAsPlaylistAction::class,
            Search\SaveAsSmartPlaylistAction::class,
            Share\ExternalShareAction::class,
            SmartPlaylist\RefreshPlaylistAction::class,
            SmartPlaylist\UpdatePlaylistAction::class,
            Song\UpdateFromTagsAction::class,
            Update\ClearAction::class,
            Update\UpdateAction::class,
            Update\UpdatePluginsAction::class,
        ] as $class) {
            yield $class => [$class];
        }
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('actions')]
    public function testARequestFromAnotherSiteIsRefused(string $class): void
    {
        $_SERVER['HTTP_REFERER'] = 'https://evil.example/page';

        // nothing is injected, so reaching any dependency would fail differently
        $reflection = new ReflectionClass($class);
        $action     = $reflection->newInstanceWithoutConstructor();
        $method     = $reflection->hasMethod('handle') ? $reflection->getMethod('handle') : $reflection->getMethod('run');

        $this->expectException(AccessDeniedException::class);

        $method->invoke($action, $this->mock(ServerRequestInterface::class), $this->mock(GuiGatekeeperInterface::class));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->referer = $_SERVER['HTTP_REFERER'] ?? null;
        $this->webPath = AmpConfig::get('web_path');
        AmpConfig::set('web_path', 'https://music.example', true);
    }

    protected function tearDown(): void
    {
        AmpConfig::set('web_path', $this->webPath, true);
        if ($this->referer === null) {
            unset($_SERVER['HTTP_REFERER']);
        } else {
            $_SERVER['HTTP_REFERER'] = $this->referer;
        }

        parent::tearDown();
    }
}
