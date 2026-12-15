# Entity-Relationship Design (ERD)

**Project:** Sports Ecosystem & AI Platform
**Document ID:** `02-ERD` | **Version:** 2.0 | **Status:** Aligned with Laravel migrations
**DBMS:** PostgreSQL 16 (production/dev) & SQLite `:memory:` (automated tests) | **Depends on:** `01-SRS.md`

---

## Table of Contents

1. [Design Principles and Conventions](#1-design-principles-and-conventions)
2. [Conceptual Overview (all entities)](#2-conceptual-overview-all-entities)
3. [Core Schema](#3-core-schema)
4. [CourtBook Schema](#4-courtbook-schema)
5. [SportHub Schema (Teams, Pickup Matches, Chat)](#5-sporthub-schema-teams-pickup-matches-chat)
6. [SportArena Schema](#6-sportarena-schema)
7. [SportIQ Schema](#7-sportiq-schema)
8. [SportScout AI Schema](#8-sportscout-ai-schema)
9. [Football Manager Lite Schema](#9-football-manager-lite-schema)
10. [Integrity Constraints and Business Rules](#10-integrity-constraints-and-business-rules)
11. [Index Strategy](#11-index-strategy)
12. [Enumerations & State Machines](#12-enumerations--state-machines)
13. [Table Catalogue and Requirement Traceability](#13-table-catalogue-and-requirement-traceability)

---

## 1. Design Principles and Conventions

| Topic | Decision |
|-------|----------|
| **Table names** | Plural `snake_case` (`users`, `player_profiles`, `training_plans`, `clubs`, `club_players`, `lineups`). |
| **Primary keys** | `id` (`bigIncrements` / `smallIncrements`). Junction tables (`user_roles`, `chat_room_members`) use composite PKs. |
| **Foreign keys** | `<singular_table>_id`; declared with explicit `ON DELETE` rules (`CASCADE`, `RESTRICT`, or `SET NULL`). |
| **Timestamps** | Laravel `created_at` / `updated_at` stored in UTC. |
| **Soft delete** | `users.is_active`, `venues.is_active`, `courts.is_active`, `chat_messages.deleted_at`. |
| **Enumerations** | `varchar` + PostgreSQL `CHECK` constraints (and Laravel validation rules). |
| **Flexible data** | `json` columns for `notifications.data`, `scouting_reports.*`, and `lineups.slots`. |
| **Extensions** | PostgreSQL `citext` and `btree_gist` enabled via `docker/postgres/init/` and core migration. |

**Mermaid notation:** `||` exactly one · `o|` zero or one · `}o` zero or many · `}|` one or many. Key markers: `PK` primary key, `FK` foreign key, `UK` unique.

---

## 2. Conceptual Overview (all entities)

```mermaid
erDiagram
    users ||--o{ user_roles : has
    roles ||--o{ user_roles : granted_as
    users ||--o| player_profiles : has
    sports ||--o{ player_profiles : of
    player_profiles ||--o{ player_availability : declares
    users ||--o{ notifications : receives
    users ||--o{ chat_room_members : joins
    chat_rooms ||--o{ chat_room_members : contains
    chat_rooms ||--o{ chat_messages : holds
    users ||--o{ chat_messages : sends

    users ||--o{ venues : owns
    venues ||--o{ courts : contains
    sports ||--o{ courts : played_on
    courts ||--o{ bookings : reserved_by
    users ||--o{ bookings : makes

    sports ||--o{ teams : of
    users ||--o{ teams : captains
    teams ||--o{ team_members : has
    users ||--o{ team_members : is
    teams |o--o| chat_rooms : discusses_in
    users ||--o{ pickup_matches : hosts
    sports ||--o{ pickup_matches : of
    bookings |o--o{ pickup_matches : linked_to
    pickup_matches ||--o{ match_players : includes
    pickup_matches ||--o{ pickup_ratings : rated_in

    users ||--o{ tournaments : organizes
    sports ||--o{ tournaments : of
    tournaments ||--o{ tournament_teams : receives
    teams ||--o{ tournament_teams : registers
    tournaments ||--o{ tournament_groups : divided_into
    tournament_groups ||--o{ group_teams : contains
    teams ||--o{ group_teams : assigned_to
    tournaments ||--o{ tournament_matches : schedules
    tournament_groups |o--o{ tournament_matches : plays
    courts |o--o{ tournament_matches : hosted_on
    tournament_matches ||--o{ match_events : records

    users ||--o{ performance_metrics : tracks
    sports |o--o{ performance_metrics : per_sport
    users ||--o{ workouts : logs
    sports ||--o{ workouts : of
    users ||--o{ goals : sets
    sports ||--o{ goals : of
    users ||--o{ training_plans : follows
    goals |o--o{ training_plans : targets
    training_plans ||--o{ training_plan_details : schedules
    workouts |o--o| training_plan_details : syncs

    users ||--o| athlete_profiles : creates
    sports ||--o{ benchmarks : defines
    sports ||--o{ sport_reference_profiles : exemplars_for
    athlete_profiles ||--o{ scouting_reports : evaluated_in
    users ||--o{ watchlists : keeps
    athlete_profiles ||--o{ watchlists : watched_in

    users ||--o{ clubs : owns
    clubs ||--o{ club_players : employs
    users |o--o{ club_players : imported_from
    clubs ||--o{ lineups : configures
```

---

## 3. Core Schema

Tables: `roles`, `users`, `user_roles`, `sports`, `notifications`, `chat_rooms`, `chat_room_members`, `chat_messages`.

```mermaid
erDiagram
    roles {
        smallint id PK
        varchar name UK "admin player venue_owner organizer coach"
        varchar description
    }
    users {
        bigint id PK
        varchar email UK
        varchar username UK
        varchar password_hash
        varchar full_name
        varchar phone
        varchar avatar_url
        date date_of_birth
        boolean is_active
        boolean allow_scouting
        timestamp last_login_at
        timestamp created_at
        timestamp updated_at
    }
    user_roles {
        bigint user_id PK, FK
        smallint role_id PK, FK
        timestamp assigned_at
        bigint assigned_by FK
    }
    sports {
        smallint id PK
        varchar name UK
        varchar slug UK
        varchar icon_url
        varchar description
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }
    notifications {
        bigint id PK
        bigint user_id FK
        varchar type
        varchar title
        text body
        json data
        boolean is_read
        timestamp read_at
        timestamp created_at
    }
    chat_rooms {
        bigint id PK
        varchar type "direct team tournament"
        varchar name
        bigint team_id UK, FK
        bigint tournament_id UK, FK
        bigint created_by FK
        timestamp created_at
    }
    chat_room_members {
        bigint room_id PK, FK
        bigint user_id PK, FK
        timestamp joined_at
        timestamp last_read_at
    }
    chat_messages {
        bigint id PK
        bigint room_id FK
        bigint sender_id FK
        text content
        varchar message_type "text image system"
        timestamp created_at
        timestamp edited_at
        timestamp deleted_at
    }

    users ||--o{ user_roles : has
    roles ||--o{ user_roles : granted_as
    users ||--o{ notifications : receives
    users ||--o{ chat_rooms : creates
    chat_rooms ||--o{ chat_room_members : contains
    users ||--o{ chat_room_members : joins
    chat_rooms ||--o{ chat_messages : holds
    users ||--o{ chat_messages : sends
```

---

## 4. CourtBook Schema

Tables: `venues`, `courts`, `bookings`.

```mermaid
erDiagram
    users {
        bigint id PK
    }
    sports {
        smallint id PK
    }
    venues {
        bigint id PK
        bigint owner_id FK "users.id"
        varchar name
        text description
        varchar address
        varchar city
        varchar district
        decimal latitude
        decimal longitude
        varchar phone
        time open_time
        time close_time
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }
    courts {
        bigint id PK
        bigint venue_id FK
        smallint sport_id FK
        varchar name
        varchar surface_type
        boolean has_lighting
        decimal price_per_slot
        integer slot_duration_minutes
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }
    bookings {
        bigint id PK
        bigint court_id FK
        bigint user_id FK
        date booking_date
        time time_slot
        integer duration_slots
        varchar status "confirmed cancelled completed pending"
        decimal total_price
        text notes
        timestamp created_at
        timestamp updated_at
    }

    users ||--o{ venues : owns
    venues ||--o{ courts : contains
    sports ||--o{ courts : played_on
    courts ||--o{ bookings : reserved_by
    users ||--o{ bookings : makes
```

**Double-booking prevention:** `uq_bookings_court_date_slot` is a partial unique index on `(court_id, booking_date, time_slot) WHERE status IN ('confirmed', 'completed')` (PostgreSQL and SQLite). Cancelling a booking changes `status` to `'cancelled'`, immediately freeing the slot for rebooking.

---

## 5. SportHub Schema (Teams, Pickup Matches, Chat)

Tables: `player_profiles`, `player_availability`, `teams`, `team_members`, `pickup_matches`, `match_players`, `pickup_ratings`.

```mermaid
erDiagram
    users {
        bigint id PK
    }
    sports {
        smallint id PK
    }
    bookings {
        bigint id PK
    }
    chat_rooms {
        bigint id PK
    }
    player_profiles {
        bigint id PK
        bigint user_id UK, FK
        smallint sport_id FK
        varchar skill_level "beginner intermediate advanced pro"
        varchar position
        varchar city
        varchar bio
        boolean is_visible
        timestamp created_at
        timestamp updated_at
    }
    player_availability {
        bigint id PK
        bigint player_profile_id FK
        tinyint day_of_week "1=Mon .. 7=Sun"
        time start_time
        time end_time
        timestamp created_at
        timestamp updated_at
    }
    teams {
        bigint id PK
        varchar name
        varchar slug UK
        smallint sport_id FK
        bigint captain_id FK
        text description
        varchar logo_url
        varchar city
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }
    team_members {
        bigint id PK
        bigint team_id FK
        bigint user_id FK
        varchar role "captain member"
        timestamp created_at
        timestamp updated_at
    }
    pickup_matches {
        bigint id PK
        bigint host_id FK
        smallint sport_id FK
        varchar title
        text description
        varchar area
        varchar location_detail
        decimal latitude
        decimal longitude
        date match_date
        time time_slot
        integer duration_minutes
        integer max_players
        varchar skill_level
        varchar status "open full ongoing completed cancelled"
        bigint chat_room_id FK
        bigint booking_id FK "nullable CourtBook link"
        timestamp created_at
        timestamp updated_at
    }
    match_players {
        bigint id PK
        bigint match_id FK
        bigint user_id FK
        varchar status "joined left removed"
        boolean attended
        timestamp joined_at
    }
    pickup_ratings {
        bigint id PK
        bigint match_id FK
        bigint rater_id FK
        bigint rated_user_id FK
        tinyint skill_score "1..5"
        tinyint punctuality_score "1..5"
        text comment
        timestamp created_at
    }

    users ||--o| player_profiles : has
    sports ||--o{ player_profiles : of
    player_profiles ||--o{ player_availability : declares
    sports ||--o{ teams : of
    users ||--o{ teams : captains
    teams ||--o{ team_members : has
    users ||--o{ team_members : belongs_to
    users ||--o{ pickup_matches : hosts
    sports ||--o{ pickup_matches : of
    chat_rooms |o--o{ pickup_matches : discusses
    bookings |o--o{ pickup_matches : linked_to
    pickup_matches ||--o{ match_players : includes
    users ||--o{ match_players : joins
    pickup_matches ||--o{ pickup_ratings : rated_in
    users ||--o{ pickup_ratings : rates
```

---

## 6. SportArena Schema

Tables: `tournaments`, `tournament_teams`, `tournament_groups`, `group_teams`, `tournament_matches`, `match_events`.

```mermaid
erDiagram
    users {
        bigint id PK
    }
    teams {
        bigint id PK
    }
    courts {
        bigint id PK
    }
    tournaments {
        bigint id PK
        varchar name
        varchar slug UK
        smallint sport_id FK
        bigint organizer_id FK
        varchar format "round_robin single_elimination double_elimination group_stage"
        varchar status "draft open registration_closed ongoing completed cancelled"
        text description
        varchar city
        integer max_teams
        integer min_teams
        date registration_deadline
        date start_date
        date end_date
        decimal entry_fee
        varchar prize_description
        timestamp created_at
        timestamp updated_at
    }
    tournament_teams {
        bigint id PK
        bigint tournament_id FK
        bigint team_id FK
        varchar status "pending approved rejected"
        bigint approved_by FK
        timestamp approved_at
        timestamp created_at
        timestamp updated_at
    }
    tournament_groups {
        bigint id PK
        bigint tournament_id FK
        varchar name
        timestamp created_at
        timestamp updated_at
    }
    group_teams {
        bigint id PK
        bigint group_id FK
        bigint team_id FK
    }
    tournament_matches {
        bigint id PK
        bigint tournament_id FK
        bigint group_id FK "nullable"
        bigint home_team_id FK
        bigint away_team_id FK
        bigint court_id FK "nullable"
        date match_date
        time time_slot
        integer home_score
        integer away_score
        varchar status "scheduled ongoing completed cancelled postponed"
        timestamp created_at
        timestamp updated_at
    }
    match_events {
        bigint id PK
        bigint match_id FK
        bigint player_id FK "nullable"
        bigint team_id FK
        varchar event_type "goal assist yellow_card red_card own_goal"
        smallint minute
        varchar notes
        timestamp created_at
    }

    users ||--o{ tournaments : organizes
    tournaments ||--o{ tournament_teams : receives
    teams ||--o{ tournament_teams : registers
    tournaments ||--o{ tournament_groups : divided_into
    tournament_groups ||--o{ group_teams : contains
    teams ||--o{ group_teams : assigned_to
    tournaments ||--o{ tournament_matches : schedules
    tournament_groups |o--o{ tournament_matches : groups
    teams ||--o{ tournament_matches : competes
    courts |o--o{ tournament_matches : hosted_on
    tournament_matches ||--o{ match_events : records
```

**Notes:**
- `uq_tournament_matches_court_date_slot` enforces that no two `tournament_matches` share `(court_id, match_date, time_slot)` when those columns are non-null.
- Tournament standings and top scorers are computed dynamically from `tournament_matches` and `match_events` by `TournamentController::standings()` and `TournamentController::topScorers()`.

---

## 7. SportIQ Schema

Tables: `performance_metrics`, `workouts`, `goals`, `training_plans`, `training_plan_details`.

```mermaid
erDiagram
    users {
        bigint id PK
    }
    sports {
        smallint id PK
    }
    performance_metrics {
        bigint id PK
        bigint user_id FK
        smallint sport_id FK "nullable - NULL means overall row"
        integer matches_played
        integer wins
        integer goals_or_points
        float avg_pace_min_per_km
        float weekly_distance_km
        integer elo_rating "default 1000"
        timestamp updated_at
    }
    workouts {
        bigint id PK
        bigint user_id FK
        smallint sport_id FK
        date workout_date
        varchar workout_type "easy long interval strength match"
        integer duration_minutes
        float distance_km
        integer calories
        integer avg_heart_rate
        text notes
        timestamp created_at
        timestamp updated_at
    }
    goals {
        bigint id PK
        bigint user_id FK
        smallint sport_id FK
        varchar title
        varchar target_metric "distance_km target_pace weekly_sessions target_time_min"
        float current_value
        float target_value
        date deadline
        varchar status "active completed expired"
        timestamp created_at
        timestamp updated_at
    }
    training_plans {
        bigint id PK
        bigint user_id FK
        smallint sport_id FK
        bigint goal_id FK "nullable"
        varchar goal_description
        date start_date
        date end_date
        tinyint total_weeks "1..52"
        text ai_explanation
        varchar status "active completed paused archived"
        timestamp created_at
        timestamp updated_at
    }
    training_plan_details {
        bigint id PK
        bigint training_plan_id FK
        tinyint week_number
        tinyint day_of_week "1..7"
        varchar session_type "easy long interval rest"
        float target_distance_km
        integer target_duration_min
        float target_pace
        text instructions
        boolean is_completed
        timestamp completed_at
        bigint workout_id FK "nullable"
        timestamp created_at
        timestamp updated_at
    }

    users ||--o{ performance_metrics : tracks
    sports |o--o{ performance_metrics : per_sport
    users ||--o{ workouts : logs
    sports ||--o{ workouts : of
    users ||--o{ goals : sets
    sports ||--o{ goals : of
    users ||--o{ training_plans : owns
    sports ||--o{ training_plans : of
    goals |o--o{ training_plans : linked_to
    training_plans ||--o{ training_plan_details : contains
    workouts |o--o| training_plan_details : synced_with
```

---

## 8. SportScout AI Schema

Tables: `athlete_profiles`, `benchmarks`, `scouting_reports`, `watchlists`, `sport_reference_profiles`.

```mermaid
erDiagram
    users {
        bigint id PK
    }
    sports {
        smallint id PK
    }
    athlete_profiles {
        bigint id PK
        bigint user_id UK, FK
        tinyint age
        varchar gender
        float height_cm
        float weight_kg
        float sprint_100m_sec
        float run_5km_min
        float vertical_jump_cm
        float agility_sec
        tinyint endurance_level "1..10"
        timestamp created_at
        timestamp updated_at
    }
    benchmarks {
        bigint id PK
        smallint sport_id FK
        varchar metric_name
        float mean_value
        float std_dev
        float weight
        boolean lower_is_better
        timestamp created_at
        timestamp updated_at
    }
    scouting_reports {
        bigint id PK
        bigint athlete_profile_id FK
        float overall_score "0..100"
        json percentile_breakdown
        json strengths
        json weaknesses
        json recommended_sports
        timestamp created_at
        timestamp updated_at
    }
    watchlists {
        bigint id PK
        bigint coach_id FK
        bigint athlete_profile_id FK
        text notes
        timestamp created_at
        timestamp updated_at
    }
    sport_reference_profiles {
        bigint id PK
        smallint sport_id FK
        float height_cm
        float weight_kg
        float sprint_100m_sec
        float run_5km_min
        float vertical_jump_cm
        float agility_sec
        float endurance_level
        timestamp created_at
        timestamp updated_at
    }

    users ||--o| athlete_profiles : creates
    athlete_profiles ||--o{ scouting_reports : evaluated_in
    users ||--o{ watchlists : manages
    athlete_profiles ||--o{ watchlists : bookmarked_in
    sports ||--o{ benchmarks : defines
    sports ||--o{ sport_reference_profiles : exemplars
```

---

## 9. Football Manager Lite Schema

Tables: `clubs`, `club_players`, `lineups`.

```mermaid
erDiagram
    users {
        bigint id PK
    }
    clubs {
        bigint id PK
        bigint owner_id FK "users.id"
        varchar name
        varchar short_name "2..5 chars"
        varchar formation "4-3-3 4-4-2 3-5-2 4-2-3-1"
        varchar tactical_style "balanced possession counter pressing defensive"
        timestamp created_at
        timestamp updated_at
    }
    club_players {
        bigint id PK
        bigint club_id FK
        bigint user_id FK "nullable - imported from SportArena"
        varchar name
        tinyint jersey_number
        varchar position "GK CB LB RB CDM CM CAM LW RW ST"
        tinyint pace "1..99"
        tinyint shooting "1..99"
        tinyint passing "1..99"
        tinyint defending "1..99"
        tinyint physical "1..99"
        tinyint overall_rating "derived"
        timestamp created_at
        timestamp updated_at
    }
    lineups {
        bigint id PK
        bigint club_id FK
        varchar name
        varchar formation
        json slots "11-slot map 0..10 to club_player_id"
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }

    users ||--o{ clubs : owns
    clubs ||--o{ club_players : employs
    users |o--o{ club_players : imported_from
    clubs ||--o{ lineups : configures
```

---

## 10. Integrity Constraints and Business Rules

| Table | Constraint | Purpose |
|-------|-----------|---------|
| `users` | `UNIQUE (email)`, `UNIQUE (username)` | Unique user identity |
| `user_roles` | `PRIMARY KEY (user_id, role_id)` | No duplicate role grants |
| `player_profiles` | `UNIQUE (user_id)` | One primary player profile per user |
| `player_availability` | `CHECK (day_of_week BETWEEN 1 AND 7)`, `CHECK (end_time > start_time)` | Valid weekly availability window |
| `bookings` | `uq_bookings_court_date_slot` partial unique index `WHERE status IN ('confirmed', 'completed')` | **Strict double-booking prevention** |
| `team_members` | `UNIQUE (team_id, user_id)` | Single membership per player and team |
| `tournament_teams` | `UNIQUE (tournament_id, team_id)` | One registration per team per tournament |
| `group_teams` | `UNIQUE (group_id, team_id)` | No duplicate team in a group |
| `tournament_matches` | `uq_tournament_matches_court_date_slot` partial unique index | No court double-booking across tournament matches |
| `match_players` | `UNIQUE (match_id, user_id)` | Single participation row per player per match |
| `pickup_ratings` | `UNIQUE (match_id, rater_id, rated_user_id)`, `CHECK (rater_id != rated_user_id)` | One rating per pair per match, no self-rating |
| `performance_metrics` | `uq_performance_metrics_user_sport` + `uq_performance_metrics_user_overall` (`WHERE sport_id IS NULL`) | One row per `(user, sport)` and one overall row |
| `training_plan_details` | `uq_plan_week_day` on `(training_plan_id, week_number, day_of_week)` | One session per plan day |
| `athlete_profiles` | `UNIQUE (user_id)` | One athlete scouting profile per user |
| `benchmarks` | `UNIQUE (sport_id, metric_name)`, `CHECK (std_dev > 0)` | Valid sport benchmark distributions |
| `watchlists` | `UNIQUE (coach_id, athlete_profile_id)` | No duplicate watchlist entries |
| `club_players` | `UNIQUE (club_id, jersey_number)` | Unique squad jersey number within a club |

---

## 11. Index Strategy

| Table | Index | Supports |
|-------|-------|----------|
| `notifications` | `ix_notifications_user_unread (user_id, is_read, created_at DESC)` | Notification bell & unread counts |
| `chat_messages` | `ix_chat_messages_room_created (room_id, created_at DESC)` | Paginated chat history |
| `venues` | `ix_venues_owner_id`, `ix_venues_city_district` | Owner venues & city filtering |
| `bookings` | `uq_bookings_court_date_slot`, `ix_bookings_court_id`, `ix_bookings_user_id`, `ix_bookings_booking_date` | Double-booking guard & availability lookups |
| `pickup_matches` | `ix_pickup_matches_host_id`, `ix_pickup_matches_sport_id`, `ix_pickup_matches_match_date`, `ix_pickup_matches_status`, `ix_pickup_matches_booking_id` | Discovery, Smart Match, CourtBook link |
| `tournament_matches` | `ix_tournament_matches_tournament_id`, `ix_tournament_matches_match_date`, `uq_tournament_matches_court_date_slot` | Fixtures & conflict-free scheduling |
| `workouts` | `ix_workouts_user_date`, `ix_workouts_user_sport_date` | SportIQ weekly mileage & pace recalculation |
| `goals` | `ix_goals_user_status`, `ix_goals_user_sport_status` | Active goal progress evaluation |
| `training_plans` | `ix_training_plans_user_status` | User plan listing |
| `training_plan_details` | `ix_plan_details_week` | Weekly plan loading |
| `scouting_reports` | `(athlete_profile_id, id)` | Latest report lookup |
| `clubs`, `club_players`, `lineups` | `clubs(owner_id)`, `club_players(club_id, user_id)`, `lineups(club_id, is_active)` | Squad loading & active lineup lookup |

---

## 12. Enumerations & State Machines

| Column | Allowed values |
|--------|----------------|
| `roles.name` | `admin`, `player`, `venue_owner`, `organizer`, `coach` |
| `player_profiles.skill_level` | `beginner`, `intermediate`, `advanced`, `pro` |
| `chat_rooms.type` | `direct`, `team`, `tournament` |
| `chat_messages.message_type` | `text`, `image`, `system` |
| `bookings.status` | `confirmed`, `cancelled`, `completed`, `pending` |
| `team_members.role` | `captain`, `member` |
| `pickup_matches.status` | `open`, `full`, `ongoing`, `completed`, `cancelled` |
| `match_players.status` | `joined`, `left`, `removed` |
| `tournaments.format` | `round_robin`, `single_elimination`, `double_elimination`, `group_stage` |
| `tournaments.status` | `draft`, `open`, `registration_closed`, `ongoing`, `completed`, `cancelled` |
| `tournament_teams.status` | `pending`, `approved`, `rejected` |
| `tournament_matches.status` | `scheduled`, `ongoing`, `completed`, `cancelled`, `postponed` |
| `match_events.event_type` | `goal`, `assist`, `yellow_card`, `red_card`, `own_goal` |
| `workouts.workout_type` | `easy`, `long`, `interval`, `strength`, `match` |
| `goals.target_metric` | `distance_km`, `target_pace`, `weekly_sessions`, `target_time_min` |
| `goals.status` | `active`, `completed`, `expired` |
| `training_plans.status` | `active`, `completed`, `paused`, `archived` |
| `training_plan_details.session_type` | `easy`, `long`, `interval`, `rest` |

```mermaid
stateDiagram-v2
    direction LR
    [*] --> confirmed: create booking
    confirmed --> cancelled: user/owner/admin cancels (slot freed)
    confirmed --> completed: booking date passed
    cancelled --> [*]
    completed --> [*]
```

```mermaid
stateDiagram-v2
    direction LR
    [*] --> open: host creates match (1/max_players)
    open --> full: join reaches max_players
    full --> open: player leaves (< max_players)
    open --> completed: host completes match
    full --> completed: host completes match
    open --> cancelled: host cancels
```

---

## 13. Table Catalogue and Requirement Traceability

| # | Table | Module | Main purpose | Key requirements |
|---|-------|--------|--------------|------------------|
| 1 | `roles` | Core | Role catalogue | FR-CORE-05, 07 |
| 2 | `users` | Core | Accounts, credentials, scouting opt-in | FR-CORE-01…07 |
| 3 | `user_roles` | Core | User ↔ role M:N pivot | FR-CORE-05, 07 |
| 4 | `sports` | Core | Sports catalogue | FR-CORE-08 |
| 5 | `notifications` | Core | In-app notifications | FR-CORE-09 |
| 6 | `chat_rooms` | Core / SportHub | Direct, team, tournament rooms | FR-SH-06 |
| 7 | `chat_room_members` | Core / SportHub | Chat room membership | FR-SH-04, 06 |
| 8 | `chat_messages` | Core / SportHub | Chat message history | FR-SH-06 |
| 9 | `venues` | CourtBook | Venues and opening hours | FR-CB-01, 03 |
| 10 | `courts` | CourtBook | Bookable courts per sport | FR-CB-02, 04 |
| 11 | `bookings` | CourtBook | Court reservations (unique partial index) | FR-CB-05…09 |
| 12 | `player_profiles` | SportHub | Player matchmaking profile | FR-SH-01 |
| 13 | `player_availability` | SportHub | Weekly player availability slots | FR-SH-01 |
| 14 | `teams` | SportHub / SportArena | Teams | FR-SH-02 |
| 15 | `team_members` | SportHub / SportArena | Team roster & captaincy | FR-SH-02 |
| 16 | `pickup_matches` | SportHub | Pickup matches (optional `booking_id`) | FR-SH-03, 04, 07 |
| 17 | `match_players` | SportHub | Pickup match participants & attendance | FR-SH-03, 04 |
| 18 | `pickup_ratings` | SportHub | Post-match peer skill/punctuality ratings | FR-SH-05 |
| 19 | `tournaments` | SportArena | Tournaments | FR-SA-01 |
| 20 | `tournament_teams` | SportArena | Team registrations & approvals | FR-SA-02, 03 |
| 21 | `tournament_groups` | SportArena | Tournament groups | FR-SA-04 |
| 22 | `group_teams` | SportArena | Group ↔ team assignment | FR-SA-04 |
| 23 | `tournament_matches` | SportArena | Scheduled & completed fixtures | FR-SA-05, 06 |
| 24 | `match_events` | SportArena | Goals, assists, cards | FR-SA-06 |
| 25 | `performance_metrics` | SportIQ | Per-sport & overall Elo, distance, pace, stats | FR-SIQ-01 |
| 26 | `workouts` | SportIQ | Logged workouts | FR-SIQ-02 |
| 27 | `goals` | SportIQ | Fitness & performance goals | FR-SIQ-03 |
| 28 | `training_plans` | SportIQ | AI progressive training plans | FR-SIQ-04 |
| 29 | `training_plan_details` | SportIQ | Daily plan sessions (`easy`/`interval`/`long`/`rest`) | FR-SIQ-04, 05 |
| 30 | `athlete_profiles` | SportScout AI | Physical & athletic combine profile | FR-SC-01 |
| 31 | `benchmarks` | SportScout AI | Sport metric mean/std/weight benchmarks | FR-SC-02 |
| 32 | `scouting_reports` | SportScout AI | Immutable percentile + KNN evaluation snapshots | FR-SC-02 |
| 33 | `watchlists` | SportScout AI | Coach private talent watchlist | FR-SC-03 |
| 34 | `sport_reference_profiles` | SportScout AI | KNN reference exemplars per sport | FR-SC-02 |
| 35 | `clubs` | Football Manager Lite | Virtual football clubs | FR-FM-01 |
| 36 | `club_players` | Football Manager Lite | Club squad players (optional `user_id` import) | FR-FM-02 |
| 37 | `lineups` | Football Manager Lite | Saved 11-slot tactical lineups | FR-FM-03 |

**Total: 37 domain tables** (plus Laravel framework infrastructure tables `cache`, `jobs`, `sessions`).
