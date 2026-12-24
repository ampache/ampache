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
use Ampache\Module\System\Core;
use Ampache\Module\System\Preference;
use Ampache\Repository\Model\User;
use Exception;
use Override;
use WpOrg\Requests\Requests;

class AmpacheGoogleMaps extends AmpachePlugin implements PluginLocationInterface
{
    #[Override]
    public string $categories = 'geolocation';

    #[Override]
    public string $description = "Show user's location with Google Maps";

    #[Override]
    public string $max_ampache = '999999';

    #[Override]
    public string $min_ampache = '370022';

    #[Override]
    public string $name = 'GoogleMaps';

    #[Override]
    public string $url = 'http://maps.google.com';

    #[Override]
    public string $version = '000001';

    // These are internal settings used by this class, run this->load to fill them out
    private string $api_key = '';

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->description = T_("Show user's location with Google Maps");
    }

    /**
     * display_map
     * @param array<int, array{latitude: mixed, longitude: mixed, name: mixed, last_date: mixed, hits: mixed}> $points
     */
    public function display_map(array $points): bool
    {
        if (!$this->api_key) {
            debug_event(self::class, 'Missing API key, display map plugin skipped.', 3);

            return false;
        }

        echo '<script>' . "\n";
        echo 'function map_ready() {' . "\n";
        echo 'var mapOptions = {' . "\n";
        if ($points !== []) {
            echo 'center: { lat: ' . $points[0]['latitude'] . ', lng: ' . $points[0]['longitude'] . ' }, ' . "\n";
        } else {
            // No geolocation data? Display `Paris` city.
            echo 'center: { lat: 48.853, lng: 2.348 }, ' . "\n";
        }

        echo 'zoom: 11' . "\n";
        echo '};' . "\n";
        echo 'var map = new google.maps.Map(document.getElementById("map-canvas"), ' . "\n";
        echo 'mapOptions);' . "\n";
        echo 'var marker;' . "\n";
        foreach ($points as $point) {
            $ptdescr = T_("Hits") . ": " . $point['hits'] . "\n";
            $ptdescr .= T_("Last activity") . ": " . date("r", $point['last_date']);
            if (!empty($point['name'])) {
                $ptdescr = $point['name'] . "\n" . $ptdescr;
            }

            echo 'marker = new google.maps.Marker({' . "\n";
            echo 'position: { lat: ' . $point['latitude'] . ', lng: ' . $point['longitude'] . ' }, ' . "\n";
            // geo_name is a free-text API handshake field, so this must be a proper JS string literal, not concatenation
            echo 'title:' . (json_encode($ptdescr, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '""') . "\n";
            echo '});' . "\n";
            echo 'marker.setMap(map);' . "\n";
        }

        echo '}' . "\n";

        echo 'function loadMapScript() {' . "\n";
        echo 'var script = document.createElement("script");' . "\n";
        echo 'script.src = "https://maps.googleapis.com/maps/api/js?key=' . $this->api_key . '&" + "callback=map_ready";' . "\n";
        echo 'document.body.appendChild(script);' . "\n";
        echo '}' . "\n";
        echo 'loadMapScript();';

        echo '</script>' . "\n";
        echo '<div id="map-canvas" class="google-maps-canvas"></div>' . "\n";

        return true;
    }

    /**
     * get_location_name
     */
    public function get_location_name(float $latitude, float $longitude): string
    {
        $name = "";
        try {
            $url = "https://maps.googleapis.com/maps/api/geocode/json?latlng=" . $latitude . "," . $longitude
                . "&key=" . urlencode($this->api_key);
            $request = Requests::get($url, [], Core::requests_options());

            $place = json_decode($request->body, true);
            if (count($place['results']) > 0) {
                $name = $place['results'][0]['formatted_address'];
            }
        } catch (Exception $exception) {
            debug_event(self::class, 'Error getting location name: ' . $exception->getMessage(), 1);
        }

        return $name;
    }

    /**
     * install
     * Inserts plugin preferences into Ampache
     */
    public function install(): bool
    {
        return Preference::insert('gmaps_api_key', 'Google Maps API key', '', AccessLevelEnum::MANAGER->value, 'string', 'plugins', $this->name);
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
        if (trim((string) $data['gmaps_api_key']) === '') {
            $data                  = [];
            $data['gmaps_api_key'] = Preference::get_by_user(-1, 'gmaps_api_key');
        }

        if (strlen(trim((string) $data['gmaps_api_key'])) !== 0) {
            $this->api_key = trim((string) $data['gmaps_api_key']);
        }

        return true;
    }

    /**
     * uninstall
     * Removes our preferences from the database returning it to its original form
     */
    public function uninstall(): bool
    {
        return Preference::delete('gmaps_api_key');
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
