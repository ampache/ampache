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

use Ampache\Config\AmpConfig;
use Ampache\Gui\NowPlaying\NowPlayingView;
use Ampache\Module\Api\Api;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Playback\Stream;
use Ampache\Module\System\Core;
use Ampache\Module\System\Dba;
use Ampache\Module\Util\Ui;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\User;
use Gettext\Generator\ArrayGenerator;
use Gettext\Loader\MoLoader;
use Gettext\Translator;
use Gettext\TranslatorFunctions;
use Psr\Log\LoggerInterface;

/**
 * set_memory_limit
 * This function attempts to change the php memory limit using init_set.
 * Will never reduce it below the current setting.
 */
function set_memory_limit(int|string $new_limit): void
{
    $current_limit = ini_get('memory_limit');
    if ($current_limit == -1) {
        return;
    }

    $current_limit = Ui::unformat_bytes($current_limit);
    $new_limit     = Ui::unformat_bytes($new_limit);

    if ($current_limit < $new_limit) {
        ini_set('memory_limit', $new_limit);
    }
}

/**
 * scrub_in
 * Run on inputs, stuff that might get stuck in our db
 *
 * @param array<array-key, mixed>|string $input
 * @return ($input is array ? list<string> : string)
 */
function scrub_in(array|string $input): array|string
{
    if (!is_array($input)) {
        return stripslashes(htmlspecialchars(strip_tags($input), ENT_NOQUOTES, AmpConfig::get('site_charset', 'UTF-8')));
    }
    $results = [];
    foreach ($input as $item) {
        $results[] = scrub_in((string) $item);
    }

    return $results;
}

/**
 * scrub_out
 * This function is used to escape user data that is getting redisplayed
 * onto the page, it htmlentities the mojo
 * This is the inverse of the scrub_in function
 * (Not deprecated yet see Ui::scrubOut)
 */
function scrub_out(?string $string): string
{
    if ($string === null) {
        return '';
    }

    return htmlentities($string, ENT_QUOTES, AmpConfig::get('site_charset', 'UTF-8'));
}

/**
 * unhtmlentities
 * Undoes htmlentities()
 */
function unhtmlentities(string $string): string
{
    return html_entity_decode($string, ENT_QUOTES, AmpConfig::get('site_charset', 'UTF-8'));
}

/**
 * make_bool
 * This takes a value and returns what we consider to be the correct boolean
 * value. We need a special function because PHP considers "false" to be true.
 *
 */
function make_bool(bool|int|string|null $string): bool
{
    if (is_bool($string)) {
        return $string;
    }
    if ($string === null) {
        return false;
    }
    if (strcasecmp((string) $string, 'false') == 0 || $string === '0' || $string === 0) {
        return false;
    }

    return (bool) $string;
}

/**
 * invert_bool
 * This returns the opposite of what you've got
 */
function invert_bool(bool|string $value): bool
{
    return !make_bool($value);
}

/**
 * get_languages
 * This function does a dir of ./locale and pulls the names of the
 * different languages installed, this means that all you have to do
 * is drop one in and it will show up on the context menu. It returns
 * in the form of an array of names
 * @return array<string, string>
 */
function get_languages(): array
{
    /* Open the locale directory */
    $handle = opendir(__DIR__ . '/../../locale');

    if (!is_resource($handle)) {
        debug_event('general.lib', 'Error unable to open locale directory', 1);

        return ["en_US" => "English (US)"];
    }

    $results = [];

    while (false !== ($file = readdir($handle))) {
        $full_file = __DIR__ . '/../../locale/' . $file;

        // Check to see if it's a directory
        if (
            is_dir($full_file)
            && !str_starts_with($file, '.')
            && $file != 'base'
        ) {
            $name = match ($file) {
                'af_ZA' => 'Afrikaans',
                'bg_BG' => '&#x0411;&#x044a;&#x043b;&#x0433;&#x0430;&#x0440;&#x0441;&#x043a;&#x0438;',
                'ca_ES' => 'Catal&#224;',
                'cs_CZ' => '&#x010c;esky',
                'da_DK' => 'Dansk',
                'de_CH' => 'Deutschschweiz',
                'de_DE' => 'Deutsch',
                'el_GR' => 'Greek',
                'en_AU' => 'English (AU)',
                'en_GB' => 'English (UK)',
                'en_US' => 'English (US)',
                'es_AR' => 'Espa&#241;ol (AR)',
                'es_ES' => 'Espa&#241;ol',
                'es_MX' => 'Espa&#241;ol (MX)',
                'et_EE' => 'Eesti',
                'eu_ES' => 'Euskara',
                'fi_FI' => 'Suomi',
                'fr_BE' => 'Fran&#231;ais de Belgique ',
                'fr_FR' => 'Fran&#231;ais',
                'ga_IE' => 'Gaeilge',
                'gl_ES' => 'Galician',
                'hi_IN' => 'Hindi',
                'hu_HU' => 'Magyar',
                'id_ID' => 'Indonesia',
                'is_IS' => 'Icelandic',
                'it_IT' => 'Italiano',
                'ja_JP' => '&#x65e5;&#x672c;&#x8a9e;',
                'ko_KR' => '&#xd55c;&#xad6d;&#xb9d0;',
                'lt_LT' => 'Lietuvi&#371;',
                'lv_LV' => 'Latvie&#353;u',
                'nb_NO' => 'Norsk',
                'nl_NL' => 'Nederlands',
                'no_NO' => 'Norsk bokm&#229;l',
                'pl_PL' => 'Polski',
                'pt_BR' => 'Portugu&#234;s Brasileiro',
                'pt_PT' => 'Portugu&#234;s',
                'ro_RO' => 'Rom&#226;n&#259;',
                'ru_RU' => '&#1056;&#1091;&#1089;&#1089;&#1082;&#1080;&#1081;',
                'sk_SK' => 'Sloven&#269;ina',
                'sl_SI' => 'Sloven&#353;&#269;ina',
                'sr_CS' => 'Srpski',
                'sv_SE' => 'Svenska',
                'tr_TR' => 'T&#252;rk&#231;e',
                'uk_UA' => 'Українська',
                'vi_VN' => 'Ti&#7871;ng Vi&#7879;t',
                'zh_CN' => '&#31616;&#20307;&#20013;&#25991;',
                'zh_TW' => '&#32321;&#39636;&#20013;&#25991;',
                'zh-Hant' => '&#32321;&#39636;&#20013;&#25991; (' . $file . ')',
                'zh_SG' => 'Chinese (Singapore)',
                'ar_SA' => '&#1575;&#1604;&#1593;&#1585;&#1576;&#1610;&#1577;',
                'he_IL' => '&#1506;&#1489;&#1512;&#1497;&#1514;',
                'fa_IR' => '&#1601;&#1575;&#1585;&#1587;&#1610;',
                default => sprintf(
                    /* HINT: File */
                    T_('Unknown %s'),
                    '(' . $file . ')'
                ),
            };

            $results[$file] = $name;
        }
    }

    // Sort the list of languages by country code
    ksort($results);

    // Prepend English (US)
    return ["en_US" => "English (US)"] + $results;
}

/**
 * is_rtl
 * This checks whether to be a Right-To-Left language.
 */
function is_rtl(string $locale): bool
{
    return in_array($locale, ["he_IL", "fa_IR", "ar_SA"]);
}

// Declare apache_request_headers and getallheaders if it don't exists (PHP <= 5.3 + FastCGI)
if (!function_exists('apache_request_headers')) {
    /**
     * @return array<string, mixed>
     */
    function apache_request_headers(): array
    {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (str_starts_with($name, 'HTTP_')) {
                $name           = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))));
                $headers[$name] = $value;
            } elseif ($name == "CONTENT_TYPE") {
                $headers["Content-Type"] = $value;
            } elseif ($name == "CONTENT_LENGTH") {
                $headers["Content-Length"] = $value;
            }
        }

        return $headers;
    }
}
if (!function_exists('getallheaders')) {
    /**
     * @return array<string, mixed>
     */
    function getallheaders(): array
    {
        return apache_request_headers();
    }
}

/**
 * check_http_referer
 * Check the http referer's origin against the server web_path's origin
 */
function check_http_referer(): bool
{
    $referer = Core::get_server('HTTP_REFERER');

    $web_path = AmpConfig::get_web_path('/client');

    if (
        empty($referer)
        && empty($web_path)
    ) {
        // cli / tests
        return true;
    }

    if (empty($referer) || empty($web_path)) {
        return false;
    }

    // a substring match accepts any referer that merely embeds web_path; compare parsed origins so only an exact match passes
    $referer_origin  = parse_url($referer);
    $web_path_origin = parse_url($web_path);

    if (
        $referer_origin === false
        || $web_path_origin === false
        || empty($referer_origin['scheme'])
        || empty($referer_origin['host'])
        || empty($web_path_origin['scheme'])
        || empty($web_path_origin['host'])
    ) {
        return false;
    }

    $referer_port  = $referer_origin['port'] ?? (strcasecmp((string) $referer_origin['scheme'], 'https') === 0 ? 443 : 80);
    $web_path_port = $web_path_origin['port'] ?? (strcasecmp((string) $web_path_origin['scheme'], 'https') === 0 ? 443 : 80);

    return strcasecmp((string) $referer_origin['scheme'], (string) $web_path_origin['scheme']) === 0
        && strcasecmp((string) $referer_origin['host'], (string) $web_path_origin['host']) === 0
        && $referer_port === $web_path_port;
}

/**
 * get_current_path
 */
function get_current_path(): string
{
    if (strlen((string) $_SERVER['PHP_SELF'])) {
        $root = $_SERVER['PHP_SELF'];
    } else {
        $root = $_SERVER['REQUEST_URI'];
    }

    return (string) $root;
}

/**
 * get_web_path
 */
function get_web_path(): string
{
    $root = get_current_path();

    return (string) preg_replace('#(.*)/(\w+\.php)$#', '$1', $root);
}

/**
 * get_datetime
 */
function get_datetime(DateTimeInterface|int $time, string $date_format = 'short', string $time_format = 'short', string $overwrite = ''): string
{
    if ($time instanceof DateTimeInterface) {
        $time = $time->getTimestamp();
    }

    // allow time or date only
    $date_type = ($date_format == 'none') ? IntlDateFormatter::NONE : IntlDateFormatter::SHORT;
    $time_type = ($time_format == 'none') ? IntlDateFormatter::NONE : IntlDateFormatter::SHORT;
    // if no override is set but you have a custom_datetime
    $pattern  = ($overwrite == '') ? (string) AmpConfig::get('custom_datetime', '') : $overwrite;
    $timezone = (!empty(AmpConfig::get('custom_timezone')))
        ? AmpConfig::get('custom_timezone')
        : AmpConfig::get('date_timezone');

    // get your locale and set the date based on that, unless you have 'custom_datetime set'
    $locale = AmpConfig::get('lang', 'en_US');
    $format = new IntlDateFormatter($locale, $date_type, $time_type, $timezone, null, $pattern);

    return $format->format($time) ?: '';
}

/**
 * check_config_values
 * checks to make sure that they have at least set the needed variables
 * @param array<string, mixed> $conf
 */
function check_config_values(array $conf): bool
{
    if (!$conf['database_hostname']) {
        return false;
    }
    if (!$conf['database_name']) {
        return false;
    }
    if (!$conf['database_username']) {
        return false;
    }
    if (!$conf['session_length']) {
        return false;
    }
    if (!$conf['session_name']) {
        return false;
    }
    if (!isset($conf['session_cookielife'])) {
        return false;
    }
    if (!isset($conf['session_cookiesecure'])) {
        return false;
    }

    return ! (
        isset($conf['debug'])
        && !isset($conf['log_path'])
    );
}

/**
 * return_bytes
 * @noinspection PhpMissingBreakStatementInspection
 */
function return_bytes(string $val): int
{
    $val  = trim($val);
    $last = strtolower((string) $val[strlen($val) - 1]);
    switch ($last) {
        case 'g':
            $val = (int) $val * 1024;
            // Intentional break fall-through
        case 'm':
            $val = (int) $val * 1024;
            // Intentional break fall-through
        case 'k':
            $val = (int) $val * 1024;
            break;
    }

    return (int) $val;
}

/**
 * check_config_writable
 * This checks whether we can write the config file
 */
function check_config_writable(): bool
{
    // file exists && is writable, or dir is writable
    return ((file_exists(__DIR__ . '/../../config/ampache.cfg.php') && is_writeable(__DIR__ . '/../../config/ampache.cfg.php'))
        || (!file_exists(__DIR__ . '/../../config/ampache.cfg.php') && is_writeable(__DIR__ . '/../../config/')));
}

/**
 * check_htaccess_rest_writable
 */
function check_htaccess_rest_writable(): bool
{
    return ((file_exists(__DIR__ . '/../../public/rest/.htaccess') && is_writeable(__DIR__ . '/../../public/rest/.htaccess'))
        || (!file_exists(__DIR__ . '/../../public/rest/.htaccess') && is_writeable(__DIR__ . '/../../public/rest/')));
}

/**
 * check_htaccess_play_writable
 */
function check_htaccess_play_writable(): bool
{
    return ((file_exists(__DIR__ . '/../../public/client/play/.htaccess') && is_writeable(__DIR__ . '/../../public/client/play/.htaccess'))
        || (!file_exists(__DIR__ . '/../../public/client/play/.htaccess') && is_writeable(__DIR__ . '/../../public/client/play/')));
}

/**
 * check_htaccess_jellyfin_writable
 */
function check_htaccess_jellyfin_writable(): bool
{
    return ((file_exists(__DIR__ . '/../../public/jellyfin/.htaccess') && is_writeable(__DIR__ . '/../../public/jellyfin/.htaccess'))
        || (!file_exists(__DIR__ . '/../../public/jellyfin/.htaccess') && is_writeable(__DIR__ . '/../../public/jellyfin/')));
}

/**
 * check_htaccess_public_writable
 */
function check_htaccess_public_writable(): bool
{
    return ((file_exists(__DIR__ . '/../../public/client/.htaccess') && is_writeable(__DIR__ . '/../../public/client/.htaccess'))
        || (!file_exists(__DIR__ . '/../../public/client/.htaccess') && is_writeable(__DIR__ . '/../../public/client/')));
}

/**
 * debug_result
 * Convenience function to format the output.
 */
function debug_result(bool|string $status = false, ?string $value = null, string $comment = ''): string
{
    $class = ($status) ? 'success' : 'danger';

    if ($value === null) {
        $value = ($status) ? T_('OK') : T_('Error');
    }

    return '<button type="button" class="btn btn-' . $class . '">' . scrub_out($value)
        . '<em>' . $comment . '</em></button>';
}

/**
 * ampache_error_handler
 *
 * An error handler for ampache that traps as many errors as it can and logs
 * them.
 */
function ampache_error_handler(int $errno, string $errstr, string $errfile, int $errline): bool
{
    $level = 1;

    switch ($errno) {
        case E_WARNING:
            $error_name = 'Runtime Error';
            break;
        case E_COMPILE_WARNING:
        case E_NOTICE:
        case E_CORE_WARNING:
            $error_name = 'Warning';
            $level      = 6;
            break;
        case E_ERROR:
            $error_name = 'Fatal run-time Error';
            break;
        case E_PARSE:
            $error_name = 'Parse Error';
            break;
        case E_CORE_ERROR:
            $error_name = 'Fatal Core Error';
            break;
        case E_COMPILE_ERROR:
            $error_name = 'Zend run-time Error';
            break;
        case E_DEPRECATED:
        case E_USER_DEPRECATED:
            $error_name = 'Deprecated';
            $level      = 6;
            break;
        case E_ALL:
            $error_name = "Strict Error";
            break;
        default:
            $error_name = "Error";
            $level      = 2;
            break;
    }

    // List of things that should only be displayed if they told us to turn
    // on the firehose
    $ignores = [
        // We know var is deprecated, shut up
        'var: Deprecated. Please use the public/private/protected modifiers',
        // getid3 spews errors, yay!
        'getimagesize() [',
        'Non-static method getid3',
        'Assigning the return value of new by reference is deprecated',
        // The XML-RPC lib is broken (kinda)
        'used as offset, casting to integer',
    ];

    foreach ($ignores as $ignore) {
        if (str_contains($errstr, $ignore)) {
            $error_name = 'Ignored ' . $error_name;
            $level      = 7;
        }
    }

    // Deprecation notices coming from third-party code in vendor/ are noise we can't fix; bury them
    // unless the firehose is on, but still surface deprecations from our own code.
    if (
        ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED)
        && str_contains(str_replace('\\', '/', $errfile), '/vendor/')
    ) {
        $error_name = 'Ignored ' . $error_name;
        $level      = 7;
    }

    if (!(error_reporting() & $errno)) {
        // Ignored, probably via @. But not really, so use the super-sekrit level
        $level = 7;
    }

    if (str_contains($errstr, 'date.timezone')) {
        $error_name = 'Warning';
        $errstr     = 'You have not set a valid timezone (date.timezone) in your php.ini file. This may cause display issues with dates. This warning is non-critical and not caused by Ampache.';
    }

    $log_line = "[$error_name] $errstr in file $errfile($errline)";
    debug_event('log.lib', $log_line, $level, 'ampache');

    return true;
}

/**
 * debug_event
 * This function is called inside Ampache, it's actually a wrapper for the
 * log_event. It checks config for debug and debug_level and only
 * calls log event if both requirements are met.
 *
 * @deprecated Use LegacyLogger
 */
function debug_event(string $type, string $message, int $level, string $username = ''): bool
{
    if (!$username && Core::get_global('user') instanceof User) {
        $username = Core::get_global('user')->username;
    }

    global $dic;
    if (!$dic) {
        return false;
    }

    $logger = $dic->get(LoggerInterface::class);

    // If the message is multiple lines, make multiple log lines
    foreach (explode("\n", $message) as $line) {
        $logger->log(
            $level,
            $line,
            [
                'username' => $username,
                'event_type' => $type
            ]
        );
    }

    return true;
}

/**
 * @param int[]|null $catalogs
 * @param array<string, mixed>|null $options
 */
function catalog_worker(string $action, ?array $catalogs = null, ?array $options = null): void
{
    $sse_url = AmpConfig::get_web_path() . "/server/sse.server.php?worker=catalog&action=" . $action . "&catalogs=" . urlencode(json_encode($catalogs) ?: '');
    if ($options) {
        $sse_url .= "&options=" . urlencode(json_encode($options) ?: '');
    }

    echo '<script>';
    echo "sse_worker('$sse_url');";
    echo "</script>\n";
}

/**
 * return_referer
 * returns the script part of the referer address passed by the web browser
 * this is not %100 accurate. Also because this is not passed by us we need
 * to clean it up, take the filename then check for a /admin/ and dump the rest
 */
function return_referer(): string
{
    $referer = Core::get_server('HTTP_REFERER');

    // client-side navigation rewrites the address bar before its fetch goes out, so the referer can equal this exact request.
    $refererParts = parse_url($referer) ?: [];
    $refererUri   = ($refererParts['path'] ?? '') . (isset($refererParts['query']) ? '?' . $refererParts['query'] : '');
    if ($refererUri !== '' && $refererUri === Core::get_server('REQUEST_URI')) {
        return 'index.php';
    }

    if (str_ends_with($referer, '/')) {
        $file = 'index.php';
    } else {
        $file = basename($referer);
        /* Strip off the filename */
        $referer = substr($referer, 0, strlen($referer) - strlen($file));
    }

    if (substr($referer, strlen($referer) - 6, 6) == 'admin/') {
        $file = 'admin/' . $file;
    }

    return $file;
}

/**
 * The most options a parent select will hold before the edit dialogs offer a search field instead.
 */
const SELECT_LIST_LIMIT = 1000;

/**
 * A search field bound to `$name`, holding the id in a second field so a picked parent posts its id and a typed one its name.
 */
function show_parent_search(string $name, string $key, int $object_id, string $object_name, string $target): void
{
    // the box you type in carries no name of its own, so only one of the two hidden fields is ever posted
    echo sprintf(
        '<input type="text" id="%s_search" class="parent-search" value="%s" data-target="%s" autocomplete="off">' . "\n",
        $key,
        scrub_out($object_name),
        $target
    );
    echo sprintf('<input type="hidden" id="%s" name="%s" value="%d">' . "\n", $key, $name, $object_id);
    echo sprintf('<input type="hidden" id="%s_name" name="%s_name" value="" disabled="disabled">' . "\n", $key, $name);
    // the bundle is a deferred module: on a full page load it runs after this, but before DOMContentLoaded
    echo sprintf('<script>window.parentSearch ? parentSearch("%1$s") : document.addEventListener("DOMContentLoaded", () => parentSearch("%1$s"));</script>' . "\n", $key);
}

/**
 * A select of every album this user can see, or a search field once there are more of them than SELECT_LIST_LIMIT.
 */
function show_album_select(string $name, int $album_id = 0, bool $allow_add = false, int $song_id = 0, bool $allow_none = false, ?int $user_id = null): void
{
    static $album_id_cnt = 0;

    // Generate key to use for HTML element ID
    if ($song_id) {
        $key = "album_select_" . $song_id;
    } else {
        $key = "album_select_c" . ++$album_id_cnt;
    }

    $sql    = "SELECT `album`.`id`, `album`.`name`, `album`.`prefix` FROM `album` ";
    $params = [];
    $where  = [];
    if ($user_id !== null) {
        $sql .= "INNER JOIN `artist` ON `artist`.`id` = `album`.`album_artist` ";
        $where[]  = "`album`.`album_artist` IS NOT NULL AND `artist`.`user` = ?";
        $params[] = $user_id;
    }

    // the list is a catalog browse like any other, so it shows what this user is allowed to see
    $user = Core::get_global('user');
    if (AmpConfig::get('catalog_filter') && $user instanceof User) {
        $where[] = Catalog::get_user_filter('album', $user->getId());
    }

    if ($where !== []) {
        $sql .= 'WHERE ' . implode(' AND ', $where) . ' ';
    }

    // `name` is indexed and the prefix is put back in php, so the sort is read from the index instead of built in a temp table
    $sql .= 'ORDER BY `album`.`name` LIMIT ' . (SELECT_LIST_LIMIT + 1);
    $db_results = Dba::read($sql, $params);
    $rows       = [];
    while ($row = Dba::fetch_assoc($db_results)) {
        $rows[] = $row;
    }

    $count = count($rows);
    if ($count > SELECT_LIST_LIMIT) {
        $album = new Album($album_id);
        show_parent_search($name, $key, $album_id, $album->get_fullname(), 'album');

        return;
    }

    // Added ID field so we can easily observe this element
    echo "<select name=\"$name\" id=\"$key\">\n";

    if ($allow_none) {
        echo "\t<option value=\"-2\"></option>\n";
    }

    foreach ($rows as $row) {
        $selected   = '';
        $album_name = trim($row['prefix'] . " " . $row['name']);
        if ($row['id'] == $album_id) {
            $selected = "selected=\"selected\"";
        }

        echo "\t<option value=\"" . $row['id'] . "\" $selected>" . scrub_out($album_name) . "</option>\n";
    }

    if ($allow_add) {
        // Append additional option to the end with value=-1
        echo "\t<option value=\"-1\">" . T_('Add New') . "...</option>\n";
    }

    echo "</select>\n";

    if ($count === 0) {
        echo "<script>check_inline_song_edit('" . $name . "', " . $song_id . ")</script>\n";
    }
}

/**
 * A select of every artist this user can see, or a search field once there are more of them than SELECT_LIST_LIMIT.
 */
function show_artist_select(string $name, int $artist_id = 0, bool $allow_add = false, int $song_id = 0, bool $allow_none = false, ?int $user_id = null): void
{
    static $artist_id_cnt = 0;
    // Generate key to use for HTML element ID
    if ($song_id) {
        $key = $name . "_select_" . $song_id;
    } else {
        $key = $name . "_select_c" . ++$artist_id_cnt;
    }

    $sql    = "SELECT `artist`.`id`, `artist`.`name`, `artist`.`prefix` FROM `artist` ";
    $params = [];
    $where  = [];
    if ($user_id !== null) {
        $where[]  = '`user` = ?';
        $params[] = $user_id;
    }

    // the list is a catalog browse like any other, so it shows what this user is allowed to see
    $user = Core::get_global('user');
    if (AmpConfig::get('catalog_filter') && $user instanceof User) {
        $where[] = Catalog::get_user_filter('artist', $user->getId());
    }

    if ($where !== []) {
        $sql .= 'WHERE ' . implode(' AND ', $where) . ' ';
    }

    // `name` is indexed and the prefix is put back in php, so the sort is read from the index instead of built in a temp table
    $sql .= 'ORDER BY `artist`.`name` LIMIT ' . (SELECT_LIST_LIMIT + 1);
    $db_results = Dba::read($sql, $params);
    $rows       = [];
    while ($row = Dba::fetch_assoc($db_results)) {
        $rows[] = $row;
    }

    $count = count($rows);
    if ($count > SELECT_LIST_LIMIT) {
        show_parent_search($name, $key, $artist_id, Artist::get_fullname_by_id($artist_id), 'artist');

        return;
    }

    echo "<select name=\"$name\" id=\"$key\">\n";

    if ($allow_none) {
        echo "\t<option value=\"-2\"></option>\n";
    }

    foreach ($rows as $row) {
        $selected = ($row['id'] == $artist_id)
            ? "selected=\"selected\""
            : '';

        echo "\t<option value=\"" . $row['id'] . "\" $selected>" . scrub_out(trim($row['prefix'] . ' ' . $row['name'])) . "</option>\n";
    }

    if ($allow_add) {
        // Append additional option to the end with value=-1
        echo "\t<option value=\"-1\">" . T_('Add New') . "...</option>\n";
    }

    echo "</select>\n";

    if ($count === 0) {
        echo "<script>check_inline_song_edit('" . $name . "', " . $song_id . ")</script>\n";
    }
}

/**
 * show_catalog_select
 * Yet another one of these buggers. this shows a drop down of all of your
 * catalogs.
 */
function show_catalog_select(string $name, int $catalog_id, bool $allow_none = false, string $gather_types = '', string $catalog_type = ''): void
{
    echo "<select name=\"$name\">\n";

    $params = [];
    $sql    = "SELECT `id`, `name` FROM `catalog` ";
    $where  = "WHERE";
    if (!empty($gather_types)) {
        $sql .= $where . " `gather_types` = ? ";
        $params[] = $gather_types;
        $where    = "AND";
    }

    if (!empty($catalog_type)) {
        $sql .= $where . " `catalog_type` = ? ";
        $params[] = $catalog_type;
    }
    $sql .= "ORDER BY `name`;";
    $db_results = Dba::read($sql, $params);
    $results    = [];
    while ($row = Dba::fetch_assoc($db_results)) {
        $results[] = $row;
    }

    if (
        empty($results)
        && !empty($gather_types)
    ) {
        /* HINT: Requested object string/id/type ("album", "myusername", "some song title", 1298376) */
        echo "\t<option value=\"-1\" selected=\"selected\">" . sprintf(T_('Not Found: %s'), $gather_types) . "</option>\n";
    } elseif ($allow_none) {
        echo "\t<option value=\"-1\">" . T_('None') . "</option>\n";
    }

    foreach ($results as $row) {
        $selected = '';
        if ($row['id'] == (string) $catalog_id) {
            $selected = "selected=\"selected\"";
        }

        echo "\t<option value=\"" . $row['id'] . "\" $selected>" . scrub_out($row['name']) . "</option>\n";
    }

    echo "</select>\n";
}

/**
 * show_license_select
 * This displays a select of every license we've got in Ampache.
 * It's used by the Edit page and takes a $name and a $license_id
 */
function show_license_select(string $name, ?int $license_id = 0, ?int $song_id = 0): void
{
    static $license_id_cnt = 0;

    // Generate key to use for HTML element ID
    if ($song_id > 0) {
        $key = "license_select_" . $song_id;
    } else {
        $key = "license_select_c" . ++$license_id_cnt;
    }

    // Added ID field so we can easily observe this element
    echo "<select name=\"$name\" id=\"$key\">\n";

    $sql        = "SELECT `id`, `name`, `description`, `external_link` FROM `license` WHERE `order` != 0 ORDER BY `order`";
    $db_results = Dba::read($sql);

    while ($row = Dba::fetch_assoc($db_results)) {
        $selected = '';
        if ($row['id'] == $license_id) {
            $selected = "selected=\"selected\"";
        }

        echo "\t<option value=\"" . $row['id'] . "\" $selected";
        if (!empty($row['description'])) {
            echo " title=\"" . addslashes($row['description']) . "\"";
        }
        if (!empty($row['external_link'])) {
            echo " data-link=\"" . $row['external_link'] . "\"";
        }
        echo ">" . scrub_out($row['name']) . "</option>\n";
    }

    echo "</select>\n";
    echo "<a href=\"javascript:show_selected_license_link('" . $key . "');\"><br>" . T_('View License') . " " . Ui::get_material_symbol('exit_to_app') . "</a>";
}

/**
 * show_user_select
 * This one is for users! shows a select/option statement so you can pick a user
 * to blame
 */
function show_user_select(string $name, string $selected = ''): void
{
    echo "<select name=\"$name\">\n";
    echo "\t<option value=\"-1\">" . T_('All') . "</option>\n";

    $sql        = "SELECT `id`, `username`, `fullname` FROM `user` ORDER BY `fullname`";
    $db_results = Dba::read($sql);

    while ($row = Dba::fetch_assoc($db_results)) {
        $select_txt = '';
        if ($row['id'] == $selected) {
            $select_txt = 'selected="selected"';
        }
        // If they don't have a full name, revert to the username
        $row['fullname'] = $row['fullname'] ?: $row['username'];

        echo "\t<option value=\"" . $row['id'] . "\" $select_txt>" . scrub_out($row['fullname']) . "</option>\n";
    }

    echo "</select>\n";
}

function xoutput_headers(): void
{
    $output = (Core::get_request('xoutput') !== '') ? Core::get_request('xoutput') : 'xml';
    if ($output == 'xml') {
        header("Content-type: text/xml; charset=" . AmpConfig::get('site_charset', 'UTF-8'));
        header("Content-Disposition: attachment; filename=ajax.xml");
    } else {
        header("Content-type: application/json; charset=" . AmpConfig::get('site_charset', 'UTF-8'));
    }

    header("Expires: Tuesday, 27 Mar 1984 05:00:00 GMT");
    header("Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT");
    header("Cache-Control: no-store, no-cache, must-revalidate");
    header("Pragma: no-cache");
}

/**
 * @param array<string|int, mixed> $array
 */
function xoutput_from_array(array $array, bool $callback = false, string $type = ''): string
{
    // Top level only: this is the ajax fragment map, one entry per target element, and each of them
    // has to carry its own icon definitions. A $callback pass is Api recursing through nested data.
    if (!$callback) {
        foreach ($array as $key => $value) {
            if (is_string($value)) {
                $array[$key] = Ui::make_fragment_self_contained($value);
            }
        }
    }

    $output = (Core::get_request('xoutput') !== '') ? Core::get_request('xoutput') : 'xml';
    if ($output == 'xml') {
        return Api::output_xml_from_array($array, $callback, $type);
    } elseif ($output == 'raw') {
        $outputnode = Core::get_request('xoutputnode');

        return (string) ($array[$outputnode] ?? '');
    }

    return json_encode($array) ?: '';
}

/**
 * display_notification
 * Show a javascript notification to the user
 */
function display_notification(string $message, int $timeout = 5000): void
{
    // json_encode() already returns a quoted JS string literal; wrapping it again put the quotes on screen
    $literal = json_encode(
        $message,
        JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP
    ) ?: '""';

    echo "<script>";
    // pages like stream.php load no bundle, so fall back to the parent frame that hosts the notifier
    echo "(function(w){var f=w.displayNotification||(w.parent&&w.parent.displayNotification);if(typeof f==='function'){f(" . $literal . ", " . $timeout . ");}})(window);";
    echo "</script>\n";
}

/**
 * The Now Playing html, after expiring the rows it is about to read
 */
function render_now_playing(): string
{
    Stream::garbage_collection();

    return new NowPlayingView(Stream::get_now_playing(), AmpConfig::get_web_path('/client'))->render();
}

/**
 */
function show_table_render(bool $render = false, bool $force = false): void
{
    // Include table render javascript only once
    if ($force || !defined('TABLE_RENDERED')) {
        if (!defined('TABLE_RENDERED')) {
            define('TABLE_RENDERED', 1);
        }
        if ($render) { ?>
            <script>
                $(document).ready(function () {
                    sortPlaylistRender();
                });
            </script>
            <?php
        }
    }
}

/**
 * load_gettext
 * Sets up our local gettext settings.
 */
function load_gettext(): bool
{
    // The catalog is read once per language and kept: parsing the .mo costs about nine
    // milliseconds, and every T_() call comes through here now. Keying on the language rather
    // than a flag keeps the explicit reload after someone changes their language preference.
    static $loaded = null;

    $lang = (string) AmpConfig::get('lang', 'en_US');
    if ($loaded === $lang) {
        return true;
    }

    $loaded = $lang;
    $mopath = __DIR__ . '/../../locale/' . $lang . '/LC_MESSAGES/messages.mo';

    if (!file_exists($mopath)) {
        return true;
    }

    $compiled = compiled_gettext_catalogue($mopath);
    $gettext  = ($compiled === null)
        ? Translator::createFromTranslations(new MoLoader()->loadFile($mopath))
        : new Translator()->loadTranslations($compiled);

    TranslatorFunctions::register($gettext);

    return true;
}

/**
 * compiled_gettext_catalogue
 *
 * The path to a php version of a .mo catalog, or null when one cannot be had.
 *
 * Decoding the binary catalog costs about nine milliseconds of every request; including a php
 * array the opcache already holds costs two. The cached file is named after the catalog it was
 * built from, so a new .mo simply asks for a name that does not exist yet and nothing has to be
 * expired. Every failure here is answered with null, which puts the caller back on the .mo.
 */
function compiled_gettext_catalogue(string $mopath): ?string
{
    $stamp = @filemtime($mopath);
    $size  = @filesize($mopath);
    if ($stamp === false || $size === false) {
        return null;
    }

    // one shipped beside the catalog is taken as it is, which lets whoever builds the release
    // pay this once rather than leaving it to the first listener through the door
    $sibling = substr($mopath, 0, -3) . '.php';
    if (is_readable($sibling) && (int) @filemtime($sibling) >= $stamp) {
        return $sibling;
    }

    $dir = (string) AmpConfig::get('tmp_dir_path', '');
    if ($dir === '' || !is_dir($dir) || !is_writable($dir)) {
        $dir = sys_get_temp_dir();
    }

    $cached = sprintf('%s/ampache-gettext-%s.php', rtrim($dir, '/'), md5($mopath . $stamp . $size));
    if (is_readable($cached)) {
        return $cached;
    }

    try {
        $content = new ArrayGenerator()->generateString(new MoLoader()->loadFile($mopath));
    } catch (Throwable $error) {
        debug_event('gettext', 'Could not compile ' . $mopath . ': ' . $error->getMessage(), 3);

        return null;
    }

    // written aside and moved into place: two requests compiling at once must never leave a
    // half-written file behind for a third one to include
    $scratch = @tempnam($dir, 'ampache-gettext-');
    if (
        !is_string($scratch)
        || @file_put_contents($scratch, $content) === false
        || !@rename($scratch, $cached)
    ) {
        if (is_string($scratch)) {
            @unlink($scratch);
        }

        return null;
    }

    @chmod($cached, 0644);

    return $cached;
}

/**
 * T_
 * Translate string
 */
function T_(string $msgid): string
{
    load_gettext();

    if (function_exists('__')) {
        return __($msgid);
    }

    return $msgid;
}

/**
 */
function nT_(string $original, string $plural, float|int|string $value): string
{
    load_gettext();

    if (function_exists('n__')) {
        return n__($original, $plural, (int) $value);
    }

    return ((int) $value === 1) ? $original : $plural;
}

/**
 * get_themes
 * this looks in /themes and pulls all of the
 * theme.cfg.php files it can find and returns an
 * array of the results
 * @return array<string, array<string, mixed>>
 */
function get_themes(): array
{
    $results = [];

    $lst_files = glob(__DIR__ . '/../../public/client/themes/*/theme.cfg.php');
    if (!$lst_files) {
        debug_event('themes', 'Failed to open /themes directory', 2);

        return $results;
    }

    foreach ($lst_files as $cfg_file) {
        $name = basename(dirname($cfg_file)); // Get last dirname (name of the theme)
        debug_event('themes', "Checking $name", 5);
        $theme_cfg = get_theme($name);
        if (is_null($theme_cfg)) {
            debug_event('themes', "Warning: $name theme config is empty", 1);
            continue;
        }

        $results[$name] = $theme_cfg;
    }

    // Sort by the theme name
    ksort($results);

    return $results;
}

/**
 * get_theme
 * get a single theme and read the config file then return the results
 * @return array<string, mixed>|null
 */
function get_theme(string $name): ?array
{
    static $_mapcache = [];

    if (strlen($name) < 1) {
        return null;
    }

    $name = basename(strtolower($name));

    if (array_key_exists($name, $_mapcache)) {
        return $_mapcache[$name];
    }

    $config_file = __DIR__ . "/../../public/client/themes/" . $name . "/theme.cfg.php";
    if (file_exists($config_file)) {
        $results = parse_ini_file($config_file);
        if (is_array($results)) {
            $results['path'] = $name;
            $results['base'] = explode(',', (string) $results['base']);
            $nbbases         = count($results['base']);
            for ($count = 0; $count < $nbbases; $count++) {
                $results['base'][$count] = (is_array($results['base'][$count]))
                        ? $results['base'][$count]
                        : explode('|', $results['base'][$count]);
            }
            $results['colors']      = explode(',', (string) $results['colors']);
            $results['color_bases'] = explode(',', (string) ($results['color_bases'] ?? ''));
        } else {
            $results = null;
        }
    } else {
        $results = null;
    }

    $_mapcache[$name] = $results;

    return $results;
}

/**
 * @deprecated Will be removed
 */
function canEditArtist(
    Artist $artist,
    int $userId,
): bool {
    if (
        AmpConfig::get('upload_allow_edit')
        && $artist->user !== null
        && $userId == $artist->user
    ) {
        return true;
    }

    global $dic;
    if (!$dic) {
        return false;
    }

    return $dic->get(PrivilegeCheckerInterface::class)->check(
        AccessTypeEnum::INTERFACE,
        AccessLevelEnum::CONTENT_MANAGER
    );
}
