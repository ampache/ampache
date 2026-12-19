# Podcast Browse

This page lists the filters and sorts the `podcast` browse accepts. Refer to the main [Api Browse methods](https://ampache.org/api/api-browse) page for how to send them.

## API methods using this browse

`browse`, `podcasts`

## Available browse filters

Send filters in the `cond` parameter as `filter,value` pairs, separated by `;`

e.g. `cond=starts_with,a;catalog,2`

| Filter            | Value          | Description                                                                                                                                                         |
|-------------------|----------------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `alpha_match`     | string         | Alias of `like`.                                                                                                                                                    |
| `catalog`         | catalog id     | Only podcasts in this catalog. `0` is ignored rather than matching catalog zero, so it means every catalog.                                                         |
| `catalog_enabled` | none           | Only podcasts in an enabled catalog. Needs no value.                                                                                                                |
| `equal`           | string         | The podcast title is exactly this value. Matching is case insensitive.                                                                                              |
| `exact_match`     | string         | Alias of `equal`.                                                                                                                                                   |
| `id`              | array          | Only these podcast ids. It takes a list, which `cond` cannot send, so `cond=id,1` builds an empty list and the browse returns nothing.                              |
| `like`            | string         | The podcast title contains this value.                                                                                                                              |
| `not_like`        | string         | The podcast title does not contain this value.                                                                                                                      |
| `not_starts_with` | string         | The podcast title does not start with this value.                                                                                                                   |
| `played`          | 0 or 1         | `1` for only podcasts that have been played at least once, `0` for only those never played. Anything else is ignored.                                               |
| `played_by`       | user id        | Only podcasts this user has played. Combines with `played_gt`.                                                                                                      |
| `played_days`     | days           | Only podcasts played in the last this many days, which with the cron cache on reads the cached counts. Ignored when `played_by`, `played_gt` or `played_lt` is set. |
| `played_gt`       | UNIX timestamp | Only podcasts played at or after this time. Combines with `played_by`.                                                                                              |
| `played_lt`       | UNIX timestamp | Only podcasts played at or before this time. Combines with `played_by` and `played_gt`.                                                                             |
| `regex_match`     | regex          | The podcast title matches this MySQL regular expression. Setting it clears any `regex_not_match` filter.                                                            |
| `regex_not_match` | regex          | The podcast title does not match this MySQL regular expression. Setting it clears any `regex_match` filter.                                                         |
| `starts_with`     | string         | The podcast title starts with this value.                                                                                                                           |
| `unplayed`        | 0 or 1         | Alias of `played` with the value reversed: `1` for only podcasts never played, `0` for only those played at least once. Anything else is ignored.                   |
| `user_catalog`    | none           | Only podcasts in a catalog the current user is allowed to see. Needs no value.                                                                                      |
| `user_flag`       | 0 or 1         | Send `1` for podcasts the current user has favorited, `0` for the ones they have not.                                                                               |
| `user_rating`     | 0 to 5         | Only podcasts the current user rated this value. Send `0` for podcasts they have not rated at all.                                                                  |

## Available browse sorts

Send a single sort in the `sort` parameter as `name,order`, where order is `ASC` or `DESC`.

e.g. `sort=name,DESC`

| Sort               | Description                                                                                                            |
|--------------------|------------------------------------------------------------------------------------------------------------------------|
| `catalog`          | The catalog id it belongs to.                                                                                          |
| `episodes`         | How many episodes the podcast has.                                                                                     |
| `id`               | The podcast id, which is the order they were created in.                                                               |
| `last_played`      | When the podcast's episodes were last played.                                                                          |
| `lastsync`         | When the feed was last synced.                                                                                         |
| `name`             | Podcast title.                                                                                                         |
| `play_count`       | How many plays match `played_by` and `played_gt`, or the total play count when neither is set.                         |
| `play_date`        | The latest play matching `played_by` and `played_gt`, or when it was last played when neither is set.                  |
| `rand`             | Random order, applied per request. Paging through it repeats and skips podcasts, so ask for everything in one call.    |
| `rating`           | Your own rating, then when you set it. Podcasts you have not rated group together.                                     |
| `title`            | Alias of `name`.                                                                                                       |
| `total_count`      | How many times the podcast's episodes have been played.                                                                |
| `total_skip`       | How many times it has been skipped.                                                                                    |
| `user_flag`        | When you added it to your favorites. This is a date, not a flag, so everything you have not favorited groups together. |
| `user_flag_rating` | When you added it to your favorites, then your rating.                                                                 |
| `userflag`         | Alias of `user_flag`.                                                                                                  |
| `website`          | Website address.                                                                                                       |
