# Live Stream Browse

This page lists the filters and sorts the `live_stream` browse accepts. Refer to the main [Api Browse methods](https://ampache.org/api/api-browse) page for how to send them.

## API methods using this browse

`live_streams`

## Available browse filters

Send filters in the `cond` parameter as `filter,value` pairs, separated by `;`

e.g. `cond=starts_with,a;catalog,2`

| Filter            | Value          | Description                                                                                                                                                             |
|-------------------|----------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `alpha_match`     | string         | Alias of `like`.                                                                                                                                                        |
| `catalog`         | catalog id     | Only live streams in this catalog. `0` is ignored rather than matching catalog zero, so it means every catalog.                                                         |
| `catalog_enabled` | none           | Only live streams in an enabled catalog. Needs no value.                                                                                                                |
| `equal`           | string         | The live stream name is exactly this value. Matching is case insensitive.                                                                                               |
| `exact_match`     | string         | Alias of `equal`.                                                                                                                                                       |
| `id`              | array          | Only these live stream ids. It takes a list, which `cond` cannot send, so `cond=id,1` builds an empty list and the browse returns nothing.                              |
| `like`            | string         | The live stream name contains this value.                                                                                                                               |
| `not_like`        | string         | The live stream name does not contain this value.                                                                                                                       |
| `not_starts_with` | string         | The live stream name does not start with this value.                                                                                                                    |
| `played`          | 0 or 1         | `1` for only live streams that have been played at least once, `0` for only those never played. Anything else is ignored.                                               |
| `played_by`       | user id        | Only live streams this user has played. Combines with `played_gt`.                                                                                                      |
| `played_days`     | days           | Only live streams played in the last this many days, which with the cron cache on reads the cached counts. Ignored when `played_by`, `played_gt` or `played_lt` is set. |
| `played_gt`       | UNIX timestamp | Only live streams played at or after this time. Combines with `played_by`.                                                                                              |
| `played_lt`       | UNIX timestamp | Only live streams played at or before this time. Combines with `played_by` and `played_gt`.                                                                             |
| `regex_match`     | regex          | The live stream name matches this MySQL regular expression. Setting it clears any `regex_not_match` filter.                                                             |
| `regex_not_match` | regex          | The live stream name does not match this MySQL regular expression. Setting it clears any `regex_match` filter.                                                          |
| `starts_with`     | string         | The live stream name starts with this value.                                                                                                                            |
| `unplayed`        | 0 or 1         | Alias of `played` with the value reversed: `1` for only live streams never played, `0` for only those played at least once. Anything else is ignored.                   |
| `user_catalog`    | none           | Only live streams in a catalog the current user is allowed to see. Needs no value.                                                                                      |
| `user_flag`       | 0 or 1         | Send `1` for live streams the current user has favorited, `0` for the ones they have not.                                                                               |
| `user_rating`     | 0 to 5         | Only live streams the current user rated this value. Send `0` for live streams they have not rated at all.                                                              |

## Available browse sorts

Send a single sort in the `sort` parameter as `name,order`, where order is `ASC` or `DESC`.

e.g. `sort=name,DESC`

| Sort               | Description                                                                                                            |
|--------------------|------------------------------------------------------------------------------------------------------------------------|
| `catalog`          | The catalog id it belongs to.                                                                                          |
| `codec`            | Stream codec.                                                                                                          |
| `genre`            | Genre string on the stream.                                                                                            |
| `id`               | The live stream id, which is the order they were created in.                                                           |
| `name`             | Stream name.                                                                                                           |
| `play_count`       | How many plays match `played_by` and `played_gt`, or the total play count when neither is set.                         |
| `play_date`        | The latest play matching `played_by` and `played_gt`, or when it was last played when neither is set.                  |
| `rating`           | Your own rating, then when you set it. Live streams you have not rated group together.                                 |
| `site_url`         | The stream's home page.                                                                                                |
| `title`            | Alias of `name`.                                                                                                       |
| `url`              | The stream URL.                                                                                                        |
| `user_flag`        | When you added it to your favorites. This is a date, not a flag, so everything you have not favorited groups together. |
| `user_flag_rating` | When you added it to your favorites, then your rating.                                                                 |
| `userflag`         | Alias of `user_flag`.                                                                                                  |
