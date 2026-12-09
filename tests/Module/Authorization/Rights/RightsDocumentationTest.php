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

namespace Ampache\Module\Authorization\Rights;

use Ampache\Config\ConfigContainer;
use Ampache\Config\Init\InitializationHandlerConfig;
use Ampache\Gui\Preferences\PreferenceHelpCatalog;
use PHPUnit\Framework\TestCase;

class RightsDocumentationTest extends TestCase
{
    private string $dir = '';

    public function testAFileWhoseContentChangedIsRewritten(): void
    {
        $this->createSubject()->write();
        file_put_contents($this->dir . 'rights.html', 'edited by hand', FILE_APPEND);

        self::assertSame(['rights.html'], $this->createSubject()->write());
        self::assertStringNotContainsString('edited by hand', (string) file_get_contents($this->dir . 'rights.html'));
    }

    public function testAFileWithoutAStampReadsAsEmpty(): void
    {
        self::assertSame('', RightsDocumentation::readStamp('# Ampache rights'));
    }

    public function testAGitTreeIsADevBuildUntilItsVersionIsTagged(): void
    {
        $git = 'git -C ' . escapeshellarg($this->dir) . ' -c user.name=test -c user.email=test@example.org ';
        exec($git . 'init -q -b work && ' . $git . 'commit -q --allow-empty -m start 2>&1', $output, $code);
        if ($code !== 0) {
            self::markTestSkipped('git is not available');
        }

        $this->createSubject()->write();
        self::assertMatchesRegularExpression(
            '/^Generated .* UTC from Ampache ' . preg_quote(InitializationHandlerConfig::VERSION, '/') . '~dev, branch work, commit [0-9a-f]+$/',
            RightsDocumentation::readStamp((string) file_get_contents($this->dir . 'RIGHTS.md'))
        );

        exec($git . 'tag ' . escapeshellarg(InitializationHandlerConfig::VERSION));
        unlink($this->dir . 'RIGHTS.md');
        $this->createSubject()->write();
        self::assertStringEndsWith(
            'UTC from Ampache ' . InitializationHandlerConfig::VERSION,
            RightsDocumentation::readStamp((string) file_get_contents($this->dir . 'RIGHTS.md'))
        );
    }

    public function testARunWithNothingChangedKeepsTheFilesAndTheirStamp(): void
    {
        $this->createSubject()->write();
        $release  = 'from Ampache ' . InitializationHandlerConfig::VERSION;
        $markdown = str_replace($release, $release . '~dev, branch old, commit abc1234', (string) file_get_contents($this->dir . 'RIGHTS.md'));
        file_put_contents($this->dir . 'RIGHTS.md', $markdown);

        self::assertSame([], $this->createSubject()->write());
        self::assertSame($markdown, file_get_contents($this->dir . 'RIGHTS.md'));
    }

    public function testBothFilesAreWrittenWithAStamp(): void
    {
        self::assertSame(RightsDocumentation::FILES, $this->createSubject()->write());

        foreach (RightsDocumentation::FILES as $name) {
            // the temporary folder is outside any git tree, like a release archive
            self::assertMatchesRegularExpression(
                '/^Generated \d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC from Ampache ' . preg_quote(InitializationHandlerConfig::VERSION, '/') . '$/',
                RightsDocumentation::readStamp((string) file_get_contents($this->dir . $name))
            );
        }
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rights_docs_' . uniqid() . '/';
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function createSubject(): RightsDocumentation
    {
        $matrix = new RightsMatrix();

        return new RightsDocumentation($matrix, new RightsEvaluator(new ConfigContainer([]), $matrix), new PreferenceHelpCatalog(), $this->dir);
    }
}
