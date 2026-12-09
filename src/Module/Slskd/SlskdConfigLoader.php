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

namespace Ampache\Module\Slskd;

use Ampache\Config\AmpConfig;
use Ampache\Module\System\Preference;
use Ampache\Repository\Model\User;
use Override;

final class SlskdConfigLoader implements SlskdConfigLoaderInterface
{
    #[Override]
    public function forUser(User $user): ?SlskdConfig
    {
        $user->set_preferences();

        $url    = trim((string) ($user->prefs['slsk_url'] ?? ''));
        $key    = trim((string) ($user->prefs['slsk_api_key'] ?? ''));

        // the system values stand in when the user left the url or key blank
        if ($url === '' || $key === '') {
            $url    = trim((string) Preference::get_by_user(-1, 'slsk_url'));
            $key    = trim((string) Preference::get_by_user(-1, 'slsk_api_key'));
        }

        // the format is the user's own choice wherever the server comes from, and the system value only applies when they have none
        if (isset($user->prefs['slsk_prefer_flac']) && (string) $user->prefs['slsk_prefer_flac'] !== '') {
            $flac = AmpConfig::to_bool($user->prefs['slsk_prefer_flac']);
        } else {
            $system = Preference::get_by_user(-1, 'slsk_prefer_flac');
            $flac   = ((string) $system === '') ? true : AmpConfig::to_bool($system);
        }

        // only an http(s) address is a slskd server, whatever else the setting holds
        if ($url === '' || $key === '' || !preg_match('#^https?://#i', $url)) {
            return null;
        }

        return new SlskdConfig(rtrim($url, '/'), $key, $flac);
    }
}
