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

namespace Ampache\Module\Application\Register;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Gui\Register\UserActivationView;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\System\Core;
use Ampache\Repository\UserRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ValidateAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'validate';

    public function __construct(
        private ConfigContainerInterface $configContainer,
        private UserRepositoryInterface $userRepository,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        // Check allow_public_registration
        if (
            $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::ALLOW_PUBLIC_REGISTRATION) === false
        ) {
            throw new AccessDeniedException('Error `allow_public_registration` disabled');
        }

        $username           = trim(scrub_in(Core::get_get('username')));
        $validation         = trim(scrub_in(Core::get_get('auth')));
        $userValidationCode = $this->userRepository->getValidationByUsername($username);

        if ($validation !== '' && $validation === $userValidationCode) {
            // an account waiting on an admin stays disabled after the email is confirmed
            if ($this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::ADMIN_ENABLE_REQUIRED)) {
                $this->userRepository->clearValidationByUsername($username);
            } else {
                $this->userRepository->activateByUsername($username);
            }

            $validationResult = true;
        } else {
            $validationResult = false;
        }

        echo new UserActivationView(
            AmpConfig::get_web_path('/client'),
            str_replace('_', '-', (string) AmpConfig::get('lang', 'en_US')),
            (string) AmpConfig::get('site_charset', 'UTF-8'),
            (string) AmpConfig::get('site_title'),
            $validationResult
        )->render();

        return null;
    }
}
