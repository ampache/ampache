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

use Ahc\Cli\Application;
use Ahc\Cli\Input\Command;
use Ampache\Module\System\Crypto\SymmetricEncrypterInterface;
use Ampache\Module\User\Authorization\UserKeyGeneratorInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Override;

final class AdminUpdateUserCommand extends Command
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly UserKeyGeneratorInterface $userKeyGenerator,
        private readonly SymmetricEncrypterInterface $symmetricEncrypter,
    ) {
        parent::__construct('admin:updateUser', T_('Update User'));

        $this
            ->option('-a|--apikey', T_('Generate new API key'), 'boolval', false)
            ->option('-s|--streamtoken', T_('Generate new Stream token'), 'boolval', false)
            ->option('-r|--rsstoken', T_('Generate new RSS token'), 'boolval', false)
            ->option('-p|--subsonic', T_('Set the Subsonic password'), 'strval', '')
            ->option('-l|--level', T_('Access Level'), 'intval', -1)
            ->argument('[username]', T_('Username'))
            ->usage('<bold>  admin:updateUser some-user --apikey</end> <comment> ## ' . T_('Update API key for user with the name `some-user`') . '</end><eol/>');
    }

    public function execute(
        ?string $username,
    ): int {
        if (!$this->app() instanceof Application) {
            return 1;
        }

        $interactor  = $this->io();
        $apiKey      = $this->values()['apikey'] === true;
        $streamToken = $this->values()['streamtoken'] === true;
        $rssToken    = $this->values()['rsstoken'] === true;
        $subsonic    = (string) $this->values()['subsonic'];
        $accessLevel = $this->values()['level'];
        $user        = ($username)
            ? $this->userRepository->findByUsername($username)
            : null;

        if (!$user instanceof User) {
            /* HINT: filename (File path) OR table name (podcast, video, etc) */
            $interactor->error(
                sprintf(T_('Missing: %s'), $username ?? 'username'),
                true
            );

            return 1;
        }

        if ($user->access === 100) {
            /* HINT: Requested object string/id/type ("album", "myusername", "some song title", 1298376) */
            $interactor->error(
                sprintf(T_('Bad Request: %s'), $user->getUsername()),
                true
            );

            return 1;
        }

        if ($apiKey) {
            $this->userKeyGenerator->generateApikey($user);

            $interactor->ok(
                sprintf(
                    '%s (%d)',
                    T_('API key'),
                    $user->apikey ?? ''
                ),
                true
            );
        }

        if ($streamToken) {
            $this->userKeyGenerator->generateStreamToken($user);

            $interactor->ok(
                sprintf(
                    '%s (%d)',
                    T_('Stream Token'),
                    $user->streamtoken ?? ''
                ),
                true
            );
        }

        if ($rssToken) {
            $this->userKeyGenerator->generateRssToken($user);

            $interactor->ok(
                sprintf(
                    '%s (%d)',
                    T_('RSS Token'),
                    $user->rsstoken ?? ''
                ),
            );
        }

        $exitCode = 0;
        if ($subsonic !== '') {
            $secret = $this->symmetricEncrypter->encrypt($subsonic);
            if ($secret === null) {
                $interactor->error(
                    T_('Could not store the Subsonic password. Check that secret_key is set in your Ampache config'),
                    true
                );

                $exitCode = 1;
            } else {
                $this->userRepository->updateSubsonicSecret($user->getId(), $secret);

                $interactor->ok(
                    T_('Subsonic Password'),
                    true
                );
            }
        }

        if (
            in_array($accessLevel, [0, 5, 25, 50, 75, 100], true)
            && $accessLevel !== $user->access
        ) {
            $user->update_access($accessLevel);

            $interactor->ok(
                sprintf(
                    '%s (%d)',
                    T_('Access Level'),
                    $user->access
                ),
                true
            );
        }

        return $exitCode;
    }

    #[Override]
    protected function defaults(): self
    {
        $this->option('-h, --help', T_('Help'))->on($this->showHelp(...));

        $this->onExit(static fn($exitCode = 0) => exit($exitCode));

        return $this;
    }
}
