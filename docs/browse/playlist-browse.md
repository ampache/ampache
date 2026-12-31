# Playlist Browse

This page lists the filters and sorts the `playlist` browse accepts. Refer to the main [Api Browse methods](https://ampache.org/api/api-browse) page for how to send them.

**NOTE** This browse is real playlists only. The `playlists` method combines them with smartlists through the [playlist_search browse](https://ampache.org/api/browse/playlist_search-browse) unless `hide_search=1` is sent.

**NOTE** The items inside a playlist are returned by `playlist_songs`, which uses the `playlist_media` browse. That browse hands back the stored order and takes no filters or sorts at all.

## API methods using this browse

`playlists`, `user_playlists`

## Available browse filters

Send filters in the `cond` parameter as `filter,value` pairs, separated by `;`

e.g. `cond=starts_with,a`

| Filter            | Value          | Description                                                                                                                              |
|-------------------|----------------|------------------------------------------------------------------------------------------------------------------------------------------|
| `alpha_match`     | string         | Alias of `like`.                                                                                                                         |
| `artist`          | artist id      | Only playlists this artist is credited on.                                                                                               |
| `equal`           | string         | The playlist name is exactly this value. Matching is case insensitive.                                                                   |
| `exact_match`     | string         | Alias of `equal`.                                                                                                                        |
| `flagged`         | 0 or 1         | `1` for only playlists someone has added to their favorites, `0` for only those nobody has. Combines with `flagged_by` and `flagged_gt`. |
| `flagged_by`      | user id        | Only playlists this user has added to their favorites.                                                                                   |
| `flagged_gt`      | UNIX timestamp | Only playlists added to someone's favorites at or after this time. Combines with `flagged_by`.                                           |
| `flagged_lt`      | UNIX timestamp | Only playlists added to someone's favorites at or before this time. Combines with `flagged_by` and `flagged_gt`.                         |
| `id`              | array          | Only these playlist ids. It takes a list, which `cond` cannot send, so `cond=id,1` builds an empty list and the browse returns nothing.  |
| `like`            | string         | The playlist name contains this value.                                                                                                   |
| `not_like`        | string         | The playlist name does not contain this value.                                                                                           |
| `not_starts_with` | string         | The playlist name does not start with this value.                                                                                        |
| `playlist_open`   | user id        | Only lists this user can open: public ones, their own, ones they collaborate on and ones shared with them.                               |
| `playlist_type`   | 0 or 1         | Send `0` for lists owned by the current user, `1` for every list they can open. Sending it twice toggles it.                             |
| `playlist_user`   | user id        | Only lists owned by this user.                                                                                                           |
| `rated`           | 0 or 1         | `1` for only playlists someone has rated, `0` for only those nobody has. Combines with `rated_by`.                                       |
| `rated_by`        | user id        | Only playlists this user has rated.                                                                                                      |
| `rated_gt`        | UNIX timestamp | Only playlists rated at or after this time. Combines with `rated_by`.                                                                    |
| `rated_lt`        | UNIX timestamp | Only playlists rated at or before this time. Combines with `rated_by` and `rated_gt`.                                                    |
| `regex_match`     | regex          | The playlist name matches this MySQL regular expression. Setting it clears any `regex_not_match` filter.                                 |
| `regex_not_match` | regex          | The playlist name does not match this MySQL regular expression. Setting it clears any `regex_match` filter.                              |
| `starts_with`     | string         | The playlist name starts with this value.                                                                                                |
| `user_flag`       | 0 or 1         | Send `1` for playlists the current user has favorited, `0` for the ones they have not.                                                   |
| `user_rating`     | 0 to 5         | Only playlists the current user rated this value. Send `0` for unrated ones.                                                             |

## Available browse sorts

Send a single sort in the `sort` parameter as `name,order`, where order is `ASC` or `DESC`.

e.g. `sort=name,DESC`

| Sort               | Description                                                                                                                                   |
|--------------------|-----------------------------------------------------------------------------------------------------------------------------------------------|
| `creation_date`    | Alias of `date`.                                                                                                                              |
| `date`             | When the playlist was created.                                                                                                                |
| `flag_date`        | When it was last added to favorites by the `flagged_by` user, or by anyone when that is not set.                                              |
| `id`               | The playlist id, which is the order they were created in.                                                                                     |
| `last_count`       | How many items the playlist held when it was last counted.                                                                                    |
| `last_duration`    | The playlist's total duration, as of when it was last counted.                                                                                |
| `last_update`      | When it was last updated.                                                                                                                     |
| `name`             | Playlist name, then id, so playlists with the same name keep a stable order.                                                                  |
| `play_count`       | How many plays match `played_by` and `played_gt`, or the total play count when neither is set.                                                |
| `play_date`        | The latest play matching `played_by` and `played_gt`, or when it was last played when neither is set.                                         |
| `rand`             | Random order, applied per request. Paging through it repeats and skips playlists, so ask for everything in one call.                          |
| `rating`           | Your own rating, then when you set it. Playlists you have not rated group together.                                                           |
| `rating_avg`       | The average rating, from the `rated_by` user's rating alone when that is set. Ties go to the latest rating, then to how many people rated it. |
| `title`            | Alias of `name`.                                                                                                                              |
| `type`             | Visibility: `public` or `private`.                                                                                                            |
| `user`             | The id of the user who owns it.                                                                                                               |
| `user_flag`        | When you added it to your favorites. This is a date, not a flag, so everything you have not favorited groups together.                        |
| `user_flag_rating` | When you added it to your favorites, then your rating.                                                                                        |
| `userflag`         | Alias of `user_flag`.                                                                                                                         |
| `username`         | The owner's username.                                                                                                                         |
