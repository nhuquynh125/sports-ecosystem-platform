# Task 7 — Football Manager Lite, Part 1

Copy each file to the same relative path in the repo (`backend/` -> your Laravel root, `frontend/` -> your Vite root).

## Backend (Laravel 11)
1. Copy `database/migrations/*`, `app/Models/Fm/*`, `app/Support/Fm/*`, `app/Http/Controllers/Api/V1/FootballManagerController.php`, `database/seeders/FootballManagerSeeder.php`.
2. Paste `routes/fm_routes_snippet.php` into the authenticated `/api/v1` group of `routes/api.php` (+ the `use` line).
3. In `DatabaseSeeder::run()` add `$this->call(FootballManagerSeeder::class);` after users/teams are seeded.
4. `php artisan migrate --seed`  (or `migrate:fresh --seed`)

### Assumptions to check
- Auth: `$request->user()` (Sanctum). Swap in your `ResolvesAuthUser` trait if you prefer.
- SportArena schema: constants at the top of `FootballManagerController` (`teams`, `team_members(team_id, user_id)`, `users.name`).
- Seeder owners: `owner@/coach@/player@/organizer@sporthub.local`, falls back to the first user.
- Errors use `{ "detail": "..." }`; success bodies use `{ "data": ... }`.

## Frontend
1. Copy `src/lib/fm.ts` and `src/pages/FootballManagerPage.tsx`.
2. Add the route: `<Route path="/fm" element={<FootballManagerPage />} />` (import the page).
3. In `src/lib/fm.ts`, `request()` reads the bearer token from `localStorage['token']` and the base URL from `VITE_API_URL` (default `/api/v1`) — adapt to your existing API client.
4. Styling uses plain Tailwind utility classes (no extra UI libraries).
5. `npm run build`
