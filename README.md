# Emiringkay

A real-time, cozy 1:1 & group stranger social app built with **Laravel 13**, **Inertia v3 + Vue 3**, **Tailwind CSS v4**, **Laravel Reverb**, and **WebRTC**.

### Live Site
**Visit Emiringkay live:** [https://emiringkay-web.onrender.com](https://emiringkay-web.onrender.com)

> *Note: Hosted on Render's free tier — the first visit after inactivity may take ~30–50 seconds while the container wakes up.*

---

## Features
- **Zero-Friction Anonymous Identity:** Instant random handle on arrival (with 🎲 Reroll) and optional Account Claiming inside Circle to save connections across devices.
- **1:1 Meet (Text, Omegle-Style Video, & Live Pixel Mask):** Real-time matchmaking by Vibe (`Chill`, `Vent`, `Play`, `Spark`, `Debate`) with automatic low-traffic vibe relaxation, 1-tap **Next Stranger** (`Esc` twice), and **Mutual Unmask**.
- **Interactive Live Rooms:** Full-bleed dual video, live floating emoji reactions (`🔥 😂 💜 ✨ 😮 👏`), live typing indicators, vibe-matched icebreakers, Doodle Board, Trivia Duel, Breathing Sync, and soft Web Audio chimes.
- **Circle (Mutual Keeps & Live DMs):** Mutual Keeps unlock private real-time 1:1 DMs over Reverb `PrivateChannel` with real online/offline presence.
- **Soft Night Plaza:** Host or join cozy group lounges (up to 8 peers), daily reflection prompts, and badges.

## Local Development
```bash
composer install
npm install
php artisan migrate
npm run build
```

Run the app + WebSocket server:
```bash
php artisan serve
php artisan reverb:start
```
Then open **`http://localhost:8000`** (use a Normal + Incognito window to test two real users side by side).

## Testing
```bash
php artisan test --compact
```

## Deployment
See [`RENDER_DEPLOYMENT.md`](RENDER_DEPLOYMENT.md) for free \$0 Render deployment and upgrading to persistent PostgreSQL, Redis, and TURN.
