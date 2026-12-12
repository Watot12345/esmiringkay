# Emiringkay — Real Public Core Design

**Date:** 2026-12-12  
**Status:** Draft (Pending Approval)  
**Target Milestone:** Approach 1 — Real Public Core

---

## 1. Intent & Why

Emiringkay is being shipped to the **real public** as a fun, spontaneous 1:1 and group social app (Meet, Room, Keep, Circle, Plaza). Today, the core real-time plumbing (Laravel + Inertia Vue 3 + Laravel Reverb + WebRTC) exists, but multi-user identity, presence, room privacy, and low-traffic matchmaking still rely on single-user/demo shortcuts (`guest@emiringkay.test`, hardcoded `onlineCount => 1284`, hardcoded `stranger_peer@emiringkay.test`, public `room.{id}` channels, and strict Vibe+Mode silos).

This design removes every production shortcut and makes real strangers genuinely able to match, chat, keep connections, DM in Circle, and hang out in Plaza — with zero signup friction.

---

## 2. Goals, Non-Goals, and Anti-Goals

### Goals
- **Frictionless Real Identity (Option A):** Every visitor automatically gets their own real, unique `User` record and fun random handle (e.g., *Neon Otter*) tied to their Laravel session + persistent remember-me cookie. No signup wall to start matching.
- **Real Room Ownership & Privacy:** Both matched users are recorded in `room_participants`. `Keep`, `Skip` (7-day exclusion), `Report`, and `Circle` DMs act on the two real participants. `room.{id}` broadcasts on a `PrivateChannel` authorized only for active participants of that room.
- **Real Live Presence:** Replace hardcoded `onlineCount => 1284` and `is_online => true` with real active-user counts backed by cache heartbeats (and clean `0` / real-count states when empty).
- **Smart Low-Traffic Matchmaking:** Match exact `Vibe + Mode` first. After waiting 8 seconds without an exact match, automatically relax the search to match any waiting stranger in the same `Mode` (keeping `text`, `video`, and `mask` modes compatible) and expose real live waiting count so users know someone is there.
- **Production-Safe WebRTC & Deployment Config:** Only include TURN servers in `TurnCredentialService` when `TURN_URL` and `TURN_SECRET` are explicitly configured via environment variables (falling back cleanly to STUN otherwise). Set `APP_DEBUG="false"` in `render.yaml`.
- **TDD Coverage:** Write failing Pest feature tests first proving 2-user isolation, real matchmaking (including vibe-relaxation), private channel authorization, mutual Keep → Circle DM flow, real presence counts, and Plaza multi-user separation before implementing each change.

### Non-Goals (Deferred to Next Milestone)
- Account claiming / email + password registration & login UI (Phase 2).
- Migrating `render.yaml` from SQLite to managed PostgreSQL + Redis (Phase 2).
- Provisioning a paid/external TURN server (supported via `.env` config, not provisioned here).
- New games/activities beyond existing Doodle and Trivia.

### Anti-Goals (What Would Make This a Failure)
- Shipping any hardcoded fallback counts (`1284`), hardcoded `is_online => true`, or shared `guest@emiringkay.test` / `stranger_peer@emiringkay.test` records in production code.
- Breaking existing 1:1 WebRTC signaling or companion/solo test mode if explicitly requested in dev/tests.
- Introducing a signup wall that blocks strangers from clicking **Start** within 2 seconds of landing.

---

## 3. Constraints

- **Stack:** Laravel 13, PHP 8.4, Inertia v3 + Vue 3 + Tailwind v4, Laravel Reverb (`@laravel/echo-vue` + `pusher-js`), Pest 4.
- **Database:** Must work cleanly on SQLite (default in local + current `render.yaml`) and PostgreSQL, and with both Redis and Laravel `database` cache drivers.
- **Existing Schema:** Reuse existing `room_participants` pivot table (`room_id`, `user_id`, `joined_at`, `left_at`, `skipped`) and `connections` / `direct_messages` / `plaza_rooms` tables.
- **Testing:** All existing 41 Pest tests must continue passing (updating tests only where they previously asserted fake/shared-guest behavior).

---

## 4. Approaches Considered

| Approach | Summary | Trade-offs |
|---|---|---|
| **Approach 1 — Real Public Core (Selected)** | Fix guest identity, `room_participants`, private channels, real presence, smart low-traffic matchmaking, Circle & Plaza real users, and clean WebRTC/deploy config across the whole app. | Medium-sized build touching all 4 screens, but every feature works for real strangers immediately without requiring external cloud DBs yet. |
| **Approach 2 — 1:1 Meet First** | Only fix Welcome + Room; leave Circle and Plaza on shared guest fallback. | Faster to ship 1:1 chat, but clicking Keep, Circle, or Plaza remains broken for real users until a second pass. |
| **Approach 3 — Full Public Launch + Cloud Stack** | Approach 1 + Account Claim UI + managed Postgres & Redis migration. | Largest scope; blocks progress on external cloud database setup. |

**Selected:** Approach 1, because it delivers a complete, honest, fun multi-user experience now and leaves a clean foundation for Approach 3's Account Claim + Postgres/Redis upgrade next.

---

## 5. Architecture & Key Decisions

### 5.1 Instant Anonymous Identity (`EnsureGuestUser` Middleware)
- Add a migration adding `is_guest` (`boolean`, default `false`) to `users`.
- Create `App\Http\Middleware\EnsureGuestUser` appended to the `web` middleware group (before `HandleInertiaRequests`).
- Behavior:
  - If `Auth::check()` is already true (authenticated user or existing guest session), do nothing.
  - Otherwise, create a new `User` with:
    - `is_guest => true`
    - `name` & `display_name`: generated from a fun adjective + noun pool (e.g., `Cosmic Mango`, `Velvet Otter`, `Neon Gecko`) with a short numeric suffix on collision.
    - `email`: unique synthetic placeholder `guest_<uuid>@guest.emiringkay.local` (satisfies existing unique non-null `users.email` column without a destructive column alter).
    - `password`: random 32-char string (hashed).
    - `birthdate_confirmed => true`, `trust_score => 50`, `status => 'active'`.
  - Log the user in via `Auth::login($user, remember: true)` so Laravel's standard session + persistent remember cookie keeps the same identity across page reloads and WebSocket channel auth (`/broadcasting/auth`).
- Share `auth.user` (`id`, `display_name`, `is_guest`) via `HandleInertiaRequests` so Vue pages display the user's handle and never need to invent ad-hoc `sessionStorage` IDs for identity.
- Remove all `guest@emiringkay.test` and `stranger_peer@emiringkay.test` fallbacks from `MeetController`, `CircleController`, and `PlazaController`.

### 5.2 Real Room Participants, Actions & Private Channels
- When `MatchingEngine` pairs User A and User B into a `Room`, attach both users to `room_participants` (`joined_at => now()`).
- Store `initiator_user_id` (or determine deterministically from the first participant attached to `room_participants`) so WebRTC offer/answer roles never collide.
- Update `MeetController`:
  - `room()`: Authorize that `$request->user()` is a participant of `$room` (403 otherwise). Pass partner's `display_name` and `id` (never exposing private data).
  - `sendMessage()` & `signal()`: Authorize that `$request->user()` is a participant of `$room` and use `(string) $request->user()->id` as `senderId`.
  - `skip()`: Mark participant `skipped => true, left_at => now()`, end the room, and call `$this->matchingEngine->recordSkip((string) $user->id, (string) $partner->id)` so the 7-day exclusion actually fires.
  - `report()`: Record `reporter_id => $user->id` and `reported_id => $partner->id` (fixing the current bug where `reported_id` was set to `$reporterId`).
  - `keep()`: Resolve `$targetUserId` from the room's actual other participant (`$room->participants()->where('users.id', '!=', $user->id)->firstOrFail()`), removing `stranger_peer@emiringkay.test`.
- Update Room Broadcast Events (`MessageSent`, `WebRtcSignal`, `RoomEnded`, `KeepRequested`, `ActivityUpdated`):
  - Switch from public `new Channel("room.{$this->roomId}")` to `new PrivateChannel("room.{$this->roomId}")`.
  - Update `routes/channels.php` `room.{id}` authorization callback to verify `$room && is_null($room->ended_at) && $room->participants()->where('users.id', $user->id)->exists()`.
  - Update `Room/Show.vue` to subscribe via `echoInstance.private(\`room.${props.room.id}\`)` and ensure CSRF token is sent with `/broadcasting/auth` (standard Laravel Echo behavior with `<meta name="csrf-token">`).

### 5.3 Real Live Presence & Smart Low-Traffic Matchmaking
- Create `App\Domain\Matching\Services\PresenceService`:
  - Tracks active user IDs in cache with a 90-second TTL (`presence:active_users` index + per-user `presence:user:{id}` heartbeat keys).
  - `touch(User $user)`: called on page visits (`Welcome`, `Room`, `Circle`, `Plaza`) and `/match/status` polls.
  - `onlineCount(): int`: counts currently alive users (pruning expired IDs) — returns real count (`>= 1` for the current visitor, never hardcoded `1284`).
  - `isOnline(int $userId): bool`: used by `CircleController::index()` instead of hardcoded `is_online => true`.
- Upgrade `MatchingEngine`:
  - Keep exact `queue:{pool}:{vibe}:{mode}:{lang}` queues for fast exact-vibe pairing.
  - Add `relaxVibe` flag on `matchStatus()` (or check ticket age `joined_at >= 8 seconds`): if no exact vibe match is found after 8 seconds of waiting, scan the other vibes for the **same `mode` and `lang`** and pair the two waiting strangers (setting the room's vibe to the waiting peer's vibe or `Chill`).
  - Add `waitingCount(string $mode): int` so `Welcome.vue` can show real queue activity (e.g. live online count + honest waiting state).
  - Keep `companion` test shortcut strictly gated to non-production (`app()->environment('local', 'testing')`) so production never creates fake solo rooms.

### 5.4 Circle & Plaza Real Multi-User Support
- `CircleController` & Real-Time Private DMs (Builder Call — included for security and real UX):
  - Always use `$request->user()` (guaranteed by `EnsureGuestUser`).
  - Replace hardcoded `'is_online' => true` in `CircleController::index()` and hardcoded `Online` in `Circle/Show.vue` with `$this->presenceService->isOnline($partner->id)`.
  - Switch `DirectMessageSent` to `new PrivateChannel("connection.{$this->connectionId}")` and `KeepMatched` to `new PrivateChannel("user.{$this->userId}")`.
  - Add `Broadcast::channel('connection.{id}', ...)` in `routes/channels.php` authorizing only `user_a` or `user_b` of that mutual `Connection`.
  - Subscribe `Circle/Show.vue` to `echoInstance.private(\`connection.${props.connection.id}\`)` so incoming DMs appear live without refreshing.
- `PlazaController` & `PlazaService` (Production Data Integrity):
  - Always use `$request->user()` (guaranteed by `EnsureGuestUser`).
  - Ensure two different browsers visiting `/plaza/rooms/{id}` appear as two distinct `PlazaRoomMember`s with their own generated handles and can chat live.
  - **Remove auto-seeded fake rooms and fake events** from `PlazaService` (which previously inserted fake rooms with `rand(2, 6)` participants and fake events with `14, 28, 42` attendees). Compute `current_participants` from real `PlazaRoomMember` counts and show a clean, helpful empty-state UI in `Plaza/Index.vue` prompting visitors to create the first room.
  - Update `PlazaTest.php` to verify empty-state behavior and real multi-user room creation/joining instead of asserting fake auto-seeded rows.

### 5.5 WebRTC TURN & Deployment Config
- `TurnCredentialService`:
  - Always return Google STUN servers.
  - Only append the TURN entry when both `config('services.turn.url')` and `config('services.turn.secret')` are non-empty strings (no fake `turn.emiringkay.com` default).
- `render.yaml`:
  - Change `APP_DEBUG` from `"true"` to `"false"`.

---

## 6. What's Left to the Builder

- Exact word lists for random fun handles (e.g., 20 adjectives × 20 nouns).
- Exact cache key names and pruning implementation inside `PresenceService` (must work identically on `array`, `database`, and `redis` cache stores).
- Vue UI polish for displaying the user's generated handle (e.g., a subtle pill in the header/nav) and the "Expanding search to other vibes..." status copy in `Welcome.vue` after 8 seconds, following `modern-web-guidance` patterns.
- Updating existing Pest tests that previously assumed unauthenticated/hardcoded `onlineCount => 1284` or `companion` in any environment, while adding new 2-user TDD tests for every new behavior.
