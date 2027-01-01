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

namespace Ampache\Module\Application\Admin\User;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Gui\Form\AddUserFormView;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Art\Art;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\System\AmpError;
use Ampache\Module\System\Core;
use Ampache\Module\Util\Mailer;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class AddUserAction extends AbstractUserAction
{
    public const string REQUEST_KEY = 'add_user';

    public function __construct(
        private readonly UiInterface $ui,
        private readonly ModelFactoryInterface $modelFactory,
        private readonly ConfigContainerInterface $configContainer,
        private readonly UserRepositoryInterface $userRepository,
        private readonly RequestParserInterface $requestParser,
    ) {}

    protected function handle(ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::DEMO_MODE)) {
            return null;
        }

        if (!$this->requestParser->verifyForm('add_user')) {
            throw new AccessDeniedException();
        }

        $body = (array) $request->getParsedBody();

        $this->ui->showHeader();
        $user_id  = 0;
        $username = trim(scrub_in(htmlspecialchars($body['username'] ?? '', ENT_NOQUOTES)));
        $fullname = trim(scrub_in(htmlspecialchars($body['fullname'] ?? '', ENT_NOQUOTES)));
        $email    = scrub_in((string) filter_input(INPUT_POST, 'email', FILTER_SANITIZE_EMAIL));
        $website  = (isset($body['website']))
            ? filter_var(trim(urldecode($body['website'])), FILTER_VALIDATE_URL) ?: ''
            : '';
        $access               = AccessLevelEnum::tryFrom((int) ($body['access'] ?? 0)) ?? AccessLevelEnum::USER;
        $catalog_filter_group = (int) scrub_in(htmlspecialchars($body['catalog_filter_group'] ?? '', ENT_NOQUOTES));
        $passOne              = Core::get_post('password_1');
        $passTwo              = Core::get_post('password_2');
        $state                = (string) scrub_in(htmlspecialchars($body['state'] ?? '', ENT_NOQUOTES));
        $city                 = (string) scrub_in(Core::get_get('city'));

        if ($passOne !== $passTwo || !strlen($passOne)) {
            AmpError::add('password', T_("Your Passwords don't match"));
        }

        if (empty($username)) {
            AmpError::add('username', T_('A Username is required'));
        }

        /* make sure the username doesn't already exist */
        if ($this->userRepository->idByUsername($username) > 0) {
            AmpError::add('username', T_('That name already exists'));
        }

        // Check the mail for correct address formation and if it already exists
        if (
            !Mailer::validate_address($email)
            || $this->userRepository->idByEmail($email) > 0
        ) {
            AmpError::add('email', T_('You entered an invalid e-mail address'));
        }

        /* Attempt to create the user if there wasn't a validation error */
        if (!AmpError::occurred()) {
            $user_id = User::create($username, $fullname, $email, $website, $passOne, $access, $catalog_filter_group, $state, $city);
            if ($user_id < 1) {
                AmpError::add('general', T_("The new User was not created"));
            }
        }

        /* If we've got an error then show add form! */
        if (
            AmpError::occurred()
            || $user_id < 1
        ) {
            echo new AddUserFormView(
                $this->configContainer->getWebPath('/admin'),
                $this->requestParser->getFromRequest('username'),
                $this->requestParser->getFromRequest('fullname'),
                $this->requestParser->getFromRequest('email'),
                $this->requestParser->getFromRequest('website'),
                Art::getUploadLimit('user'),
                (bool) AmpConfig::get('catalog_filter')
            )->render();

            $this->ui->showQueryStats();
            $this->ui->showFooter();

            return null;
        }

        $user         = $this->modelFactory->createUser($user_id);
        $avatar_error = $user->upload_avatar();

        $useraccess = '';
        switch ($access->value) {
            case 5:
                $useraccess = T_('Guest');
                break;
            case 25:
                $useraccess = T_('User');
                break;
            case 50:
                $useraccess = T_('Content Manager');
                break;
            case 75:
                $useraccess = T_('Catalog Manager');
                break;
            case 100:
                $useraccess = T_('Admin');
        }

        /* HINT: %1 Username, %2 Access (Guest, User, Admin) */
        $text = sprintf(T_('%1$s has been created with an access level of %2$s'), $username, $useraccess);
        // the account exists even when its avatar is refused, so the refusal is added to the confirmation
        if ($avatar_error !== null) {
            $text .= ' ' . $avatar_error;
        }

        $this->ui->showConfirmation(
            T_('New User Added'),
            $text,
            sprintf(
                '%s/users.php',
                $this->configContainer->getWebPath('/admin')
            )
        );

        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
