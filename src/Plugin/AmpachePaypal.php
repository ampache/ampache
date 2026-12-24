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
use Ampache\Module\System\Preference;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\User;
use Override;

class AmpachePaypal extends AmpachePlugin implements PluginDisplayUserFieldInterface
{
    #[Override]
    public string $categories = 'user';

    #[Override]
    public string $description = 'PayPal donation button on user page';

    #[Override]
    public string $max_ampache = '999999';

    #[Override]
    public string $min_ampache = '370034';

    #[Override]
    public string $name = 'Paypal';

    #[Override]
    public string $url = '';

    #[Override]
    public string $version = '000001';

    private string $business      = '';
    private string $currency_code = 'USD';

    // These are internal settings used by this class, run this->load to fill them out
    private string $username = '';

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->description = T_('PayPal donation button on user page');
    }

    /**
     * display_user_field
     * This display the module in user page
     */
    public function display_user_field(?library_item $libitem = null): void
    {
        $name = ($libitem != null) ? $libitem->get_fullname() : (T_('User') . " `" . $this->username . "` " . T_('on') . " " . AmpConfig::get('site_title'));
        $lang = substr((string) AmpConfig::get('lang', 'en_US'), 0, 2);
        if ($lang === '' || $lang === '0') {
            $lang = 'US';
        }

        echo "<form action='https://www.paypal.com/cgi-bin/webscr' method='post' target='_top'>\n";
        echo "<input type='hidden' name='cmd' value='_donations'>\n";
        echo "<input type='hidden' name='business' value='" . scrub_out($this->business) . "'>\n";
        echo "<input type='hidden' name='lc' value='" . scrub_out($lang) . "'>\n";
        echo "<input type='hidden' name='item_name' value='" . scrub_out($name) . "'>\n";
        echo "<input type='hidden' name='no_note' value='0'>\n";
        echo "<input type='hidden' name='currency_code' value='" . scrub_out($this->currency_code) . "'>\n";
        echo "<input type='hidden' name='bn' value='PP-DonationsBF:btn_donate_SM.gif:NonHostedGuest'>\n";
        echo "<input type='image' src='https://www.paypalobjects.com/en_US/i/btn/btn_donate_SM.gif' border='0' name='submit' alt='" . T_('PayPal - The safer, easier way to pay online!') . "'>\n";
        echo "<img alt= '' src='https://www.paypalobjects.com/fr_XC/i/scr/pixel.gif' width='1' height='1'>\n";
        echo "</form>\n";
    }

    /**
     * install
     * Inserts plugin preferences into Ampache
     */
    public function install(): bool
    {
        if (!Preference::insert('paypal_business', 'PayPal ID', '', AccessLevelEnum::USER->value, 'string', 'plugins', $this->name)) {
            return false;
        }

        return Preference::insert('paypal_currency_code', 'PayPal Currency Code', 'USD', AccessLevelEnum::USER->value, 'string', 'plugins', $this->name);
    }

    /**
     * load
     * This loads up the data we need into this object, this stuff comes from the preferences.
     */
    public function load(User $user): bool
    {
        $user->set_preferences();
        $data = $user->prefs;

        $this->username = (string) $user->get_fullname();
        $this->business = trim((string) $data['paypal_business']);
        if ($this->business === '') {
            debug_event('paypal.plugin', 'No PayPal ID, user field plugin skipped', 3);

            return false;
        }

        $this->currency_code = trim((string) $data['paypal_currency_code']);
        if ($this->currency_code === '') {
            $this->currency_code = 'USD';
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
            Preference::delete('paypal_business')
            && Preference::delete('paypal_currency_code')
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
