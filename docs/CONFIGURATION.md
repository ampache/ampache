# Basic Configuration

## Configuring Ampache

Ampache strives to have sane defaults while providing the ability to change the configuration to meet a majority of people's needs. Ampache has two main locations for its config. The Config file located at ```/config/ampache.cfg.php``` and the Database preferences which are per user and modified via the web interface.

## Database Server Requirements

Ampache runs against MySQL 5.7 / MariaDB 10.2 or later. Beyond the credentials in the config file
it expects two things of the server itself.

A server older than MySQL 5.7.6 or MariaDB 10.2.1 has no generated columns, so it never gets `song.file_sort` and song searches sort by `file` instead (slower on a large library). `bin/cli admin:updateDatabase -e` adds the column once the server is upgraded.

### autocommit must be on

`autocommit` is on by default in both MySQL and MariaDB, and Ampache expects that. It opens an explicit
transaction in only two places, the `cleanup:consolidateStats` and `cleanup:restoreStats` command line tools, and commits
nowhere else.

With `autocommit = 0` every connection sits in one transaction that is never committed. The first `SELECT` a
process makes pins a read view for as long as that connection lives, which on a long running task such as the
cron means locks are held and undo log is kept for the whole run. On MariaDB 11.6.2 and later, where
`innodb_snapshot_isolation` is on by default, it also turns an ordinary concurrent write into a hard failure:

```text
SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'song'
```

Ampache forces `autocommit` back on for its own connections, so this does not break it, but the setting still
affects everything else using that server. If `/test.php` warns about it, set it back to the default:

```ini
[mysqld]
autocommit = 1
```

Note that `PDO::ATTR_AUTOCOMMIT` does not help here: pdo_mysql assumes the connection is already in autocommit
and sends nothing, so only an explicit `SET SESSION autocommit = 1` puts it back.

### Storage engine

The install schema creates every table as InnoDB. Tables left on MyISAM or Aria from a much older install still
work, but they take a table lock for the whole of each write, so a catalog update blocks playback.

## Apache with PHP-FPM or CGI

Jellyfin clients, API Bearer tokens and the DAAP password use the `Authorization` header, which Apache does not pass to PHP-FPM or CGI on
its own. Without it, Jellyfin signs in but every following request answers 401, and QuickConnect has no device id.

Debian and Ubuntu pass it on in their PHP-FPM config, so enable that (with your PHP version) and reload Apache:

```shell
a2enconf php8.5-fpm
```

If you set up the FPM handler yourself, or run CGI, add this line to your virtual host:

```apache
SetEnvIf Authorization "(.+)" HTTP_AUTHORIZATION=$1
```

## Jellyfin Backend

The Jellyfin backend is off by default and is enabled from the admin preferences (`jellyfin_backend_enable`).

### perpetual_api_session is recommended while it is on

Jellyfin clients have no silent re-authentication path: once the API session behind a paired device expires,
the client cannot obtain a new one by itself and the device has to be paired again from scratch.

Enable *API sessions do not expire* (`perpetual_api_session`) in the admin preferences while the backend is
enabled. Sessions then last until they are signed out or revoked, and an administrator can still clear all of
them at once with *Clear Perpetual API Sessions* on the debug page.

Left off, a Jellyfin session is given a long fixed lifetime instead (70 days) so ordinary use is not
interrupted, but a device that goes unused past it will need pairing again.

## Enable Debug Logging

Ampache has a very in-depth logging system that requires a few config options to be configured before you can log.

* **debug** - Must be enabled so Ampache will write debugging information to the log.
* **debug_level** - Debug Level tells Ampache how much information you want to log. Level 3 is a good place for an average user.
* **log_path** - Folder to store the log (Default: "/var/log/ampache"). Make sure you create the folder!
* **log_filename** - The name of the log file.

## Web Interface Configuration Options

This chapter will cover those in the Database as all options in the config file are well documented. You can find a current copy of the config file at [Github](https://github.com/ampache/ampache/raw/develop/config/ampache.cfg.php.dist). As an admin you can change the permission level required to change any of the below preferences by modifying the _Level_ under Server Config for the preference in question.

### Interface

This section contains all of the preferences directly relating to the interface and how Ampache looks or displays information to the user.

* **Popular Threshold** - This setting determines how many Top artists, Top Albums, Statistics, Recently Played Tracks are listed throughout the interface. Larger numbers can increase load times as more data has to be displayed on any one page. The Default is 10.
* **Language** - Ampache is translated into many different languages using GETTEXT, this is a list of all current translations. At any one moment some of the strings may be missing from any one of the translations. If you would like to fix a missing string or contribute a new language please read [Translating](https://github.com/ampache/ampache/blob/develop/locale/base/TRANSLATIONS.md).

* **Theme** - This sets the theme for the current user. Ampache reads the /public/themes directory for a listing of all current installed themes. For more information on creating a theme see the [Themes](https://ampache.org/docs/themes).

* **Statistics Day Threshold** - This defines how many days are used to build the statistical displays in Ampache. Because the counts can get meaningless over the long periods of time, as it becomes impossible for new albums to ever make it near the top of the list you can limit the number of previous days used. The default value is 7, or one week.

* **of_the_moment** - This defines the amount of items Album/Video of the Moment will display. The default value is 6.

### Streaming

This section defines how Ampache streams your Music. Some options in here require additional configuration in the _/config/ampache.cfg.php_

* **Transcode Bitrate** - This defines the bitrate you would like Ampache to attempt to transcode at. The default is 128kbps.

* **Type of Playback** - This is one of the most important options. It appears on the menu as well as a drop down. This defines what Ampache is to do with the music that is to be streamed. The default is Web Player, other options are Stream, Democratic and Localplay, each shown only when allowed.

* **Transcoding** - This defines the transcoding behavior of Ampache.

### Playlists

* **Playlist Type** - This defines what type of Playlist is generated by Ampache on play. Different applications work better with different playlist types. The default is M3u. It only applies to the Stream playback type.

* **Playlist Method** - This defines the behavior of the Play and Add actions in Ampache.
  * Send on Add: The playlist is sent to the music player client each time a song/album/artist is added (not recommended for MPD)
  * Send and Clear on Add: Same as "Send on Add", but the playlist is cleared after being sent to the client.
  * Clear on Send: The playlist is sent to the music player client only with the "Play" button (radio tower icon), and then cleared.
  * Default: Play and Add behave normally and nothing is sent automatically (the default).

### Options

This section contains preferences for different features that can be enabled, disabled within Ampache.

* **Allow Downloads** - If this is enabled then you can download individual songs by clicking on their download link. If you have allow zip downloads in the config file this Option will also enable the Full Album, Full Artist, Selected, Playlist downloads. Default is enabled.

* **Localplay Access** - The lowest access level allowed to control Localplay. Disabled prevents all access to Localplay; this is the default value.

### System

This section is only visible to Administrators and pertains to non-user options that often affect Ampache's operation as a whole, but are not deemed to be a security risk and thus are allowed to be in the Interface.

* **Website Title** - This defines the Website Title for your Ampache site, the default is "Ampache :: For the Love of Music".

* **Lock Songs** - When enabled this prevents any two users from listening to the exact same song at the exact same time. This is a quasi-legal feature meant to simulate a shared pile of CD's in an office. Default is off.

* **Force HTTP playback regardless of port** - This tells Ampache to always send HTTP in its playlists regardless of what the client is providing. Default is off.

* **Allow Streaming**, **Allow Democratic Play**, **Allow Localplay Play** - These options control which play types are currently allowed. Streaming is the only one enabled by default as all other options require additional configuration on the part of the administrator.

### Modules

This is a list of the current Localplay Modules and Plugins that you can enable and disable. These Plugins and Modules may add additional preferences to Ampache which are not defined here. Catalog Updates will not be performed if there are any non-official Plugins currently installed.

## Ampache User Levels

There are 5 user levels on Ampache. They are as follows.

* **Guest** - Read only access, guest users can look at the interface but they cannot stream
* **User** - Standard user can modify its own settings, stream music and use Ampache. Most users should be set to this level
* **Content Manager** - Added ability to make some additional setting changes not open to normal users
* **Catalog Manager** - Everything except for user management
* **Admin** - Everything
