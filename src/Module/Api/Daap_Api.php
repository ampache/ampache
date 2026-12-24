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

namespace Ampache\Module\Api;

use Ampache\Config\AmpConfig;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Query\Search;
use Ampache\Module\Statistics\Rating;
use Ampache\Module\System\Core;
use Ampache\Module\System\Dba;
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Tag;
use CurlHandle;

/**
 * DAAP Class
 *
 * This class wrap Ampache to DAAP API functions. See https://github.com/andytinycat/daapdocs/blob/master/daapdocs.txt
 * These are all static calls.
 */
class Daap_Api
{
    public const int AMPACHEID_SMARTPL = 400000000;

    public const int BASE_LIBRARY = 0;

    /** @var array<string> */
    public static array $metas = [
        'dmap.itemid',
        'dmap.itemname',
        'dmap.itemkind',
        'dmap.persistentid',
        'daap.songalbum',
        'daap.songartist',
        'daap.songbitrate',
        'daap.songbeatsperminute',
        'daap.songcomment',
        'daap.songcompilation',
        'daap.songcomposer',
        'daap.songdateadded',
        'daap.songdatemodified',
        'daap.songdisccount',
        'daap.songdiscnumber',
        'daap.songdisabled',
        'daap.songeqpreset',
        'daap.songformat',
        'daap.songgenre',
        'daap.songdescription',
        'daap.songrelativevolume',
        'daap.songsamplerate',
        'daap.songsize',
        'daap.songstarttime',
        'daap.songstoptime',
        'daap.songtime',
        'daap.songtrackcount',
        'daap.songtracknumber',
        'daap.songuserrating',
        'daap.songyear',
        'daap.songdatakind',
        'daap.songdataurl',
        'com.apple.itunes.norm-volume',
    ];

    /** @var array<string, array{type: string, code: string}> */
    public static array $tags = [];

    public static function apiOutput(string $string): void
    {
        self::_setHeaders();

        if (Core::get_server('REQUEST_METHOD') != 'OPTIONS') {
            header("Content-length: " . strlen($string));
            echo $string;
        } else {
            header("Content-type: text/plain");
            header("Content-length: 0");
        }
    }

    /**
     * base_library
     */
    public static function base_library(): string
    {
        $library = self::_tlv('dmap.itemid', Daap_Api::BASE_LIBRARY);
        $library .= self::_tlv('dmap.persistentid', Daap_Api::BASE_LIBRARY);
        $library .= self::_tlv('dmap.itemname', 'Music');
        $library .= self::_tlv('daap.baseplaylist', 1);
        $counts = Catalog::get_server_counts(0);
        $library .= self::_tlv('dmap.itemcount', $counts['song']);

        return self::_tlv('dmap.listingitem', $library);
    }

    /**
     * content_codes
     * @param array<mixed> $input
     */
    public static function content_codes(array $input): void
    {
        $output = self::_tlv('dmap.status', 200);
        foreach (self::$tags as $name => $tag) {
            $entry = self::_tlv('dmap.contentcodesname', $name);
            $pcode = str_split($tag['code']);
            $icode = (ord($pcode[0]) << 24) + (ord($pcode[1]) << 16) + (ord($pcode[2]) << 8) + ord($pcode[3]);
            $entry .= self::_tlv('dmap.contentcodesnumber', $icode);
            $entry .= self::_tlv('dmap.contentcodestype', self::_get_type_id($tag['type']));
            $output .= self::_tlv('dmap.dictionary', $entry);
        }

        $output = self::_tlv('dmap.contentcodesresponse', $output);
        self::apiOutput($output);
    }

    public static function create_dictionary(): void
    {
        self::_add_dict('mdcl', 'list', 'dmap.dictionary'); // a dictionary entry
        self::_add_dict('mstt', 'int', 'dmap.status'); // the response status code, these appear to be http status codes
        self::_add_dict('miid', 'int', 'dmap.itemid'); // an item's id
        self::_add_dict('minm', 'string', 'dmap.itemname'); // an items name
        self::_add_dict(
            'mikd',
            'byte',
            'dmap.itemkind'
        ); // the kind of item. So far, only '2' has been seen, an audio file?
        self::_add_dict('mper', 'long', 'dmap.persistentid'); // a persistent id
        self::_add_dict('mcon', 'list', 'dmap.container'); // an arbitrary container
        self::_add_dict('mcti', 'int', 'dmap.containeritemid'); // the id of an item in its container
        self::_add_dict('mpco', 'int', 'dmap.parentcontainerid');
        self::_add_dict('msts', 'string', 'dmap.statusstring');
        self::_add_dict('mimc', 'int', 'dmap.itemcount'); // number of items in a container
        self::_add_dict('mrco', 'int', 'dmap.returnedcount'); // number of items returned in a request
        self::_add_dict('mtco', 'int', 'dmap.specifiedtotalcount'); // number of items in response to a request
        self::_add_dict('mctc', 'int', 'dmap.containercount');
        self::_add_dict('mlcl', 'list', 'dmap.listing'); // a list
        self::_add_dict('mlit', 'list', 'dmap.listingitem'); // a single item in said list
        self::_add_dict('mbcl', 'list', 'dmap.bag');
        self::_add_dict('mdcl', 'list', 'dmap.dictionary');
        self::_add_dict('msrv', 'list', 'dmap.serverinforesponse'); // response to a /server-info
        self::_add_dict('msau', 'byte', 'dmap.authenticationmethod');
        self::_add_dict('mslr', 'byte', 'dmap.loginrequired');
        self::_add_dict('mpro', 'version', 'dmap.protocolversion');
        self::_add_dict('apro', 'version', 'daap.protocolversion');
        self::_add_dict('msal', 'byte', 'dmap.supportsautologout');
        self::_add_dict('msup', 'byte', 'dmap.supportsupdate');
        self::_add_dict('mspi', 'byte', 'dmap.supportspersistentids');
        self::_add_dict('msex', 'byte', 'dmap.supportsextensions');
        self::_add_dict('msbr', 'byte', 'dmap.supportsbrowse');
        self::_add_dict('msqy', 'byte', 'dmap.supportsquery');
        self::_add_dict('msix', 'byte', 'dmap.supportsindex');
        self::_add_dict('msrs', 'byte', 'dmap.supportsresolve');
        self::_add_dict('mstm', 'int', 'dmap.timeoutinterval');
        self::_add_dict('msdc', 'int', 'dmap.databasescount');
        self::_add_dict('mccr', 'list', 'dmap.contentcodesresponse'); // response to a /content-codes
        self::_add_dict('mcnm', 'int', 'dmap.contentcodesnumber'); // the four letter code
        self::_add_dict('mcna', 'string', 'dmap.contentcodesname'); // the full name of the code
        self::_add_dict('mcty', 'short', 'dmap.contentcodestype'); // the type of the code
        self::_add_dict('mlog', 'list', 'dmap.loginresponse'); // response to a /login
        self::_add_dict('mlid', 'int', 'dmap.sessionid'); // the session id for the login session
        self::_add_dict('mupd', 'list', 'dmap.updateresponse'); // response to a /update
        self::_add_dict('musr', 'int', 'dmap.serverrevision'); // revision to use for requests
        self::_add_dict('muty', 'byte', 'dmap.updatetype');
        self::_add_dict('mudl', 'list', 'dmap.deletedidlisting'); // used in updates?
        self::_add_dict('avdb', 'list', 'daap.serverdatabases'); // response to a /databases
        self::_add_dict('abpro', 'list', 'daap.databasebrowse');
        self::_add_dict('abal', 'list', 'daap.browsealbumlisting');
        self::_add_dict('abar', 'list', 'daap.browseartistlisting');
        self::_add_dict('abcp', 'list', 'daap.browsecomposerlisting');
        self::_add_dict('abgn', 'list', 'daap.browsegenrelisting');
        self::_add_dict('adbs', 'list', 'daap.databasesongs'); // response to a /databases/id/items
        self::_add_dict('asal', 'string', 'daap.songalbum');
        self::_add_dict('asar', 'string', 'daap.songartist');
        self::_add_dict('ascp', 'string', 'daap.songcomposer');
        self::_add_dict('asbt', 'short', 'daap.songsbeatsperminute');
        self::_add_dict('asbr', 'short', 'daap.songbitrate');
        self::_add_dict('ascm', 'string', 'daap.songcomment');
        self::_add_dict('asco', 'byte', 'daap.songcompilation');
        self::_add_dict('asda', 'date', 'daap.songdateadded');
        self::_add_dict('asdm', 'date', 'daap.songdatemodified');
        self::_add_dict('asdc', 'short', 'daap.songdiscount');
        self::_add_dict('asdn', 'short', 'daap.songdiscnumber');
        self::_add_dict('asdb', 'byte', 'daap.songdisabled');
        self::_add_dict('aseq', 'string', 'daap.songqpreset');
        self::_add_dict('asfm', 'string', 'daap.songformat');
        self::_add_dict('asgn', 'string', 'daap.songgenre');
        self::_add_dict('asdt', 'string', 'daap.songdescription');
        self::_add_dict('asrv', 'byte', 'daap.songrelativevolume');
        self::_add_dict('assr', 'int', 'daap.songsamplerate');
        self::_add_dict('assz', 'int', 'daap.songsize');
        self::_add_dict('asst', 'int', 'daap.songstarttime'); // in milliseconds
        self::_add_dict('assp', 'int', 'daap.songstoptime'); // in milliseconds
        self::_add_dict('astm', 'int', 'daap.songtime'); // in milliseconds
        self::_add_dict('astc', 'short', 'daap.songtrackcount');
        self::_add_dict('astn', 'short', 'daap.songtracknumber');
        self::_add_dict('asur', 'byte', 'daap.songuserrating');
        self::_add_dict('asyr', 'short', 'daap.songyear');
        self::_add_dict('asdk', 'byte', 'daap.songdatakind');
        self::_add_dict('asul', 'string', 'daap.songdataurl');
        self::_add_dict('aply', 'list', 'daap.databaseplaylists'); // response to a /databases/id/containers
        self::_add_dict('abpl', 'byte', 'daap.baseplaylist');
        self::_add_dict('apso', 'list', 'daap.playlistsongs'); // response to a /databases/id/containers/id/items
        self::_add_dict('prsv', 'list', 'daap.resolve');
        self::_add_dict('arif', 'list', 'daap.resolveinfo');
        self::_add_dict('ated', 'short', 'daap.supportsextradata');
        self::_add_dict('asgr', 'short', 'daap.supportsgroups');
        self::_add_dict('aeMQ', 'byte', 'daap.aeMQ');
        self::_add_dict('aeTr', 'byte', 'daap.aeTr');
        self::_add_dict('aeSL', 'byte', 'daap.aeSL');
        self::_add_dict('aeSR', 'byte', 'daap.aeSR');
        self::_add_dict('msed', 'byte', 'dmap.supportsedit');
        self::_add_dict('aeNV', 'int', 'com.apple.itunes.norm-volume');
        self::_add_dict('aeSP', 'byte', 'com.apple.itunes.smart-playlist');
    }

    public static function createApiError(string $tag, int $code, string $msg = ''): bool
    {
        $output = self::_tlv('dmap.status', $code);
        if (!empty($msg)) {
            $output .= self::_tlv('dmap.statusstring', $msg);
        }
        $output = self::_tlv($tag, $output);
        self::apiOutput($output);

        return false;
    }

    public static function createError(int $code): bool
    {
        $error = "";
        switch ($code) {
            case 404:
                $error = "Not Found";
                break;
            case 401:
                $error = "Unauthorized";
                break;
            case 500:
                $error = "Internal Server Error";
                break;
        }
        header("Content-type: text/html");
        header("HTTP/1.0 " . $code . " " . $error, true, $code);

        $html = "<!DOCTYPE html><html><head><title>" . $error . "</title></head><body><h1>" . $code . " " . $error . "</h1></body></html>";
        self::apiOutput($html);

        return false;
    }

    /**
     * databases
     * @param array<mixed> $input
     */
    public static function databases(array $input): bool
    {
        $output = '';
        // Database list
        if (count($input) == 0) {
            if (!self::_check_session('daap.serverdatabases')) {
                return false;
            }

            $output = self::_tlv('dmap.status', 200);
            $output .= self::_tlv('dmap.updatetype', 0);
            $output .= self::_tlv('dmap.specifiedtotalcount', 1);
            $output .= self::_tlv('dmap.returnedcount', 1);

            $tlv = self::_tlv('dmap.itemid', 1);
            $tlv .= self::_tlv('dmap.persistentid', 1);
            $tlv .= self::_tlv('dmap.itemname', 'Ampache');
            $counts = Catalog::get_server_counts(0);
            $tlv .= self::_tlv('dmap.itemcount', $counts['song']);
            $tlv .= self::_tlv('dmap.containercount', count(Playlist::get_playlists()));
            $tlv = self::_tlv('dmap.listingitem', $tlv);
            $output .= self::_tlv('dmap.listing', $tlv);

            $output = self::_tlv('daap.serverdatabases', $output);
        } elseif (count($input) == 2) {
            if ($input[1] == 'items') {
                // Songs list
                if (!self::_check_session('daap.databasesongs')) {
                    return false;
                }

                $output = self::_catalog_songs();
                $output = self::_tlv('daap.databasesongs', $output);
            } elseif ($input[1] == 'containers') {
                // Playlist list
                if (!self::_check_session('daap.databaseplaylists')) {
                    return false;
                }

                $output = self::_tlv('dmap.status', 200);
                $output .= self::_tlv('dmap.updatetype', 0);

                $playlists = Playlist::get_playlists();
                $searches  = Search::get_searches();
                $output .= self::_tlv('dmap.specifiedtotalcount', count($playlists) + count($searches) + 1);
                $output .= self::_tlv('dmap.returnedcount', count($playlists) + count($searches) + 1);

                $library = self::base_library();
                foreach ($playlists as $playlist_id) {
                    $playlist = new Playlist($playlist_id);
                    $library .= self::tlv_playlist($playlist);
                }
                foreach ($searches as $search) {
                    $playlist = new Search($search['id'], 'song');
                    $library .= self::tlv_playlist($playlist, true);
                }
                $output .= self::_tlv('dmap.listing', $library);

                $output = self::_tlv('daap.databaseplaylists', $output);
            }
        } elseif (count($input) == 3) {
            // Stream
            if ($input[1] == 'items') {
                if (!self::_check_session('daap.databasesongs')) {
                    return false;
                }

                $finfo = explode('.', (string) $input[2]);
                if (count($finfo) == 2) {
                    $object_id = (int) ($finfo[0]);
                    $type      = $finfo[1];

                    $params  = '';
                    $headers = apache_request_headers();
                    $client  = $headers['User-Agent'];
                    if (!empty($client)) {
                        $client = urlencode(preg_replace('/[\s\/]/', '_', $client));
                        $params .= '&client=' . $client;
                    }
                    $params .= '&transcode_to=' . $type;
                    $className = ObjectTypeToClassNameMapper::map('song');
                    /** @var Song $media */
                    $media = new $className($object_id);
                    $url   = $media->play_url($params, 'api', true, -1);
                    self::follow_stream($url);

                    return false;
                }
            }
        } elseif (count($input) == 4) {
            // Playlist
            if ($input[1] == 'containers' && $input[3] == 'items') {
                $object_id = (int) ($input[2]);

                if (!self::_check_session('daap.playlistsongs')) {
                    return false;
                }

                if ($object_id == Daap_Api::BASE_LIBRARY) {
                    $output = self::_catalog_songs();
                    $output = self::_tlv('daap.playlistsongs', $output);
                } else {
                    if ($object_id > Daap_Api::AMPACHEID_SMARTPL) {
                        $object_id -= Daap_Api::AMPACHEID_SMARTPL;
                        $playlist = new Search($object_id, 'song');
                    } else {
                        $playlist = new Playlist($object_id);
                    }

                    if ($playlist->isNew()) {
                        self::createApiError('daap.playlistsongs', 500, 'Invalid playlist id: ' . $object_id);
                    } else {
                        $meta   = explode(',', strtolower(Core::get_get('meta')));
                        $output = self::_tlv('dmap.status', 200);
                        $output .= self::_tlv('dmap.updatetype', 0);
                        $items    = $playlist->get_items();
                        $song_ids = [];
                        foreach ($items as $item) {
                            if ($item['object_type']->value == 'song') {
                                $song_ids[] = $item['object_id'];
                            }
                        }
                        Song::build_cache($song_ids);
                        $songs = [];
                        foreach ($song_ids as $song_id) {
                            $songs[] = new Song($song_id);
                        }
                        $output .= self::_tlv('dmap.specifiedtotalcount', count($songs));
                        $output .= self::_tlv('dmap.returnedcount', count($songs));
                        $output .= self::_tlv('dmap.listing', self::_tlv_songs($songs, $meta));

                        $output = self::_tlv('daap.playlistsongs', $output);
                    }
                }
            }
        }
        self::apiOutput($output);

        return true;
    }

    /**
     * follow_stream
     */
    public static function follow_stream(string $url): void
    {
        set_time_limit(0);
        ob_end_clean();
        if (function_exists('curl_version')) {
            $headers      = apache_request_headers();
            $reqheaders   = [];
            $reqheaders[] = "User-Agent: " . urlencode(preg_replace('/[\s\/]+/', '_', $headers['User-Agent']));
            if (array_key_exists('Range', $headers)) {
                $reqheaders[] = "Range: " . $headers['Range'];
            }
            // Curl support, we stream transparently to avoid redirect. Redirect can fail on few clients
            $curl = curl_init($url);
            if ($curl) {
                curl_setopt_array(
                    $curl,
                    [
                        CURLOPT_HTTPHEADER => $reqheaders,
                        CURLOPT_HEADER => false,
                        CURLOPT_RETURNTRANSFER => false,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_WRITEFUNCTION => self::output_body(...),
                        CURLOPT_HEADERFUNCTION => self::output_header(...),
                        // Ignore invalid certificate
                        // Default trusted chain is crap anyway and currently no custom CA option
                        CURLOPT_SSL_VERIFYPEER => false,
                        CURLOPT_SSL_VERIFYHOST => 0,
                        CURLOPT_TIMEOUT => 0
                    ]
                );
                curl_exec($curl);
            }
        } else {
            // Stream media using http redirect if no curl support
            header("Location: " . $url);
        }
    }

    /**
     * login
     * @param array<mixed> $input
     */
    public static function login(array $input): void
    {
        if (!self::_check_auth('dmap.loginresponse')) {
            return;
        }

        // Create a new daap session
        $sql = "INSERT INTO `daap_session` (`creationdate`) VALUES (?)";
        Dba::write($sql, [time()]);
        $sid = (int) Dba::insert_id();

        $output = self::_tlv('dmap.status', 200);
        $output .= self::_tlv('dmap.sessionid', $sid);

        $output = self::_tlv('dmap.loginresponse', $output);
        self::apiOutput($output);
    }

    /**
     * logout
     * @param array<mixed> $input
     */
    public static function logout(array $input): void
    {
        if (!self::_check_auth()) {
            return;
        }

        $sql = "DELETE FROM `daap_session` WHERE `id` = ?;";
        Dba::write($sql, [Core::get_get('session-id')]);

        self::_setHeaders();
        header("HTTP/1.0 204 Logout Successful", true, 204);
    }

    public static function output_body(CurlHandle $curl, string $data): int
    {
        unset($curl);

        echo $data;
        ob_flush();

        return strlen($data);
    }

    public static function output_header(CurlHandle $curl, string $header): int
    {
        unset($curl);

        $rheader = trim($header);
        $rhpart  = explode(':', $rheader);
        if (!empty($rheader) && count($rhpart) > 1) {
            if ($rhpart[0] != "Transfer-Encoding") {
                header($rheader);
            }
        }

        return strlen($header);
    }

    /**
     * server_info (Based on the server_info part of the forkedd-daapd project)
     * @param array<mixed> $input
     */
    public static function server_info(array $input): void
    {
        $output = self::_tlv('dmap.status', 200);
        $output .= self::_tlv('dmap.protocolversion', '0.2.0.0');
        $output .= self::_tlv('dmap.itemname', 'Ampache');
        $output .= self::_tlv('daap.protocolversion', '0.3.0.0');
        $output .= self::_tlv('daap.supportsextradata', 0); // daap.supportsextradata
        $output .= self::_tlv('daap.supportsgroups', 0);
        $output .= self::_tlv('daap.aeMQ', 1); // unknown - used by iTunes
        $output .= self::_tlv('daap.aeTr', 1); // unknown - used by iTunes
        $output .= self::_tlv('daap.aeSL', 1); // unknown - used by iTunes
        $output .= self::_tlv('daap.aeSR', 1); // unknown - used by iTunes
        $output .= self::_tlv('dmap.supportsedit', 0);

        if (AmpConfig::get('daap_pass')) {
            $output .= self::_tlv('dmap.loginrequired', 1);
        } else {
            $output .= self::_tlv('dmap.loginrequired', 0);
        }
        $output .= self::_tlv('dmap.timeoutinterval', 1800);
        $output .= self::_tlv('dmap.supportsautologout', 1);

        $output .= self::_tlv('dmap.authenticationmethod', 2); // FIXME im not shre about this value "2"?
        $output .= self::_tlv('dmap.supportsupdate', 1);
        $output .= self::_tlv('dmap.supportspersistentids', 1); // FIXME im not sure if ampache supports it
        $output .= self::_tlv('dmap.supportsextensions', 0);
        $output .= self::_tlv('dmap.supportsbrowse', 0);
        $output .= self::_tlv('dmap.supportsquery', 0);
        $output .= self::_tlv('dmap.supportsindex', 0);
        $output .= self::_tlv('dmap.databasescount', 1);

        $output = self::_tlv('dmap.serverinforesponse', $output);
        self::apiOutput($output);
    }

    public static function tlv_playlist(Playlist|Search $playlist, bool $isSmart = false): string
    {
        $pl_id = (($isSmart) ? Daap_Api::AMPACHEID_SMARTPL : 0) + $playlist->id;
        $plist = self::_tlv('dmap.itemid', $pl_id);
        $plist .= self::_tlv('dmap.persistentid', $pl_id);
        $plist .= self::_tlv('dmap.itemname', $playlist->name);
        $plist .= self::_tlv('dmap.itemcount', count($playlist->get_items()));
        if ($isSmart) {
            $plist .= self::_tlv('com.apple.itunes.smart-playlist', 1);
        }

        return self::_tlv('dmap.listingitem', $plist);
    }

    /**
     * update
     * @param array<mixed> $input
     */
    public static function update(array $input): void
    {
        if (!self::_check_session('dmap.updateresponse')) {
            return;
        }

        $output = self::_tlv('dmap.serverrevision', Catalog::getLastUpdate());
        $output .= self::_tlv('dmap.status', 200);

        $output = self::_tlv('dmap.updateresponse', $output);
        self::apiOutput($output);
    }

    private static function _add_dict(string $code, string $type, string $name): void
    {
        self::$tags[$name] = [
            'type' => $type,
            'code' => $code,
        ];
    }

    /**
     * _catalog_songs
     */
    private static function _catalog_songs(): string
    {
        // $type = filter_input(INPUT_GET, 'type', FILTER_SANITIZE_SPECIAL_CHARS);
        $meta   = explode(',', strtolower(Core::get_get('meta')));
        $output = self::_tlv('dmap.status', 200);
        $output .= self::_tlv('dmap.updatetype', 0);

        $songs    = [];
        $catalogs = Catalog::get_catalogs();
        foreach ($catalogs as $catalog_id) {
            $catalog = Catalog::create_from_id($catalog_id);
            if ($catalog === null) {
                break;
            }
            $songs = array_merge($songs, $catalog->get_songs());
        }

        $output .= self::_tlv('dmap.specifiedtotalcount', count($songs));
        $output .= self::_tlv('dmap.returnedcount', count($songs));
        $output .= self::_tlv('dmap.listing', self::_tlv_songs($songs, $meta));

        return $output;
    }

    private static function _check_auth(string $code = ''): bool
    {
        $authenticated = false;
        $pass          = AmpConfig::get('daap_pass');
        // DAAP password specified, need to authenticate the client
        if (!empty($pass)) {
            $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
            if ($auth === '' && function_exists('apache_request_headers')) {
                $auth = apache_request_headers()['Authorization'] ?? '';
            }
            if (str_starts_with(strtolower((string) $auth), 'basic')) {
                $decauth  = base64_decode(substr($auth, 6));
                $userpass = explode(':', (string) $decauth);
                if (count($userpass) == 2) {
                    if (hash_equals((string) $pass, $userpass[1])) {
                        $authenticated = true;
                    }
                }
            }
        } else {
            $authenticated = true;
        }

        if (!$authenticated) {
            debug_event(self::class, 'Authentication failed. Wrong DAAP password?', 3);
            if (!empty($code)) {
                self::createApiError($code, 403);
            }
        }

        return $authenticated;
    }

    /**
     * Requires both a valid daap_pass (when configured) and an active, non-expired
     * daap_session row, rejecting the request instead of just logging on failure.
     */
    private static function _check_session(string $code): bool
    {
        // Purge expired sessions
        $sql = "DELETE FROM `daap_session` WHERE `creationdate` < ?";
        Dba::write($sql, [time() - 1800]);

        if (!self::_check_auth($code)) {
            return false;
        }

        $session_id = Core::get_get('session-id');
        if (!isset($_GET['session-id']) || $session_id === '') {
            debug_event(self::class, 'Missing session id.', 2);
            self::createApiError($code, 403);

            return false;
        }

        $sql        = "SELECT * FROM `daap_session` WHERE `id` = ?;";
        $db_results = Dba::read($sql, [$session_id]);

        if (Dba::num_rows($db_results) == 0) {
            debug_event(self::class, 'Unknown session id `' . $session_id . '`.', 4);
            self::createApiError($code, 403);

            return false;
        }

        return true;
    }

    private static function _get_type_id(string $type): int
    {
        switch ($type) {
            case 'byte':
                return 1;
            case 'unsigned byte':
                return 2;
            case 'short':
                return 3;
            case 'unsigned short':
                return 4;
            case 'int':
                return 5;
            case 'unsigned int':
                return 6;
            case 'long':
                return 7;
            case 'unsigned long':
                return 8;
            case 'string':
                return 9;
            case 'date':
                // represented as a 4 byte integer
                return 10;
            case 'version':
                // represented as a 4 singles bytes, e.g. 0.1.0.0 or as two shorts, e.g. 1.0
                return 11;
            case 'list':
                return 12;
            default:
                return 0;
        }
    }

    private static function _setHeaders(): void
    {
        header("Content-Type: application/x-dmap-tagged");
        header("DAAP-Server: Ampache");
        header("Accept-Ranges: bytes");
        header("Cache-Control: no-cache");
        header("Expires: -1");
    }

    private static function _tlv(string $tag, mixed $value): string
    {
        if (array_key_exists($tag, self::$tags)) {
            $code = self::$tags[$tag]['code'];
            switch (self::$tags[$tag]['type']) {
                case 'byte':
                    return self::_tlv_byte($code, $value);
                case 'short':
                    return self::_tlv_short($code, $value);
                case 'int':
                    return self::_tlv_int($code, $value);
                case 'long':
                    return self::_tlv_long($code, $value);
                case 'string':
                    return self::_tlv_string($code, $value);
                case 'date':
                    return self::_tlv_date($code, $value);
                case 'version':
                    return self::_tlv_version($code, $value);
                case 'list':
                    return self::_tlv_list($code, $value);
                default:
                    debug_event(self::class, 'Unsupported tag type `' . self::$tags[$tag]['type'] . '`.', 3);
                    break;
            }

            return $code . pack("N", strlen((string) $value)) . $value;
        }
        debug_event(self::class, 'Unknown DAAP tag `' . $tag . '`.', 3);

        return '';
    }

    private static function _tlv_byte(string $tag, int $value): string
    {
        return $tag . "\x00\x00\x00\x01" . pack("C", $value);
    }

    private static function _tlv_date(string $tag, int $value): string
    {
        return self::_tlv_int($tag, $value);
    }

    private static function _tlv_int(string $tag, int $value): string
    {
        return $tag . "\x00\x00\x00\x04" . pack("N", $value);
    }

    private static function _tlv_list(string $tag, mixed $value): string
    {
        return self::_tlv_string($tag, $value);
    }

    private static function _tlv_long(string $tag, int $value): string
    {
        // Really?! PHP...
        // Need to split value into two 32-bit integer because php pack function doesn't support 64-bit integer...
        $higher = ($value >> 32) & 0xffffffff;
        $lower  = $value & 0xffffffff;

        return $tag . "\x00\x00\x00\x08" . pack("NN", $higher, $lower);
    }

    private static function _tlv_short(string $tag, int $value): string
    {
        return $tag . "\x00\x00\x00\x02" . pack("n", $value);
    }

    /**
     * @param array<int, Song> $songs
     * @param array<int, string> $meta
     */
    private static function _tlv_songs(array $songs, array $meta): string
    {
        if (array_search('all', $meta) > -1) {
            $meta = self::$metas;
        }
        $tlv_out = '';
        /** @var Song $song */
        foreach ($songs as $song) {
            $output = self::_tlv('dmap.itemkind', 2);
            $output .= self::_tlv('dmap.itemid', $song->id);

            foreach ($meta as $tag) {
                switch ($tag) {
                    case 'dmap.itemname':
                        $output .= self::_tlv($tag, $song->get_fullname());
                        break;
                    case 'dmap.containeritemid':
                        /* case 'dmap.persistentid': */ $output .= self::_tlv($tag, $song->id);
                        break;
                    case 'daap.songalbum':
                        $output .= self::_tlv($tag, $song->get_album_fullname());
                        break;
                    case 'daap.songartist':
                        $output .= self::_tlv($tag, $song->get_parent_fullname());
                        break;
                    case 'daap.songcomposer':
                        $output .= self::_tlv($tag, $song->composer);
                        break;
                    case 'daap.songbitrate':
                        $output .= self::_tlv($tag, (int) ($song->bitrate / 1000));
                        break;
                    case 'daap.songcomment':
                        $output .= self::_tlv($tag, $song->comment);
                        break;
                    case 'daap.songdateadded':
                        $output .= self::_tlv($tag, $song->addition_time);
                        break;
                    case 'daap.songdatemodified':
                        if ($song->update_time) {
                            $output .= self::_tlv($tag, $song->update_time);
                        }
                        break;
                    case 'daap.songdiscnumber':
                        $output .= self::_tlv($tag, $song->disk);
                        break;
                    case 'daap.songformat':
                        $output .= self::_tlv($tag, $song->type);
                        break;
                    case 'daap.songgenre':
                        $output .= self::_tlv($tag, Tag::get_display($song->get_tags(), false, 'song'));
                        break;
                    case 'daap.songsamplerate':
                        $output .= self::_tlv($tag, $song->rate);
                        break;
                    case 'daap.songsize':
                        $output .= self::_tlv($tag, $song->size);
                        break;
                    case 'daap.songtime':
                        $output .= self::_tlv($tag, $song->time * 1000);
                        break;
                    case 'daap.songtracknumber':
                        $output .= self::_tlv($tag, $song->track);
                        break;
                    case 'daap.songuserrating':
                        $rating       = new Rating($song->id, "song");
                        $rating_value = $rating->get_average_rating();
                        $output .= self::_tlv($tag, $rating_value);
                        break;
                    case 'daap.songyear':
                        $output .= self::_tlv($tag, $song->year);
                        break;
                }
            }
            $tlv_out .= self::_tlv('dmap.listingitem', $output);
        }

        return $tlv_out;
    }

    private static function _tlv_string(string $tag, mixed $value): string
    {
        return $tag . pack("N", strlen((string) $value)) . $value;
    }

    private static function _tlv_version(string $tag, string $value): string
    {
        $values = explode('.', $value);
        if (count($values) == 4) {
            return $tag . "\x00\x00\x00\x04" . pack("C", $values[0]) . pack("C", $values[1]) . pack("C", $values[2]) . pack("C", $values[3]);
        }
        debug_event(self::class, 'Malformed `' . $tag . '` version `' . $value . '`.', 3);

        return '';
    }
}
