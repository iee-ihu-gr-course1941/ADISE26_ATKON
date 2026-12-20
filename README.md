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

## API

Requests go through `public/api.php`. The API uses `/api/v1/` routes, for example:

| Method | Route | Purpose |
| --- | --- | --- |
| `POST` | `/api/v1/auth/login` | Log in |
| `POST` | `/api/v1/auth/register` | Register |
| `POST` | `/api/v1/auth/logout` | Log out |
| `GET` | `/api/v1/users/me` | Get the current user |
| `GET` | `/api/v1/lobbies` | Search lobbies |
| `POST` | `/api/v1/lobbies` | Create a lobby |
| `POST` | `/api/v1/lobbies/join` | Join a lobby |
| `POST` | `/api/v1/lobbies/leave` | Leave a lobby |
| `POST` | `/api/v1/lobbies/start` | Start a lobby |

Existing `.php` API URLs are temporarily supported by the dispatcher so clients
can migrate incrementally. Some game endpoint files are currently empty stubs;
they are not yet part of the versioned API.
