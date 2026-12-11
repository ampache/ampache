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

namespace Ampache\Module\System\Plugin;

use Ampache\Config\AmpConfig;
use Ampache\Module\Database\database_object;
use Ampache\Plugin\AmpachePlugin;
use Ampache\Plugin\PluginEnum;
use Ampache\Repository\Model\UpdateInfoEnum;
use Ampache\Repository\Model\User;
use Ampache\Repository\UpdateInfoRepositoryInterface;

class Plugin
{
    /**
     * The plugin names `get_plugins()` found, keyed by the method asked for
     *
     * @var array<string, array<string, string>>
     */
    private static array $_plugins_cache = [];

    /**
     * Installed plugin versions, keyed `Plugin_<name>`, or null when not yet loaded
     *
     * A plain static rather than `database_object`'s cache, which is a no-op unless `memory_cache` is
     * enabled — and it is commented out by default, so this read ran once per plugin per page.
     *
     * @var array<string, int>|null
     */
    private static ?array $_version_cache = null;

    public ?AmpachePlugin $_plugin = null;
    public ?string $name           = null;

    /**
     * Constructor
     * This constructor loads the Plugin config file which defines how to
     * install/uninstall the plugin from Ampache's database
     */
    public function __construct(?string $name = null)
    {
        $controller = ($name)
            ? PluginEnum::LIST[strtolower($name)] ?? null
            : null;
        if ($controller === null) {
            debug_event(self::class, 'Cannot find plugin `' . $name . '`.', 1);

            return;
        }

        global $dic;

        // make() rather than get(), because load() writes per-user state onto the instance
        $this->_plugin = $dic->make($controller);
        $this->name    = $name;
    }

    /**
     * get_plugin_version
     * This returns the version of the specified plugin
     */
    public static function get_plugin_version(string $plugin_name): int
    {
        self::$_version_cache ??= self::getUpdateInfoRepository()->getPluginVersions();

        return self::$_version_cache['Plugin_' . $plugin_name] ?? 0;
    }

    /**
     * get_plugins
     * This returns an array of plugin names
     * @return array<string, string>
     */
    public static function get_plugins(?PluginTypeEnum $type = null): array
    {
        $type = (string) $type?->value;

        if (isset(self::$_plugins_cache[$type])) {
            return self::$_plugins_cache[$type];
        }

        // the list is cached once complete, a plugin that throws while it is built would leave it empty for the process
        $plugins = [];
        foreach (array_keys(PluginEnum::LIST) as $name) {
            if ($type !== '') {
                $plugin = new Plugin($name);
                if (!$plugin->_plugin instanceof AmpachePlugin) {
                    continue;
                }

                if (self::is_installed($plugin->_plugin->name) === 0) {
                    //debug_event(self::class, 'Plugin ' . $name . ' is not installed, skipping', 5);
                    continue;
                }

                if (!$plugin->is_valid()) {
                    debug_event(self::class, 'Plugin ' . $name . ' failed is_valid check, skipping', 3);
                    continue;
                }

                if (!method_exists($plugin->_plugin, $type)) {
                    continue;
                }
            }

            // It's a plugin record it
            $plugins[$name] = $name;
        }

        // Little stupid but hey
        ksort($plugins);
        self::$_plugins_cache[$type] = $plugins;

        return $plugins;
    }

    /**
     * is_installed
     * This checks to see if the specified plugin is currently installed in
     * the database, it doesn't check the files for integrity
     */
    public static function is_installed(string $plugin_name): int
    {
        /* All we do is check the version */
        return self::get_plugin_version($plugin_name);
    }

    /**
     * Check if an update is available.
     */
    public static function is_update_available(): bool
    {
        foreach (array_keys(PluginEnum::LIST) as $name) {
            $plugin = new Plugin($name);
            if ($plugin->_plugin instanceof AmpachePlugin) {
                $installed_version = self::get_plugin_version($plugin->_plugin->name);
                // if any plugin needs an update then you need to update
                if (
                    $installed_version > 0
                    && $installed_version < $plugin->_plugin->version
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Display Plugin Update information and update links.
     */
    public static function show_update_available(): void
    {
        $web_path = AmpConfig::get_web_path();

        $admin_path = AmpConfig::get_web_path('/admin');

        echo '<div id="autoupdate_plugins">';
        echo '<span>' . T_('Update available') . '</span> ' . T_('You have Plugins that need an update!');
        echo '<br />';
        echo '<a class="nohtml" href="' . $web_path . '/update.php?type=sources&action=update_plugins">' . T_('Update Plugins automatically') . '</a> | <a class="nohtml" href="' . $admin_path . '/modules.php?action=show_plugins">' . T_('Manage Plugins') . '</a>';
        echo '<br />';
        echo '</div>';
    }

    /**
     * Check all plugins for updates and update them if required.
     */
    public static function update_all(): bool
    {
        $failure = false;
        foreach (array_keys(PluginEnum::LIST) as $name) {
            $plugin            = new Plugin($name);
            $installed_version = self::get_plugin_version($plugin->_plugin->name ?? '');
            if (
                $plugin->_plugin instanceof AmpachePlugin
                && $installed_version > 0
                && $installed_version < $plugin->_plugin->version
            ) {
                if ($plugin->_plugin->upgrade()) {
                    $plugin->set_plugin_version($plugin->_plugin->version);
                } else {
                    $failure = true;
                }
            }
        }

        return !$failure;
    }

    /**
     * @deprecated inject dependency
     */
    private static function getUpdateInfoRepository(): UpdateInfoRepositoryInterface
    {
        global $dic;

        return $dic->get(UpdateInfoRepositoryInterface::class);
    }

    /**
     * get_ampache_db_version
     * This function returns the Ampache database version
     */
    public function get_ampache_db_version(): string
    {
        if (database_object::is_cached('plugin_version_db_version', 1)) {
            return database_object::get_from_cache('plugin_version_db_version', 1)[0];
        }

        $version = (string) self::getUpdateInfoRepository()->getValueByKey(UpdateInfoEnum::DB_VERSION);
        database_object::add_to_cache('plugin_version_db_version', 1, [$version]);

        return $version;
    }

    /**
     * install
     * This runs the install function of the plugin and inserts a row into
     * the update_info table to indicate that it's installed.
     */
    public function install(): bool
    {
        if (
            $this->_plugin instanceof AmpachePlugin
            && $this->_plugin->install()
        ) {
            $this->set_plugin_version($this->_plugin->version);

            return true;
        }

        return false;
    }

    /**
     * is_valid
     * This checks to make sure the plugin has the required functions and
     * settings. Ampache requires public variables name, description, and
     * version (as an int), and methods install, uninstall, and load. We
     * also check that Ampache's database version falls within the min/max
     * version specified by the plugin.
     */
    public function is_valid(): bool
    {
        if (!$this->_plugin instanceof AmpachePlugin) {
            return false;
        }

        /* Check the plugin to make sure it's got the needed vars */
        if ($this->_plugin->name === '') {
            return false;
        }

        if ($this->_plugin->description === '') {
            return false;
        }

        if ($this->_plugin->version === '') {
            return false;
        }

        /* Make sure it's within the version confines */
        $db_version = $this->get_ampache_db_version();

        if (
            empty($db_version)
            || $db_version < $this->_plugin->min_ampache
        ) {
            return false;
        }

        return $db_version <= $this->_plugin->max_ampache;
    }

    /**
     * load
     * This calls the plugin's load function
     */
    public function load(User $user): bool
    {
        if (!$this->_plugin instanceof AmpachePlugin) {
            return false;
        }

        $user->set_preferences();

        return $this->_plugin->load($user);
    }

    /**
     * remove_plugin_version
     * This removes the version row from the db done on uninstall
     */
    public function remove_plugin_version(): void
    {
        if (!$this->_plugin instanceof AmpachePlugin) {
            return;
        }

        self::getUpdateInfoRepository()->removePluginVersion($this->_plugin->name);
        self::$_version_cache = null;
    }

    /**
     * set_plugin_version
     * This sets the plugin version in the update_info table
     */
    public function set_plugin_version(string $version): void
    {
        if (!$this->_plugin instanceof AmpachePlugin) {
            return;
        }

        self::getUpdateInfoRepository()->setPluginVersion($this->_plugin->name, (int) $version);
        self::$_version_cache = null;
    }

    /**
     * uninstall
     * This runs the uninstall function of the plugin and removes the row
     * from the update_info table to indicate that it isn't installed.
     */
    public function uninstall(): bool
    {
        if (
            $this->_plugin instanceof AmpachePlugin
            && $this->_plugin->uninstall()
        ) {
            $this->remove_plugin_version();

            return true;
        }

        return false;
    }

    /**
     * upgrade
     * This runs the upgrade function of the plugin (if it exists) and
     * updates the database to indicate our new version.
     */
    public function upgrade(): bool
    {
        if (
            $this->_plugin instanceof AmpachePlugin
            && $this->_plugin->upgrade()
        ) {
            $this->set_plugin_version($this->_plugin->version);

            return true;
        }

        return false;
    }
}
