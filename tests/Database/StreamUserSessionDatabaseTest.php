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
use Ampache\Module\Playback\Stream;
use Ampache\Repository\Model\User;

/**
 * An api download url names its user through a stream session, so the play action can tell who is asking.
 */
class StreamUserSessionDatabaseTest extends DatabaseTestCase
{
    public function testTheSessionOfTheBaseUrlIsBoundWithoutBeingRepeated(): void
    {
        AmpConfig::set_by_array(['use_auth' => true, 'require_session' => true], true);

        $user           = new User();
        $user->username = 'manager';

        // no stream token, so the base url carries this very session
        self::assertSame('', Stream::get_user_session_param($user));
        self::assertSame('manager', self::$pdo->query("SELECT `username` FROM `session` WHERE `id` = '" . Stream::get_session() . "'")->fetchColumn());
    }

    public function testTheStreamSessionIsBoundToTheUserAndGoesInTheUrlWhenTheBaseUrlHasNone(): void
    {
        AmpConfig::set_by_array(['use_auth' => true, 'require_session' => false], true);

        $user           = new User();
        $user->username = 'manager';

        $param = Stream::get_user_session_param($user);

        self::assertStringStartsWith('&ssid=', $param);
        $session = substr($param, strlen('&ssid='));
        self::assertSame('manager', self::$pdo->query("SELECT `username` FROM `session` WHERE `id` = '" . $session . "'")->fetchColumn());
    }

    protected function tearDown(): void
    {
        AmpConfig::set_by_array(['use_auth' => false, 'require_session' => false], true);
    }
}
