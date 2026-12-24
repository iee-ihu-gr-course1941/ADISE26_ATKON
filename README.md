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

1. Copy `private/.env.example` to `private/.env` and set the local MySQL values.
2. Import `sql/schema.sql` into the database configured in `private/.env`.
3. Serve the repository with Apache and PHP, with `mod_rewrite` enabled.
4. Open the project URL in a browser.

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
| `POST` | `auth/logout` | Log out |
| `GET` | `users/me` | Get the current user |
| `GET` | `users` | List users |
| `GET` | `lobbies` | Search lobbies |
| `POST` | `lobbies` | Create a lobby |
| `POST` | `lobbies/join` | Join a lobby |
| `POST` | `lobbies/leave` | Leave a lobby |
| `POST` | `lobbies/start` | Start a lobby |

Some game endpoint files are currently empty stubs and are not yet registered
as API routes.
