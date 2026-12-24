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

namespace Ampache\Plugin;

use Ampache\Repository\Model\User;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class AmpacheGoogleAnalyticsTest extends TestCase
{
    // "</" is escaped anyway; "<!--<script>" needs the hex flags or it swallows the closing tag
    public function testATrackingIdCannotBreakOutOfTheScript(): void
    {
        $plugin = new AmpacheGoogleAnalytics();
        (new ReflectionProperty(AmpacheGoogleAnalytics::class, 'tracking_id'))->setValue($plugin, '<!--<script>');

        ob_start();
        $plugin->display_on_footer();
        $output = (string) ob_get_clean();

        $this->assertStringNotContainsString('<!--<script', $output);
        $this->assertStringContainsString('gtag(\'config\', "\u003C!--\u003Cscript\u003E");', $output);
    }

    public function testAUniversalAnalyticsIdRendersNoTag(): void
    {
        $user        = $this->createMock(User::class);
        $user->prefs = ['googleanalytics_tracking_id' => 'UA-12345-1'];

        $this->assertFalse(new AmpacheGoogleAnalytics()->load($user));
    }

    // Universal Analytics stopped collecting in 2023, only the GA4 tag records anything
    public function testFooterLoadsTheGa4Tag(): void
    {
        $plugin = new AmpacheGoogleAnalytics();
        (new ReflectionProperty(AmpacheGoogleAnalytics::class, 'tracking_id'))->setValue($plugin, 'G-ABC123');

        ob_start();
        $plugin->display_on_footer();
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('https://www.googletagmanager.com/gtag/js?id=G-ABC123', $output);
        $this->assertStringContainsString('gtag(\'config\', "G-ABC123");', $output);
        $this->assertStringNotContainsString('analytics.js', $output);
    }
}
