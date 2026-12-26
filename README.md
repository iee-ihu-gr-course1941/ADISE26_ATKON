# ADISE26_ATKON

Quoridor project for ADISE 2026.

## Project structure

```text
public/                  Web root, frontend, and API entry point
  api.php                API route dispatcher
  css/
  html/
  js/
lib/
  controllers/           HTTP endpoint handlers
  lobby/                 Lobby rules and database operations
  auth.php
  db.php
  loadEnv.php
private/
  .env                   Local database credentials (not committed)
  .env.example           Environment file template
sql/
  schema.sql             Database schema
```

Keep application logic and credentials outside `public/`. Configure Apache's
document root to `public/` when possible. For the standard XAMPP `htdocs`
layout, the repository-root `.htaccess` forwards requests into `public/`.

## Local setup

1. Copy `private/.env.example` to `private/.env` and set the database values.
2. Change the school's registered return URL from the lobbies page to
   `https://users.iee.ihu.gr/~athapoly/ADISE26_ATKON/auth-callback.php`.
3. Set `SCHOOL_CLIENT_ID`, `SCHOOL_CLIENT_SECRET`, and `SCHOOL_REDIRECT_URI` in
   `private/.env`. The redirect URI must exactly match the school application,
   and the application must allow the `profile` scope.
4. Import `sql/schema.sql` into the database configured in `private/.env`.
5. Serve the repository with Apache and PHP, with `mod_rewrite` and the PHP
   cURL extension enabled.
6. Use the existing username/password forms or choose **Student Login**.

For a database created from a previous schema, apply the pending SQL files under
`sql/migrations/` in order (`002_school_auth.sql`, `003_game_wall_slots.sql`,
`004_turn_timer.sql`, `005_bot_players.sql`). Student sign-in stores the school's
stable user ID and never stores school passwords or access tokens. The OAuth
client secret belongs only in the untracked `private/.env`. Existing local
accounts are never linked to school identities just because their usernames
match. Use the clean `auth-callback.php` URL for the school app registration;
the `api.php?__route=auth/callback` route is not suitable if the provider
appends callback parameters with a second `?`.

Run the deterministic bot decision checks with `php tests/bot_engine_test.php`.

After pulling on the production server, restore Apache-readable permissions with:

```bash
bash scripts/fix-permissions.sh
```

The script keeps `.env` files owner-readable only and does not create or move
database credentials.

## API

Requests go through `public/api.php`. Route names are passed with the `__route`
query parameter, for example `api.php?__route=auth/login`:

| Method | Route | Purpose |
| --- | --- | --- |
| `POST` | `auth/login` | Log in |
| `POST` | `auth/register` | Register |
| `GET` | `auth/school-login` | Start school sign-in |
| `GET` | `auth/callback` | Complete school sign-in |
| `POST` | `auth/logout` | Log out |
| `GET` | `users/me` | Get the current user |
| `GET` | `users` | List users |
| `GET` | `lobbies` | Search lobbies |
| `POST` | `lobbies` | Create a lobby |
| `POST` | `lobbies/join` | Join a lobby |
| `POST` | `lobbies/leave` | Leave a lobby |
| `POST` | `lobbies/start` | Start a lobby |
| `GET` | `game/state` | Get active or finished game state |
| `POST` | `game/move` | Move current player's pawn |
| `POST` | `game/wall` | Place a horizontal or vertical wall |
| `POST` | `game/resign` | Forfeit the active match |

Turn timers enforce a 30-second limit per turn and remove players after 2
consecutive missed turns. Manual vote-kick controller stubs (`initiateKick.php`
and `voteKick.php`) are not registered yet.
