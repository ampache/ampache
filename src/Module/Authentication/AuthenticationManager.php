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

namespace Ampache\Module\Authentication;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Authentication\Authenticator\AuthenticatorInterface;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\System\Crypto\SymmetricEncrypterInterface;
use Ampache\Module\System\Session;

final class AuthenticationManager implements AuthenticationManagerInterface
{
    public function __construct(
        private readonly ConfigContainerInterface $configContainer,
        /** @var AuthenticatorInterface[] $authenticatorList */
        private array $authenticatorList,
        private readonly SymmetricEncrypterInterface $symmetricEncrypter,
        private readonly DatabaseConnectionInterface $databaseConnection,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function login(
        string $username,
        string $password,
        bool $allow_ui = false,
    ): array {
        $result = [];

        foreach ($this->configContainer->getArray('auth_methods') as $method) {
            $authenticator = $this->authenticatorList[$method] ?? null;

            if ($authenticator === null) {
                continue;
            }

            $result = $authenticator->auth($username, $password);
            if ($result['success'] || ($allow_ui && !empty($result['ui_required']))) {
                // todo what is this ui_required thing?
                break;
            }
        }

        return $result;
    }

    /**
     * This is called when you want to log out and nuke your session.
     * This is the function used for the Ajax logouts, if no id is passed
     * it tries to find one from the session,
     */
    public function logout(string $key = '', bool $relogin = true): void
    {
        // If no key is passed try to find the session id
        $key = ($key === '' || $key === '0')
            ? session_id()
            : $key;

        // Nuke the cookie before all else
        Session::destroy((string) $key);
        if ((!$relogin) && $this->configContainer->get('logout_redirect')) {
            $target = $this->configContainer->get('logout_redirect');
        } else {
            $target = $this->configContainer->getWebPath() . '/login.php';
        }

        // Do a quick check to see if this is an AJAXed logout request
        // if so use the iframe to redirect
        if (defined('AJAX_INCLUDE')) {
            ob_end_clean();
            ob_start();

            xoutput_headers();

            $results             = [];
            $results['reloader'] = '<script>reloadRedirect("' . $target . '")</script>';
            echo xoutput_from_array($results);
        } else {
            /* Redirect them to the login page */
            header('Location: ' . $target);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function postAuth(string $method): ?array
    {
        $result = [];

        if (in_array($method, $this->configContainer->getArray('auth_methods'), true)) {
            $authenticator = $this->authenticatorList[$method] ?? null;

            if ($authenticator !== null) {
                $result = $authenticator->postAuth();
            }
        }

        return $result;
    }

    /**
     * @return array{
     *     success?: bool,
     *     type?: string,
     *     username?: string
     * }
     */
    public function tokenLogin(
        string $username,
        string $token,
        string $salt,
    ): array {
        if ($token === '' || $salt === '' || $username === '') {
            return [];
        }

        $row = $this->databaseConnection->fetchRow(
            'SELECT `apikey`, `subsonic_secret`, `username` FROM `user` WHERE `username` = ?',
            [$username]
        );
        // an unknown user gets the answer of a user without a secret, so the reply does not reveal who has an account
        $unsupported = [
            'success' => false,
            'type' => 'unsupported',
        ];
        if (!is_array($row) || ($row['username'] ?? null) !== $username) {
            return $unsupported;
        }

        // The dedicated Subsonic password is preferred; the api key remains accepted so clients configured before the
        // secret existed keep working. Both are reversible values, which is what md5(secret . salt) requires.
        $candidates = [];
        if (!empty($row['subsonic_secret'])) {
            $candidates[] = $this->symmetricEncrypter->decrypt((string) $row['subsonic_secret']);
        }

        if (!empty($row['apikey'])) {
            $candidates[] = (string) $row['apikey'];
        }

        // nothing a token can be checked against, which the subsonic api reports apart from a wrong token
        if ($candidates === []) {
            return $unsupported;
        }

        foreach ($candidates as $candidate) {
            if ($candidate !== null && hash_equals(hash('md5', $candidate . $salt), $token)) {
                return [
                    'success' => true,
                    'type' => 'api',
                    'username' => $username
                ];
            }
        }

        return [];
    }
}
