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

namespace Ampache\Gui\Playback;

use PHPUnit\Framework\TestCase;

class LocalplayNowPlayingViewTest extends TestCase
{
    public function testAPlayingSongShowsItsLabelAndTimeline(): void
    {
        $html = new LocalplayNowPlayingView(['state' => 'play', 'track_title' => '<b>', 'track_artist' => 'A', 'elapsed' => 61.4, 'duration' => 125.0])->render();

        self::assertStringContainsString('A - &lt;b&gt;', $html);
        self::assertStringContainsString('1:01 / 2:05', $html);
        self::assertStringContainsString('lp-np-seek', $html);
    }

    public function testASongWithoutADurationHasNoTimeline(): void
    {
        $html = new LocalplayNowPlayingView(['state' => 'play', 'track_title' => 'radio'])->render();

        self::assertStringNotContainsString('lp-np-seek', $html);
    }
}
