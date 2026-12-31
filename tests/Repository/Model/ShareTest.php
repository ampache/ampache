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

namespace Ampache\Repository\Model;

use Ampache\Config\AmpConfig;
use Ampache\Module\Database\Exception\QueryFailedException;
use Ampache\Repository\ShareRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class ShareTest extends TestCase
{
    private ContainerInterface&MockObject $dic;
    private ShareRepositoryInterface&MockObject $shareRepository;

    public function testBuildCacheSkipsAnEmptyList(): void
    {
        $this->shareRepository->expects(static::never())
            ->method('getRowsByIds');

        self::assertFalse(Share::build_cache([]));
    }

    public function testBuildCacheWarmsTheCacheFromTheRepository(): void
    {
        AmpConfig::set('memory_cache', true, true);

        $this->shareRepository->expects(static::once())
            ->method('getRowsByIds')
            ->with([666])
            ->willReturn([['id' => 666, 'object_type' => 'song']]);

        self::assertTrue(Share::build_cache([666]));
    }

    public function testGetUrlEncodesTheSecret(): void
    {
        self::assertStringEndsWith(
            '/share.php?id=666&secret=%22%3E%3Cscript%3E%26x%3D1',
            Share::get_url(666, '"><script>&x=1')
        );
    }

    /**
     * Sharing a private list is the whole point of the link: the visitor on the other end has no account, so
     * asking whether they may see the list would refuse every one of them.
     */
    public function testIsValidKeepsWorkingForAPrivatePlaylist(): void
    {
        AmpConfig::set('share', true, true);

        $private = $this->createMock(Playlist::class);
        // the tell that the wrong question is gone: a private list answers no here and is served anyway
        $private->method('isVisible')->willReturn(false);
        $this->bootLoader($private);

        $subject                 = new Share();
        $subject->id             = 666;
        $subject->object_type    = 'playlist';
        $subject->object_id      = 42;
        $subject->expire_days    = 0;
        $subject->max_counter    = 0;
        $subject->allow_stream   = false;
        $subject->allow_download = false;

        self::assertTrue($subject->is_valid('', ''));
    }

    /**
     * A link handed out before a takedown has to stop working with it. The visitor has no account, so the
     * withdrawal is read off the item rather than from whoever is on the other end.
     */
    public function testIsValidRefusesAShareWhoseObjectWasWithdrawn(): void
    {
        AmpConfig::set('share', true, true);

        $withdrawn = $this->createMock(Album::class);
        $withdrawn->method('isEnabled')->willReturn(false);
        $this->bootLoader($withdrawn);

        $subject                 = new Share();
        $subject->id             = 666;
        $subject->object_type    = 'album';
        $subject->object_id      = 42;
        $subject->expire_days    = 0;
        $subject->max_counter    = 0;
        $subject->allow_stream   = false;
        $subject->allow_download = false;

        self::assertFalse($subject->is_valid('', ''));
    }

    /**
     * The secret is compared with `hash_equals()`; a wrong guess must fail even when both the stored secret and
     * the guess are "magic hash" shaped (`0e` followed only by digits), which PHP's loose `!=` treats as equal
     * numbers rather than as the different strings they are
     */
    public function testIsValidRefusesAWrongSecretEvenWhenBothAreMagicHashShaped(): void
    {
        AmpConfig::set('share', true, true);

        $subject                 = new Share();
        $subject->id             = 666;
        $subject->object_type    = 'song';
        $subject->object_id      = 42;
        $subject->secret         = '0e123456';
        $subject->expire_days    = 0;
        $subject->max_counter    = 0;
        $subject->allow_stream   = false;
        $subject->allow_download = false;

        $this->bootLoader(null);

        self::assertFalse($subject->is_valid('0e000000', ''));
        self::assertTrue($subject->is_valid('0e123456', ''));
    }

    /**
     * Rows stored before the secret was encoded still hold it raw in `public_url`
     */
    public function testShowActionButtonsEscapesTheStoredUrl(): void
    {
        $user         = $this->createMock(User::class);
        $user->method('has_access')->willReturn(true);
        $GLOBALS['user'] = $user;

        $subject                 = new Share();
        $subject->id             = 666;
        $subject->user           = 1;
        $subject->allow_download = true;
        $subject->public_url     = 'http://localhost/share.php?id=666&secret="><script>';

        ob_start();
        $subject->show_action_buttons();
        $output = (string) ob_get_clean();

        self::assertStringNotContainsString('<script>', $output);
        self::assertStringContainsString('secret=&quot;&gt;&lt;script&gt;&amp;action=download', $output);
    }

    public function testUpdateAppliesTheDataAndPersists(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);

        $subject = new Share();

        $subject->id          = 666;
        $subject->user        = 42;
        $subject->description = 'old-description';

        $this->shareRepository->expects(static::once())
            ->method('update')
            ->with($subject, $user);

        self::assertTrue(
            $subject->update(
                [
                    'max_counter' => '42',
                    'expire' => '7',
                    'allow_stream' => '1',
                    'allow_download' => '0',
                    'description' => 'new-description',
                ],
                $user
            )
        );

        // the request data arrives as strings, so the model is what gives them their real types
        self::assertSame(42, $subject->max_counter);
        self::assertSame(7, $subject->expire_days);
        self::assertTrue($subject->allow_stream);
        self::assertFalse($subject->allow_download);
        self::assertSame('new-description', $subject->description);
    }

    public function testUpdateKeepsTheCurrentDescriptionWhenNoneIsSupplied(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);

        $subject = new Share();

        $subject->id          = 666;
        $subject->user        = 42;
        $subject->description = 'old-description';

        $this->shareRepository->expects(static::once())
            ->method('update');

        self::assertTrue(
            $subject->update(
                [
                    'max_counter' => '0',
                    'expire' => '0',
                    'allow_stream' => '0',
                    'allow_download' => '0',
                ],
                $user
            )
        );

        self::assertSame('old-description', $subject->description);
    }

    /**
     * A non-owner, non-manager update must not reach the repository at all -- it was previously sent through
     * unchanged and reported success even though the statement's own ownership scoping silently wrote nothing
     */
    public function testUpdateRefusesANonOwnerWithoutWritingAnything(): void
    {
        $user = $this->createMock(User::class);
        $user->method('has_access')->willReturn(false);
        $user->method('getId')->willReturn(99);

        $subject       = new Share();
        $subject->id   = 666;
        $subject->user = 42;

        $this->shareRepository->expects(static::never())
            ->method('update');

        self::assertFalse(
            $subject->update(
                [
                    'max_counter' => '42',
                    'expire' => '7',
                    'allow_stream' => '1',
                    'allow_download' => '1',
                    'description' => 'some-description',
                ],
                $user
            )
        );
    }

    public function testUpdateReturnsFalseIfTheWriteFailed(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);

        $subject = new Share();

        $subject->id   = 666;
        $subject->user = 42;

        $this->shareRepository->expects(static::once())
            ->method('update')
            ->willThrowException(new QueryFailedException('some-error'));

        self::assertFalse(
            $subject->update(
                [
                    'max_counter' => '42',
                    'expire' => '7',
                    'allow_stream' => '1',
                    'allow_download' => '1',
                    'description' => 'some-description',
                ],
                $user
            )
        );
    }

    protected function setUp(): void
    {
        $this->shareRepository = $this->createMock(ShareRepositoryInterface::class);
        $this->dic             = $this->createMock(ContainerInterface::class);

        $this->dic->method('get')
            ->willReturnMap([
                [ShareRepositoryInterface::class, $this->shareRepository],
                [LoggerInterface::class, $this->createMock(LoggerInterface::class)],
            ]);

        // the model reaches its repository through the `global $dic` bridge; phpunit.xml sets
        // backupGlobals so the real container is restored after every test
        $GLOBALS['dic'] = $this->dic;
    }

    private function bootLoader(?object $item): void
    {
        $loader = $this->createMock(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturn($item);

        // `debug_event()` reaches the same container, so it cannot all resolve to the loader
        $dic = $this->createMock(ContainerInterface::class);
        $dic->method('get')->willReturnCallback(
            fn(string $id): object => ($id === LibraryItemLoaderInterface::class)
                ? $loader
                : $this->createMock(LoggerInterface::class)
        );

        $GLOBALS['dic'] = $dic;
    }
}
