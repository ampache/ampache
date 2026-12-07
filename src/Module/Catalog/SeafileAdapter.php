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

namespace Ampache\Module\Catalog;

use Ampache\Module\System\AmpError;
use Ampache\Module\System\Core;
use Exception;
use stdClass;
use WpOrg\Requests\Exception\Http as HttpException;
use WpOrg\Requests\Hooks;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

class SeafileAdapter
{
    /** @var array<string, stdClass[]> */
    private array $directory_cache = [];

    /** the library as Seafile lists it: id, name... */
    private ?stdClass $library = null;

    /**
     * SeafileAdapter constructor.
     */
    public function __construct(
        private readonly ?string $server,
        private readonly ?string $library_name,
        private readonly ?int $call_delay,
        private readonly ?string $api_key,
    ) {}

    /**
     * request API key from Seafile Server based on username and password
     * @throws Exception
     */
    public static function request_api_key(string $server_uri, string $username, string $password): string
    {
        $response = Requests::post(
            rtrim($server_uri, '/') . '/api2/auth-token/',
            [],
            ['username' => $username, 'password' => $password],
            Core::requests_options(['timeout' => 60])
        );
        if (!$response->success) {
            throw new Exception(T_("Could not authenticate with Seafile"));
        }

        return json_decode($response->body)->token;
    }

    /**
     * The slash-separated path a stored virtual path stands for: library, then directory, then file name
     */
    public static function to_folder_path(string $file_path): string
    {
        $split = explode('|', $file_path, 3);
        if (count($split) < 3) {
            return trim($file_path, '/');
        }

        return implode('/', array_filter(
            [trim($split[0], '/'), trim($split[1], '/'), trim($split[2], '/')],
            static fn(string $part): bool => $part !== ''
        ));
    }

    /**
     * Downloads a file to the tmp dir; partial keeps its first 2 MB, enough for tags with embedded art
     */
    public function download(stdClass $file, bool $partial = false): string
    {
        $path    = implode('/', array_map(rawurlencode(...), explode('/', $file->dir . $file->name)));
        $url     = json_decode($this->api('/api2/repos/' . $this->library?->id . '/file/?reuse=1&p=' . $path)->body);
        $headers = [];
        if ($partial) {
            $headers['Range'] = 'bytes=0-2097152';
        }

        // a big file on a slow link takes what it takes, only a transfer stalled for a minute is dropped
        $hooks = new Hooks();
        $hooks->register('curl.before_send', static function ($handle): void {
            curl_setopt_array($handle, [CURLOPT_TIMEOUT => 0, CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 60]);
        });

        // a folder of its own keeps the file name, which tags fall back on, and two plays of one name apart
        $folder = Core::get_tmp_dir() . DIRECTORY_SEPARATOR . uniqid('seafile-', true);
        mkdir($folder);
        $tempfilename = $folder . DIRECTORY_SEPARATOR . $file->name;
        file_put_contents($tempfilename, $this->get((string) $url, $headers, ['hooks' => $hooks])->body);

        return $tempfilename;
    }

    /**
     * Runs $func on every file of the library and returns how many it added, -1 when prepare() has not run
     * @param callable(stdClass): int $func
     */
    public function for_all_files(callable $func): int
    {
        if (!$this->library instanceof stdClass) {
            return -1;
        }

        $count = 0;
        foreach ($this->list_directory('/', true) as $item) {
            $count += $func($item);
        }

        return $count;
    }

    /**
     * Splits a virtual path stored in the database into the folder and the file name
     * @return array{
     *     path: string,
     *     filename: string
     * }
     */
    public function from_virtual_path(string $file_path): array
    {
        $split = explode('|', $file_path);

        return [
            'path' => $split[1],
            'filename' => $split[2],
        ];
    }

    public function get_file(string $path, string $name): ?stdClass
    {
        foreach ($this->get_cached_directory($path) ?? [] as $file) {
            if ($file->name === $name) {
                return $file;
            }
        }

        return null;
    }

    /**
     * get_format_string
     */
    public function get_format_string(): string
    {
        return 'Seafile server "' . $this->server . '", library "' . $this->library_name . '"';
    }

    /**
     * Finds the library by name, once; false, with an error to show, when the server has no such library
     */
    public function prepare(): bool
    {
        if ($this->library instanceof stdClass) {
            return true;
        }

        if (!$this->ready()) {
            return false;
        }

        /** @var stdClass[] $libraries */
        $libraries = json_decode($this->api('/api2/repos/')->body);
        foreach ($libraries as $library) {
            if ($library->name == $this->library_name) {
                $this->library = $library;

                return true;
            }
        }

        AmpError::add(
            'general',
            sprintf(
                T_('Could not find the Seafile library called "%s", no media was updated'),
                $this->library_name
            )
        );

        return false;
    }

    /**
     * Whether the catalog has everything needed to reach the Seafile library
     */
    public function ready(): bool
    {
        return (
            $this->server != null
            && $this->api_key != null
            && $this->library_name != null
            && $this->call_delay != null
        );
    }

    /**
     * The "library|/folder/|name" path stored in the database for a Seafile file
     */
    public function to_virtual_path(stdClass $file): string
    {
        return ($this->library->name ?? '') . '|' . $file->dir . '|' . $file->name;
    }

    /**
     * GETs a path of the Seafile api, waiting the configured delay first
     */
    private function api(string $path): Response
    {
        usleep((int) $this->call_delay * 1000);

        return $this->get(rtrim((string) $this->server, '/') . $path, ['Authorization' => 'Token ' . $this->api_key]);
    }

    /**
     * GETs a url; a throttled call waits the seconds Seafile asks and retries, any other error status throws
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     */
    private function get(string $url, array $headers = [], array $options = []): Response
    {
        while (true) {
            $response = Requests::get($url, $headers, Core::requests_options($options + ['timeout' => 60]));
            if ($response->status_code !== 429) {
                $response->throw_for_status();

                return $response;
            }

            preg_match('/(\d+) sec/', (string) (json_decode($response->body)->detail ?? ''), $matches);
            $secs = (int) ($matches[1] ?? 0);

            debug_event('SeafileAdapter', sprintf('Throttled by Seafile, waiting %d seconds.', $secs), 5);
            sleep($secs + 1);
        }
    }

    /**
     * @return stdClass[]|null
     */
    private function get_cached_directory(string $path): ?array
    {
        if (array_key_exists($path, $this->directory_cache)) {
            $directory = $this->directory_cache[$path];

            if ($directory !== []) {
                return $directory;
            }

            return null;
        }

        if (!$this->library instanceof stdClass) {
            return null;
        }

        try {
            $directory = $this->list_directory($path);
        } catch (HttpException $httpException) {
            if ($httpException->getCode() === 404) {
                return null;
            }

            throw $httpException;
        }

        $this->directory_cache[$path] = $directory;

        return $directory;
    }

    /**
     * The items of a folder, or every file under it when recursive, each with the folder it sits in as dir
     * @return stdClass[]
     */
    private function list_directory(string $path, bool $recursive = false): array
    {
        $query = '?p=' . rawurlencode($path);
        if ($recursive) {
            $query .= '&recursive=1&t=f';
        }

        $items = json_decode($this->api('/api/v2.1/repos/' . $this->library?->id . '/dir/' . $query)->body)->dirent_list;
        foreach ($items as $item) {
            // a recursive listing drops the trailing slash the stored virtual paths keep
            $item->dir = rtrim((string) $item->parent_dir, '/') . '/';
        }

        return $items;
    }
}
