# System Architecture and Interaction Flows

**Project:** Sports Ecosystem & AI Platform
**Document ID:** `03-ARCHITECTURE-AND-FLOWS` | **Version:** 2.0 | **Status:** Aligned with Laravel + React implementation
**Depends on:** `01-SRS.md`, `02-ERD.md`

---

## Table of Contents

1. [Architectural Overview and Style](#1-architectural-overview-and-style)
2. [Technology Stack](#2-technology-stack)
3. [High-Level System Architecture](#3-high-level-system-architecture)
4. [Backend Internal Structure](#4-backend-internal-structure)
5. [Deployment View](#5-deployment-view)
6. [API Conventions](#6-api-conventions)
7. [Security Architecture and RBAC Matrix](#7-security-architecture-and-rbac-matrix)
8. [Flow 1 — Registration, Login (JWT) and RBAC](#8-flow-1--registration-login-jwt-and-rbac)
9. [Flow 2 — Court Booking with Double-Booking Prevention](#9-flow-2--court-booking-with-double-booking-prevention)
10. [Flow 3 — Tournament Registration and Organizer Approval](#10-flow-3--tournament-registration-and-organizer-approval)
11. [Cross-Cutting Concerns](#11-cross-cutting-concerns)
12. [Architecture Decision Records](#12-architecture-decision-records)

---

## 1. Architectural Overview and Style

The platform is a **Laravel modular monolith** exposed through a **stateless REST API** under `/api/v1` and consumed by a **React + TypeScript single-page application (SPA)**.

| Driver (from SRS) | Architectural response |
|-------------------|------------------------|
| Six functional modules sharing users, roles, and player data | One deployable Laravel backend (`backend/`), one PostgreSQL database, clear controller/service boundaries per module |
| Small student team, one semester (CON-05) | Modular monolith avoids distributed-systems overhead while keeping module services decoupled |
| Booking integrity under concurrency (NFR-REL-02) | Enforced both by `SELECT ... FOR UPDATE` in `BookingController` and by the database partial unique index `uq_bookings_court_date_slot` |
| Horizontal scalability (NFR-SCA-01) | Stateless REST API with JWT (`php-open-source-saver/jwt-auth`); persistent state in PostgreSQL |
| Advisory AI (ASM-05) | In-process PHP AI engines (`SmartMatchService`, `TrainingPlanService`, `SportScoutService`, `FootballManagerAIService`) with optional Gemini/OpenAI prose enhancement |

---

## 2. Technology Stack

| Layer | Technology | Notes |
|-------|-----------|-------|
| **Frontend** | React 19 + TypeScript (Vite 7), React Router v6, TanStack Query v5, Tailwind CSS, Radix UI | Responsive SPA with Axios client + typed endpoints |
| **Backend** | PHP 8.3+, **Laravel** (`bootstrap/app.php`, Eloquent ORM, FormRequests, JsonResources) | REST API under `/api/v1` |
| **Auth** | JWT via `php-open-source-saver/jwt-auth` + bcrypt (`Hash::make`) | `auth.jwt` & `role:...` middleware |
| **Database** | **PostgreSQL 16** (`citext`, `btree_gist`, partial unique indexes); SQLite `:memory:` for tests | Single primary datastore |
| **AI Engines** | In-process PHP engines (`KnnClassifier`, `SportScoutService`, `SmartMatchService`, `TrainingPlanService`, `FootballManagerAIService`) | Deterministic baseline + optional Gemini/OpenAI text enrichment |
| **Tooling & CI** | Docker Compose, PHPUnit 12, Laravel Pint, ESLint, TypeScript `tsc`, GitHub Actions | CI: Pint + PHPUnit + ESLint + Vite build |

---

## 3. High-Level System Architecture

### 3.1 Context and containers

```mermaid
flowchart TB
    subgraph USERS["Users"]
        PL(["Player"])
        VO(["Venue Owner"])
        OR(["Organizer"])
        CO(["Coach"])
        AD(["Admin"])
    end

    subgraph CLIENT["Client tier"]
        SPA["Web SPA<br/>React 19 + TypeScript + Vite"]
    end

    subgraph SERVER["Application tier - Laravel API (/api/v1)"]
        direction TB
        MW["Middleware & Exception Handler<br/>CORS, auth.jwt, role:..., JSON {detail}"]
        subgraph MODS["Business modules (Controllers & Services)"]
            direction LR
            M0["Core & Admin<br/>Auth, Users, Roles, Sports,<br/>Notifications, Chat, Analytics"]
            M1["CourtBook<br/>Venues, Courts, Bookings"]
            M2["SportHub<br/>Profiles, Teams, Pickup Matches"]
            M3["SportArena<br/>Tournaments, Groups, Schedule, Standings"]
            M4["SportIQ<br/>Workouts, Goals, Metrics, Training Plans"]
            M5["SportScout AI<br/>Evaluate, Athletes, Compare, Watchlist"]
            M6["Football Manager Lite<br/>Clubs, Squads, Lineups, AI Coach, Poisson Sim"]
        end
        AI["In-Process AI Services<br/>SmartMatch v2, TrainingPlan, SportScout KNN, FM Poisson"]
    end

    subgraph DATA["Data tier"]
        PG[("PostgreSQL 16<br/>37 domain tables")]
    end

    subgraph EXT["Optional External LLM"]
        LLM["Gemini / OpenAI API<br/>(optional explanation prose)"]
    end

    USERS --> SPA
    SPA -- "HTTPS /api/v1 JSON + Bearer JWT" --> MW
    MW --> MODS
    M0 --- PG
    M1 --- PG
    M2 --- PG
    M3 --- PG
    M4 --- PG
    M5 --- PG
    M6 --- PG
    M2 --> AI
    M4 --> AI
    M5 --> AI
    M6 --> AI
    M2 -- "match completion & ratings" --> M4
    M3 -- "match results & events" --> M4
    M3 -- "import team squad" --> M6
    M1 -- "booking_id link" --> M2
    AI -. "optional when API key set" .-> LLM
```

### 3.2 Module responsibilities and dependencies

| Module | Owns tables | Depends on | Principal endpoints |
|--------|-------------|------------|---------------------|
| **Core & Admin** | `roles`, `users`, `user_roles`, `sports`, `notifications`, `chat_rooms`, `chat_room_members`, `chat_messages` | — | `/auth/*`, `/users/*`, `/admin/*`, `/sports`, `/notifications/*`, `/chat/*` |
| **CourtBook** | `venues`, `courts`, `bookings` | Core | `/venues/*`, `/bookings/*` |
| **SportHub** | `player_profiles`, `player_availability`, `teams`, `team_members`, `pickup_matches`, `match_players`, `pickup_ratings` | Core, CourtBook (optional `booking_id`), SmartMatchService | `/player-profiles/*`, `/teams/*`, `/matches/*`, `/ai/smart-match*` |
| **SportArena** | `tournaments`, `tournament_teams`, `tournament_groups`, `group_teams`, `tournament_matches`, `match_events` | Core, SportHub, CourtBook (`court_id`), `PerformanceIntegrationService` | `/tournaments/*` |
| **SportIQ** | `performance_metrics`, `workouts`, `goals`, `training_plans`, `training_plan_details` | Core, `MetricsService`, `GoalService`, `TrainingPlanService` | `/sportiq/summary`, `/sportiq/workouts*`, `/sportiq/goals*`, `/sportiq/training-plans*` |
| **SportScout AI** | `athlete_profiles`, `benchmarks`, `scouting_reports`, `watchlists`, `sport_reference_profiles` | Core, `SportScoutService`, `KnnClassifier` | `/scout/profiles*`, `/scout/evaluate`, `/scout/athletes`, `/scout/compare`, `/scout/watchlist*` |
| **Football Manager Lite** | `clubs`, `club_players`, `lineups` | Core, SportArena (`teams` import), `FootballManagerAIService` | `/fm/clubs*`, `/fm/players/*`, `/fm/importable-teams`, `/fm/simulate` |

---

## 4. Backend Internal Structure

### 4.1 Request lifecycle inside Laravel

```mermaid
flowchart LR
    RT["routes/api.php<br/>(/api/v1)"] --> MW["Middleware<br/>auth.jwt, role:..."]
    MW --> CT["Controller + FormRequest<br/>Validation & Auth resolution"]
    CT --> SV["Service Layer<br/>Business rules, AI engines, DB::transaction"]
    SV --> MD["Eloquent Models<br/>& JsonResources"]
    MD --> DB[("PostgreSQL 16")]
```

### 4.2 Repository directory layout

```text
backend/
├── app/
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── Admin/          # AdminAnalyticsController, AdminUserController
│   │   │   ├── AI/             # SmartMatchController
│   │   │   ├── Api/V1/         # FootballManagerController
│   │   │   ├── Auth/           # AuthController
│   │   │   ├── Scout/          # ScoutController, WatchlistController
│   │   │   ├── SportIQ/        # SummaryController, WorkoutController, GoalController, TrainingPlanController
│   │   │   └── *.php           # BookingController, CourtController, PickupMatchController, TeamController, TournamentController, VenueController, ...
│   │   ├── Middleware/         # JwtAuthenticate, CheckRole
│   │   ├── Requests/           # Auth, Scout, SportIQ FormRequests
│   │   └── Resources/          # UserResource, SportIQ resources
│   ├── Models/                 # Eloquent models + Fm/{Club, ClubPlayer, Lineup}
│   ├── Services/
│   │   ├── AI/                 # FootballManagerAIService, KnnClassifier, SmartMatchService, SportScoutService, TrainingPlanService
│   │   ├── SportIQ/            # GoalService, MetricsService
│   │   └── PerformanceIntegrationService.php
│   └── Support/Fm/             # Formations, RatingGenerator
├── bootstrap/app.php           # /api/v1 prefix, middleware aliases, {detail} exception handlers
├── database/
│   ├── migrations/             # Versioned schema migrations
│   └── seeders/                # DatabaseSeeder, FootballManagerSeeder, EcosystemDemoSeeder
├── routes/api.php              # API route definitions
└── tests/                      # Feature/ & Unit/ PHPUnit suites
frontend/
└── src/                        # api/, components/, config/, context/, lib/, pages/, router/, types/
```

---

## 5. Deployment View

```mermaid
flowchart LR
    subgraph DEV["Developer machine / demo environment"]
        direction LR
        B["Browser"] -- "http://localhost:5173" --> FE["frontend<br/>Vite dev server / static build"]
        FE -- "Proxy /api/v1 -> :8000" --> BE["backend<br/>Laravel PHP 8.3+ API"]
        BE -- "TCP 5432" --> PGC[("db: postgres:16-alpine<br/>volume: postgres_data")]
        HC["healthcheck<br/>pg_isready"] -.-> PGC
    end
```

---

## 6. API Conventions

| Aspect | Rule |
|--------|------|
| Base path | `/api/v1` (configured in `bootstrap/app.php` via `apiPrefix: 'api/v1'`) |
| Resources | Plural kebab-case: `/venues/{id}/availability`, `/tournaments/{id}/registrations/{teamId}` |
| Auth header | `Authorization: Bearer <access_token>` |
| Pagination | `?page=1&page_size=20` → `{ "items": [...], "total": n, "page": 1, "page_size": 20 }` |
| Error body | Always `{ "detail": "..." }` (HTTP 422 also includes `"errors": { ... }` field map) |

### 6.1 Status-code mapping

| Situation | Status | Example `detail` |
|-----------|:------:|------------------|
| Created | 201 | — |
| Business rule violated | 400 | `"Booking cannot be cancelled in its current state."` |
| Not authenticated / invalid or expired JWT | 401 | `"Unauthenticated."` / `"Token has expired."` |
| Authenticated but lacking role / ownership | 403 | `"Forbidden: not your venue."` |
| Resource missing | 404 | `"Booking not found"` |
| Duplicate or conflict | 409 | `"This time slot is already booked."` |
| Validation failure | 422 | `"The email has already been taken."` |

### 6.2 Endpoint catalogue (principal endpoints)

| Module | Endpoint | Method | Access |
|--------|----------|--------|--------|
| Health | `/api/v1/health` | GET | Public |
| Auth | `/api/v1/auth/register`, `/api/v1/auth/login` | POST | Public |
| Auth | `/api/v1/auth/me`, `/api/v1/auth/refresh`, `/api/v1/auth/logout` | GET, POST | Authenticated |
| Admin | `/api/v1/admin/analytics`, `/api/v1/admin/users` | GET | `admin` |
| Admin | `/api/v1/admin/users/{id}/status`, `/api/v1/admin/users/{id}/roles` | PATCH, PUT | `admin` |
| CourtBook | `/api/v1/venues`, `/api/v1/venues/{id}/availability` | GET | Authenticated |
| CourtBook | `/api/v1/venues/owner/mine`, `/api/v1/venues`, `/api/v1/venues/{id}/courts` | GET, POST | `venue_owner`, `admin` |
| CourtBook | `/api/v1/bookings`, `/api/v1/bookings/me`, `/api/v1/bookings/{id}` | GET, POST, DELETE | Authenticated |
| SportHub | `/api/v1/matches`, `/api/v1/matches/{id}/join`, `/api/v1/matches/{id}/leave`, `/api/v1/matches/{id}/ratings` | GET, POST, PUT, DELETE | Authenticated |
| Smart Match | `/api/v1/ai/smart-match`, `/api/v1/ai/smart-match/evaluate` | POST, GET | Authenticated |
| SportArena | `/api/v1/teams`, `/api/v1/teams/{id}/members` | GET, POST, DELETE | Authenticated |
| SportArena | `/api/v1/tournaments`, `/api/v1/tournaments/{id}/register`, `/api/v1/tournaments/{id}/standings`, `/api/v1/tournaments/{id}/top-scorers` | GET, POST | Authenticated |
| SportArena | `/api/v1/tournaments/{id}/registrations/{teamId}`, `/api/v1/tournaments/{id}/groups`, `/api/v1/tournaments/{id}/generate-schedule`, `/api/v1/tournaments/{id}/matches/{matchId}/result` | POST, PATCH | `organizer`, `admin` |
| SportIQ | `/api/v1/sportiq/summary`, `/api/v1/sportiq/workouts*`, `/api/v1/sportiq/goals*` | GET, POST, PATCH, DELETE | Authenticated |
| SportIQ | `/api/v1/sportiq/training-plans`, `/api/v1/sportiq/training-plans/generate`, `/api/v1/sportiq/training-plan-details/{id}/toggle` | GET, POST, PATCH | Authenticated |
| SportScout AI | `/api/v1/scout/profiles*`, `/api/v1/scout/evaluate` | GET, POST | Authenticated (privacy-guarded) |
| SportScout AI | `/api/v1/scout/athletes`, `/api/v1/scout/compare`, `/api/v1/scout/watchlist*` | GET, POST, DELETE | `coach`, `admin` |
| FM Lite | `/api/v1/fm/clubs*`, `/api/v1/fm/players/*`, `/api/v1/fm/clubs/{club}/lineups`, `/api/v1/fm/clubs/{club}/import-team/{teamId}` | GET, POST, PATCH, DELETE | Authenticated (owner-guarded) |
| FM AI | `/api/v1/fm/clubs/{club}/analyze`, `/api/v1/fm/clubs/{club}/ask`, `/api/v1/fm/simulate` | POST | Authenticated |

---

## 7. Security Architecture and RBAC Matrix

### 7.1 Authentication design

| Item | Design |
|------|--------|
| Access token | JWT signed via `php-open-source-saver/jwt-auth`, default TTL **60 min** (`JWT_TTL`) |
| Refresh & Logout | `POST /api/v1/auth/refresh` issues a new JWT; `POST /api/v1/auth/logout` blacklists the token |
| Password storage | bcrypt via Laravel `Hash::make` |
| Authorization | Route middleware `auth.jwt` + `role:...` (`CheckRole`) combined with controller/service object ownership checks |

### 7.2 Request authorization pipeline

```mermaid
flowchart TD
    A["Incoming request"] --> B{"Protected route?"}
    B -- "no" --> Z["Controller runs"]
    B -- "yes" --> C{"JwtAuthenticate:<br/>Valid Bearer JWT?"}
    C -- no --> E401["401 detail: Token / Unauthenticated"]
    C -- yes --> D{"User active?"}
    D -- no --> E403a["403 detail: Account is locked"]
    D -- yes --> F{"CheckRole middleware<br/>role:... satisfied?"}
    F -- no --> E403b["403 detail: Forbidden"]
    F -- yes --> G{"Object-level check OK?<br/>owner, captain, opt-in"}
    G -- no --> E403c["403 or 404"]
    G -- yes --> Z
```

### 7.3 RBAC matrix (endpoint level)

Legend: ✔ allowed · ✔* allowed with object-level condition · ✘ denied (403) · — not applicable

| Operation | Guest | player | venue_owner | organizer | coach | admin |
|-----------|:----:|:------:|:-----------:|:---------:|:-----:|:-----:|
| Register / login | ✔ | — | — | — | — | — |
| `GET/PATCH /users/me`, `/notifications`, `/chat` | ✘ | ✔ | ✔ | ✔ | ✔ | ✔ |
| `GET /admin/analytics`, `/admin/users`, lock/roles | ✘ | ✘ | ✘ | ✘ | ✘ | ✔ |
| `GET /venues`, availability | ✘ | ✔ | ✔ | ✔ | ✔ | ✔ |
| `GET /venues/owner/mine`, `POST /venues`, courts | ✘ | ✘ | ✔ | ✘ | ✘ | ✔ |
| `POST /bookings`, cancel own booking | ✘ | ✔* | ✔* | ✔* | ✔* | ✔ |
| Create/join pickup matches, Smart Match v2 | ✘ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Create teams, manage own team members | ✘ | ✔* | ✔* | ✔* | ✔* | ✔ |
| Register team to tournament | ✘ | ✔* (captain) | ✘ | ✘ | ✔* (captain) | ✔ |
| Create tournament, approve registrations, schedule, results | ✘ | ✘ | ✘ | ✔* (own) | ✘ | ✔ |
| SportIQ workouts, goals, training plans | ✘ | ✔ | ✔ | ✔ | ✔ | ✔ |
| `POST /scout/evaluate` (self or opted-in athlete) | ✘ | ✔* (self) | ✘ | ✘ | ✔* (opt-in) | ✔ |
| `GET /scout/athletes`, `compare`, `watchlist` | ✘ | ✘ | ✘ | ✘ | ✔ | ✔ |
| Football Manager Lite (own clubs, analyze, simulate) | ✘ | ✔* | ✔* | ✔* | ✔* | ✔ |

---

## 8. Flow 1 — Registration, Login (JWT) and RBAC

### 8.1 Registration

```mermaid
sequenceDiagram
    autonumber
    actor G as Guest
    participant FE as React SPA
    participant RT as Laravel Router
    participant CT as AuthController
    participant DB as PostgreSQL

    G->>FE: Fill registration form (email, username, password, role)
    FE->>RT: POST /api/v1/auth/register
    RT->>CT: RegisterRequest validates input
    alt Validation fails (duplicate email/username or invalid role)
        CT-->>FE: 422 {detail, errors}
        FE-->>G: Show field errors
    else Role is admin
        CT-->>FE: 403 / 422 Cannot self-assign admin role
    else Valid input
        CT->>CT: Hash::make(password)
        CT->>DB: INSERT INTO users & user_roles
        DB-->>CT: Rows created
        CT-->>FE: 201 Created (UserResource)
        FE-->>G: Redirect to login
    end
```

### 8.2 Login, JWT refresh and RBAC guard

```mermaid
sequenceDiagram
    autonumber
    actor U as User
    participant FE as React SPA
    participant MW as JwtAuthenticate & CheckRole
    participant CT as AuthController / AdminUserController
    participant DB as PostgreSQL

    U->>FE: Enter email and password
    FE->>CT: POST /api/v1/auth/login
    CT->>DB: SELECT user + roles WHERE email = :email
    alt Wrong credentials
        CT-->>FE: 401 {detail: "Invalid credentials."}
    else User is_active = false
        CT-->>FE: 403 {detail: "Account is locked."}
    else Valid active user
        CT->>DB: UPDATE users SET last_login_at = now()
        CT-->>FE: 200 {access_token, token_type: "bearer", expires_in, user}
    end

    U->>FE: Open protected Admin page
    FE->>MW: GET /api/v1/admin/users (Authorization: Bearer JWT)
    MW->>MW: Verify JWT & CheckRole(admin)
    alt Missing or invalid/expired JWT
        MW-->>FE: 401 {detail: "Unauthenticated." / "Token has expired."}
        FE->>CT: POST /api/v1/auth/refresh
        CT-->>FE: 200 {access_token, token_type, expires_in}
    else Role not admin
        MW-->>FE: 403 {detail: "Forbidden"}
    else Admin verified
        MW->>CT: AdminUserController::index()
        CT->>DB: Query users + roles
        CT-->>FE: 200 OK
    end
```

---

## 9. Flow 2 — Court Booking with Double-Booking Prevention

```mermaid
sequenceDiagram
    autonumber
    actor P1 as Player A
    actor P2 as Player B
    participant FE as React SPA
    participant CT as BookingController
    participant DB as PostgreSQL

    P1->>FE: Select venue & date
    FE->>CT: GET /api/v1/venues/7/availability?date=2026-11-20
    CT->>DB: SELECT bookings WHERE status IN ('confirmed','completed')
    CT-->>FE: 200 slots marked available / booked

    par Player A books
        P1->>FE: Book 18:00
        FE->>CT: POST /api/v1/bookings (court_id, booking_date, time_slot)
    and Player B books
        P2->>FE: Book 18:00
        FE->>CT: POST /api/v1/bookings (court_id, booking_date, time_slot)
    end

    CT->>DB: BEGIN TRANSACTION
    CT->>DB: SELECT ... FROM bookings WHERE court_id, booking_date, time_slot AND status IN ('confirmed','completed') FOR UPDATE
    alt First transaction (Player A)
        CT->>DB: INSERT INTO bookings (status = 'confirmed', total_price)
        CT->>DB: INSERT INTO notifications (booking_confirmed, booking_received)
        CT->>DB: COMMIT
        CT-->>FE: 201 Created
    else Slot already locked / uq_bookings_court_date_slot violation (Player B)
        DB-->>CT: Existing row or SQLSTATE 23505
        CT->>DB: ROLLBACK
        CT-->>FE: 409 {detail: "This time slot is already booked."}
    end
```

---

## 10. Flow 3 — Tournament Registration and Organizer Approval

```mermaid
sequenceDiagram
    autonumber
    actor CP as Team Captain
    actor OR as Organizer
    participant FE as React SPA
    participant CT as TournamentController
    participant DB as PostgreSQL

    CP->>FE: Select tournament and team
    FE->>CT: POST /api/v1/tournaments/15/register {team_id}
    CT->>DB: Verify tournament open, captain owns team, matching sport_id, no duplicate
    alt Validation fails
        CT-->>FE: 400 or 409 {detail}
    else Valid
        CT->>DB: INSERT INTO tournament_teams (status = 'pending')
        CT-->>FE: 201 Created (registration_status: "pending")
    end

    OR->>FE: Approve or reject team registration
    FE->>CT: PATCH /api/v1/tournaments/15/registrations/88 {action, rejection_reason}
    CT->>CT: Check tournament->organizer_id == actor->id or admin
    alt Not organizer/admin
        CT-->>FE: 403 {detail}
    else Authorized
        CT->>DB: UPDATE tournament_teams SET status = approved/rejected, approved_by, approved_at
        CT->>DB: INSERT INTO notifications (tournament_registration_approved / rejected)
        CT-->>FE: 200 OK
    end
```

---

## 11. Cross-Cutting Concerns

| Concern | Approach |
|---------|----------|
| **Error handling** | Centralized in `bootstrap/app.php`: ValidationException → 422 `{detail, errors}`, AuthenticationException / JWT exceptions → 401 `{detail}`, HttpException → status `{detail}`. |
| **Transactions** | `DB::transaction(...)` wraps booking creation, tournament group/result updates, training plan generation & detail toggling, and FM squad deletions. |
| **Concurrency** | `SELECT ... FOR UPDATE` + PostgreSQL partial unique indexes (`uq_bookings_court_date_slot`, `uq_tournament_matches_court_date_slot`). |
| **Notifications** | In-app `notifications` records created synchronously on bookings, match joins, tournament decisions, role updates, and scouting evaluations. |
| **Testing & CI** | PHPUnit 12 Feature & Unit tests (`php artisan test` against SQLite `:memory:`), Laravel Pint (`./vendor/bin/pint --test`), ESLint, and TypeScript/Vite build automated in `.github/workflows/ci.yml`. |

---

## 12. Architecture Decision Records

| ID | Decision | Rationale |
|----|----------|-----------|
| ADR-01 | **Laravel modular monolith** | Single deployable PHP API (`backend/`) sharing identity, DB, and cross-module services cleanly. |
| ADR-02 | **PostgreSQL 16 primary + SQLite `:memory:` for fast tests** | Partial unique indexes and `SELECT ... FOR UPDATE` guarantee booking integrity while keeping `php artisan test` instant and dependency-free in CI. |
| ADR-03 | **Database-enforced double-booking guard** | `uq_bookings_court_date_slot` prevents duplicate active slots under any concurrent path. |
| ADR-04 | **Stateless JWT (`jwt-auth`) + M:N `user_roles`** | Supports multi-role users (`player` + `coach`) with clean middleware (`auth.jwt`, `role:...`). |
| ADR-05 | **Uniform `{ "detail": "..." }` error envelope** | Consistent error handling across the React Axios client (`ApiError`). |
| ADR-06 | **In-process AI engines with deterministic fallbacks** | KNN (`SportScoutService`), Smart Match v2, <=10% Training Plan generator, and FM Poisson Monte Carlo run deterministically without external API keys, with optional Gemini/OpenAI prose enrichment. |
