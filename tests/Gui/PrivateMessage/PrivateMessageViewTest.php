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

namespace Ampache\Gui\PrivateMessage;

use Ampache\MockeryTestCase;
use Ampache\Repository\Model\PrivateMessageInterface;

final class PrivateMessageViewTest extends MockeryTestCase
{
    public function testAnHttpsUrlBecomesALinkWithItsQueryEscaped(): void
    {
        $this->assertSame(
            'Open: <a href="https://music.example.com/albums.php?action=show_missing&amp;mbid=abc" target="_blank" rel="noopener noreferrer">https://music.example.com/albums.php?action=show_missing&amp;mbid=abc</a>',
            $this->html('Open: https://music.example.com/albums.php?action=show_missing&mbid=abc')
        );
    }

    public function testAQuoteInsideAUrlCannotLeaveTheHrefAttribute(): void
    {
        $html = $this->html('https://a.example/"onmouseover="alert(1)');

        $this->assertStringNotContainsString('"onmouseover', $html);
        $this->assertStringContainsString('&quot;onmouseover', $html);
    }

    public function testMarkupInTheMessageIsEscapedAndLineBreaksKept(): void
    {
        $this->assertSame("&lt;script&gt;alert(1)&lt;/script&gt;<br />\nline two", $this->html("<script>alert(1)</script>\nline two"));
    }

    public function testOnlyHttpUrlsAreLinked(): void
    {
        $this->assertSame('javascript:alert(1) and /albums.php?x=1', $this->html('javascript:alert(1) and /albums.php?x=1'));
    }

    public function testPunctuationAfterAUrlStaysOutsideTheLink(): void
    {
        $this->assertSame(
            'See <a href="https://a.example/x" target="_blank" rel="noopener noreferrer">https://a.example/x</a>.',
            $this->html('See https://a.example/x.')
        );
    }

    private function html(string $message): string
    {
        $pvmsg = $this->mock(PrivateMessageInterface::class);
        $pvmsg->allows('getMessage')->andReturn($message);

        return (new PrivateMessageView('https://web.example', $pvmsg))->getMessageHtml();
    }
}
