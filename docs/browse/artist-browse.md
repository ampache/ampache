# Artist Browse

This page lists the filters and sorts the `artist` browse accepts. Refer to the main [Api Browse methods](https://ampache.org/api/api-browse) page for how to send them.

**NOTE** The `album_artist` and `song_artist` browses are this browse with the matching filter already applied, so they take the same filters and sorts.

**NOTE** An artist is shared across catalogs (there is no artist catalog column), so the catalog filters resolve through `catalog_map`.

## API methods using this browse

`artists`, `browse`, `genre_artists`, `label_artists`

## Available browse filters

Send filters in the `cond` parameter as `filter,value` pairs, separated by `;`

e.g. `cond=starts_with,a;catalog,2`

| Filter            | Value          | Description                                                                                                                                                        |
|-------------------|----------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `add_gt`          | UNIX timestamp | Only artists with a song added to the catalog at or after this time.                                                                                               |
| `add_lt`          | UNIX timestamp | Only artists with a song added to the catalog at or before this time.                                                                                              |
| `album_artist`    | 0 or 1         | Send `1` for artists credited as an album artist, `0` for artists never credited as one.                                                                           |
| `alpha_match`     | string         | Alias of `like`.                                                                                                                                                   |
| `catalog`         | catalog id     | Only artists with something in this catalog, resolved through `catalog_map`. `0` means every catalog.                                                              |
| `catalog_enabled` | none           | Only artists in an enabled catalog. Needs no value.                                                                                                                |
| `enabled`         | 0 or 1         | Send `1` for enabled artists, `0` for disabled ones.                                                                                                               |
| `equal`           | string         | The artist name is exactly this value. Matching is case insensitive.                                                                                               |
| `exact_match`     | string         | Alias of `equal`.                                                                                                                                                  |
| `flagged`         | 0 or 1         | `1` for only artists someone has added to their favorites, `0` for only those nobody has. Combines with `flagged_by` and `flagged_gt`.                             |
| `flagged_by`      | user id        | Only artists this user has added to their favorites.                                                                                                               |
| `flagged_gt`      | UNIX timestamp | Only artists added to someone's favorites at or after this time. Combines with `flagged_by`.                                                                       |
| `flagged_lt`      | UNIX timestamp | Only artists added to someone's favorites at or before this time. Combines with `flagged_by` and `flagged_gt`.                                                     |
| `genre`           | genre id       | Only artists tagged with this genre.                                                                                                                               |
| `id`              | array          | Only these artist ids. It takes a list, which `cond` cannot send, so `cond=id,1` builds an empty list and the browse returns nothing.                              |
| `label`           | label id       | Only artists signed to this label.                                                                                                                                 |
| `like`            | string         | The artist name contains this value.                                                                                                                               |
| `mood`            | mood id        | Only artists tagged with this mood.                                                                                                                                |
| `no_genre`        | none           | Only artists with no genre at all. Needs no value, and clears any `genre` filter.                                                                                  |
| `no_tag`          | none           | Alias of `no_genre`.                                                                                                                                               |
| `not_like`        | string         | The artist name does not contain this value.                                                                                                                       |
| `not_starts_with` | string         | The artist name does not start with this value.                                                                                                                    |
| `played`          | 0 or 1         | `1` for only artists that have been played at least once, `0` for only those never played. Anything else is ignored.                                               |
| `played_by`       | user id        | Only artists this user has played. Combines with `played_gt`.                                                                                                      |
| `played_days`     | days           | Only artists played in the last this many days, which with the cron cache on reads the cached counts. Ignored when `played_by`, `played_gt` or `played_lt` is set. |
| `played_gt`       | UNIX timestamp | Only artists played at or after this time. Combines with `played_by`.                                                                                              |
| `played_lt`       | UNIX timestamp | Only artists played at or before this time. Combines with `played_by` and `played_gt`.                                                                             |
| `rated`           | 0 or 1         | `1` for only artists someone has rated, `0` for only those nobody has. Combines with `rated_by`.                                                                   |
| `rated_by`        | user id        | Only artists this user has rated.                                                                                                                                  |
| `rated_gt`        | UNIX timestamp | Only artists rated at or after this time. Combines with `rated_by`.                                                                                                |
| `rated_lt`        | UNIX timestamp | Only artists rated at or before this time. Combines with `rated_by` and `rated_gt`.                                                                                |
| `regex_match`     | regex          | The artist name matches this MySQL regular expression. Setting it clears any `regex_not_match` filter.                                                             |
| `regex_not_match` | regex          | The artist name does not match this MySQL regular expression. Setting it clears any `regex_match` filter.                                                          |
| `song_artist`     | 0 or 1         | Send `1` for artists credited on a song, `0` for artists never credited on one.                                                                                    |
| `starts_with`     | string         | The artist name starts with this value.                                                                                                                            |
| `tag`             | genre id       | Alias of `genre`.                                                                                                                                                  |
| `unplayed`        | 0 or 1         | Alias of `played` with the value reversed: `1` for only artists never played, `0` for only those played at least once. Anything else is ignored.                   |
| `update_gt`       | UNIX timestamp | Only artists with a song whose tags were updated at or after this time.                                                                                            |
| `update_lt`       | UNIX timestamp | Only artists with a song whose tags were updated at or before this time.                                                                                           |
| `user_catalog`    | none           | Only artists with something in a catalog the current user can see. Needs no value.                                                                                 |
| `user_flag`       | 0 or 1         | Send `1` for artists the current user has favorited, `0` for the ones they have not.                                                                               |
| `user_rating`     | 0 to 5         | Only artists the current user rated this value. Send `0` for artists they have not rated at all.                                                                   |

## Available browse sorts

Send a single sort in the `sort` parameter as `name,order`, where order is `ASC` or `DESC`.

e.g. `sort=name,DESC`

| Sort               | Description                                                                                                                                   |
|--------------------|-----------------------------------------------------------------------------------------------------------------------------------------------|
| `addition_time`    | When it was added to the catalog.                                                                                                             |
| `album_count`      | How many albums the artist has.                                                                                                               |
| `flag_date`        | When it was last added to favorites by the `flagged_by` user, or by anyone when that is not set.                                              |
| `id`               | The artist id, which is the order they were created in.                                                                                       |
| `last_played`      | When the artist's songs were last played.                                                                                                     |
| `last_update`      | When it was last updated.                                                                                                                     |
| `name`             | Artist name.                                                                                                                                  |
| `placeformed`      | Where the artist was formed.                                                                                                                  |
| `play_count`       | How many plays match `played_by` and `played_gt`, or the total play count when neither is set.                                                |
| `play_date`        | The latest play matching `played_by` and `played_gt`, or when it was last played when neither is set.                                         |
| `rand`             | Random order, applied per request. Paging through it repeats and skips artists, so ask for everything in one call.                            |
| `rating`           | Your own rating, then when you set it. Artists you have not rated group together.                                                             |
| `rating_avg`       | The average rating, from the `rated_by` user's rating alone when that is set. Ties go to the latest rating, then to how many people rated it. |
| `song_count`       | How many songs it has.                                                                                                                        |
| `time`             | Total running time of the artist's songs in seconds.                                                                                          |
| `title`            | Alias of `name`.                                                                                                                              |
| `total_count`      | How many times the artist's songs have been played.                                                                                           |
| `total_skip`       | How many times it has been skipped.                                                                                                           |
| `user_flag`        | When you added it to your favorites. This is a date, not a flag, so everything you have not favorited groups together.                        |
| `user_flag_rating` | When you added it to your favorites, then your rating.                                                                                        |
| `userflag`         | Alias of `user_flag`.                                                                                                                         |
| `yearformed`       | The year the artist formed.                                                                                                                   |
