# Settle

Expense sharing for ad-hoc groups of friends. Symfony 7.4 JSON API plus a React single-page app.

## Development

1. Copy `.env.example` to `.env` and fill in the values.
2. `docker login ghcr.io -u <username> -p <token>` (nginx/mariadb images live there).
3. `docker compose up -d` starts PHP, nginx (port `NGINX_PORT`, default 80), the database and the `scheduler` that creates repeating expenses. The PHP container installs Composer dependencies and runs migrations on start; restart `scheduler` to pick up code changes.
4. Create a user: `docker compose exec php bin/console app:user:create <email> <password>`. Reset a forgotten password with `docker compose exec php bin/console app:user:reset-password <email>`, which prompts for a new temporary password.
5. Frontend: `cd frontend && npm install && npm run dev`, then open http://localhost:5173. The Vite dev server proxies `/api` to nginx (override with `VITE_API_PROXY`).

Quality gates, run locally (not in the container): `composer checkup`, `composer test` (needs the database container up), and in `frontend/`: `npm run lint`, `npm run format:check`, `npm run typecheck`, `npx vitest run`, `npm run build`.

## Production

`docker/Dockerfile` builds the production images (`prod`: PHP-FPM app, `web`: nginx), which are deployed with Docker Compose over SSH. See [DEPLOYMENT.md](DEPLOYMENT.md).

## License

AGPL-3.0-or-later, see [LICENSE](LICENSE).
