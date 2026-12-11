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
 */

namespace Ampache\Module\Util;

use Ampache\Config\AmpConfig;
use Ampache\Module\Catalog\Catalog_local;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class UploadTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function filenameDataProvider(): array
    {
        return [
            'a plain name is untouched' => ['song.mp3', 'song.mp3'],
            'spaces and unicode survive' => ['Will Atkinson - Victims.mp3', 'Will Atkinson - Victims.mp3'],
            'relative traversal' => ['../../../../tmp/pwned.mp3', 'pwned.mp3'],
            'absolute path' => ['/etc/cron.d/pwned.mp3', 'pwned.mp3'],
            'windows separators' => ['..\\..\\windows\\pwned.mp3', 'pwned.mp3'],
            'mixed separators' => ['../foo\\bar/pwned.mp3', 'pwned.mp3'],
            'a bare traversal segment leaves nothing usable' => ['../..', '..'],
            'empty stays empty' => ['', ''],
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFoldersOutsideTheCatalog(): iterable
    {
        yield 'up through a real folder' => ['sub/../..'];
        yield 'up twice' => ['../..'];
        yield 'a link that leads out' => ['way-out'];
        yield 'a file through a link that leads out' => ['way-out/..'];
        yield 'a folder that is not there' => ['missing'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFoldersThatStayAtTheRoot(): iterable
    {
        yield 'no folder' => [''];
        yield 'zero' => ['0'];
        yield 'the parent' => ['..'];
    }

    /**
     * @return iterable<string, array{int, string, int}>
     */
    public static function provideRefusedFiles(): iterable
    {
        yield 'no upload catalog' => [0, 'song.mp3', 0];
        yield 'a script' => [1, 'shell.php', 0];
        yield 'a script behind a song extension' => [1, 'song.mp3.php', 0];
        yield 'no extension' => [1, 'song', 0];
        yield 'an upload php gave up on' => [1, 'song.mp3', UPLOAD_ERR_INI_SIZE];
    }

    /**
     * @return iterable<string, array{bool, int, int, bool}>
     */
    public static function provideUploadRights(): iterable
    {
        yield 'uploads off' => [false, 100, 25, false];
        yield 'a guest below the default level' => [true, 5, 25, false];
        yield 'a user at the default level' => [true, 25, 25, true];
        yield 'a user below a raised level' => [true, 25, 50, false];
        yield 'a content manager at a raised level' => [true, 50, 50, true];
    }

    public function testAddToCatalogRefusesAnUploadFromNoUser(): void
    {
        $catalog = $this->createMock(Catalog_local::class);
        $catalog->expects(self::never())->method('add_file');

        self::assertFalse(Upload::add_to_catalog($catalog, '/tmp', '/tmp/song.mp3', [], 0));
    }

    #[DataProvider('provideUploadRights')]
    public function testCanUploadNeedsUploadsOnAndTheConfiguredLevel(bool $allowUpload, int $access, int $level, bool $expected): void
    {
        $user         = $this->createStub(User::class);
        $user->access = $access;

        AmpConfig::set('allow_upload', $allowUpload, true);
        AmpConfig::set('upload_access_level', $level, true);

        try {
            self::assertSame($expected, Upload::can_upload($user));
        } finally {
            AmpConfig::set('allow_upload', false, true);
            AmpConfig::set('upload_access_level', 25, true);
        }
    }

    #[DataProvider('provideRefusedFiles')]
    public function testCheckRefusesAFileBeforeEverLookingForTheCatalog(int $catalogId, string $name, int $error): void
    {
        AmpConfig::set('catalog_file_pattern', 'mp3|ogg|flac', true);
        $_FILES['upl'] = ['name' => $name, 'error' => $error];

        try {
            self::assertNull(Upload::check($catalogId));
        } finally {
            unset($_FILES['upl']);
        }
    }

    public function testCheckTargetDirAllowsARealSubdirectory(): void
    {
        $catalogDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ampache-upload-test-' . bin2hex(random_bytes(8));
        $subDir     = $catalogDir . DIRECTORY_SEPARATOR . 'sub';
        mkdir($subDir, 0777, true);

        try {
            $_POST['folder'] = 'sub';

            self::assertSame(realpath($subDir), Upload::check_target_dir($catalogDir));
        } finally {
            unset($_POST['folder']);
            rmdir($subDir);
            rmdir($catalogDir);
        }
    }

    public function testCheckTargetDirFollowsALinkThatStaysInsideTheCatalog(): void
    {
        $catalogDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ampache-upload-test-' . bin2hex(random_bytes(8));
        mkdir($catalogDir . DIRECTORY_SEPARATOR . 'sub', 0777, true);
        symlink($catalogDir . DIRECTORY_SEPARATOR . 'sub', $catalogDir . DIRECTORY_SEPARATOR . 'alias');

        try {
            $_POST['folder'] = 'alias';

            self::assertSame(realpath($catalogDir . DIRECTORY_SEPARATOR . 'sub'), Upload::check_target_dir($catalogDir));
        } finally {
            unset($_POST['folder']);
            unlink($catalogDir . DIRECTORY_SEPARATOR . 'alias');
            rmdir($catalogDir . DIRECTORY_SEPARATOR . 'sub');
            rmdir($catalogDir);
        }
    }

    #[DataProvider('provideFoldersOutsideTheCatalog')]
    public function testCheckTargetDirRefusesAFolderThatLeavesTheCatalog(string $folder): void
    {
        $base       = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ampache-upload-test-' . bin2hex(random_bytes(8));
        $catalogDir = $base . DIRECTORY_SEPARATOR . 'catalog';
        mkdir($catalogDir . DIRECTORY_SEPARATOR . 'sub', 0777, true);
        mkdir($base . DIRECTORY_SEPARATOR . 'outside');
        symlink($base . DIRECTORY_SEPARATOR . 'outside', $catalogDir . DIRECTORY_SEPARATOR . 'way-out');

        try {
            $_POST['folder'] = $folder;

            self::assertNull(Upload::check_target_dir($catalogDir));
        } finally {
            unset($_POST['folder']);
            unlink($catalogDir . DIRECTORY_SEPARATOR . 'way-out');
            rmdir($base . DIRECTORY_SEPARATOR . 'outside');
            rmdir($catalogDir . DIRECTORY_SEPARATOR . 'sub');
            rmdir($catalogDir);
            rmdir($base);
        }
    }

    /**
     * A sibling directory that merely starts with the catalog path (`/mnt/music-private` vs `/mnt/music`) must be
     * refused; the old `str_contains()` check accepted it because it is not anchored to a real parent directory.
     */
    public function testCheckTargetDirRefusesASiblingDirectoryThatOnlySharesAPrefix(): void
    {
        $base       = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ampache-upload-test-' . bin2hex(random_bytes(8));
        $catalogDir = $base . '-music';
        $siblingDir = $base . '-music-private';
        mkdir($catalogDir, 0777, true);
        mkdir($siblingDir, 0777, true);

        try {
            $_POST['folder'] = '..' . DIRECTORY_SEPARATOR . basename($siblingDir);

            self::assertNull(Upload::check_target_dir($catalogDir));
        } finally {
            unset($_POST['folder']);
            rmdir($catalogDir);
            rmdir($siblingDir);
        }
    }

    #[DataProvider('provideFoldersThatStayAtTheRoot')]
    public function testCheckTargetDirSendsAnEmptyFolderToTheCatalogRoot(string $folder): void
    {
        $catalogDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ampache-upload-test-' . bin2hex(random_bytes(8));
        mkdir($catalogDir);

        try {
            $_POST['folder'] = $folder;

            self::assertSame(realpath($catalogDir), Upload::check_target_dir($catalogDir));
        } finally {
            unset($_POST['folder']);
            rmdir($catalogDir);
        }
    }

    public function testCheckTargetPathRefusesANameAlreadyInTheCatalog(): void
    {
        $existing = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ampache-upload-test-' . bin2hex(random_bytes(8)) . '.mp3';
        touch($existing);

        try {
            self::assertNull(Upload::check_target_path($existing));
            self::assertSame($existing . '.new', Upload::check_target_path($existing . '.new'));
        } finally {
            unlink($existing);
        }
    }

    /**
     * The name is joined onto the catalog directory, so a name carrying a path would write outside the catalog.
     */
    #[DataProvider('filenameDataProvider')]
    public function testCleanFilenameKeepsOnlyTheName(string $given, string $expected): void
    {
        self::assertSame($expected, Upload::clean_filename($given));
    }

    public function testGetRootCreatesOneFolderPerUserWhenUploadSubdirIsOn(): void
    {
        $catalogDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ampache-upload-test-' . bin2hex(random_bytes(8));
        mkdir($catalogDir);

        $catalog = $this->createMock(Catalog_local::class);
        $catalog->method('get_path')->willReturn($catalogDir);

        AmpConfig::set('upload_subdir', true, true);

        try {
            $expected = realpath($catalogDir) . DIRECTORY_SEPARATOR . 'alice';

            self::assertSame($expected, Upload::get_root($catalog, 'alice'));
            self::assertDirectoryExists($expected);
            // the second upload finds the folder the first one made
            self::assertSame($expected, Upload::get_root($catalog, 'alice'));
            self::assertSame(['alice'], array_values(array_diff((array) scandir($catalogDir), ['.', '..'])));
        } finally {
            AmpConfig::set('upload_subdir', false, true);
            rmdir($catalogDir . DIRECTORY_SEPARATOR . 'alice');
            rmdir($catalogDir);
        }
    }

    /**
     * realpath('') is the working directory, so an empty root sent uploads and the upload browser to the web root.
     */
    public function testGetRootRefusesACatalogWhosePathIsMissing(): void
    {
        $catalog = $this->createMock(Catalog_local::class);
        $catalog->method('get_path')->willReturn(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ampache-upload-missing-' . bin2hex(random_bytes(8)));

        self::assertNull(Upload::get_root($catalog, 'admin'));
    }

    public function testGetRootRefusesAnUploadWithNoUsernameWhenUploadSubdirIsOn(): void
    {
        $catalog = $this->createMock(Catalog_local::class);
        $catalog->method('get_path')->willReturn(sys_get_temp_dir());

        AmpConfig::set('upload_subdir', true, true);

        try {
            // without a name the upload would land in the root that every user's folder sits in
            self::assertNull(Upload::get_root($catalog, ''));
            self::assertNull(Upload::get_root($catalog, '0'));
        } finally {
            AmpConfig::set('upload_subdir', false, true);
        }
    }

    public function testGetRootReturnsTheResolvedCatalogPath(): void
    {
        $catalog = $this->createMock(Catalog_local::class);
        $catalog->method('get_path')->willReturn(sys_get_temp_dir());

        AmpConfig::set('upload_subdir', false, true);

        self::assertSame(realpath(sys_get_temp_dir()), Upload::get_root($catalog, 'admin'));
    }

    /**
     * A false from add_to_catalog() hands the file to rerror(), which is what takes it back out of the catalog
     */
    #[RunInSeparateProcess]
    public function testRerrorDeletesTheRefusedFileAndAnswersWithAnError(): void
    {
        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ampache-upload-test-' . bin2hex(random_bytes(8)) . '.mp3';
        touch($file);

        $_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
        $this->expectOutputString('{"status":"error"}');
        ob_start();

        try {
            self::assertFalse(Upload::rerror($file));
            self::assertFileDoesNotExist($file);
            self::assertSame(500, http_response_code());
        } finally {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    /**
     * `%FILE%` is a client-chosen filename substituted straight into an admin-configured shell command;
     * unescaped, a filename carrying shell metacharacters runs arbitrary commands as the web server user
     */
    public function testUploadScriptEscapesShellMetacharactersInTheFilename(): void
    {
        $targetdir = sys_get_temp_dir();
        $marker    = $targetdir . DIRECTORY_SEPARATOR . 'ampache-upload-script-test-' . bin2hex(random_bytes(8));
        $payload   = 'song.mp3; touch ' . escapeshellarg($marker) . ' #';

        AmpConfig::set('allow_upload_scripts', true, true);
        AmpConfig::set('upload_script', 'echo %FILE%', true);

        try {
            Upload::upload_script($targetdir, $payload);

            self::assertFileDoesNotExist($marker);
        } finally {
            AmpConfig::set('allow_upload_scripts', false, true);
            AmpConfig::set('upload_script', '', true);
            if (file_exists($marker)) {
                unlink($marker);
            }
        }
    }

    public function testUploadScriptRunsInTheTargetFolderOnlyWhenScriptsAreAllowed(): void
    {
        $targetdir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ampache-upload-test-' . bin2hex(random_bytes(8));
        mkdir($targetdir);
        $marker = $targetdir . DIRECTORY_SEPARATOR . 'ran';
        $cwd    = (string) getcwd();

        AmpConfig::set('upload_script', 'echo %FILE% > ran', true);

        try {
            AmpConfig::set('allow_upload_scripts', false, true);
            Upload::upload_script($targetdir, $targetdir . DIRECTORY_SEPARATOR . 'song.mp3');
            self::assertFileDoesNotExist($marker);

            AmpConfig::set('allow_upload_scripts', true, true);
            Upload::upload_script($targetdir, $targetdir . DIRECTORY_SEPARATOR . 'song.mp3');
            self::assertSame($targetdir . DIRECTORY_SEPARATOR . 'song.mp3', trim((string) file_get_contents($marker)));
        } finally {
            chdir($cwd);
            AmpConfig::set('allow_upload_scripts', false, true);
            AmpConfig::set('upload_script', '', true);
            if (file_exists($marker)) {
                unlink($marker);
            }
            rmdir($targetdir);
        }
    }
}
