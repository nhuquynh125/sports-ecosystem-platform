# Software Requirements Specification (SRS)

**Project:** Sports Ecosystem & AI Platform
**Course:** Đồ án Cơ sở 2 — Faculty of Computer Science
**Document ID:** `01-SRS` | **Version:** 2.0 | **Status:** Aligned with implementation
**Standard followed:** structure adapted from IEEE Std 830-1998 / ISO/IEC/IEEE 29148

---

## Table of Contents

1. [Introduction](#1-introduction)
2. [Overall Description](#2-overall-description)
3. [User Roles and Permissions](#3-user-roles-and-permissions)
4. [Functional Requirements](#4-functional-requirements)
5. [Non-Functional Requirements](#5-non-functional-requirements)
6. [Use-Case Model](#6-use-case-model)
7. [Detailed Use-Case Specifications](#7-detailed-use-case-specifications)
8. [Requirements Traceability Matrix](#8-requirements-traceability-matrix)
9. [Appendix: Assumptions and Open Issues](#9-appendix-assumptions-and-open-issues)

---

## 1. Introduction

### 1.1 Purpose

This document specifies the functional and non-functional requirements of the
**Sports Ecosystem & AI Platform**. It is the contractual baseline between the
project team, the supervising lecturers and the future users, and the input for
the data model (`02-ERD.md`) and architecture (`03-ARCHITECTURE-AND-FLOWS.md`).

### 1.2 Scope

The platform is a web-based system that unifies the amateur-sports workflow in
one place — from finding a court, to forming a team, entering a tournament,
tracking performance, and being discovered by coaches. It consists of **six
modules** over a **shared core** (identity, roles, sports catalogue, player
profiles, notifications, chat):

| Module | Scope summary |
|--------|---------------|
| **CourtBook** | Venues and courts are published by owners; players search availability slots and book time slots online with guaranteed no double-booking (database unique partial index + row locking). |
| **SportHub** | Player profiles per sport, weekly availability, team creation and membership, pickup matches (optionally linked to CourtBook bookings), player ratings, real-time/room chat, and **Smart Match v2** AI player recommendations. |
| **SportIQ** | Tracks per-sport and overall `performance_metrics` (Elo, matches, wins, goals/points, weekly distance, average pace), logs `workouts`, evaluates `goals`, and generates AI progressive `training_plans` enforcing the `<= 10%` weekly volume progression rule. |
| **SportArena** | Organizers create tournaments; teams register; organizers approve/reject; groups and circle-method fixtures are generated without court/team slot clashes; match results & events update standings, top scorers, and SportIQ metrics. |
| **SportScout AI** | Evaluates `athlete_profiles` using Z-score/normal-CDF percentiles against sport `benchmarks` and standardized-Euclidean KNN (`k=5`) over `sport_reference_profiles`; supports side-by-side comparison, immutable `scouting_reports`, and coach `watchlists`. |
| **Football Manager Lite** | Virtual club management game (`clubs`, `club_players`, `lineups`): users manage squads (or import from SportArena teams), set 11-slot formations, run AI tactical analysis & EN/VI Q&A, and simulate matches via Poisson Monte Carlo (`1,000` runs). |

**Out of scope (version 1.0):** native mobile apps; video streaming or
analysis; real payment-gateway settlement; multi-language content beyond Vietnamese and English; league licensing or betting features.

### 1.3 Definitions, Acronyms and Abbreviations

| Term | Definition |
|------|------------|
| **SRS** | Software Requirements Specification |
| **RBAC** | Role-Based Access Control |
| **JWT** | JSON Web Token (RFC 7519) used for stateless authentication |
| **Court** | A single bookable playing area (pitch, badminton court, etc.) inside a venue |
| **Venue** | A facility owned by a `venue_owner` that contains one or more courts |
| **Slot** | A contiguous time interval `[start_time, end_time)` on a court |
| **Booking** | A reservation of a slot on a court by a user |
| **Double-booking** | Two active bookings that overlap in time on the same court |
| **Team** | A named group of players for a given sport |
| **Registration** | A team's application to join a tournament |
| **Elo rating** | Numeric skill indicator updated after every rated match |
| **FR / NFR / UC** | Functional Requirement / Non-Functional Requirement / Use Case |
| **MoSCoW** | Priority scheme: **M**ust, **S**hould, **C**ould, **W**on't (this release) |

### 1.4 References

1. IEEE Std 830-1998 — Recommended Practice for Software Requirements Specifications.
2. ISO/IEC/IEEE 29148:2018 — Requirements engineering.
3. RFC 7519 — JSON Web Token (JWT); OWASP ASVS 4.0 and OWASP Top 10 (2021).
4. PostgreSQL 16 documentation — *Exclusion constraints* and *Range types*.
5. Project conventions — repository `README.md`.

### 1.5 Document Overview

Section 2 gives context; Section 3 defines actors; Sections 4–5 list
requirements with unique IDs; Sections 6–7 model behaviour with use cases;
Section 8 links requirements to use cases.

---

## 2. Overall Description

### 2.1 Product Perspective

The product is a new, self-contained web application: a browser-based
single-page client communicating with a REST backend under the prefix
`/api/v1`, persisting data in PostgreSQL. Modules are developed as separate
packages of one **modular monolith** and share the core identity and data
layer, so that, for example, a *player rating* (SportIQ) can feed a *scouting
report* (SportScout AI) and a *virtual player* (Football Manager Lite).

```mermaid
flowchart LR
    subgraph CORE["Shared Core"]
        ID["Identity & RBAC"]
        PR["Player Profiles"]
        NT["Notifications"]
        CH["Chat"]
    end
    CB["CourtBook"] --> CORE
    SH["SportHub"] --> CORE
    SA["SportArena"] --> CORE
    SQ["SportIQ"] --> CORE
    SS["SportScout AI"] --> CORE
    FM["Football Manager Lite"] --> CORE
    SA -- "match results" --> SQ
    SQ -- "ratings and stats" --> SS
    SQ -- "seed attributes" --> FM
    SH -- "teams" --> SA
    CB -- "court reservation for matches" --> SA
```

### 2.2 Product Functions (high level)

- Account management, authentication and role-based authorization.
- Venue/court publishing, availability search, booking and cancellation.
- Player profiles, availability calendar, teams, matchmaking and chat.
- Tournament lifecycle management with registration approval workflow.
- Statistics capture, rating computation, leaderboards.
- AI talent scoring and recommendation.
- Football-management simulation.
- In-app notifications for every significant event.

### 2.3 User Characteristics

| User class | Technical skill | Frequency | Notes |
|------------|-----------------|-----------|-------|
| Player | Low–medium | Several times per week | Mobile browser is the primary device |
| Venue owner | Low | Daily | Needs a simple calendar-style management view |
| Organizer | Medium | Per tournament | Handles many registrations and fixtures |
| Coach | Medium | Weekly | Interprets statistics and AI output |
| Admin | High | Daily | Moderation and platform configuration |

### 2.4 Operating Environment

- Client: current versions of Chrome, Edge, Firefox, Safari; responsive from 360 px width.
- Server: Linux container; PostgreSQL 16; time stored in UTC.
- Deployment via Docker Compose (development) and a single VM or PaaS (demo).

### 2.5 Design and Implementation Constraints

| ID | Constraint |
|----|-----------|
| CON-01 | All endpoints are under the base prefix `/api/v1`. |
| CON-02 | All errors use the envelope `{ "detail": "..." }`. |
| CON-03 | Database tables are plural `snake_case`; PostgreSQL is the only primary datastore. |
| CON-04 | Documentation (SRS, ERD, architecture) must be approved before coding starts (faculty rule). |
| CON-05 | The project must be deliverable within one academic semester by the student team. |
| CON-06 | Only open-source or free-tier tools and libraries may be used. |

### 2.6 Assumptions and Dependencies

| ID | Assumption / dependency |
|----|--------------------------|
| ASM-01 | Users have a modern browser and internet access. |
| ASM-02 | Email delivery (verification, reset) is provided by an SMTP service; for the demo a console/mock mailer is acceptable. |
| ASM-03 | Payments are simulated by a sandbox provider returning success/failure callbacks. |
| ASM-04 | Maps and geolocation use free map tiles; coordinates are entered by the venue owner. |
| ASM-05 | The AI model is trained on sample/synthetic and collected platform data; its output is *advisory only*. |

---

## 3. User Roles and Permissions

### 3.1 Actors

| Actor | Code | Description |
|-------|------|-------------|
| Guest | *(none)* | Unauthenticated visitor; can browse public venues, tournaments and leaderboards. |
| Administrator | `admin` | Operates the platform: manages users and roles, approves venues, moderates content, manages the sports catalogue. |
| Player | `player` | Default role. Books courts, maintains a profile and availability, joins teams, plays matches, uses chat and Football Manager Lite. |
| Venue Owner | `venue_owner` | Owns venues and courts; sets prices and opening hours; manages incoming bookings and closures. |
| Organizer | `organizer` | Creates and runs tournaments; approves or rejects team registrations; records results. |
| Coach | `coach` | Analyses player data, uses SportScout AI, keeps watchlists and reports, may coach a team. |
| System / Scheduler | — | Background jobs (booking expiry, reminders, rating recalculation). |
| AI Engine | — | Internal component producing player scores and recommendations. |

A user may hold **several roles** simultaneously (e.g. `player` + `coach`); the
`admin` role is assigned only by another administrator.

### 3.2 Permission Matrix (summary)

Legend: ● full · ◐ own resources only · ○ read-only · — no access

| Capability | Guest | player | venue_owner | organizer | coach | admin |
|------------|:----:|:------:|:-----------:|:---------:|:-----:|:-----:|
| Browse venues / tournaments / leaderboards | ○ | ○ | ○ | ○ | ○ | ● |
| Register / log in | ● | — | — | — | — | — |
| Manage own account & profile | — | ◐ | ◐ | ◐ | ◐ | ● |
| Book / cancel courts | — | ◐ | ◐ | ◐ | ◐ | ● |
| Manage venues & courts | — | — | ◐ | — | — | ● |
| Approve venue listings | — | — | — | — | — | ● |
| Create / manage teams | — | ◐ | — | — | ◐ | ● |
| Register team to tournament | — | ◐ (captain) | — | — | ◐ (captain) | ● |
| Create tournaments, approve registrations | — | — | — | ◐ | — | ● |
| Record match results & stats | — | — | — | ◐ | ◐ (own team) | ● |
| View AI scouting & manage watchlist | — | — | — | — | ◐ | ● |
| Football Manager Lite | — | ◐ | ◐ | ◐ | ◐ | ● |
| Manage users, roles, sports catalogue | — | — | — | — | — | ● |

The authoritative endpoint-level matrix is in `03-ARCHITECTURE-AND-FLOWS.md`.

---

## 4. Functional Requirements

Priority uses MoSCoW. IDs are stable and referenced by use cases and tests.

### 4.1 Core Platform (CORE)

| ID | Requirement | Priority |
|----|-------------|:--------:|
| FR-CORE-01 | The system shall allow a guest to register with email, username, password and full name, selecting an initial role among `player`, `venue_owner`, `organizer`, `coach`. | M |
| FR-CORE-02 | The system shall reject registration when the email or username already exists (HTTP 422 validation error). | M |
| FR-CORE-03 | The system shall store passwords only as salted, adaptive hashes (bcrypt via `Hash::make`). | M |
| FR-CORE-04 | The system shall authenticate users by email and password and issue a JWT access token (`php-open-source-saver/jwt-auth`) with refresh (`/auth/refresh`) and logout invalidation (`/auth/logout`). | M |
| FR-CORE-05 | The system shall enforce RBAC on every protected endpoint (`auth.jwt` and `role:...` middleware) and return 401 for unauthenticated and 403 for unauthorized requests. | M |
| FR-CORE-06 | The system shall allow users to view and edit their account data and change their password (`GET/PATCH /users/me`, `POST /users/me/password`). | M |
| FR-CORE-07 | The system shall allow an admin to list, search, activate/deactivate users (`PATCH /admin/users/{id}/status`) and grant/revoke roles (`PUT /admin/users/{id}/roles`), preventing self-lockout, and view platform analytics (`GET /admin/analytics`). | M |
| FR-CORE-08 | The system shall allow an admin to manage the `sports` catalogue (e.g. football, basketball, badminton, volleyball, athletics, running). | M |
| FR-CORE-09 | The system shall create in-app notifications for significant events and let users list, count unread, and mark them as read. | M |

### 4.2 CourtBook (CB)

| ID | Requirement | Priority |
|----|-------------|:--------:|
| FR-CB-01 | A venue owner shall create, edit and deactivate venues (`venues`: name, address, city, district, coordinates, opening hours, contact). | M |
| FR-CB-02 | A venue owner shall create and edit courts of a venue (`courts`), each tied to a sport, with `surface_type`, `has_lighting`, `price_per_slot`, and `slot_duration_minutes`. | M |
| FR-CB-03 | Users shall search active venues by city, sport, and search query (`GET /venues`). | M |
| FR-CB-04 | Users shall view a venue's courts and availability slots for a selected date (`GET /venues/{id}/availability?date=`), marking each slot as `available` or `booked`. | M |
| FR-CB-05 | A player shall create a booking (`POST /bookings`) for a court, future date (`booking_date`), `time_slot`, and `duration_slots`, computing `total_price = price_per_slot * duration_slots`. | M |
| FR-CB-06 | **The system shall guarantee that two active bookings (`confirmed`, `completed`) never overlap on the same `(court_id, booking_date, time_slot)`**, enforced both by `SELECT ... FOR UPDATE` inside a transaction and by the database unique index `uq_bookings_court_date_slot` (HTTP 409 on conflict). | M |
| FR-CB-07 | A user (booking owner, venue owner, or admin) shall cancel an active booking (`DELETE /bookings/{id}`); the status becomes `cancelled` and the slot is immediately freed for rebooking. | M |
| FR-CB-08 | A venue owner shall view bookings for their venues (`GET /bookings/venue/{venueId}`). | M |
| FR-CB-09 | The system shall notify both the player (`booking_confirmed`) and the venue owner (`booking_received`) when a booking is created. | M |

### 4.3 SportHub (SH)

| ID | Requirement | Priority |
|----|-------------|:--------:|
| FR-SH-01 | A player shall maintain a profile (`player_profiles`: sport, skill level, position, city, bio, visibility) and weekly availability windows (`player_availability`). | M |
| FR-SH-02 | A player or coach shall create and manage teams (`teams`, `team_members`), with captain-only member addition/removal and duplicate-member guards (HTTP 409). | M |
| FR-SH-03 | Users shall create, list, join, leave, complete, and cancel pickup matches (`pickup_matches`, `match_players`), optionally linked to a CourtBook reservation (`booking_id`). | M |
| FR-SH-04 | Joining a pickup match shall enforce capacity transitions (`open` ↔ `full`), prevent duplicate joins (HTTP 409), block joining full matches (HTTP 400), notify the host (`match_joined`), and add the player to the match's `chat_rooms` membership (`chat_room_members`). | M |
| FR-SH-05 | Participants shall rate each other after completed pickup matches (`pickup_ratings`: `skill_score`, `punctuality_score`), updating `performance_metrics`. | M |
| FR-SH-06 | The system shall provide chat rooms (`direct`, `team`, `tournament`) with paginated message history (`chat_messages`). | M |
| FR-SH-07 | **Smart Match v2** (`POST /ai/smart-match`) shall rank candidate players across 7 weighted features including `co_play_history` (past co-played matches and host ratings), and `GET /ai/smart-match/evaluate` shall benchmark v1 vs v2 using `Precision@3`, `Recall@3`, and `NDCG@3`. | M |

### 4.4 SportIQ (SIQ)

| ID | Requirement | Priority |
|----|-------------|:--------:|
| FR-SIQ-01 | The system shall maintain `performance_metrics` per `(user_id, sport_id)` plus an overall row (`sport_id IS NULL`), tracking `matches_played`, `wins`, `goals_or_points`, `avg_pace_min_per_km`, `weekly_distance_km`, and `elo_rating`. | M |
| FR-SIQ-02 | Players shall log and delete `workouts` (`easy`, `long`, `interval`, `strength`, `match`), automatically recalculating per-sport and overall `weekly_distance_km` and `avg_pace_min_per_km`. | M |
| FR-SIQ-03 | Players shall create, update, and delete `goals` (`distance_km`, `target_pace`, `weekly_sessions`, `target_time_min`); logging workouts or toggling plan sessions shall recalculate `current_value` and auto-complete goals when reached. | M |
| FR-SIQ-04 | **AI Training Plan Generator** (`POST /sportiq/training-plans/generate`) shall parse natural-language or structured goals, persist `training_plans` and `training_plan_details`, strictly enforce the **`<= 10%` weekly volume progression rule**, include `>= 2` mandatory rest days per week, and never schedule `interval` and `long` sessions back-to-back. | M |
| FR-SIQ-05 | Toggling a training plan detail (`PATCH /sportiq/training-plan-details/{id}/toggle`) shall sync a corresponding `workouts` entry and update linked `goals` (restricted to the plan owner). | M |

### 4.5 SportArena (SA)

| ID | Requirement | Priority |
|----|-------------|:--------:|
| FR-SA-01 | An organizer shall create and manage tournaments (`tournaments`: sport, format `round_robin`/`single_elimination`/`double_elimination`/`group_stage`, dates, `max_teams`, `min_teams`). | M |
| FR-SA-02 | A team captain shall register an active team of matching sport to an open tournament (`tournament_teams`, status `pending`), rejecting wrong sport (400) and duplicates (409). | M |
| FR-SA-03 | The tournament organizer (or admin) shall approve or reject registrations (`PATCH /tournaments/{id}/registrations/{teamId}`) and notify team captains/members. | M |
| FR-SA-04 | The organizer shall assign approved teams into `tournament_groups` (`group_teams`). | M |
| FR-SA-05 | **Circle-method fixture generator** (`POST /tournaments/{id}/generate-schedule`) shall produce all unique pairings (handling both even and odd team counts), avoid existing court conflicts, and guarantee no team plays twice in the same slot and no court is double-booked. | M |
| FR-SA-06 | The organizer shall submit match results and `match_events` (`goal`, `assist`, `yellow_card`, `red_card`, `own_goal`), updating `standings` (sorted by points, goal difference, goals for), top scorers, and players' `performance_metrics`. | M |

### 4.6 SportScout AI (SC)

| ID | Requirement | Priority |
|----|-------------|:--------:|
| FR-SC-01 | Athletes shall store physical & performance metrics in `athlete_profiles` (`height_cm`, `weight_kg`, `sprint_100m_sec`, `run_5km_min`, `vertical_jump_cm`, `agility_sec`, `endurance_level`). | M |
| FR-SC-02 | **SportScout AI** (`POST /scout/evaluate`) shall compute Z-scores and normal-CDF percentiles against sport `benchmarks` (inverting lower-is-better metrics), produce an overall 0–100 score, classify strengths/weaknesses, run standardized-Euclidean KNN (`k=5`) over `sport_reference_profiles` for top-3 sport recommendations, store an immutable `scouting_reports` snapshot, and notify the athlete. | M |
| FR-SC-03 | Coaches and admins shall search/filter opted-in athletes (`GET /scout/athletes`), compare two athletes side by side against one common benchmark sport (`GET /scout/compare`), and manage private `watchlists` (`GET/POST/DELETE /scout/watchlist`). | M |
| FR-SC-04 | Privacy opt-out (`users.allow_scouting = false`) shall block coaches from viewing profiles or generating scouting reports (HTTP 403). | M |

### 4.7 Football Manager Lite (FM)

| ID | Requirement | Priority |
|----|-------------|:--------:|
| FR-FM-01 | Authenticated users shall create and view virtual clubs (`clubs`: `name`, `short_name`, `formation`, `tactical_style`). | M |
| FR-FM-02 | Club owners shall add, edit, and delete squad players (`club_players`: unique `jersey_number` per club, `position`, `pace`, `shooting`, `passing`, `defending`, `physical`, derived `overall_rating`) and import real players from SportArena `teams`. | M |
| FR-FM-03 | Club owners shall save 11-slot tactical `lineups` (`4-3-3`, `4-4-2`, `3-5-2`, `4-2-3-1`), marking the active lineup and updating the club formation. | M |
| FR-FM-04 | **FM AI Assistant Coach** (`POST /fm/clubs/{club}/analyze`, `POST /fm/clubs/{club}/ask`) shall compute ATK/MID/DEF/GK line averages, detect weak/out-of-position starters (`< 65` OVR), report bench gaps, recommend counter-formations, and answer EN/VI tactical questions. | M |
| FR-FM-05 | **Poisson Monte Carlo Simulator** (`POST /fm/simulate`) shall compute expected goals (`lambda`), simulate 1,000 iterations for win/draw/loss probabilities and most likely scoreline, and generate simulated match stats & events (rejecting same-club simulation with 422). | M |

---

## 5. Non-Functional Requirements

### 5.1 Performance

| ID | Requirement | Measure |
|----|-------------|---------|
| NFR-PERF-01 | Read endpoints (search, availability) shall respond within **500 ms** at the 95th percentile with 100 concurrent users on the reference environment. | Load test |
| NFR-PERF-02 | Booking creation shall complete within **1 s** at the 95th percentile. | Load test |
| NFR-PERF-03 | Chat messages shall be delivered to online recipients within **2 s**. | Manual/automated |
| NFR-PERF-04 | An AI score for one player shall be produced within **3 s**. | Benchmark |
| NFR-PERF-05 | Lists shall be paginated (default 20, max 100) to bound payload size. | Code review |

### 5.2 Security

| ID | Requirement |
|----|-------------|
| NFR-SEC-01 | All traffic shall use HTTPS in non-local environments. |
| NFR-SEC-02 | Passwords: minimum 8 characters; stored with bcrypt (`Hash::make`); never logged. |
| NFR-SEC-03 | JWT access tokens (`php-open-source-saver/jwt-auth`) default to 60 minutes TTL (`JWT_TTL`); tokens can be refreshed via `/api/v1/auth/refresh` and blacklisted on `/api/v1/auth/logout`. |
| NFR-SEC-04 | Authorization shall be enforced server-side on every request (`auth.jwt`, `role:...` middleware, and object-level ownership checks in controllers/services). |
| NFR-SEC-05 | All SQL access shall use Eloquent ORM / parameterized queries to prevent injection; all input validated via Laravel FormRequest / Validator rules. |
| NFR-SEC-06 | CORS shall allow only configured origins. |
| NFR-SEC-07 | Error responses shall not leak stack traces in production (`{ "detail": "..." }` envelope, plus `"errors"` map on 422). |
| NFR-SEC-08 | Personal data (email, phone) shall be restricted to owner/admins; scouting requires `users.allow_scouting = true`. |
| NFR-SEC-09 | Security-relevant events (`last_login_at`, role updates with notifications) are tracked with timestamps and actor context. |

### 5.3 Reliability and Data Integrity

| ID | Requirement |
|----|-------------|
| NFR-REL-01 | Target availability of **99 %** during the demonstration period. |
| NFR-REL-02 | Booking integrity (no overlap) shall be enforced by a **database constraint**, not application code alone. |
| NFR-REL-03 | Multi-step operations (booking + payment record, approval + notification) shall run in transactions. |
| NFR-REL-04 | Database shall be backed up daily; PostgreSQL data lives on a persistent volume. |
| NFR-REL-05 | Expired `pending` bookings shall be released automatically within 1 minute of expiry. |

### 5.4 Usability and Accessibility

| ID | Requirement |
|----|-------------|
| NFR-USA-01 | The UI shall be responsive (≥ 360 px) and usable on mobile browsers. |
| NFR-USA-02 | A new player shall complete a first booking in ≤ 5 steps / ≤ 3 minutes without training. |
| NFR-USA-03 | The UI shall support Vietnamese and English text; dates/currency in local format (VND). |
| NFR-USA-04 | Forms shall show inline, field-level validation messages mapped from API errors. |
| NFR-USA-05 | Target WCAG 2.1 level AA for colour contrast and keyboard navigation on core flows. |

### 5.5 Maintainability, Portability and Quality

| ID | Requirement |
|----|-------------|
| NFR-MNT-01 | Code is organised in Laravel modular layers (Routes → FormRequests/Middleware → Controllers → Services → Eloquent Models/Resources). |
| NFR-MNT-02 | Schema changes are made exclusively through versioned Laravel migrations (`backend/database/migrations/`). |
| NFR-MNT-03 | Automated tests: comprehensive PHPUnit feature & unit test suite (`php artisan test`) covering all 6 modules and AI engines. |
| NFR-MNT-04 | Conventions in `README.md` and code formatting (`./vendor/bin/pint --test`, `npm run lint`) are enforced in GitHub Actions CI. |
| NFR-POR-01 | PostgreSQL runs with `docker compose up -d db`; Laravel API and Vite SPA configure cleanly via `.env.example`. |
| NFR-POR-02 | Configuration only via environment variables; no secrets in the repository. |
| NFR-DOC-01 | System docs (`01-SRS.md`, `02-ERD.md`, `03-ARCHITECTURE-AND-FLOWS.md`) stay aligned with migrations and routes. |

### 5.6 Scalability and Compliance

| ID | Requirement |
|----|-------------|
| NFR-SCA-01 | The design shall allow horizontal scaling of stateless API instances (JWT, no server sessions). |
| NFR-SCA-02 | Frequently filtered columns shall be indexed (see ERD); search queries shall avoid full table scans. |
| NFR-CMP-01 | Users can request deletion of their account; personal data is anonymised while preserving aggregate statistics. |

---

## 6. Use-Case Model

Mermaid has no native UML use-case notation; actors and use cases are drawn
with `flowchart`. Actors are rounded nodes, use cases are ellipses.

### 6.1 Core / Identity

```mermaid
flowchart LR
    G([Guest])
    U([Any authenticated user])
    A([Admin])
    G --> UC1((Register))
    G --> UC2((Log in))
    U --> UC3((Manage profile))
    U --> UC4((View notifications))
    A --> UC5((Manage users and roles))
    A --> UC6((Manage sports catalogue))
    UC2 -. includes .-> UC7((Issue JWT tokens))
    UC5 -. includes .-> UC8((Check admin role))
```

### 6.2 CourtBook

```mermaid
flowchart LR
    P([Player])
    O([Venue Owner])
    AD([Admin])
    P --> C1((Search venues))
    P --> C2((View court availability))
    P --> C3((Book court))
    P --> C4((Cancel booking))
    P --> C5((Review venue))
    O --> C6((Manage venues and courts))
    O --> C7((Manage bookings and closures))
    AD --> C8((Approve venue))
    C3 -. includes .-> C2
    C3 -. includes .-> C9((Pay booking))
    C3 -. extends .-> C10((Prevent double-booking))
```

### 6.3 SportHub and SportIQ

```mermaid
flowchart LR
    P([Player])
    CO([Coach])
    OR([Organizer])
    P --> H1((Manage player profile and availability))
    P --> H2((Find players and teams))
    P --> H3((Create and manage team))
    P --> H4((Join team by invitation))
    P --> H5((Chat))
    OR --> Q1((Record match statistics))
    CO --> Q1
    P --> Q2((View personal stats dashboard))
    P --> Q3((View leaderboard))
    Q1 -. includes .-> Q4((Update Elo rating))
```

### 6.4 SportArena, SportScout AI and Football Manager Lite

```mermaid
flowchart LR
    OR([Organizer])
    CP([Team captain - Player or Coach])
    CO([Coach])
    P([Player / Manager])
    OR --> A1((Create tournament))
    CP --> A2((Register team))
    OR --> A3((Approve or reject registration))
    OR --> A4((Generate groups and fixtures))
    OR --> A5((Enter results and standings))
    CO --> S1((Generate AI scouting report))
    CO --> S2((Search and rank talent))
    CO --> S3((Manage watchlist))
    P --> F1((Create club))
    P --> F2((Set squad and lineup))
    P --> F3((Simulate match))
    P --> F4((View season table))
    A2 -. includes .-> A6((Validate registration))
    S1 -. includes .-> S4((Compute AI score))
```

---

## 7. Detailed Use-Case Specifications

**Template.** Every specification states: *ID, Name, Actors, Priority,
Related FRs, Preconditions, Trigger, Main flow, Alternative / exception flows,
Postconditions, Business rules.* Step numbers in alternative flows reference
the main flow.

### 7.1 Core Platform

#### UC-AUTH-01 — Register Account

| Field | Description |
|-------|-------------|
| **Actors** | Guest |
| **Priority / FRs** | Must · FR-CORE-01, 02, 03 |
| **Preconditions** | The guest is not logged in. |
| **Trigger** | The guest opens the registration form. |
| **Main flow** | 1. Guest enters email, username, full name, password and chooses a role (`player` default; `coach`, `organizer`, `venue_owner` allowed).<br>2. System validates field formats, password rules, and uniqueness of `email`/`username`.<br>3. System hashes the password and creates the `users` record and the matching `user_roles` entry.<br>4. System returns `201 Created` with the `UserResource` JSON. |
| **Alternative flows** | **2a.** Validation fails (including duplicate email/username or invalid role) → `422` `{ "detail": "...", "errors": {...} }`.<br>**2b.** Role `admin` requested → rejected (`422` / `403`, never self-assignable). |
| **Postconditions** | A new active account with the chosen role exists. |
| **Business rules** | `admin` is never self-assignable at registration. |

#### UC-AUTH-02 — Log In

| Field | Description |
|-------|-------------|
| **Actors** | Guest |
| **Priority / FRs** | Must · FR-CORE-04, 05 |
| **Preconditions** | An active account exists. |
| **Trigger** | Guest submits email and password. |
| **Main flow** | 1. System looks up the user by email.<br>2. System verifies `password_hash` via `Hash::check`.<br>3. System checks `is_active`.<br>4. System issues a JWT `access_token` (`JWTAuth::fromUser`), updates `last_login_at`, and returns `access_token`, `token_type: "bearer"`, `expires_in`, and `user`.<br>5. Client attaches `Authorization: Bearer <access_token>` to subsequent requests; `/auth/refresh` issues a fresh token and `/auth/logout` invalidates the current token. |
| **Alternative flows** | **2a.** Wrong credentials → `401` `{ "detail": "Invalid credentials." }`.<br>**3a.** Account locked (`is_active = false`) → `403` `{ "detail": "Account is locked." }`. |
| **Postconditions** | Client holds a valid JWT session. |
| **Business rules** | Inactive users are blocked from logging in and accessing protected endpoints. |

#### UC-AUTH-03 — Manage Own Account

| Field | Description |
|-------|-------------|
| **Actors** | Any authenticated user |
| **Priority / FRs** | Must · FR-CORE-06 |
| **Preconditions** | User is logged in. |
| **Main flow** | 1. User opens "My account".<br>2. System shows current data.<br>3. User edits name, phone, avatar or password (current password required for change).<br>4. System validates and saves; returns updated data. |
| **Alternative flows** | **3a.** Current password wrong → `400`.<br>**3b.** Invalid input → `422`. |
| **Postconditions** | Account data updated; `updated_at` refreshed. |

#### UC-AUTH-04 — Manage Users and Roles

| Field | Description |
|-------|-------------|
| **Actors** | Admin |
| **Priority / FRs** | Must · FR-CORE-07, 08 |
| **Preconditions** | Actor has role `admin`. |
| **Main flow** | 1. Admin searches/filters the user list.<br>2. Admin opens a user.<br>3. Admin grants or revokes a role and/or activates/deactivates the account.<br>4. System persists the change, records an audit log entry and notifies the user. |
| **Alternative flows** | **3a.** Admin tries to remove own last `admin` role → `400` (platform must keep one admin).<br>**0.** Non-admin calls endpoint → `403`. |
| **Postconditions** | Role set / status updated; deactivated users' refresh tokens revoked. |

#### UC-NOTI-01 — View and Read Notifications

| Field | Description |
|-------|-------------|
| **Actors** | Any authenticated user; System |
| **Priority / FRs** | Must · FR-CORE-09, 12 |
| **Trigger** | A module raises an event (booking confirmed, registration approved, invitation) or the user opens the notification centre. |
| **Main flow** | 1. System creates a `notifications` row for the target user (type, title, body, data).<br>2. If the user is online, system pushes it in real time.<br>3. User opens the list (paginated, unread first).<br>4. User opens/marks an item; system sets `is_read` and `read_at`. |
| **Alternative flows** | **3a.** User marks all as read → bulk update. |
| **Postconditions** | Read state is persisted. |

### 7.2 CourtBook

#### UC-CB-01 — Search Venues

| Field | Description |
|-------|-------------|
| **Actors** | Guest, Player |
| **Priority / FRs** | Must · FR-CB-04 |
| **Preconditions** | At least one venue is `approved`. |
| **Main flow** | 1. User enters filters (city/district, sport, price range, minimum rating, optional location).<br>2. System queries approved, active venues having a court matching the sport.<br>3. System returns a paginated list sorted by relevance, rating or distance. |
| **Alternative flows** | **2a.** No match → empty list with message "No venues found". |
| **Postconditions** | None (read-only). |

#### UC-CB-02 — View Court Availability

| Field | Description |
|-------|-------------|
| **Actors** | Authenticated User |
| **Priority / FRs** | Must · FR-CB-04 |
| **Preconditions** | Venue and court are active (`is_active = true`). |
| **Main flow** | 1. User selects a venue and date (`GET /api/v1/venues/{id}/availability?date=YYYY-MM-DD`).<br>2. System generates time slots between `open_time` and `close_time` according to each court's `slot_duration_minutes`.<br>3. System checks active `bookings` (`confirmed`, `completed`) for that date and marks each slot `available` or `booked`. |
| **Postconditions** | None (read-only). |

#### UC-CB-03 — Book Court

| Field | Description |
|-------|-------------|
| **Actors** | Any authenticated user |
| **Priority / FRs** | Must · FR-CB-05, 06, 09 |
| **Preconditions** | User is logged in; court is active. |
| **Trigger** | User selects a free slot and submits `POST /api/v1/bookings`. |
| **Main flow** | 1. Client sends `court_id`, `booking_date`, `time_slot`, `duration_slots`, and optional `note`.<br>2. System validates future date and slot format.<br>3. Inside a DB transaction, system runs `SELECT ... FOR UPDATE` on `(court_id, booking_date, time_slot)` for `confirmed`/`completed` bookings.<br>4. System computes `total_price = price_per_slot * duration_slots` and inserts `bookings` with status `confirmed`.<br>5. Database unique index `uq_bookings_court_date_slot` guards against concurrent race inserts.<br>6. System creates notifications (`booking_confirmed` for player, `booking_received` for venue owner) and returns `201 Created`. |
| **Alternative flows** | **2a.** Validation fails → `422`.<br>**3a / 5a.** Slot already booked or unique violation → transaction rolled back, `409` `{ "detail": "This time slot is already booked." }`. |
| **Postconditions** | A `confirmed` booking exists and the slot is blocked for other users. |

#### UC-CB-04 — Cancel Booking

| Field | Description |
|-------|-------------|
| **Actors** | Player (booking owner), Venue Owner, Admin |
| **Priority / FRs** | Must · FR-CB-07 |
| **Preconditions** | Booking status is not `cancelled` or `completed`. |
| **Main flow** | 1. User sends `DELETE /api/v1/bookings/{id}`.<br>2. System checks ownership (booking user, venue owner, or admin).<br>3. System sets status to `cancelled`.<br>4. Because `uq_bookings_court_date_slot` only indexes `confirmed`/`completed` rows, the slot is immediately free for rebooking. |
| **Alternative flows** | **2a.** Not authorized → `403`.<br>**2b.** Already `cancelled` or `completed` → `400`. |
| **Postconditions** | Booking `cancelled`; slot released. |

#### UC-CB-05 — Manage Venues and Courts

| Field | Description |
|-------|-------------|
| **Actors** | Venue Owner; Admin (approval) |
| **Priority / FRs** | Must · FR-CB-01 – 03 |
| **Preconditions** | Actor has role `venue_owner`. |
| **Main flow** | 1. Owner creates a venue (name, address, coordinates, hours, contact).<br>2. System stores it with status `pending`.<br>3. Owner adds courts (sport, name, surface, hourly price).<br>4. Admin reviews and approves the venue (`approved`) or rejects it with a reason.<br>5. Venue becomes searchable; owner can edit data or deactivate courts. |
| **Alternative flows** | **4a.** Rejected → owner notified, may edit and resubmit.<br>**5a.** Deactivating a court with future confirmed bookings → system warns and requires explicit cancellation of those bookings first. |
| **Postconditions** | Venue/courts reflect the latest data. |
| **Business rules** | Only the owner (or admin) can modify a venue; `close_time > open_time`. |

#### UC-CB-06 — Manage Bookings and Closures

| Field | Description |
|-------|-------------|
| **Actors** | Venue Owner |
| **Priority / FRs** | Must · FR-CB-11 |
| **Preconditions** | Owner has at least one approved venue. |
| **Main flow** | 1. Owner opens the calendar of a court or venue.<br>2. System shows all bookings and closures per day/week.<br>3. Owner creates a closure (court, time range, reason).<br>4. System checks for conflicting confirmed bookings and saves the closure if none. |
| **Alternative flows** | **4a.** Conflicts found → system lists them; owner may cancel them (UC-CB-04) and retry. |
| **Postconditions** | Closure blocks the time range in availability. |

#### UC-CB-07 — Review Venue

| Field | Description |
|-------|-------------|
| **Actors** | Player |
| **Priority / FRs** | Should · FR-CB-13 |
| **Preconditions** | The player has a `completed` booking at the venue without a review. |
| **Main flow** | 1. Player opens a completed booking and selects "Review".<br>2. Player gives a rating 1–5 and optional comment.<br>3. System stores the review and recalculates the venue's average rating. |
| **Alternative flows** | **3a.** A review for this booking already exists → `409`. |
| **Postconditions** | Review is visible; `venues.avg_rating` updated. |

### 7.3 SportHub

#### UC-SH-01 — Manage Player Profile and Availability

| Field | Description |
|-------|-------------|
| **Actors** | Player |
| **Priority / FRs** | Must · FR-SH-01, 02 |
| **Preconditions** | User is logged in. |
| **Main flow** | 1. Player selects a sport and creates a profile (position, level, height, weight, bio, city).<br>2. System saves it (one profile per user and sport).<br>3. Player adds weekly availability windows (day of week, start, end).<br>4. System validates that windows do not overlap and saves them. |
| **Alternative flows** | **2a.** Profile for that sport exists → `409`; user edits instead.<br>**4a.** End ≤ start or overlapping window → `422`. |
| **Postconditions** | Profile and availability are searchable (unless hidden by privacy settings). |

#### UC-SH-02 — Find Players and Teams

| Field | Description |
|-------|-------------|
| **Actors** | Player, Coach, Team Captain |
| **Priority / FRs** | Must · FR-SH-03, 09 |
| **Main flow** | 1. User enters filters (sport, city, position, level, day/time).<br>2. System queries player profiles / teams that match and are visible.<br>3. System returns ranked results, with overlap of availability highlighted.<br>4. User opens a profile and may invite the player or request to join the team. |
| **Alternative flows** | **2a.** No result → suggestions to relax filters. |
| **Postconditions** | None for search; invitation creates a `team_members` row with status `invited` (UC-SH-04). |

#### UC-SH-03 — Create and Manage Team

| Field | Description |
|-------|-------------|
| **Actors** | Player, Coach |
| **Priority / FRs** | Must · FR-SH-04, 06, 07 |
| **Preconditions** | User has a player profile for the team's sport (coaches exempt). |
| **Main flow** | 1. User enters team name, sport, city, description, logo.<br>2. System creates the team; the creator becomes captain (or coach).<br>3. System creates a `team` chat room and adds the creator.<br>4. Captain later edits info, assigns jersey numbers, removes members, or transfers captaincy. |
| **Alternative flows** | **2a.** Duplicate team name within the same sport → `409`. |
| **Postconditions** | Team and chat room exist. |
| **Business rules** | A team has exactly one captain; a player may belong to many teams but only one per sport per tournament. |

#### UC-SH-04 — Invite and Join Team

| Field | Description |
|-------|-------------|
| **Actors** | Team Captain, Player |
| **Priority / FRs** | Must · FR-SH-05 |
| **Main flow** | 1. Captain invites a player; system creates membership `invited` and notifies the player.<br>2. Player opens the invitation and accepts.<br>3. System sets membership `active`, adds player to the team chat room and notifies the captain. |
| **Alternative flows** | **2a.** Player declines → status `declined`.<br>**R.** A player may leave an active membership → status `left`; removed from chat room.<br>**1a.** Player already active in the team → `409`. |
| **Postconditions** | Membership reflects the decision. |

#### UC-SH-05 — Chat

| Field | Description |
|-------|-------------|
| **Actors** | Player, Coach, Organizer, Venue Owner |
| **Priority / FRs** | Must · FR-SH-07, 08, 10 |
| **Preconditions** | User is a member of the chat room. |
| **Main flow** | 1. User opens a room; system loads the latest messages (paginated).<br>2. Client opens a WebSocket authenticated by the access token.<br>3. User sends a message; system validates membership, persists it, and broadcasts it to online members.<br>4. Offline members receive a notification. |
| **Alternative flows** | **3a.** User not a member → connection refused / `403`.<br>**3b.** Empty or > 2 000 characters → rejected.<br>**R.** A user reports a message → admin review queue. |
| **Postconditions** | Message stored in `chat_messages`. |

### 7.4 SportIQ

#### UC-SIQ-01 — Log & Delete Workouts

| Field | Description |
|-------|-------------|
| **Actors** | Any authenticated user |
| **Priority / FRs** | Must · FR-SIQ-01, 02, 03 |
| **Main flow** | 1. User submits `POST /api/v1/sportiq/workouts` (`sport_id`, `workout_date`, `workout_type`, `duration_minutes`, optional `distance_km`, `calories`, `avg_heart_rate`).<br>2. System creates the `workouts` row.<br>3. `MetricsService` recalculates per-sport and overall (`sport_id IS NULL`) `weekly_distance_km` and `avg_pace_min_per_km` in `performance_metrics`.<br>4. `GoalService` recalculates active `goals` (`current_value`) and auto-completes any goal reaching its target.<br>5. Deleting a workout (`DELETE /api/v1/sportiq/workouts/{id}`) re-runs steps 3–4 cleanly. |
| **Postconditions** | Workouts, `performance_metrics`, and `goals` stay consistent. |

#### UC-SIQ-02 — Generate & Track AI Training Plan

| Field | Description |
|-------|-------------|
| **Actors** | Any authenticated user |
| **Priority / FRs** | Must · FR-SIQ-04, 05 |
| **Main flow** | 1. User submits `POST /api/v1/sportiq/training-plans/generate` with `sport_id`, `goal_description` (e.g. `"5km 35 phút → 28 phút"`), and `total_weeks`.<br>2. `TrainingPlanService` parses distance/pace targets and builds a multi-week schedule strictly enforcing `<= 10%` week-over-week mileage growth, `>= 2` rest days per week, and no back-to-back `interval` + `long` sessions.<br>3. System persists `training_plans`, `training_plan_details`, and a linked `goals` record, plus an AI coaching explanation.<br>4. User toggles sessions (`PATCH /api/v1/sportiq/training-plan-details/{id}/toggle`), automatically creating/removing a linked `workouts` row and updating `performance_metrics` and `goals`. |
| **Alternative flows** | **4a.** Non-owner attempts to toggle → `404`. |
| **Postconditions** | Training plan progress, workouts, and goals stay synchronized. |

### 7.5 SportArena

#### UC-SA-01 — Create Tournament

| Field | Description |
|-------|-------------|
| **Actors** | Organizer, Admin |
| **Priority / FRs** | Must · FR-SA-01 |
| **Preconditions** | Actor has role `organizer` or `admin`. |
| **Main flow** | 1. Organizer submits `POST /api/v1/tournaments` (name, `sport_id`, `format`, `max_teams`, dates, location, prize).<br>2. System validates input, generates a unique `slug`, and creates the `tournaments` row (status `open`). |

#### UC-SA-02 — Register Team to Tournament

| Field | Description |
|-------|-------------|
| **Actors** | Team Captain |
| **Priority / FRs** | Must · FR-SA-02 |
| **Preconditions** | Tournament accepts registrations; actor is captain of an active team. |
| **Main flow** | 1. Captain submits `POST /api/v1/tournaments/{id}/register` with `team_id`.<br>2. System verifies captain ownership, matching `sport_id`, no duplicate registration (`409`), and capacity.<br>3. System creates `tournament_teams` with status `pending`. |
| **Alternative flows** | **2a.** Sport mismatch → `400`.<br>**2b.** Duplicate registration → `409`. |

#### UC-SA-03 — Approve or Reject Registration

| Field | Description |
|-------|-------------|
| **Actors** | Organizer (owner of the tournament), Admin |
| **Priority / FRs** | Must · FR-SA-03 |
| **Main flow** | 1. Organizer submits `PATCH /api/v1/tournaments/{id}/registrations/{teamId}` with `action` (`approve` or `reject`) and optional `rejection_reason`.<br>2. System verifies organizer ownership (`403` otherwise), updates `tournament_teams` (`status`, `approved_by`, `approved_at`), and sends `tournament_registration_approved` / `tournament_registration_rejected` notifications to the captain and team members. |

#### UC-SA-04 — Assign Groups & Circle-Method Schedule

| Field | Description |
|-------|-------------|
| **Actors** | Organizer, Admin |
| **Priority / FRs** | Must · FR-SA-04, 05 |
| **Main flow** | 1. Organizer assigns approved teams to `tournament_groups` (`POST /api/v1/tournaments/{id}/groups`).<br>2. Organizer invokes `POST /api/v1/tournaments/{id}/generate-schedule` with `court_ids`, `start_date`, `end_date`, and `daily_time_slots`.<br>3. System runs the circle-method round-robin generator (handling even & odd team counts), checks existing `tournament_matches` to skip occupied court slots, ensures no team plays twice in the same slot, and persists `tournament_matches`. |

#### UC-SA-05 — Record Results, Standings & Top Scorers

| Field | Description |
|-------|-------------|
| **Actors** | Organizer, Admin |
| **Priority / FRs** | Must · FR-SA-06 |
| **Main flow** | 1. Organizer submits `PATCH /api/v1/tournaments/{id}/matches/{matchId}/result` with `home_score`, `away_score`, and `events` (`goal`, `assist`, `yellow_card`, `red_card`, `own_goal`).<br>2. System persists the match result & `match_events` and calls `PerformanceIntegrationService` to update `performance_metrics` for participating players.<br>3. `GET /api/v1/tournaments/{id}/standings` computes standings sorted by points, goal difference, and goals for; `GET /api/v1/tournaments/{id}/top-scorers` aggregates goal events. |

### 7.6 SportScout AI

#### UC-SC-01 — Evaluate Athlete (Percentiles & KNN)

| Field | Description |
|-------|-------------|
| **Actors** | Player (self), Coach, Admin |
| **Priority / FRs** | Must · FR-SC-01, 02, 04 |
| **Preconditions** | Target user has `allow_scouting = true` (when evaluated by a coach); at least 3 performance metrics provided. |
| **Main flow** | 1. Actor calls `POST /api/v1/scout/evaluate` with physical/performance metrics or `athlete_profile_id` and optional `sport_id`.<br>2. `SportScoutService` computes Z-scores and normal-CDF percentiles against `benchmarks`, derives `overall_score` (0–100), classifies strengths (`>= 75th`) and weaknesses (`<= 40th`), and runs standardized-Euclidean KNN (`k=5`) over `sport_reference_profiles` for top-3 `recommended_sports`.<br>3. System persists an immutable `scouting_reports` row and sends a `scouting_report_generated` notification. |
| **Alternative flows** | **1a.** Fewer than 3 performance metrics → `400`.<br>**1b.** Coach evaluates opted-out player → `403`. |

#### UC-SC-02 — Search, Compare & Manage Watchlist

| Field | Description |
|-------|-------------|
| **Actors** | Coach, Admin |
| **Priority / FRs** | Must · FR-SC-03, 04 |
| **Main flow** | 1. Coach queries `GET /api/v1/scout/athletes` with filters (`q`, `min_score`, `sport_id`, `min_age`, `max_age`, `gender`).<br>2. Coach compares two athletes via `GET /api/v1/scout/compare` against a common benchmark sport.<br>3. Coach adds/lists/removes athletes in `watchlists` (`POST/GET/DELETE /api/v1/scout/watchlist`), rejecting duplicates with `409`. |

### 7.7 Football Manager Lite

#### UC-FM-01 — Create Club, Manage Squad & Import Team

| Field | Description |
|-------|-------------|
| **Actors** | Any authenticated user |
| **Priority / FRs** | Must · FR-FM-01, 02 |
| **Main flow** | 1. User creates a club (`POST /api/v1/fm/clubs` with `name`, `short_name`, `formation`, `tactical_style`).<br>2. Club owner adds/updates/deletes `club_players` (`POST /api/v1/fm/clubs/{club}/players`, enforcing unique `jersey_number` per club) or imports real players from a SportArena team (`POST /api/v1/fm/clubs/{club}/import-team/{teamId}`). |

#### UC-FM-02 — Save Tactical Lineup

| Field | Description |
|-------|-------------|
| **Actors** | Club Owner |
| **Priority / FRs** | Must · FR-FM-03 |
| **Main flow** | 1. Owner assigns 11 club players to formation slots (`0..10`) and submits `POST /api/v1/fm/clubs/{club}/lineups`.<br>2. System validates 11 unique squad players, saves `lineups` (`slots` JSON), and if `is_active = true`, deactivates prior active lineups and updates `clubs.formation`. |

#### UC-FM-03 — AI Tactical Analysis & Poisson Match Simulation

| Field | Description |
|-------|-------------|
| **Actors** | Any authenticated user |
| **Priority / FRs** | Must · FR-FM-04, 05 |
| **Main flow** | 1. User triggers `POST /api/v1/fm/clubs/{club}/analyze` (optional `opponent_formation`) to inspect ATK/MID/DEF/GK line averages, weak/out-of-position starters (`< 65`), bench gaps, and counter-formation recommendations, or `POST /api/v1/fm/clubs/{club}/ask` for EN/VI tactical Q&A.<br>2. User triggers `POST /api/v1/fm/simulate` (`home_club_id`, `away_club_id`, `iterations`).<br>3. `FootballManagerAIService` computes Poisson expected goals (`lambda`), executes 1,000 Monte Carlo runs for win/draw/loss probabilities and most likely scoreline, and samples a featured match result with stats and events. |
| **Alternative flows** | **2a.** `home_club_id === away_club_id` → `422`. |

---

## 8. Requirements Traceability Matrix

| Module | Functional requirements | Use cases |
|--------|-------------------------|-----------|
| Core | FR-CORE-01 … 12 | UC-AUTH-01 … 04, UC-NOTI-01 |
| CourtBook | FR-CB-01 … 15 | UC-CB-01 … 07 |
| SportHub | FR-SH-01 … 10 | UC-SH-01 … 05 |
| SportIQ | FR-SIQ-01 … 08 | UC-SIQ-01 … 03 |
| SportArena | FR-SA-01 … 13 | UC-SA-01 … 05 |
| SportScout AI | FR-SC-01 … 08 | UC-SC-01 … 03 |
| Football Manager Lite | FR-FM-01 … 09 | UC-FM-01 … 04 |

| NFR group | Verified by |
|-----------|-------------|
| Performance (NFR-PERF) | Load tests (Locust/k6), query plans |
| Security (NFR-SEC) | Code review, automated auth tests, OWASP checklist |
| Reliability (NFR-REL) | Concurrency integration tests (booking, approval), backup drill |
| Usability (NFR-USA) | Usability session with 5 test users, Lighthouse |
| Maintainability (NFR-MNT) | CI lint/test/coverage gates |

---

## 9. Appendix: Assumptions and Open Issues

| ID | Item | Status |
|----|------|--------|
| OI-01 | The exact scope of **SportIQ** (statistics + rating) and **SportScout AI** (talent scoring) is defined here by the team and must be confirmed with the supervising lecturer. | Open |
| OI-02 | Role assignment at registration is self-service for non-admin roles; a stricter approval flow for `venue_owner`/`organizer` may be required. | Open |
| OI-03 | Payment is simulated; a real gateway (VNPay/MoMo sandbox) can replace it without changing the booking flow. | Accepted |
| OI-04 | Football Manager Lite is football only; other sports are out of scope. | Accepted |
| OI-05 | The AI model type (e.g. gradient boosting vs. weighted rule-based baseline) will be fixed during the SportScout AI design step. | Open |
