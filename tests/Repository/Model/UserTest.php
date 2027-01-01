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
use Ampache\Module\Art\Art;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\User\Authorization\UserKeyGeneratorInterface;
use Ampache\Repository\ImageRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class UserTest extends TestCase
{
    private ContainerInterface&MockObject $dic;
    private ImageRepositoryInterface&MockObject $imageRepository;
    private UserKeyGeneratorInterface&MockObject $userKeyGenerator;
    private UserRepositoryInterface&MockObject $userRepository;

    /**
     * @return list<array{0: string}>
     */
    public static function pathLikeUsernameProvider(): array
    {
        return [
            ['../../../../etc'],
            ['a/b'],
            ['a\\b'],
            ['.'],
            ['..'],
        ];
    }

    public function testBuildCacheSkipsAnEmptyList(): void
    {
        $this->userRepository->expects(static::never())
            ->method('getRowsByIds');

        self::assertFalse(User::build_cache([]));
    }

    public function testBuildCacheWarmsTheCacheFromTheRepository(): void
    {
        AmpConfig::set('memory_cache', true, true);

        $this->userRepository->expects(static::once())
            ->method('getRowsByIds')
            ->with([666])
            ->willReturn([['id' => 666, 'username' => 'some-user']]);

        $this->imageRepository->expects(static::once())
            ->method('getRowsByObjectIds')
            ->with([666], 'user')
            ->willReturn([]);

        self::assertTrue(User::build_cache([666]));
    }

    public function testCreateDoesNotLookUpAnEmptyEmail(): void
    {
        // every account left without an email matched, so a second one without email was refused
        AmpConfig::set('user_name_filter', 'some-user', true);

        $this->userRepository->expects(static::never())
            ->method('idByEmail');

        self::assertSame(
            0,
            User::create('some-user', 'Full Name', '', '', 'password', AccessLevelEnum::USER)
        );
    }

    #[DataProvider('pathLikeUsernameProvider')]
    public function testCreateRejectsAUsernameThatCarriesAPathSegment(string $username): void
    {
        // the name becomes a directory under the upload catalog, so a path segment must never reach the disk
        $this->userRepository->expects(static::never())
            ->method('idByUsername');

        self::assertSame(
            0,
            User::create($username, 'Full Name', 'user@example.com', '', 'password', AccessLevelEnum::USER)
        );
    }

    public function testMayChangePreferencesKeepsTheSharedGuestRowForAdmins(): void
    {
        $guest         = new User();
        $guest->id     = User::INTERNAL_SYSTEM_USER_ID;
        $guest->access = AccessLevelEnum::USER->value;

        $admin         = new User();
        $admin->id     = User::INTERNAL_SYSTEM_USER_ID;
        $admin->access = AccessLevelEnum::ADMIN->value;

        $account         = new User();
        $account->id     = 42;
        $account->access = AccessLevelEnum::USER->value;

        // every visitor of an install without login is the guest, so one of them choosing would choose for all
        static::assertFalse($guest->mayChangePreferences());
        static::assertTrue($admin->mayChangePreferences());
        static::assertTrue($account->mayChangePreferences());
    }

    public function testRevokeSessionsDropsEverySessionTheUserHolds(): void
    {
        $user           = new User();
        $user->username = 'some-user';

        $this->userRepository->expects(static::once())
            ->method('deleteSessions')
            ->with('some-user');

        $user->revokeSessions();
    }

    public function testUpdatePasswordDoesNotRotateKeysByDefault(): void
    {
        $user           = new User();
        $user->username = 'some-user';

        $this->userKeyGenerator->expects(static::never())
            ->method('generateApikey');
        $this->userKeyGenerator->expects(static::never())
            ->method('generateStreamToken');

        $user->update_password('some-password');
    }

    public function testUpdatePasswordDoesNotRotateKeysOnALoginTimeRehash(): void
    {
        // a login-time rehash is not a password change; rotating keys on every login would make them useless
        AmpConfig::set('rotate_apikey_on_password_change', true, true);

        $user           = new User();
        $user->username = 'some-user';

        $this->userKeyGenerator->expects(static::never())
            ->method('generateApikey');
        $this->userKeyGenerator->expects(static::never())
            ->method('generateStreamToken');

        $user->update_password('some-password', null, false);
    }

    public function testUpdatePasswordKeepsSessionsWhenTheSecretDidNotChange(): void
    {
        // a login-time rehash stores the same secret, so it must not log the caller out
        $user           = new User();
        $user->username = 'some-user';

        $this->userRepository->expects(static::never())
            ->method('deleteSessions');

        $user->update_password('some-password', null, false);
    }

    public function testUpdatePasswordRotatesKeysWhenEnabled(): void
    {
        AmpConfig::set('rotate_apikey_on_password_change', true, true);

        $user           = new User();
        $user->username = 'some-user';

        $this->userKeyGenerator->expects(static::once())
            ->method('generateApikey')
            ->with($user);
        $this->userKeyGenerator->expects(static::once())
            ->method('generateStreamToken')
            ->with($user);

        $user->update_password('some-password');
    }

    public function testUploadAvatarIsQuietWhenNoFileWasSent(): void
    {
        $_FILES = [];

        self::assertNull((new User())->upload_avatar());
    }

    public function testUploadAvatarReportsAFileOverTheLimitWhenNothingScalesIt(): void
    {
        // without a max size nothing is scaled, so the file itself must fit and a refusal was silent before
        AmpConfig::set('max_upload_size', 1000, true);
        $_FILES = ['avatar' => ['name' => 'a.jpg', 'tmp_name' => '/tmp/none', 'size' => 5000, 'error' => UPLOAD_ERR_OK]];

        self::assertSame(Art::insertError('max_upload_size'), (new User())->upload_avatar());
    }

    public function testUploadAvatarReportsAFilePhpDroppedForItsSize(): void
    {
        // PHP empties tmp_name when MAX_FILE_SIZE is exceeded, which read as "no avatar sent" before
        $_FILES = ['avatar' => ['name' => 'a.jpg', 'tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_FORM_SIZE]];

        self::assertSame(Art::insertError('max_upload_size'), (new User())->upload_avatar());
    }

    public function testUploadAvatarReportsAFileThatIsNotAnImage(): void
    {
        $_FILES = ['avatar' => ['name' => 'a.txt', 'tmp_name' => '/tmp/none', 'size' => 10, 'error' => UPLOAD_ERR_OK]];

        self::assertSame(Art::insertError(false), (new User())->upload_avatar());
    }

    protected function setUp(): void
    {
        $this->userRepository   = $this->createMock(UserRepositoryInterface::class);
        $this->imageRepository  = $this->createMock(ImageRepositoryInterface::class);
        $this->userKeyGenerator = $this->createMock(UserKeyGeneratorInterface::class);
        $this->dic              = $this->createMock(ContainerInterface::class);

        $this->dic->method('get')
            ->willReturnMap([
                [UserRepositoryInterface::class, $this->userRepository],
                [ImageRepositoryInterface::class, $this->imageRepository],
                [UserKeyGeneratorInterface::class, $this->userKeyGenerator],
                [LoggerInterface::class, $this->createMock(LoggerInterface::class)],
            ]);

        // the model reaches its repository through the `global $dic` bridge; phpunit.xml sets
        // backupGlobals so the real container is restored after every test
        $GLOBALS['dic'] = $this->dic;
    }

    protected function tearDown(): void
    {
        AmpConfig::set('rotate_apikey_on_password_change', false, true);
        AmpConfig::set('user_name_filter', '', true);
        AmpConfig::set('max_upload_size', null, true);
        $_FILES = [];
    }
}
