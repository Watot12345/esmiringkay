# Stability & Omegle Evolution Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Stabilize Emiringkay for real public traffic (tab-close disconnect detection, video failure recovery, secret hardening, persistent Postgres/Redis/TURN deployment readiness) and evolve the core experience (1-tap Next Stranger, live queue activity counts, real Canvas Mask Mode + Mutual Unmask, and optional guest Account Claiming).

**Architecture:** All backend features follow strict Pest TDD (failing feature tests first) on top of the existing `EnsureGuestUser`, `MatchingEngine`, `PresenceService`, and `PrivateChannel` architecture. Frontend enhancements live in `useWebRTC.ts` and the existing Inertia Vue 3 pages (`Welcome.vue`, `Room/Show.vue`, `Circle/Index.vue`), with zero hardcoded/fake counts or demo records in production.

**Tech Stack:** Laravel 13, PHP 8.4, Inertia v3 + Vue 3 + Tailwind v4, Laravel Reverb (`@laravel/echo-vue`), HTML5 Canvas `captureStream()`, Pest 4, Laravel Pint.

**Spec:** Builds directly on `docs/superpowers/specs/2026-12-12-real-public-core-design.md` and the stability + evolution roadmap agreed on 2026-12-13.

## Global Constraints

- **No static/mock/hardcoded data in production:** Queue counts, online counts, and presence must come from real cache/DB state (`0` when empty; hide zero badges cleanly).
- **Zero signup wall:** Visitors on `/` must remain able to click **Start** immediately via `EnsureGuestUser`; account claiming is strictly optional inside Circle.
- **Participant authorization:** Every `/room/{id}/*` endpoint must authorize via `MeetController::authorizeRoomParticipant($room, $user)` (403 for non-participants).
- **Private channels only:** All room and DM events broadcast on `PrivateChannel`.
- **TDD + Formatting + Build:** Every task writes failing Pest tests first, watches them fail, implements minimal code, passes the full suite (`php artisan test --compact`), formats PHP (`vendor/bin/pint --dirty --format agent`), and compiles Vite (`npm run build`).

## Review Focus

1. **Tab-close `sendBeacon` on an already-ended room:** If User A skips and User B's `pagehide` fires 200ms later, `POST /room/{id}/leave` must be idempotent (return `200`, never crash or overwrite `end_reason` if `ended_at` is already set). Covered by Task 1 tests.
2. **1-Tap Next while partner is still in the room:** `POST /room/{id}/next` must broadcast `RoomEnded` to the partner before enqueueing the caller so the partner isn't left hanging, and must never rematch the caller with the same partner immediately. Covered by Task 2 tests.
3. **Stale/abandoned tickets inflating `waitingCountsByMode()`:** Tickets without an active `ticket_alive:{id}` heartbeat must be ignored and pruned so the home screen never displays ghost waiting counts. Covered by Task 3 tests.
4. **Canvas Mask Mode on devices without a camera:** `startMedia()` in `mask` mode must still gracefully fall back to audio-only or receive-only without throwing a `CanvasCaptureMediaStreamTrack` error. Covered by Task 4.
5. **Claiming an account with an already-taken email or by a non-guest user:** `POST /account/claim` must validate unique email (422) and reject already-claimed accounts (409/422) without logging the user out or losing their existing `Connection` / `DirectMessage` history. Covered by Task 5 tests.

---

## File Structure

- **Create:** `app/Http/Controllers/AccountController.php` — Guest account claim, login, and logout endpoints.
- **Create:** `tests/Feature/RoomLeaveAndNextTest.php` — TDD tests for `/room/{id}/leave` and `/room/{id}/next`.
- **Create:** `tests/Feature/QueueCountsTest.php` — TDD tests for `MatchingEngine::waitingCountsByMode()` and live queue props.
- **Create:** `tests/Feature/AccountClaimTest.php` — TDD tests for guest claim, login, logout, and Circle history preservation.
- **Create:** `tests/Feature/DeploymentConfigTest.php` — TDD test asserting `render.yaml` contains no plaintext `APP_KEY` or `REVERB_APP_SECRET`.
- **Modify:** `routes/web.php` — Add `/room/{id}/leave`, `/room/{id}/next`, `/account/claim`, `/account/login`, `/account/logout`.
- **Modify:** `app/Domain/Matching/Services/MatchingEngine.php` — Add `waitingCountsByMode()`.
- **Modify:** `app/Http/Controllers/MeetController.php` — Add `leave()`, `next()`, expose `queueCounts`, allow `unmask_request` / `unmask_accept` signals.
- **Modify:** `resources/js/Composables/useWebRTC.ts` — Add real Canvas pixel/blur Mask Mode stream, `unmask` toggle/track swap, and `connectionFailed` recovery state.
- **Modify:** `resources/js/Pages/Welcome.vue` — Render live `queueCounts` pills per mode (only when `> 0`).
- **Modify:** `resources/js/Pages/Room/Show.vue` — Wire `pagehide` `sendBeacon('/room/{id}/leave')`, 1-tap **Next Stranger →** button + inline re-queueing overlay, Mutual Unmask button, and weak-network recovery banner.
- **Modify:** `resources/js/Pages/Circle/Index.vue` — Add optional **"Save Your Circle (Claim Account)"** banner + modal for `is_guest` users.
- **Modify:** `render.yaml`, `docker/entrypoint.sh`, `RENDER_DEPLOYMENT.md` — Move secrets to `sync: false`, support `REDIS_URL`/`DATABASE_URL`/`TURN_*`, document free Postgres + Redis + TURN setup.

---

### Task 1: Graceful Tab-Close Leave (`POST /room/{id}/leave`) & Disconnect UX

**Files:**
- Modify: `routes/web.php:14-20`
- Modify: `app/Http/Controllers/MeetController.php`
- Modify: `resources/js/Pages/Room/Show.vue`
- Test: `tests/Feature/RoomLeaveAndNextTest.php`

**Interfaces:**
- Consumes: `MeetController::authorizeRoomParticipant(Room $room, User $user): void`, `RoomEnded(string $roomId, string $reason)`
- Produces: `POST /room/{id}/leave` → JSON `['success' => true, 'already_ended' => bool]`

- [ ] **Step 1: Write failing tests in `tests/Feature/RoomLeaveAndNextTest.php`**
  - Test 1: Participant calling `POST /room/{id}/leave` sets `left_at`, ends room with `end_reason = 'leave'`, broadcasts `RoomEnded($room->id, 'leave')`, and does **not** record a 7-day skip exclusion.
  - Test 2: Calling `POST /room/{id}/leave` on an already-ended room is idempotent (`200`, preserves original `end_reason`, does not double-broadcast).
  - Test 3: Non-participant calling `POST /room/{id}/leave` receives `403`.

- [ ] **Step 2: Run test to verify it fails**
  - Run: `php artisan test --compact tests/Feature/RoomLeaveAndNextTest.php`
  - Expected: FAIL (404 Not Found for `/room/{id}/leave`).

- [ ] **Step 3: Implement `MeetController::leave(Request $request, string $id): JsonResponse` and route**
  - Add `Route::post('/room/{id}/leave', [MeetController::class, 'leave'])->name('room.leave');` in `routes/web.php`.
  - In `MeetController::leave()`: find room, authorize participant, set pivot `left_at => now()`. If `$room->ended_at !== null`, return `['success' => true, 'already_ended' => true]`. Otherwise set `ended_at => now(), end_reason => 'leave'` and `broadcast(new RoomEnded($room->id, 'leave'))->toOthers()`.
  - In `Room/Show.vue`: register a `pagehide` event listener that calls `navigator.sendBeacon(\`/room/${props.room.id}/leave\`)` when leaving an active room (and clean it up in `onUnmounted`). When `RoomEnded` arrives with `reason === 'leave'`, show *"Stranger drifted away"* copy in the post-call modal.

- [ ] **Step 4: Run tests and verify pass**
  - Run: `php artisan test --compact tests/Feature/RoomLeaveAndNextTest.php`
  - Expected: PASS (3/3).

- [ ] **Step 5: Commit**
  - Commit message: `feat: add graceful tab-close room leave endpoint and sendBeacon hook`

---

### Task 2: 1-Tap "Next Stranger →" Omegle Loop (`POST /room/{id}/next`)

**Files:**
- Modify: `routes/web.php:14-20`
- Modify: `app/Http/Controllers/MeetController.php`
- Modify: `resources/js/Pages/Room/Show.vue`
- Test: `tests/Feature/RoomLeaveAndNextTest.php`

**Interfaces:**
- Consumes: `MatchingEngine::matchOrEnqueue()`, `MatchingEngine::recordSkip()`
- Produces: `POST /room/{id}/next` → JSON `['status' => 'matched', 'room_id' => string, 'vibe' => string, 'mode' => string]` OR `['status' => 'waiting', 'ticket_id' => string, 'vibe' => string, 'mode' => string]`

- [ ] **Step 1: Add failing tests to `tests/Feature/RoomLeaveAndNextTest.php`**
  - Test 1: User A in Room 1 (with User B) calls `POST /room/{id}/next` while User C is waiting in the same Vibe + Mode → Room 1 ends (`end_reason = 'skip'`, `RoomEnded` dispatched), User A + User B are excluded from immediate rematch, and response returns `status: 'matched'` with a new `room_id` containing `[User A, User C]`.
  - Test 2: When no User C is waiting, `POST /room/{id}/next` ends Room 1 and returns `status: 'waiting'` with a `ticket_id`.
  - Test 3: Non-participant calling `POST /room/{id}/next` receives `403`.

- [ ] **Step 2: Run test to verify it fails**
  - Run: `php artisan test --compact tests/Feature/RoomLeaveAndNextTest.php`
  - Expected: FAIL (404 Not Found for `/room/{id}/next`).

- [ ] **Step 3: Implement `MeetController::next()` and 1-Tap "Next Stranger →" UI in `Room/Show.vue`**
  - Add `Route::post('/room/{id}/next', [MeetController::class, 'next'])->name('room.next');`.
  - In `MeetController::next()`: authorize participant, mark `skipped => true, left_at => now()`, record skip exclusion with partner, end room + broadcast `RoomEnded($room->id, 'skip')->toOthers()`, then call `MatchingEngine::matchOrEnqueue()` using the room's `$room->vibe` and `$room->type` and `$user->id`.
  - In `Room/Show.vue`: add a primary **"Next →"** button in the header/footer AND in the post-call modal; clicking it calls `POST /room/{id}/next`, closes the current peer connection, and either visits `/room/${data.room_id}` immediately or shows `LoadingScreen` polling `/match/status?ticket_id=...` (with `relax=1` after 8s) until matched.

- [ ] **Step 4: Run tests and verify pass**
  - Run: `php artisan test --compact tests/Feature/RoomLeaveAndNextTest.php`
  - Expected: PASS (all tests).

- [ ] **Step 5: Commit**
  - Commit message: `feat: add 1-tap Next Stranger room transition loop`

---

### Task 3: Live Queue Activity Pills (`MatchingEngine::waitingCountsByMode()`)

**Files:**
- Modify: `app/Domain/Matching/Services/MatchingEngine.php`
- Modify: `app/Http/Controllers/MeetController.php`
- Modify: `resources/js/Pages/Welcome.vue`
- Test: `tests/Feature/QueueCountsTest.php`

**Interfaces:**
- Consumes: `MatchingEngine::VIBES`, `ticket_alive:{id}` cache keys
- Produces: `MatchingEngine::waitingCountsByMode(string $lang = 'en', string $pool = 'standard'): array` returning `['text' => int, 'video' => int, 'mask' => int]`; Inertia prop `queueCounts` on `Welcome`.

- [ ] **Step 1: Write failing tests in `tests/Feature/QueueCountsTest.php`**
  - Test 1: Empty queues return `['text' => 0, 'video' => 0, 'mask' => 0]`.
  - Test 2: Enqueueing 2 alive tickets in `video` (different vibes) and 1 alive ticket in `text` returns `['text' => 1, 'video' => 2, 'mask' => 0]`.
  - Test 3: Abandoned ticket (missing `ticket_alive:{id}`) is pruned and NOT counted.
  - Test 4: `GET /` passes `queueCounts` Inertia prop matching real waiting counts.

- [ ] **Step 2: Run test to verify it fails**
  - Run: `php artisan test --compact tests/Feature/QueueCountsTest.php`
  - Expected: FAIL (`Call to undefined method MatchingEngine::waitingCountsByMode()`).

- [ ] **Step 3: Implement `waitingCountsByMode()` and wire into `MeetController` + `Welcome.vue`**
  - In `MatchingEngine::waitingCountsByMode()`: iterate over `['text', 'video', 'mask']` × `self::VIBES`, read candidates from Redis/Cache, prune any missing `ticket_alive:{ticket_id}`, count alive unique tickets per mode.
  - Pass `'queueCounts' => $this->matchingEngine->waitingCountsByMode()` in `MeetController::index()` and `'queue_counts'` in `matchStatus()`.
  - In `Welcome.vue`: display a subtle mint pill (`{{ queueCounts[mode] }} waiting`) on each mode selector button **only when `> 0`** (no clutter when `0`).

- [ ] **Step 4: Run tests and verify pass**
  - Run: `php artisan test --compact tests/Feature/QueueCountsTest.php`
  - Expected: PASS (4/4).

- [ ] **Step 5: Commit**
  - Commit message: `feat: show real live waiting counts per mode on Welcome`

---

### Task 4: Real Live Mask Mode (Canvas Filter + Mutual Unmask) & Video Recovery UI

**Files:**
- Modify: `app/Http/Controllers/MeetController.php` (`signal()` validation)
- Modify: `resources/js/Composables/useWebRTC.ts`
- Modify: `resources/js/Pages/Room/Show.vue`
- Test: `tests/Feature/WebRtcHandshakeTest.php`

**Interfaces:**
- Consumes: `POST /room/{id}/signal`
- Produces: `signalType` values `'unmask_request'` and `'unmask_accept'`; `useWebRTC()` returns `connectionFailed`, `unmaskRequestedByMe`, `unmaskRequestedByPeer`, `requestUnmask()`, `acceptUnmask()`, `retryConnection()`.

- [ ] **Step 1: Add failing test to `tests/Feature/WebRtcHandshakeTest.php`**
  - Test: `POST /room/{id}/signal` accepts `signalType: 'unmask_request'` and `'unmask_accept'` and broadcasts `WebRtcSignal` on `PrivateChannel`.

- [ ] **Step 2: Run test to verify it fails**
  - Run: `php artisan test --compact tests/Feature/WebRtcHandshakeTest.php`
  - Expected: FAIL (422 invalid `signalType`).

- [ ] **Step 3: Implement unmask signals, Canvas Mask stream, and Video Recovery UI**
  - Update `MeetController::signal()` validation to `in:ready,offer,answer,candidate,unmask_request,unmask_accept`.
  - In `useWebRTC.ts`:
    - When `enableMask = true` and a real camera track is obtained, draw the raw camera video onto an offscreen `<canvas>` (scaled down to 48×36 then drawn back up with `imageSmoothingEnabled = false` for a crisp retro-pixel mask at 24fps) and expose `canvas.captureStream(24)` as the outgoing video track while keeping the raw video track ready for instant swap via `RTCRtpSender.replaceTrack()` when Mutual Unmask succeeds!
    - If no camera exists in `mask` mode, gracefully fall back to audio-only / receive-only without creating a canvas.
    - Expose `connectionFailed` ref (set `true` when `connectionState === 'failed' || iceConnectionState === 'failed'`) and `retryConnection()` (restarts ICE / resends offer).
  - In `Room/Show.vue`:
    - When `room.type === 'mask'` and `isMaskMode`, show a **"Request Mutual Unmask"** button (and *"Stranger wants to unmask — Reveal Together!"* banner when peer requests it); when both agree, both peers swap to raw camera tracks simultaneously!
    - When `connectionFailed` is true, show an accessible `role="alert"` banner: *"Weak network — video couldn't connect"* with **Retry Video** and **Keep Chatting in Text** buttons.

- [ ] **Step 4: Run tests and build**
  - Run: `php artisan test --compact tests/Feature/WebRtcHandshakeTest.php && npm run build`
  - Expected: PASS + clean Vite build.

- [ ] **Step 5: Commit**
  - Commit message: `feat: implement live Canvas Mask Mode, Mutual Unmask, and WebRTC failure recovery`

---

### Task 5: Optional "Claim Your Handle" Account Upgrade (`AccountController`)

**Files:**
- Create: `app/Http/Controllers/AccountController.php`
- Modify: `routes/web.php`
- Modify: `resources/js/Pages/Circle/Index.vue`
- Test: `tests/Feature/AccountClaimTest.php`

**Interfaces:**
- Consumes: `EnsureGuestUser`, `User::$fillable` (`is_guest`, `display_name`, `email`, `password`)
- Produces: `POST /account/claim`, `POST /account/login`, `POST /account/logout`

- [ ] **Step 1: Write failing tests in `tests/Feature/AccountClaimTest.php`**
  - Test 1: Guest user with an existing mutual `Connection` calls `POST /account/claim` with `email`, `password`, `display_name` → same `User` ID becomes `is_guest = false`, email/name updated, password hashed, and Circle connection is preserved.
  - Test 2: Claiming with an already-used email returns `422`.
  - Test 3: Non-guest user calling `POST /account/claim` receives `422`.
  - Test 4: Claimed user can log out (`POST /account/logout`) and log back in (`POST /account/login`) from a fresh session and still access their Circle connection.

- [ ] **Step 2: Run test to verify it fails**
  - Run: `php artisan test --compact tests/Feature/AccountClaimTest.php`
  - Expected: FAIL (404 Not Found).

- [ ] **Step 3: Implement `AccountController`, routes, and gentle Circle UI banner**
  - Create `AccountController` with `claim()`, `login()`, and `logout()` using standard `Auth::attempt()` and `Hash` / `Rule::unique('users', 'email')`.
  - Register routes in `routes/web.php` (rate-limited with `throttle:10,1`).
  - In `Circle/Index.vue`: when `auth.user.is_guest` is true, render a subtle *"Save your Circle across devices"* banner with a clean modal to **Claim Account** (or **Log in to existing account**).

- [ ] **Step 4: Run tests and verify pass**
  - Run: `php artisan test --compact tests/Feature/AccountClaimTest.php`
  - Expected: PASS (4/4).

- [ ] **Step 5: Commit**
  - Commit message: `feat: add optional guest account claiming and login for Circle persistence`

---

### Task 6: Production Secrets Hardening & Persistent Postgres/Redis/TURN Config

**Files:**
- Modify: `render.yaml`
- Modify: `docker/entrypoint.sh`
- Modify: `RENDER_DEPLOYMENT.md`
- Test: `tests/Feature/DeploymentConfigTest.php`

**Interfaces:**
- Consumes: `render.yaml`, `docker/entrypoint.sh`
- Produces: Hardened `render.yaml` (no committed secrets), `REDIS_URL` forwarding in `docker/entrypoint.sh`, and clear free-tier Postgres (Neon/Supabase) + Redis (Upstash) + TURN setup instructions in `RENDER_DEPLOYMENT.md`.

- [ ] **Step 1: Write failing test in `tests/Feature/DeploymentConfigTest.php`**
  - Test: `render.yaml` must not contain plaintext `base64:` `APP_KEY` or hardcoded `REVERB_APP_SECRET` values, and `docker/entrypoint.sh` must forward `REDIS_`, `TURN_`, `DATABASE_`, and `BROADCAST_` env vars.

- [ ] **Step 2: Run test to verify it fails**
  - Run: `php artisan test --compact tests/Feature/DeploymentConfigTest.php`
  - Expected: FAIL (`render.yaml` currently contains hardcoded `APP_KEY` and `REVERB_APP_SECRET`).

- [ ] **Step 3: Harden `render.yaml`, `docker/entrypoint.sh`, and update `RENDER_DEPLOYMENT.md`**
  - In `render.yaml`: replace hardcoded `APP_KEY`, `REVERB_APP_KEY`, and `REVERB_APP_SECRET` values with `sync: false` (so Render prompts for/keeps them as secure Dashboard secrets, never committed to git).
  - In `docker/entrypoint.sh`: update `printenv | grep -E` to include `REDIS_|BROADCAST_|TURN_`.
  - In `RENDER_DEPLOYMENT.md`: add a concise **"Upgrading to Persistent Free Postgres + Redis + TURN"** section explaining how to plug in `DATABASE_URL` (Neon/Supabase), `REDIS_URL` (Upstash), and `TURN_URL`/`TURN_SECRET` (Metered.ca / Cloudflare Calls) in Render's Environment tab.

- [ ] **Step 4: Run full verification suite**
  - Run: `vendor/bin/pint --dirty --format agent && npm run build && php artisan test --compact`
  - Expected: Pint passes, Vite builds cleanly, 100% of Pest tests pass.

- [ ] **Step 5: Commit**
  - Commit message: `chore: harden render.yaml secrets and add Redis/TURN/Postgres deployment readiness`
