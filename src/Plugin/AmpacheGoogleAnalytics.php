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

use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\System\Preference;
use Ampache\Repository\Model\User;
use Override;

class AmpacheGoogleAnalytics extends AmpachePlugin implements PluginDisplayOnFooterInterface
{
    #[Override]
    public string $categories = 'stats';

    #[Override]
    public string $description = 'Google Analytics statistics';

    #[Override]
    public string $max_ampache = '999999';

    #[Override]
    public string $min_ampache = '370034';

    #[Override]
    public string $name = 'GoogleAnalytics';

    #[Override]
    public string $url = '';

    #[Override]
    public string $version = '000001';

    private string $tracking_id;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->description = T_('Google Analytics statistics');
    }

    /**
     * display_on_footer
     * This display the module in user page
     */
    public function display_on_footer(): void
    {
        echo "<!-- Google Analytics -->\n";
        $tagUrl = 'https://www.googletagmanager.com/gtag/js?id=' . urlencode($this->tracking_id);
        echo '<script async src="' . scrub_out($tagUrl) . '"></script>' . "\n";
        echo "<script>\n";
        echo "window.dataLayer = window.dataLayer || [];\n";
        echo "function gtag(){dataLayer.push(arguments);}\n";
        echo "gtag('js', new Date());\n";
        // the id lands in a script, so no quote or tag in it can close the string or the element
        $trackingId = json_encode(
            $this->tracking_id,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        echo "gtag('config', " . $trackingId . ");\n";
        echo "</script>\n";
    }

    /**
     * install
     * Inserts plugin preferences into Ampache
     */
    public function install(): bool
    {
        return Preference::insert(
            'googleanalytics_tracking_id',
            'Google Analytics 4 Measurement ID (G-XXXXXXXXXX)',
            '',
            AccessLevelEnum::ADMIN->value,
            'string',
            'plugins',
            $this->name
        );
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
        if (trim((string) $data['googleanalytics_tracking_id']) === '') {
            $data                                = [];
            $data['googleanalytics_tracking_id'] = Preference::get_by_user(-1, 'googleanalytics_tracking_id');
        }

        $this->tracking_id = trim((string) $data['googleanalytics_tracking_id']);
        if ($this->tracking_id === '') {
            debug_event('googleanalytics.plugin', 'No Tracking ID, user field plugin skipped', 3);

            return false;
        }

        // a Universal Analytics id loads a GA4 tag that records nothing
        if (str_starts_with(strtoupper($this->tracking_id), 'UA-')) {
            debug_event(
                'googleanalytics.plugin',
                'Universal Analytics ID ignored, GA4 needs a G- measurement ID',
                3
            );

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
        return Preference::delete('googleanalytics_tracking_id');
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
