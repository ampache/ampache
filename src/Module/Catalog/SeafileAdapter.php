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
        $options = [
            'http' => [
                'header' => "Content-type: application/x-www-form-urlencoded\r\n",
                'method' => 'POST',
                'content' => http_build_query(['username' => $username, 'password' => $password])
            ]
        ];

        $result = file_get_contents($server_uri . '/api2/auth-token/', false, stream_context_create($options));

        if (!$result) {
            throw new Exception(T_("Could not authenticate with Seafile"));
        }

        $token = json_decode($result);

        return $token->token;
    }

    // download a file, optionally limited to just enough to be able to read its metadata tags(currently 2MB)

    public function download(stdClass $file, bool $partial = false): string
    {
        $path    = implode('/', array_map(rawurlencode(...), explode('/', $file->dir . $file->name)));
        $url     = json_decode($this->api('/api2/repos/' . $this->library?->id . '/file/?reuse=1&p=' . $path)->body);
        $headers = [];
        if ($partial) {
            // grab a full 2 meg in case meta has image in it or something
            $headers['Range'] = 'bytes=0-2097152';
        }

        $tempfilename = Core::get_tmp_dir() . DIRECTORY_SEPARATOR . $file->name;
        file_put_contents($tempfilename, $this->get((string) $url, $headers)->body);

        return $tempfilename;
    }

    /**
     * run a function for all files in the Seafile library, listed in one recursive call
     * the function receives a directory item (type, name, size, dir...) and should return 1 if the file was added, 0 otherwise
     * Returns number added, or -1 on failure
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

    // given a database-stored "virtual" path, return the path & filename

    /**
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

    // find the library

    /**
     * prepare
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

    // do we have all the info we need?

    /**
     * ready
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

    // given a given path & filename, return the "virtual" path string which will be stored in the database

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
     */
    private function get(string $url, array $headers = []): Response
    {
        while (true) {
            $response = Requests::get($url, $headers, Core::requests_options(['timeout' => 300]));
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
     * the items of a folder, or every file under it when recursive; each item gets the folder it sits in as dir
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
