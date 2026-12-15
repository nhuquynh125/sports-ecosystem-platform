# Sports Ecosystem & AI Platform

An integrated **Sports Ecosystem & AI Platform** designed to connect **players**, **venue owners**, **tournament organizers**, and **coaches** on a single web platform. Built with a flat, modular **Laravel + PostgreSQL 16** REST API backend and a **React + TypeScript + Vite** single-page application frontend, the platform unifies facility booking, social matchmaking, personal performance analytics, tournament management, AI talent scouting, and football tactical simulation under one shared identity and database.

---

## Table of Contents

1. [Core Modules](#core-modules)
2. [User Roles & RBAC](#user-roles--rbac)
3. [Tech Stack](#tech-stack)
4. [Directory Structure](#directory-structure)
5. [Setup & Installation](#setup--installation)
   - [Option A: Docker Compose](#option-a-docker-compose)
   - [Option B: Local Development](#option-b-local-development)
6. [Demo Accounts](#demo-accounts)
7. [API & Coding Conventions](#api--coding-conventions)
8. [Testing & Quality Checks](#testing--quality-checks)
9. [Additional Documentation](#additional-documentation)

---

## Core Modules

### 1. CourtBook — Venue Discovery & Court Booking
- **Venue & Court Discovery:** Browse active sports complexes and filter courts by sport, city/district, surface type, lighting, and hourly slot pricing.
- **Real-Time Hourly Slot Availability Grid:** Inspect available and booked time slots per court for any date (`GET /api/v1/venues/{id}/availability`).
- **Double-Booking Prevention:** Enforced both in application transactions (`SELECT ... FOR UPDATE` row locking) and at the database level via partial unique indexes on `(court_id, booking_date, time_slot)` for active bookings.
- **Venue Owner Dashboard:** Create and manage venues, configure courts/pricing/slot durations, and monitor incoming bookings (`/owner/venues`).

### 2. SportHub & Smart Match AI — Pickup Matches & Social Play
- **Pickup Match Management:** Create, browse, join, and leave open pickup matches with automatic capacity tracking (`open` / `full` / `completed` / `cancelled`) and optional linked CourtBook bookings.
- **Post-Match Ratings & Career Sync:** Participants rate each other on `skill_score` and `punctuality_score` (1–5) after matches, automatically feeding into player reliability stats and SportIQ performance metrics.
- **Realtime Room Chat:** Dedicated match and team chat rooms powered by REST endpoints and optional Laravel Reverb WebSocket broadcasting.
- **Smart Match AI (`SmartMatchService`):** Ranks candidate players using a weighted similarity score across **7 factors** (v2, with v1 6-factor comparison mode):
  1. Sport match
  2. Skill level proximity
  3. Location/area match
  4. Schedule availability overlap ratio
  5. On-time attendance rate
  6. Average post-match rating
  7. Co-play history

### 3. SportIQ — Performance Analytics & AI Training Plans
- **Workout Logging:** Log sessions across sports (`easy`, `long`, `interval`, `strength`, `match`) with duration, distance, calories, heart rate, and automatic pace calculation (`min/km`).
- **Fitness Goal Tracking:** Create and track goals across `distance_km`, `target_pace`, `weekly_sessions`, and `target_time_min` with automatic evaluation and overdue expiration.
- **Analytics Charts:** Rolling 30-day pace trends, 8-week ISO training volume bars, rest-day adherence (14-day & 30-day windows), and per-sport / overall Elo & match stats.
- **AI Progressive Training Plan Generator (`TrainingPlanService`):** Parses natural-language goals (e.g., `"5km 35 phút → 28 phút"`) or structured inputs into multi-week schedules adhering to the **≤ 10% weekly volume progression rule**, alternating `easy` / `interval` / `long` sessions with **≥ 2 mandatory rest days**, never placing hard `interval` and `long` runs back-to-back, with optional Gemini/OpenAI coaching explanations and automatic SportIQ workout/goal syncing when sessions are toggled complete.

### 4. SportArena — Teams & Tournaments
- **Team Management:** Create teams, invite/remove squad members, and maintain team rosters with automatic team chat rooms.
- **Tournament Lifecycle & Registration Approval:** Organizers create tournaments (`round_robin`, `single_elimination`, `double_elimination`, `group_stage`), review team registrations (`approve` / `reject`), and assign groups.
- **Circle-Method Fixture Scheduling:** Automatic round-robin fixture generation across groups or leagues, with court/date/slot conflict prevention.
- **Live Results, Standings & Leaderboards:** Submit match scores and events (`goal`, `assist`, `yellow_card`, `red_card`, `own_goal`) with live standings tables, top-scorers leaderboards, and automatic Elo/performance metric updates for participants.

### 5. SportScout AI — Talent Evaluation & Watchlists
- **Athlete Physical Profiling:** Record anthropometric and athletic combine metrics (`height_cm`, `weight_kg`, `sprint_100m_sec`, `run_5km_min`, `vertical_jump_cm`, `agility_sec`, `endurance_level`).
- **Z-Score Percentile Benchmarking (`SportScoutService`):** Standardizes each metric against sport-specific benchmarks (`mean`, `std_dev`, `weight`, `lower_is_better`), converts Z-scores via normal CDF to 0–100 percentiles, and highlights strengths (`≥ 75`) and weaknesses (`≤ 40`).
- **KNN Sport Recommendation (`KnnClassifier`):** Standardized-Euclidean K-Nearest Neighbors (`k = 5`) against seeded sport reference profiles to rank top recommended sports with confidence scores.
- **2-Athlete Comparison & Coach Watchlists:** Side-by-side radar chart comparisons (`/scout/compare`) and private Coach talent watchlists with scouting notes (`/coach/scouting`), respecting each athlete's `allow_scouting` privacy flag.

### 6. Football Manager Lite — Virtual Clubs, Tactics & Simulation
- **Club & Squad Builder:** Create virtual clubs, add/edit/delete players with position-weighted overall rating calculation (`GK`, `CB`, `LB`, `RB`, `CDM`, `CM`, `CAM`, `LW`, `RW`, `ST`), or import real players from **SportArena** teams (`POST /api/v1/fm/clubs/{club}/import-team/{teamId}`).
- **Interactive Tactical Pitch Builder:** Arrange 11-slot starting lineups across `4-3-3`, `4-4-2`, `3-5-2`, and `4-2-3-1` formations and save active matchday lineups.
- **Assistant Coach AI (`FootballManagerAIService`):** Analyzes line ratings (`ATK`, `MID`, `DEF`, `GK`), flags weak links (`< 65`) and out-of-position assignments, recommends counter-formations, and answers bilingual (EN/VI) tactical Q&A (with optional Gemini/OpenAI enhancement).
- **Poisson Monte Carlo Match Simulator:** Runs `1,000` (configurable `100–5000`) Poisson simulations between two clubs to estimate win/draw/loss probabilities, expected goals (`xG`), and a simulated match timeline.

---

## User Roles & RBAC

Access control is enforced via JWT authentication (`auth.jwt`) and role middleware (`role:...`). One user can hold multiple roles via `user_roles`.

| Role | Summary of Permissions |
|------|------------------------|
| **`admin`** | Full platform administration: user search, lock/unlock accounts, role assignment (`/admin/users`), platform-wide KPI & module adoption analytics (`/admin/analytics`), sports catalogue CRUD, and administrative override across modules. |
| **`player`** | Browse/book courts, manage player profiles & availability slots, create/join/rate pickup matches, use Smart Match AI, track SportIQ workouts/goals/training plans, create/join teams, manage Football Manager clubs, and opt into scouting (`allow_scouting`). |
| **`venue_owner`** | All player capabilities plus creating/editing/deleting owned venues & courts and viewing venue booking schedules (`/owner/venues`). |
| **`organizer`** | All player capabilities plus creating/managing tournaments, approving/rejecting team registrations, assigning groups, generating schedules, and submitting official match results (`/organizer/tournaments`). |
| **`coach`** | All player capabilities plus browsing opted-in athletes in the SportScout talent pool, running athlete comparisons, evaluating athletes, and managing private scouting watchlists (`/coach/scouting`, `/scout/*`). |

---

## Tech Stack

| Layer | Technology |
|-------|-----------|
| **Backend** | PHP `^8.3`, Laravel `^13.17`, JWT Auth (`php-open-source-saver/jwt-auth`), Laravel Reverb (`^1.13`), Laravel Pint, PHPUnit 12 |
| **Database** | PostgreSQL 16 (`citext`, `btree_gist`, partial unique indexes); SQLite `:memory:` for fast test runs |
| **Frontend** | React 19, TypeScript `~5.9`, Vite 7, React Router v6, TanStack React Query v5, Tailwind CSS v3, shadcn/ui (Radix UI), Lucide Icons, React Hook Form + Zod, Axios |
| **Infrastructure & CI** | Docker & Docker Compose v2, GitHub Actions (`.github/workflows/ci.yml`) |

---

## Directory Structure

The repository is intentionally kept **flat, clean, and easy to navigate** — no nested controller/service/page subfolders, no `FormRequest` / `JsonResource` / `Trait` wrapper boilerplate, and sequential 4-digit migration prefixes.

```text
sports-ecosystem-platform/
├── .github/workflows/
│   └── ci.yml                             # CI: Pint, PHPUnit, ESLint, TypeScript & Vite build
├── backend/                               # Laravel REST API (/api/v1)
│   ├── app/
│   │   ├── Http/
│   │   │   ├── Controllers/               # Flat single-file controllers (SportIQController, TrainingPlanController, SmartMatchController, ...)
│   │   │   └── Middleware/                # JwtAuthenticate, CheckRole
│   │   ├── Models/                        # Flat Eloquent models (User, Venue, Court, Booking, PickupMatch, Workout, Goal, Club, ...)
│   │   ├── Services/                      # Flat business & AI services (SportIQService, TrainingPlanService, SmartMatchService, SportScoutService, FootballManagerAIService, ...)
│   │   └── Support/                       # Formations, RatingGenerator
│   ├── database/
│   │   ├── migrations/                    # Short 4-digit sequential migrations (0000_... to 0012_...)
│   │   └── seeders/                       # DatabaseSeeder, FootballManagerSeeder, EcosystemDemoSeeder
│   ├── routes/
│   │   └── api.php                        # All /api/v1 API endpoints
│   ├── tests/
│   │   ├── Feature/                       # End-to-end API & RBAC tests
│   │   └── Unit/                          # Service & AI unit tests
│   └── .env.example
├── frontend/                              # React + TypeScript + Vite SPA
│   ├── src/
│   │   ├── api/                           # Typed Axios API clients & shared TypeScript types
│   │   ├── components/                    # Flat shared & module UI components (+ components/ui/ shadcn primitives)
│   │   ├── config/                        # Navigation & role configuration
│   │   ├── context/                       # AuthContext & AuthProvider
│   │   ├── hooks/                         # Custom React hooks
│   │   ├── lib/                           # Utilities, helpers, React Query client, toast store
│   │   ├── pages/                         # Flat route pages (SportIQPage.tsx, TrainingPlansPage.tsx, ...)
│   │   ├── routes/                        # ProtectedRoute & GuestRoute guards
│   │   └── App.tsx
│   └── .env.example
├── docker/postgres/init/                  # PostgreSQL initialization scripts
├── docs/
│   ├── 01-SRS.md                          # Software Requirements Specification
│   ├── 02-ERD.md                          # Entity-Relationship Diagrams & data dictionary
│   └── 03-ARCHITECTURE-AND-FLOWS.md       # System architecture, RBAC & sequence diagrams
├── docker-compose.yml                     # PostgreSQL 16 + backend containers
├── .env.example                           # Root Docker Compose environment template
└── README.md
```

---

## Setup & Installation

### Prerequisites
- **PHP 8.3+** & **Composer** (extensions: `pdo_pgsql`, `pdo_sqlite`, `mbstring`, `xml`, `ctype`, `iconv`, `intl`)
- **Node.js 20+** & **npm**
- **Docker & Docker Compose v2** (recommended for PostgreSQL 16)

---

### Option A: Docker Compose

1. **Configure root and backend environment files:**
   ```bash
   cp .env.example .env
   cp backend/.env.example backend/.env
   cp frontend/.env.example frontend/.env
   ```
2. **Start PostgreSQL 16 and the Laravel backend container:**
   ```bash
   docker compose up -d
   docker compose ps   # verify db is healthy and backend is running
   ```
3. **Run migrations and demo seeders inside the backend container (or locally against port `5432`):**
   ```bash
   docker compose exec backend php artisan key:generate
   docker compose exec backend php artisan jwt:secret
   docker compose exec backend php artisan migrate:fresh --seed
   ```
4. **Start the frontend locally:**
   ```bash
   cd frontend
   npm install
   npm run dev
   ```
   - Frontend: `http://localhost:5173`
   - Backend API: `http://localhost:8000/api/v1` (Health check: `GET /api/v1/health`)

---

### Option B: Local Development

1. **Start PostgreSQL 16 (via Docker or local Postgres service):**
   ```bash
   cp .env.example .env
   docker compose up -d db
   ```
   Default connection: `postgresql://sports_admin:change_me_in_dotenv@localhost:5432/sports_ecosystem`

2. **Backend Setup (`backend/`):**
   ```bash
   cd backend
   cp .env.example .env
   composer install
   php artisan key:generate
   php artisan jwt:secret
   php artisan migrate:fresh --seed
   php artisan serve --port=8000
   ```
   *(Optional)* For real-time WebSocket broadcasting via Laravel Reverb:
   ```bash
   php artisan reverb:start
   ```

3. **Frontend Setup (`frontend/`):**
   ```bash
   cd frontend
   cp .env.example .env
   npm install
   npm run dev
   ```
   - Frontend runs at `http://localhost:5173` and Vite proxies `/api/v1` requests to `http://localhost:8000`.

---

## Demo Accounts

Running `php artisan migrate:fresh --seed` populates deterministic demo data across all 6 modules (`DatabaseSeeder`, `FootballManagerSeeder`, `EcosystemDemoSeeder`). All seeded accounts share the password **`Password123!`**.

| Role | Email | Username | Access Highlights |
|------|-------|----------|-------------------|
| **Admin** | `admin@sporthub.local` | `admin` | Full system access, `/admin/users`, `/admin/analytics`, role & status management |
| **Player** | `player@sporthub.local` | `player` | CourtBook bookings, SportHub matches/chat, SportIQ workouts/plans, Football Manager Lite |
| **Venue Owner** | `owner@sporthub.local` | `owner` | Venue/court management, incoming booking schedule (`/owner/venues`) |
| **Organizer** | `organizer@sporthub.local` | `organizer` | Tournament creation, registration approval, groups, schedules & results (`/organizer/tournaments`) |
| **Coach** | `coach@sporthub.local` | `coach` | SportScout AI talent search, athlete comparisons, evaluations, private watchlist (`/coach/scouting`) |
| **Athletes (×44)** | `athlete01@example.com` … `athlete44@example.com` | `athlete_01` … `athlete_44` | Opted-in player profiles with seeded physical metrics & AI scouting reports |

---

## API & Coding Conventions

| Convention | Rule |
|-----------|------|
| **Base Prefix** | All API endpoints are mounted under **`/api/v1`** (configured in `backend/bootstrap/app.php`). |
| **Authentication** | Stateless JWT (`Authorization: Bearer <access_token>`) via `JwtAuthenticate` middleware (`$request->user()`). |
| **Validation & Responses** | Inline controller validation (`$request->validate([...])`) and clean `response()->json([...])` payloads — no `FormRequest` or `JsonResource` wrappers. |
| **Error Format** | Standard JSON error envelope `{ "detail": "Human-readable message" }` (plus `"errors"` field map on HTTP `422` validation failures). |
| **Database Naming** | Plural `snake_case` tables (`users`, `player_profiles`, `tournament_teams`, `training_plans`, `clubs`, `club_players`, `lineups`), singular `snake_case` columns, `id` primary keys, `<singular>_id` foreign keys, and `is_`/`has_`/`allow_` boolean prefixes. |
| **Migrations** | Short 4-digit sequential prefixes (`0000_...`, `0001_...`, ..., `0012_...`) in `backend/database/migrations/`. |
| **Timestamps** | ISO-8601 UTC strings. |
| **Secrets** | Never commit `.env` files or private keys; only `.env.example` templates are tracked. |

---

## Testing & Quality Checks

### Backend (`backend/`)
```bash
cd backend
php artisan test                   # Run all PHPUnit Feature & Unit tests
./vendor/bin/pint --test           # Verify Laravel Pint code formatting
php artisan route:list --path=api/v1
php artisan migrate:fresh --seed
```

### Frontend (`frontend/`)
```bash
cd frontend
npm run lint                       # ESLint check
npm run build                      # TypeScript check (tsc -b) + Vite production bundle
```

---

## Additional Documentation

| Document | Description |
|----------|-------------|
| [docs/01-SRS.md](./docs/01-SRS.md) | Software Requirements Specification: scope, actors, functional & non-functional requirements |
| [docs/02-ERD.md](./docs/02-ERD.md) | Entity-Relationship Diagrams, constraints, indexes, and data dictionary |
| [docs/03-ARCHITECTURE-AND-FLOWS.md](./docs/03-ARCHITECTURE-AND-FLOWS.md) | Architecture overview, RBAC permission matrix, and core sequence diagrams |
