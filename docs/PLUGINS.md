# Ampache Plugins

## Writing plugins

Plugins are single PHP classes in `src/Plugin`, one file per plugin, in the `Ampache\Plugin`
namespace. The class name must be prefixed with `Ampache`, e.g. `AmpacheDummy` in
`src/Plugin/AmpacheDummy.php`.

Plugins are **not** discovered by scanning a folder. Every plugin has to be registered in
`PluginEnum::LIST` (`src/Plugin/PluginEnum.php`), keyed by the lowercase name it is stored
under in the database:

```php
public const array LIST = [
    // ...
    'dummy' => AmpacheDummy::class,
];
```

Copying an existing plugin is the easiest way to write a new one.

There is an empty example template available [here.](https://github.com/ampache/ampache/blob/develop/docs/examples/AmpacheExample.php)

This should let you expand and develop your own plugin quickly.

## Minimum Plugin Requirements

Extend `AmpachePlugin` (which implements `AmpachePluginInterface`) and declare the following
public properties:

* name (string)
* description (string)
* categories (string) - Groups the plugin's preferences in the interface
* url (string)
* version (string) - This plugin's version
* min_ampache (string) - Minimum Ampache DB version required
* max_ampache (string) - Maximum Ampache DB version supported

The following public methods must be implemented:

* install
* load
* uninstall
* upgrade

## Possible Plugin methods

Finally, for the plugin to actually be useful one or more of the following hooks should be
implemented as a public method. Each hook is matched against a `PluginTypeEnum` case with
`method_exists()`, so the method name has to match exactly. Most hooks also have a matching
interface in `src/Plugin`; implement it so the call sites can type check the plugin.

| Method                                                                                              | Interface                                                                                                  |
|-----------------------------------------------------------------------------------------------------|------------------------------------------------------------------------------------------------------------|
| `display_home(): void`                                                                              | `PluginDisplayHomeInterface`                                                                               |
| `display_map(array $points): bool`                                                                  | `PluginLocationInterface`                                                                                  |
| `display_on_footer(): void`                                                                         | `PluginDisplayOnFooterInterface`                                                                           |
| `display_user_field(?library_item $libitem = null): void`                                           | `PluginDisplayUserFieldInterface`                                                                          |
| `external_share(string $url, string $text): string`                                                 | `PluginExternalShareInterface`                                                                             |
| `gather_arts(string $type, ?array $options = [], ?int $limit = 5): array`                           | `PluginGatherArtsInterface`                                                                                |
| `get_avatar_url(User $user, ?int $size = 80): string`                                               | `PluginGetAvatarUrlInterface`                                                                              |
| `get_cli_commands(): list<Command\|class-string<Command>>`                                          | `PluginCliInterface`                                                                                       |
| `get_external_metadata(library_item $object, string $object_type): bool`                            | none                                                                                                       |
| `get_location_name(float $latitude, float $longitude): string`                                      | `PluginLocationInterface`                                                                                  |
| `get_lyrics(Song $song): ?array`                                                                    | `PluginGetLyricsInterface`                                                                                 |
| `get_metadata(array $gather_types, array $media_info): array`                                       | `PluginGetMetadataInterface`                                                                               |
| `get_photos(string $search, string $category = 'concert'): array`                                   | none                                                                                                       |
| `get_sonic_similar_songs(Song $song, int $limit): array`                                            | `PluginSonicAnalysisInterface` (also requires `get_sonic_path(Song $start, Song $end, int $limit): array`) |
| `get_song_preview(string $track_mbid, string $artist_name, string $title): list<SongPreviewResult>` | `PluginSongPreviewInterface`                                                                               |
| `notify(User $user, string $subject, string $message): bool`                                        | `PluginNotifyInterface`                                                                                    |
| `process_wanted(Wanted $wanted): bool`                                                              | `PluginProcessWantedInterface`                                                                             |
| `save_mediaplay(Song $song, ?int $date = null): bool`                                               | `PluginSaveMediaplayInterface`                                                                             |
| `save_rating(Rating $rating, int $new_rating): void`                                                | none                                                                                                       |
| `set_flag(Song $song, bool $flagged): void`                                                         | `PluginSaveMediaplayInterface`                                                                             |
| `shortener(string $url): ?string`                                                                   | `PluginShortenerInterface`                                                                                 |
| `stream_control(array $media_ids, ?string $ip = null, bool $isGuest = false): bool`                 | `PluginStreamControlInterface`                                                                             |

`PluginStreamControlInterface` also requires `tracksIp(): bool`, answering whether the plugin's current
configuration would ever read the per-IP guest activity history; `User::stream_control()` skips writing to
it when every loaded stream control plugin says no, so leaving an `_ip_max` preference at its unlimited
default costs nothing.

## Adding `bin/cli` commands

`PluginCliInterface` adds commands to `bin/cli` while the plugin is installed. `get_cli_commands()` returns the
commands, and a command can be built right there in the plugin file, so a plugin stays one self-contained class.

A command has to be named `plugin:<plugin name>:<action>`, where the plugin name is its `name` in lower case with
anything other than letters and digits removed. A command named any other way is skipped and logged, so a plugin
can never take over a core command.

```php
use Ahc\Cli\Input\Command;
use Ahc\Cli\IO\Interactor;

class AmpacheExample extends AmpachePlugin implements PluginCliInterface
{
    public string $name = 'Example';

    public function get_cli_commands(): array
    {
        $client = $this->client();

        return [
            new Command('plugin:example:sync', 'Sync everything with the example service')
                ->option('-l|--limit', 'Most items in one run', 'intval', 20)
                ->action(function (int $limit) use ($client): void {
                    (new Interactor())->green(sprintf('Synced %d', $client->sync($limit)), true);
                }),
        ];
    }
}
```

```shell
php bin/cli plugin:example:sync -l 50
```

* The action takes its options and arguments as parameters named after them. `-l|--limit` arrives as `$limit`.
* Write to the terminal with a new `Interactor`. The action is bound to its command, so it cannot be `static`,
  and anything else it needs comes in through `use`, as `$client` is above.
* A plugin has no constructor injection, so ask the container for a service with `global $dic` inside the
  action, as the plugin's `process_wanted()` does. The bundled slskd plugin builds both its commands this way.
* A command that needs several services is easier to write as its own class. Return its class name instead,
  such as `ExampleSyncCommand::class`, and the container builds it with its constructor arguments.
* A command runs without a signed in user. Read settings with `load()` per user, as `wanted:scan` does, or from a
  system preference.
* Commands only exist while the plugin is installed. Run `php bin/cli` with no arguments to see them.

## Notifications

`PluginNotifyInterface` delivers a message to a user by the plugin's own channel, such as a chat service or a
push notification. `notify()` returns true when the message was sent.

```php
class AmpacheExample extends AmpachePlugin implements PluginNotifyInterface
{
    public function notify(User $user, string $subject, string $message): bool
    {
        return $this->client->post($this->webhook, $subject . "\n" . $message);
    }
}
```

* Ampache sends its own message first, as a private message, an email or both, by the user's
  `wanted_notify` preference. Then it calls `notify()` on every notify plugin that loads for that user.
* `load(User $user)` has to return false for a user who has not set the plugin up, which is how a user opts in.
  Keep the plugin's own preferences per user so each person can point it at their own channel.
* `notify()` is called from anything that reports to a user. Today that is the wanted scan and the wanted
  downloads, so a plugin hears about both with no extra work.
* A failure should return false and log, never throw. A message that cannot be sent must not stop the others.

## Wanted list plugins

`process_wanted(Wanted $wanted): bool` is called for each wanted album when it is accepted, whether a manager
accepted it, `wanted_auto_accept` did, or `wanted:scan` did. A plugin that fetches albums, like Headphones or
slskd, starts the work here and reports back through a notification when it is finished.

* The album belongs to `$wanted->user`, the person who asked, so notify and record results against them rather
  than the manager who pressed accept.
* Return false for an album the plugin cannot handle. The others still get their turn.
* For work that takes time, record the request here and finish it from a `plugin:<name>:<action>` command run by cron.
  `plugin:slskd:process` does this: it searches, follows the downloads and messages the requester.

See [Wanted Albums](https://ampache.org/docs/configuration/wanted) for how users reach this.

## Scrobbling plugins

Ampache's ListenBrainz plugin can send played songs to alternative servers.

Install the plugin **ListenBrainz** in **Admin → Manage Plugins**.

Then you can set your own custom server in the plugin preferences.

### Sonosphere

Sonosphere is a [ListenBrainz-compatible API](https://sonosphere.fm/developers) server.

After the plugin is installed, you can direct Ampache to Sonosphere.

1. In [Sonosphere → Settings → Applications](https://sonosphere.fm/settings/applications),
   copy your ListenBrainz user token.
2. In your Ampache plugin preferences, paste it into **ListenBrainz User Token**
   and set **ListenBrainz API URL** to `https://sonosphere.fm`. Ampache adds
   `/1/submit-listens` automatically.
3. Save your preferences, play a song long enough for Ampache to count it as
   played, and check your recent listens on Sonosphere.

These settings send this plugin's submissions to Sonosphere. To also send them
to ListenBrainz, use [Sonosphere's ListenBrainz relay](https://sonosphere.fm/developers)
and enter the relay URL without its trailing `/1/` as the **ListenBrainz API URL**.

## Song preview providers

A preview provider finds a short sample for a track on the wanted list. `AmpacheItunes` and
`AmpacheDeezer` are the bundled examples; copy either one to add another.

* No provider indexes MusicBrainz ids, so the track is looked up by artist and title text and the
  mbid is only used for logging.
* Return every candidate as a `SongPreviewResult` (`file`, `title`, `artist`) and hand the list to
  `SongPreviewResult::rank()`, which drops anything that isn't close enough to what was asked for
  and sorts the rest best match first. The caller takes the first entry, so a bad match is worse
  than no result at all.
* `file` is the provider's own url. Ampache stores it and, on play, proxies the sample through
  Ampache (`stream_proxy`), falling back to a `303` redirect to it when proxying is disabled. A
  plugin never streams the audio itself.

