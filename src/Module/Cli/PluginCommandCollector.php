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
use Ampache\Module\System\LegacyLogger;
use Ampache\Module\System\Plugin\Plugin;
use Ampache\Module\System\Plugin\PluginTypeEnum;
use Ampache\Plugin\PluginCliInterface;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * A plugin command has to be named `plugin:<plugin name>:<action>`, so no plugin can take over a core command name
 */
final readonly class PluginCommandCollector implements PluginCommandCollectorInterface
{
    public function __construct(
        private ContainerInterface $container,
        private LoggerInterface $logger,
    ) {}

    #[Override]
    public function collect(): array
    {
        $commands = [];
        foreach (Plugin::get_plugins(PluginTypeEnum::CLI_COMMANDS) as $name) {
            $plugin = new Plugin($name);
            if ($plugin->_plugin instanceof PluginCliInterface) {
                array_push($commands, ...$this->forPlugin($plugin->_plugin->name, $plugin->_plugin));
            }
        }

        return $commands;
    }

    /**
     * @return list<Command>
     */
    public function forPlugin(string $pluginName, PluginCliInterface $plugin): array
    {
        $prefix   = 'plugin:' . preg_replace('/[^a-z0-9]+/', '', strtolower($pluginName)) . ':';
        $commands = [];

        foreach ($plugin->get_cli_commands() as $entry) {
            $command = ($entry instanceof Command) ? $entry : $this->container->get($entry);
            if (!$command instanceof Command || !str_starts_with($command->name(), $prefix)) {
                $this->logger->warning(
                    sprintf('Plugin %s command %s is not named %s<action>, skipping', $pluginName, ($entry instanceof Command) ? $entry->name() : $entry, $prefix),
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );
                continue;
            }

            $commands[] = $command;
        }

        return $commands;
    }
}
