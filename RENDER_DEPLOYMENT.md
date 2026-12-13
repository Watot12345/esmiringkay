# Deploying Emiringkay to Render (100% Free - $0)

You do **NOT** need to pay to deploy Emiringkay to Render. 

The previous configuration had `plan: starter` (Render's $7/mo tier). We have updated it to **`plan: free`** with embedded **SQLite**, so you can publish your app **completely free ($0/month)** with zero credit card charges.

---

## Why Render Asked for Payment Before
1. **Paid Plan in Blueprint**: The initial template had `plan: starter` ($7/mo) and a managed PostgreSQL database ($7/mo).
2. **Now Updated to 100% Free**: We changed `render.yaml` to **`plan: free`** and switched the database to lightweight **SQLite** stored inside the container. This eliminates the need for a separate paid database!

---

## 100% Free Deployment Options

### Option A: Manual Web Service (Easiest & Guaranteed Free - No Blueprint)

If Render asks for a credit card during Blueprint import, use this manual method which is guaranteed **Free ($0)** and never asks for payment:

1. Go to your [Render Dashboard](https://dashboard.render.com).
2. Click **New +** in the top right -> **Web Service**.
3. Connect your GitHub/GitLab repository (`esmiringkay`).
4. Fill in the basic settings:
   - **Name**: `emiringkay-web`
   - **Region**: **Singapore** (or closest to you)
   - **Branch**: `main`
   - **Language / Runtime**: Select **Docker** (it will automatically find the `Dockerfile`)
   - **Instance Type / Plan**: Select **Free ($0/month)**
5. Expand **Advanced** and set **Health Check Path**: `/up`
6. Add these Environment Variables:
   - `APP_NAME` = `Emiringkay`
   - `APP_ENV` = `production`
   - `APP_DEBUG` = `false`
   - `APP_KEY` = `<generate via php artisan key:generate --show>`
   - `DB_CONNECTION` = `sqlite`
   - `BROADCAST_CONNECTION` = `reverb`
   - `QUEUE_CONNECTION` = `database`
   - `SESSION_DRIVER` = `database`
   - `CACHE_STORE` = `database`
   - `REVERB_APP_ID` = `759439`
   - `REVERB_APP_KEY` = `<generate random string>`
   - `REVERB_APP_SECRET` = `<generate random secret>`
   - `REVERB_HOST` = `0.0.0.0`
   - `REVERB_PORT` = `8080`
   - `REVERB_SCHEME` = `http`
7. Click **Create Web Service**. It will build and go live for free at `https://<your-app>.onrender.com`.

---

### Option B: Using the Updated Free Blueprint
1. Commit and push the updated `render.yaml`:
   ```bash
   git push origin main
   ```
2. Go to **New +** -> **Blueprint** in Render.
3. Select your repository. Notice the plan is now **Free** and total monthly cost is **$0**.
4. Click **Apply**.

---

## Upgrading to Persistent Free Postgres + Redis + TURN (Recommended for Public Traffic)

SQLite resets whenever Render restarts or redeploys. To keep user accounts, Circle Keeps, DMs, and Plaza lounges permanently (and relay video across strict 4G/5G NATs), set these environment variables in your Render Dashboard:

1. **Persistent PostgreSQL** (Free tier on [Neon](https://neon.tech) or [Supabase](https://supabase.com)):
   - `DB_CONNECTION` = `pgsql`
   - `DATABASE_URL` = `postgresql://user:pass@host/db?sslmode=require`
2. **Fast Matchmaking & Presence Cache** (Free tier on [Upstash Redis](https://upstash.com)):
   - `CACHE_STORE` = `redis`
   - `REDIS_URL` = `rediss://default:pass@host:6379`
   - `REDIS_DB` = `0`
   - `REDIS_CACHE_DB` = `0` *(required for Upstash, which only supports DB 0)*
3. **Cross-Network Video Relay (TURN)** (Free tier on [Metered.ca](https://www.metered.ca/tools/openrelay/) or [Cloudflare Calls](https://developers.cloudflare.com/calls/)):
   - `TURN_URL` = `turn:your-turn-host:3478`
   - `TURN_SECRET` = `<your-turn-shared-secret>`
4. **Rotate Secrets:** Generate fresh `APP_KEY` (`php artisan key:generate --show`), `REVERB_APP_KEY`, and `REVERB_APP_SECRET` in Render's Environment tab (never commit them to `render.yaml`).
