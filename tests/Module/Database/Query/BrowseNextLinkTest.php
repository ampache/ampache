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

declare(strict_types=1);

namespace Ampache\Module\Database\Query;

use Ampache\Gui\Browse\ListRenderer\BrowseListRendererLocatorInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Util\AjaxUriRetrieverInterface;

class BrowseNextLinkTest extends MockeryTestCase
{
    public function testABatchWithMoreAfterItLinksToTheNextOne(): void
    {
        self::assertStringContainsString('&start=25&', $this->nextLink(0, 25, 50));
    }

    // an album page lists all its songs with offset 0; a More link there reloaded the same list for ever
    public function testAListShownWholeHasNoMoreLink(): void
    {
        self::assertSame('', $this->nextLink(0, 0, 7));
    }

    public function testTheLastBatchHasNoMoreLink(): void
    {
        self::assertSame('', $this->nextLink(25, 25, 50));
    }

    private function nextLink(int $start, int $offset, int $total): string
    {
        $browse = new Browse(
            $this->createMock(AjaxUriRetrieverInterface::class),
            $this->createMock(BrowseListRendererLocatorInterface::class),
            0,
            false
        );
        $browse->set_type('song');
        $browse->set_simple_browse(true);
        $browse->set_start($start);
        $browse->set_offset($offset);
        $browse->set_total($total);

        ob_start();
        $browse->show_next_link();

        return (string) ob_get_clean();
    }
}
