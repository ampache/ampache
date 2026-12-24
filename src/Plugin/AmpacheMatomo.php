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

namespace Ampache\Plugin;

use Ampache\Config\AmpConfig;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\System\Core;
use Ampache\Module\System\Preference;
use Ampache\Repository\Model\User;
use Override;

class AmpacheMatomo extends AmpachePlugin implements PluginDisplayOnFooterInterface
{
    #[Override]
    public string $categories = 'stats';

    #[Override]
    public string $description = 'Matomo statistics';

    #[Override]
    public string $max_ampache = '999999';

    #[Override]
    public string $min_ampache = '370034';

    #[Override]
    public string $name = 'Matomo';

    #[Override]
    public string $url = '';

    #[Override]
    public string $version = '000001';

    private string $matomo_url;

    // These are internal settings used by this class, run this->load to fill them out
    private string $site_id;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->description = T_('Matomo statistics');
    }

    /**
     * display_on_footer
     * This display the module in user page
     */
    public function display_on_footer(): void
    {
        $currentUrl = scrub_out("http" . (isset($_SERVER['HTTPS']) ? 's' : '') . '://' . Core::get_server('HTTP_HOST') . Core::get_server('REQUEST_URI'));
        echo "<!-- Matomo -->\n";
        echo "<script>\n";
        echo "var _paq = _paq || [];\n";
        // Defer all tracking work until after the page has fully loaded so the
        // beacon and matomo.js fetch stay off the critical rendering path.
        echo "window.addEventListener('load', function() {\n";
        echo "_paq.push(['trackLink', '" . $currentUrl . "', 'link']);\n";
        echo "_paq.push(['enableLinkTracking']);\n";
        echo "(function() {\n";
        echo "var u='" . scrub_out($this->matomo_url) . "';\n";
        echo "_paq.push(['setTrackerUrl', u+'matomo.php']);\n";
        echo "_paq.push(['setSiteId', " . scrub_out($this->site_id) . "]);\n";
        if (Core::get_global('user')?->getId() > 0) {
            echo "_paq.push(['setUserId', " . json_encode((string) Core::get_global('user')->username, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . "]);\n";
        }

        echo "var d=document, g=d.createElement('script'), s=d.getElementsByTagName('script')[0];\n";
        echo "g.async=true; g.defer=true; g.src=u+'matomo.js'; s.parentNode.insertBefore(g,s);\n";
        echo "})();\n";
        echo "});\n";
        echo "</script>\n";
        echo "<noscript><p><img src='" . scrub_out($this->matomo_url) . "matomo.php?idsite=" . scrub_out($this->site_id) . "' class='no-border' alt= '' /></p></noscript>\n";
        echo "<!-- End Matomo Code -->\n";
    }

    /**
     * install
     * Inserts plugin preferences into Ampache
     */
    public function install(): bool
    {
        if (!Preference::insert('matomo_site_id', 'Matomo Site ID', '1', AccessLevelEnum::ADMIN->value, 'string', 'plugins', 'matomo')) {
            return false;
        }

        return Preference::insert('matomo_url', 'Matomo URL', AmpConfig::get_web_path() . '/matomo/', AccessLevelEnum::ADMIN->value, 'string', 'plugins', $this->name);
    }

    /**
     * load
     * This loads up the data we need into this object, this stuff comes from the preferences.
     */
    public function load(User $user): bool
    {
        $user->set_preferences();
        $data = $user->prefs;
        // load system when nothing is given
        if (!strlen(trim((string) $data['matomo_site_id'])) || !strlen(trim((string) $data['matomo_url']))) {
            $data                   = [];
            $data['matomo_site_id'] = Preference::get_by_user(-1, 'matomo_site_id');
            $data['matomo_url']     = Preference::get_by_user(-1, 'matomo_url');
        }

        $this->site_id = trim((string) $data['matomo_site_id']);
        if ($this->site_id === '') {
            debug_event('matomo.plugin', 'No Matomo Site ID, user field plugin skipped', 3);

            return false;
        }

        $this->matomo_url = trim((string) $data['matomo_url']);
        if ($this->matomo_url === '') {
            debug_event('matomo.plugin', 'No Matomo URL, user field plugin skipped', 3);

            return false;
        }

        return true;
    }

    /**
     * uninstall
     * Removes our preferences from the database returning it to its original form
     */
    public function uninstall(): bool
    {
        return (
            Preference::delete('matomo_site_id')
            && Preference::delete('matomo_url')
        );
    }

    /**
     * upgrade
     * This is a recommended plugin function
     */
    public function upgrade(): bool
    {
        return true;
    }
}
