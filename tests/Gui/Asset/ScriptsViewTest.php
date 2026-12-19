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

namespace Ampache\Gui\Asset;

use Ampache\MockeryTestCase;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Module\Util\EnvironmentInterface;
use Override;

/**
 * The page reads the vite manifest itself: a broken or partial build must leave the page without its bundle,
 * never take the page down with it.
 */
class ScriptsViewTest extends MockeryTestCase
{
    private string $manifest;
    private mixed $previousDic = null;

    public function testABuildWithoutTheMainEntryHasNoUrl(): void
    {
        file_put_contents($this->manifest, '{"src/js/other.js": {"file": "assets/other-1.js"}}');

        $this->assertNull($this->subject('http://localhost/ampache')->getEntrypointUrl());
    }

    public function testAManifestThatIsNotAnObjectHasNoUrl(): void
    {
        foreach (['"abc"', '[]', '42', '{"src/js/main.js": "assets/main-1.js"}', '{"src/js/main.js": {"file": 5}}'] as $json) {
            file_put_contents($this->manifest, $json);

            $this->assertNull($this->subject('http://localhost/ampache')->getEntrypointUrl(), $json);
        }
    }

    public function testAMissingManifestHasNoUrl(): void
    {
        $this->assertNull($this->subject('http://localhost/ampache')->getEntrypointUrl());
    }

    public function testAnUnreadableManifestHasNoUrl(): void
    {
        file_put_contents($this->manifest, '{"src/js/main.js": ');

        $this->assertNull($this->subject('http://localhost/ampache')->getEntrypointUrl());
    }

    public function testTheEntryIsServedFromDistUnderTheWebPath(): void
    {
        file_put_contents($this->manifest, '{"src/js/main.js": {"file": "assets/main-AbC1.js", "isEntry": true}}');

        $this->assertSame('http://localhost/ampache/dist/assets/main-AbC1.js', $this->subject('http://localhost/ampache')->getEntrypointUrl());
        // a relative web path gives a relative url, which the browser resolves against the page itself
        $this->assertSame('/dist/assets/main-AbC1.js', $this->subject('')->getEntrypointUrl());
    }

    #[Override]
    protected function setUp(): void
    {
        // debug_event() logs through the container when there is one; the invalid json case must not need it
        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = null;
        $this->manifest    = sys_get_temp_dir() . '/ampache-vite-manifest-' . bin2hex(random_bytes(6)) . '.json';
    }

    #[Override]
    protected function tearDown(): void
    {
        if (is_file($this->manifest)) {
            unlink($this->manifest);
        }

        $GLOBALS['dic'] = $this->previousDic;
    }

    private function subject(string $webPath): ScriptsView
    {
        return new ScriptsView(
            $this->mock(EnvironmentInterface::class),
            $webPath,
            $this->mock(AjaxUriRetrieverInterface::class),
            $this->manifest,
        );
    }
}
