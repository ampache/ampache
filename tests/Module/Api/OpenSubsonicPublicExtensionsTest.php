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

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Authentication\AuthenticationManagerInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\NetworkCheckerInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Mockery;
use Mockery\MockInterface;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7Server\ServerRequestCreatorInterface;
use Psr\Log\LoggerInterface;

/**
 * getOpenSubsonicExtensions must answer without credentials, so a client sees how to sign in before it does.
 */
class OpenSubsonicPublicExtensionsTest extends MockeryTestCase
{
    private NetworkCheckerInterface&MockInterface $networkChecker;
    private OpenSubsonic_Api&MockInterface $openSubsonicApi;

    /** @var array<string, mixed> */
    private array $previous = [];

    private Subsonic_Api&MockInterface $subsonicApi;

    public function testALegacyServerAnswersWithItsOwnBackend(): void
    {
        AmpConfig::set('subsonic_legacy', true, true);
        $this->allowNetwork(true);

        $this->openSubsonicApi->shouldNotReceive('getopensubsonicextensions');
        $this->subsonicApi->shouldReceive('getopensubsonicextensions')->once();

        $this->callApi([]);
    }

    public function testAUserNameStillGoesThroughTheLogin(): void
    {
        $this->networkChecker->shouldNotReceive('check');
        $this->openSubsonicApi->shouldNotReceive('getopensubsonicextensions');
        $this->openSubsonicApi->shouldReceive('error')
            ->with(Mockery::any(), OpenSubsonic_Api::SSERROR_MISSINGPARAM, 'getopensubsonicextensions')
            ->once();

        // the refusal drops the output buffer, so it gets one of its own
        ob_start();
        $this->callApi(['u' => 'bob']);
    }

    public function testTheApiAccessListStillApplies(): void
    {
        $this->allowNetwork(false);

        $this->openSubsonicApi->shouldNotReceive('getopensubsonicextensions');
        $this->subsonicApi->shouldReceive('error')
            ->with(Mockery::any(), Subsonic_Api::SSERROR_UNAUTHORIZED, 'getopensubsonicextensions')
            ->once();

        // the refusal drops the output buffer, so it gets one of its own
        ob_start();
        $this->callApi([]);
    }

    public function testTheListIsServedWithoutCredentials(): void
    {
        $this->allowNetwork(true);

        $this->openSubsonicApi->shouldReceive('getopensubsonicextensions')
            ->with(
                ['action' => 'getOpenSubsonicExtensions', 'f' => 'json'],
                Mockery::on(static fn(User $user): bool => $user->getId() === User::INTERNAL_SYSTEM_USER_ID)
            )
            ->once();

        $this->callApi([]);
    }

    protected function setUp(): void
    {
        foreach (['subsonic_backend' => true, 'access_control' => true, 'subsonic_legacy' => false] as $key => $value) {
            $this->previous[$key] = AmpConfig::get($key);
            AmpConfig::set($key, $value, true);
        }

        $this->networkChecker  = $this->mock(NetworkCheckerInterface::class);
        $this->openSubsonicApi = $this->mock(OpenSubsonic_Api::class);
        $this->subsonicApi     = $this->mock(Subsonic_Api::class);
    }

    protected function tearDown(): void
    {
        AmpConfig::set_by_array($this->previous, true);

        parent::tearDown();
    }

    private function allowNetwork(bool $allowed): void
    {
        $this->networkChecker->shouldReceive('check')
            ->with(AccessTypeEnum::API, User::INTERNAL_SYSTEM_USER_ID, AccessLevelEnum::GUEST)
            ->once()
            ->andReturn($allowed);
    }

    /**
     * @param array<string, string> $credentials
     */
    private function callApi(array $credentials): void
    {
        $request = new ServerRequest('GET', '/rest/getOpenSubsonicExtensions.view')
            ->withQueryParams(['action' => 'getOpenSubsonicExtensions', 'f' => 'json', ...$credentials]);

        $requestCreator = $this->mock(ServerRequestCreatorInterface::class);
        $requestCreator->shouldReceive('fromGlobals')->andReturn($request);

        new SubsonicApiApplication(
            $this->mock(AuthenticationManagerInterface::class),
            $this->mock(LoggerInterface::class)->shouldIgnoreMissing(),
            $this->networkChecker,
            $this->openSubsonicApi,
            $requestCreator,
            $this->subsonicApi,
            $this->mock(UserRepositoryInterface::class),
        )->run();
    }
}
