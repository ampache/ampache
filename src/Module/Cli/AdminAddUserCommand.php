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

namespace Ampache\Module\Cli;

use Ahc\Cli\Input\Command;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\System\Preference;
use Ampache\Repository\Model\User;
use Override;

final class AdminAddUserCommand extends Command
{
    public function __construct(
        private readonly ConfigContainerInterface $configContainer,
    ) {
        parent::__construct('admin:addUser', T_('Add a User'));

        $this
            ->option('-p|--password', T_('Password'), 'strval', bin2hex(random_bytes(20)))
            ->option('-e|--email', T_('E-mail'), 'strval', '')
            ->option('-w|--website', T_('Website'), 'strval', '')
            ->option('-n|--name', T_('Name'), 'strval', '')
            ->option(
                '-l|--level',
                T_('Access Level'),
                'intval',
                AccessLevelEnum::fromTextual(($this->configContainer->get('auto_user') ?? 'guest'))
            )
            ->argument('<username>', T_('Username'))
            ->usage('<bold>  admin:addUser some-user</end> <comment> ## ' . T_('Add a User with the name `some-user`') . '</end><eol/>');
    }

    public function execute(
        string $username,
    ): int {
        $values     = $this->values();
        $interactor = $this->io();

        $accessLevel = AccessLevelEnum::tryFrom((int) $values['level']) ?? AccessLevelEnum::USER;

        $result = User::create(
            $username,
            $values['name'],
            $values['email'],
            $values['website'],
            $values['password'],
            $accessLevel
        );

        if ($result > 0) {
            $interactor->ok(
                sprintf(
                    T_('Created %s user %s with password %s'),
                    $accessLevel->toDescription(),
                    $username,
                    $values['password']
                ),
                true
            );
            echo "\n";

            Preference::fix_user_preferences(-1);
        } else {
            $interactor->error(
                T_('User creation failed'),
                true
            );

            return 1;
        }

        return 0;
    }

    #[Override]
    protected function defaults(): self
    {
        $this->option('-h, --help', T_('Help'))->on($this->showHelp(...));

        $this->onExit(static fn($exitCode = 0) => exit($exitCode));

        return $this;
    }
}
