# Changelog

## v1.0.0 (2026-12-30)
- **Initial Release:** Lightweight single-container PHP 8.2 Jellyfin media catalog browser and self-service access request portal (`AccessRequestarr`).
- **Enforced First-Time Admin Setup:** Locks the public catalog and request form until an administrator creates a password, verifies the Jellyfin Server URL & API Key (`/System/Info`), and configures Gmail STARTTLS SMTP credentials.
- **Side-by-Side Jellyfin Media Library & Dynamic Genre Filter:** Displays uncollapsed **Movies** (`CollapseBoxSetItems=false`) and **TV Shows** side-by-side with bold inline `(N)` totals, a dynamic **All Genres** dropdown (`A–Z`), a shared real-time search bar, a synchronized `ALL | # | A–Z` quick-filter bar, and independent 15-per-page pagination.
- **Clickable Title Details Modal:** Clicking any Movie or TV Show title opens a dark-mode info modal with its tagline, year, content rating, community rating, runtime, genres, studios, and Jellyfin plot synopsis.
- **Self-Caching Local Trailer Player (`▶`):** Automatically discovers local Movie and TV Show trailers (`*-trailer.*` and `trailers/*`), inspects MKV/WebM and MP4 binary codec headers in pure PHP (`path|mtime|size` cached in `data.json`) so unsupported codecs stay hidden (`—`), and streams browser-playable trailers with full `HTTP 206` byte-range seeking.
- **Self-Service Access Request Portal:** Lets prospective viewers submit a desired Jellyfin username, password, email address, and access memo without leaving or altering the main portal URL.
- **Local-Network-Gated Admin Console:** Automatically hides the **Admin** and **Logout** buttons from public WAN visitors while displaying an amber pending-request ring (`Admin (N)`) on the LAN and condensing **Requests** and **Settings** into a dedicated tabbed Admin view.
- **One-Click Jellyfin Provisioning & Gmail SMTP Notifications:** Creates approved Jellyfin user accounts directly via `POST /Users/New`, purges plaintext request passwords immediately upon approval or denial, and dispatches customizable template emails (`{username}`, `{email}`, `{memo}`, `{url}`) over `smtp.gmail.com:587` (`STARTTLS`) with per-template **Test Email** checks.
- **In-App Changelog & GitHub Release Updater:** Adds a header **Changelog** modal backed by `CHANGELOG.md` and release update checks against `MoreBloodWine/AccessRequestarr`.
