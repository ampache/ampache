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

use DOMDocument;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class XmlCdataTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function valueProvider(): iterable
    {
        yield 'plain' => ['Rock & <Roll>'];
        yield 'closes the section' => ['zz]]><injected/><![CDATA[end'];
        yield 'closes it twice' => [']]>]]>'];
        yield 'nothing' => [''];
    }

    public function testNothingElseWritesASection(): void
    {
        $offenders = [];
        $files     = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(__DIR__ . '/../../../src', FilesystemIterator::SKIP_DOTS)
        );

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'XmlCdata.php') {
                continue;
            }

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) && str_contains($token[1], 'CDATA[')) {
                    $offenders[] = $file->getFilename() . ':' . $token[2];
                }
            }
        }

        static::assertSame([], $offenders, 'Write CDATA sections with XmlCdata::wrap()');
    }

    #[DataProvider('valueProvider')]
    public function testWrapKeepsTheValueAsText(string $value): void
    {
        $document = new DOMDocument();

        static::assertTrue($document->loadXML('<name>' . XmlCdata::wrap($value) . '</name>'));
        static::assertSame($value, $document->documentElement?->textContent);
        static::assertSame(0, $document->getElementsByTagName('injected')->length);
    }
}
