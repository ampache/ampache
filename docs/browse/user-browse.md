# User Browse

This page lists the filters and sorts the `user` browse accepts. Refer to the main [Api Browse methods](https://ampache.org/api/api-browse) page for how to send them.

**NOTE** Users have no rating or favorite of their own, so this browse has no `user_flag` or `user_rating` filters.

**NOTE** The `follower` browse type is an alias of this one, with `follow_user` and `user` as aliases of `follower_of` and `followed_by`.

**NOTE** Only an admin can filter or sort by `email`, or match a full name its user keeps private. For everyone else an `email` filter finds no account, and the name filters and the `fullname` filter and sort only read the username and a public full name.

## API methods using this browse

`followers`, `following`, `users`

## Available browse filters

Send filters in the `cond` parameter as `filter,value` pairs, separated by `;`

e.g. `cond=starts_with,a`

| Filter            | Value   | Description                                                                                                                         |
|-------------------|---------|-------------------------------------------------------------------------------------------------------------------------------------|
| `access`          | integer | Only users with this access level: `5` guest, `25` user, `50` content manager, `75` catalog manager, `100` admin.                   |
| `alpha_match`     | string  | Alias of `like`.                                                                                                                    |
| `disabled`        | 0 or 1  | Send `1` for disabled accounts, `0` for active ones.                                                                                |
| `email`           | string  | The email address contains this value.                                                                                              |
| `equal`           | string  | The full name, username or email is exactly this value.                                                                             |
| `exact_match`     | string  | Alias of `equal`.                                                                                                                   |
| `follow_user`     | user id | Alias of `follower_of`.                                                                                                             |
| `followed_by`     | user id | Only accounts this user follows.                                                                                                    |
| `follower_of`     | user id | Only accounts that follow this user.                                                                                                |
| `fullname`        | string  | The full name contains this value.                                                                                                  |
| `id`              | array   | Only these user ids. It takes a list, which `cond` cannot send, so `cond=id,1` builds an empty list and the browse returns nothing. |
| `like`            | string  | The full name, username or email contains this value.                                                                               |
| `name`            | string  | Alias of `like`, so it matches the full name, username or email.                                                                    |
| `not_like`        | string  | The full name, username or email does not contain this value.                                                                       |
| `not_starts_with` | string  | None of the full name, username or email starts with this value.                                                                    |
| `regex_match`     | regex   | The full name, username or email matches this MySQL regular expression.                                                             |
| `regex_not_match` | regex   | None of the full name, username or email matches this MySQL regular expression.                                                     |
| `starts_with`     | string  | The full name, username or email starts with this value.                                                                            |
| `user`            | user id | Alias of `followed_by`.                                                                                                             |
| `username`        | string  | The username contains this value.                                                                                                   |

## Available browse sorts

Send a single sort in the `sort` parameter as `name,order`, where order is `ASC` or `DESC`.

e.g. `sort=access,DESC`

| Sort              | Description                                                                                                      |
|-------------------|------------------------------------------------------------------------------------------------------------------|
| `access`          | Access level, lowest first.                                                                                      |
| `city`            | City on the user's profile.                                                                                      |
| `create_date`     | When the account was created.                                                                                    |
| `disabled`        | Disabled accounts group together.                                                                                |
| `email`           | Email address.                                                                                                   |
| `follow_date`     | When the follow was made.                                                                                        |
| `fullname`        | The user's full name.                                                                                            |
| `fullname_public` | Whether the user shows their full name publicly.                                                                 |
| `id`              | The user id, which is the order the accounts were created in.                                                    |
| `last_seen`       | When the user was last seen.                                                                                     |
| `rand`            | Random order, applied per request. Paging through it repeats and skips users, so ask for everything in one call. |
| `state`           | Processing state of the episode.                                                                                 |
| `username`        | The owner's username.                                                                                            |
| `website`         | Website address.                                                                                                 |
