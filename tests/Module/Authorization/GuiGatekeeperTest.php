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

namespace Ampache\Module\Authorization;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\MockeryTestCase;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;

class GuiGatekeeperTest extends MockeryTestCase
{
    private MockInterface&ConfigContainerInterface $configContainer;
    private mixed $previousUser;
    private MockInterface&PrivilegeCheckerInterface $privilegeChecker;
    private GuiGatekeeper $subject;

    /**
     * @return iterable<string, array{bool, ?int, ?int, bool, bool}>
     */
    public static function provideUploadEdits(): iterable
    {
        // content manager, user signed in, owner of the upload, upload_allow_edit, may edit
        yield 'a content manager, upload_allow_edit off' => [true, 24, 7, false, true];
        yield 'the owner, upload_allow_edit on' => [false, 24, 24, true, true];
        yield 'the owner, upload_allow_edit off' => [false, 24, 24, false, false];
        yield 'another user, upload_allow_edit on' => [false, 24, 7, true, false];
        yield 'nobody owns it, upload_allow_edit on' => [false, 24, null, true, false];
        // a song uploaded with no account reads as owner 0, which is also the id of nobody signed in
        yield 'owner 0, nobody signed in, upload_allow_edit on' => [false, null, 0, true, false];
    }

    /**
     * @return iterable<string, array{bool, int, AccessLevelEnum, bool, bool}>
     */
    public static function provideUploads(): iterable
    {
        // allow_upload, upload_access_level, level checked, user has it, may upload
        yield 'a user at the user level' => [true, 25, AccessLevelEnum::USER, true, true];
        yield 'below the content manager level' => [true, 50, AccessLevelEnum::CONTENT_MANAGER, false, false];
        yield 'at the admin level' => [true, 100, AccessLevelEnum::ADMIN, true, true];
        yield 'a level that does not exist falls back to user' => [true, 33, AccessLevelEnum::USER, true, true];
        yield 'uploads off' => [false, 25, AccessLevelEnum::USER, true, false];
        yield 'the level set to nobody' => [true, 0, AccessLevelEnum::DEFAULT, true, false];
    }

    public function testIsDemoModeReadsTheConfigFlag(): void
    {
        $this->configContainer->shouldReceive('isDemoMode')
            ->andReturnTrue();

        $this->assertTrue($this->subject->isDemoMode());
    }

    public function testMayAccessPerformsPrivilegeCheck(): void
    {
        $type  = AccessTypeEnum::API;
        $level = AccessLevelEnum::ADMIN;

        $this->privilegeChecker->shouldReceive('check')
            ->with($type, $level)
            ->once()
            ->andReturnTrue();

        $this->assertTrue(
            $this->subject->mayAccess($type, $level)
        );
    }

    public function testMayAdministerIsRefusedInDemoMode(): void
    {
        // demo mode answers every privilege check with true, so the level alone would let a visitor write
        $this->privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN)
            ->andReturnTrue();
        $this->configContainer->shouldReceive('isDemoMode')
            ->andReturnTrue();

        $this->assertFalse($this->subject->mayAdminister());
    }

    public function testMayAdministerIsRefusedWithoutTheLevel(): void
    {
        $this->privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN)
            ->andReturnFalse();
        $this->configContainer->shouldReceive('isDemoMode')->andReturnFalse();

        $this->assertFalse($this->subject->mayAdminister());
    }

    public function testMayAdministerNeedsTheLevelAndNoDemoMode(): void
    {
        $this->privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN)
            ->andReturnTrue();
        $this->configContainer->shouldReceive('isDemoMode')
            ->andReturnFalse();

        $this->assertTrue($this->subject->mayAdminister());
    }

    #[DataProvider('provideUploadEdits')]
    public function testMayEditUploadGoesToAContentManagerOrToTheOwnerWithUploadAllowEdit(
        bool $contentManager,
        ?int $userId,
        ?int $ownerId,
        bool $uploadAllowEdit,
        bool $expected,
    ): void {
        unset($GLOBALS['user']);
        if ($userId !== null) {
            $user = $this->mock(User::class);
            $user->shouldReceive('getId')->andReturn($userId);
            $GLOBALS['user'] = $user;
        }
        $this->privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::CONTENT_MANAGER)
            ->andReturn($contentManager);
        $this->configContainer->shouldReceive('isFeatureEnabled')
            ->with(ConfigurationKeyEnum::UPLOAD_ALLOW_EDIT)
            ->andReturn($uploadAllowEdit);

        $this->assertSame($expected, $this->subject->mayEditUpload($ownerId));
    }

    #[DataProvider('provideUploads')]
    public function testMayUploadNeedsUploadsOnAndTheConfiguredLevel(
        bool $allowUpload,
        int $configured,
        AccessLevelEnum $level,
        bool $hasLevel,
        bool $expected,
    ): void {
        $this->configContainer->shouldReceive('isFeatureEnabled')
            ->with(ConfigurationKeyEnum::ALLOW_UPLOAD)
            ->andReturn($allowUpload);
        $this->configContainer->shouldReceive('getInt')
            ->with(ConfigurationKeyEnum::UPLOAD_ACCESS_LEVEL)
            ->andReturn($configured);
        $this->privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, $level)
            ->andReturn($hasLevel);

        $this->assertSame($expected, $this->subject->mayUpload());
    }

    #[Override]
    protected function setUp(): void
    {
        $this->privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $this->configContainer  = $this->mock(ConfigContainerInterface::class);
        $this->configContainer->shouldReceive('isFeatureEnabled')->andReturnFalse()->byDefault();

        $this->subject = new GuiGatekeeper(
            $this->privilegeChecker,
            $this->configContainer
        );
        $this->previousUser = $GLOBALS['user'] ?? null;
    }

    #[Override]
    protected function tearDown(): void
    {
        $GLOBALS['user'] = $this->previousUser;

        parent::tearDown();
    }
}
