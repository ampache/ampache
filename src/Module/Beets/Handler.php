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

namespace Ampache\Module\Beets;

/**
 * Description of handler
 *
 * @author raziel
 */
abstract class Handler
{
    /** Beets fields that Ampache reads under another name */
    protected const array RENAMED_FIELDS = [
        'mb_trackid' => 'mbid',
        'albumtype' => 'release_type',
        'albumstatus' => 'release_status',
        'catalognum' => 'catalog_number',
        'albumdisambig' => 'version',
        'disctitle' => 'disksubtitle',
    ];

    // Seperator between command and arguments
    protected string $commandSeperator;

    /** @var array<string, array{string, string}> */
    protected array $fieldMapping = [];

    private Catalog $handler;
    private string $handlerCommand;

    /**
     * Get a command to get songs with a timestamp in $tag newer than $time.
     * For example: 'ls added:2014-10-02..'
     */
    public function getTimedCommand(string $command, string $tag, int $time): string
    {
        $commandParts = [$command];
        if ($time > 0) {
            $commandParts[] = $tag . ':' . date('Y-m-d', $time) . '..';
        } else {
            // Add an empty part so we get a trailing slash if needed
            $commandParts[] = '';
        }

        return implode($this->commandSeperator, $commandParts);
    }

    /**
     * setHandler
     */
    public function setHandler(Catalog $handler, string $command): void
    {
        $this->handler        = $handler;
        $this->handlerCommand = $command;
    }

    /**
     * Starts a command
     */
    abstract public function start(string $command): void;

    /**
     * Call function from the dispatcher e.g. to store the new song
     * @param array<string, mixed> $data
     */
    protected function dispatch(array $data): void
    {
        if (is_callable([$this->handler, $this->handlerCommand])) {
            call_user_func([$this->handler, $this->handlerCommand], $data);
        }
    }

    /**
     * Resolves the differences between Beets and Ampache properties
     * @param array<string, mixed> $song
     * @return array<string, mixed>
     */
    protected function mapFields(array $song): array
    {
        foreach ($this->fieldMapping as $from => $to) {
            [$key, $format] = $to;
            $song[$key]     = sprintf($format, $song[$from]);
        }

        foreach (static::RENAMED_FIELDS as $from => $to) {
            if (isset($song[$from])) {
                $song[$to] = $song[$from];
            }
        }

        $song['genre'] = preg_split('/[\s]?[,|;][\s?]/', (string) $song['genre']);

        return $song;
    }
}
