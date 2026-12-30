> [!CAUTION]
> **DO NOT USE — LIVE TESTING IN PROGRESS (Updated: 2026-12-30 05:03 AM EST)** This repository is currently undergoing active live testing and deployment verification. Please wait until this notice is removed before cloning or installing.

# AccessRequestarr

Lightweight single-container PHP 8.2 Jellyfin media catalog browser and self-service access request portal with enforced first-time admin setup, clickable title details, self-caching local trailer streaming, one-click Jellyfin REST API user provisioning, and built-in Gmail STARTTLS SMTP notifications.

## Overview
**AccessRequestarr** lets you safely share a live, read-only view of your Jellyfin **Movies** and **TV Shows** libraries with friends or family without exposing your Jellyfin server directly or manually creating accounts. Visitors can browse your full uncollapsed library, filter by **Genre** and **`ALL | # | A–Z`**, click any title for full Jellyfin metadata and synopsis, watch local trailers in-browser (`▶`), and submit an access request with their preferred username, password, email address, and memo.

On your local network, the **Admin** button appears in the header (highlighted with a gold ring whenever pending requests are waiting) while staying completely hidden from external WAN visitors. Approving a request automatically provisions the user in Jellyfin via the REST API, wipes the temporary password from `data.json`, and emails login instructions via Gmail SMTP.

## Features
- **Enforced First-Time Admin Setup:** Blocks public access on initial boot until an administrator creates a password, verifies the Jellyfin connection (`/System/Info`), and configures Gmail STARTTLS SMTP settings.
- **Side-by-Side Movies & TV Shows Browser:**
  - Queries user-scoped uncollapsed items (`/Users/{adminId}/Items?CollapseBoxSetItems=false`) so every movie—including titles grouped inside Jellyfin Collections—matches your Jellyfin dashboard count.
  - Displays **Movies** and **TV Shows** side-by-side with bold inline `(N)` totals, a dynamic **All Genres** dropdown (`A–Z`), a shared real-time search input, a synchronized `ALL | # | A–Z` filter bar, and independent 15-per-page pagination.
- **Clickable Title Details Modal:** Clicking any Movie or TV Show title opens a dark-mode details modal showing the tagline, media badge, release year, content rating, community score, runtime, full genre list, studios, and Jellyfin plot overview.
- **Smart Self-Caching Local Trailer Player (`▶`):**
  - Automatically discovers local movie and TV show trailers (`*-trailer.*` and `trailers/*`, including Trailarr libraries) when `/media` is mounted read-only.
  - Inspects Matroska/WebM and MP4 binary track headers in pure PHP (zero external `ffprobe`/`ffmpeg` dependencies required) and caches results by `path|mtime|size` in `data.json` so incompatible codecs (`HEVC`, `EAC3`, `DTS`) stay hidden (`—`) while browser-playable trailers (`VP9`, `VP8`, `AV1`, `H.264` + `Opus`, `AAC`, `MP3`) stream instantly via `HTTP 206` byte-range requests.
- **Self-Service Access Request Modal:** Validates username format, password length, email syntax, memo presence, and duplicate pending requests before queuing.
- **IP-Gated Admin Tab (`Requests` | `Settings`):**
  - Automatically restricts **Admin** and **Logout** visibility and authentication endpoints to local LAN / loopback IPs (`192.168.x.x`, `10.x.x.x`, `172.16–31.x.x`, `127.0.0.1`), hiding admin controls from public port-forwarded visitors.
  - Highlights the header **Admin** button with an amber/gold ring and pending counter whenever new requests arrive.
  - Condenses the request approval queue (5 per page), Jellyfin/SMTP settings, and customizable email templates (`{username}`, `{email}`, `{memo}`, `{url}` with live router WAN IP resolution) into a dedicated tabbed Admin view.
- **One-Click Jellyfin Provisioning & Built-In Gmail SMTP:**
  - Creates approved users directly in Jellyfin (`POST /Users/New`) and immediately clears stored request passwords upon approval or denial.
  - Sends plain-text notifications over `smtp.gmail.com:587` (`STARTTLS`) using native PHP sockets (zero external Composer dependencies) with per-template **Test Email** buttons.
- **Built-In Changelog Viewer & GitHub Update Checker:** Includes a header **Changelog** modal backed by `CHANGELOG.md` and release update checks against `MoreBloodWine/AccessRequestarr`.

## Repository Structure
- `docker-compose.yml` — Service definition (`php:8.2-apache`, port `8098:80`, `128m` memory limit, read-only `/media` mount, `restart: unless-stopped`).
- `index.php` — Complete single-file PHP 8.2 backend, Jellyfin REST & HTTP 206 trailer streamer, pure-PHP binary codec detector, native STARTTLS SMTP client, and responsive dark-mode web UI.
- `CHANGELOG.md` — Release history and feature notes (`v1.0.0`).
- `LICENSE` — MIT License.
- `.gitignore` — Excludes runtime state (`data.json`) and local secrets from Git tracking.
- `screenshots/` — UI screenshots and ETH QR code assets.

## Quick Start
1. Clone the repository and initialize `data.json`:
   ```bash
   git clone https://github.com/MoreBloodWine/AccessRequestarr.git
   cd AccessRequestarr
   touch data.json && chmod 666 data.json
   ```
2. *(Optional — Local Trailer Playback)* Update the `/media:ro` host volume path (and UID/GID if needed for restricted media permissions) in `docker-compose.yml` to match your Jellyfin media root, then start the container:
   ```bash
   docker compose up -d
   ```
3. Open `http://<your-server-ip>:8098` from a device on your local network.
4. Complete the **First-Time Admin Setup** screen:
   - Create an **Admin Password** (minimum 6 characters).
   - Enter your **Jellyfin Server URL** (e.g., `http://192.168.1.35:8096`) and **Jellyfin Admin API Key** (*Jellyfin Dashboard -> API Keys*), then click **Test Jellyfin Connection**.
   - Enter your **Gmail Address** and 16-character **Google App Password**, then click **Send Test Email**.
   - Click **Complete Setup & Launch**.
5. *(Optional)* Forward external port `8098` to `<your-server-ip>:8098` so friends can browse your catalog, view title info, play trailers, and submit access requests while **Admin** and **Logout** remain hidden from public WAN IPs.

## Security Notes
- `data.json` is excluded via `.gitignore` so your admin password hash, Jellyfin API key, Google App Password, trailer cache, and user request history are never committed to GitHub.
- Temporary request passwords are purged from `data.json` immediately after an admin approves or denies a request.
- Trailer streaming (`?action=trailer&id=...`) only serves verified Jellyfin item paths indexed under `/media/`.

## Support
If **AccessRequestarr** is useful on your self-hosted media stack, please consider a donation (ETH):

![ETH QR Code](screenshots/eth-qr.png)

- **ETH:** `0x6005b62eFA83a46913Bc7D4C1Cc6617c1eFf3360`
