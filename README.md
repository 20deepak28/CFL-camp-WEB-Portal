# CFL Camp Web Portal

A web portal for **PriyaSakhi Mahila Sangh** to plan, report and monitor Financial Literacy (CFL) camps across CFL centres. Field staff report camps with attendance and a photo from their phone; admins plan the camps, track who has reported, and export Excel reports.

Plain PHP + SQLite on the back end, a single-page HTML/JavaScript front end (Tailwind, Chart.js, SheetJS). There is no build step, and it installs as a PWA on phones.

## Features

**Field staff (Trainers and Block Coordinators)**
- See every camp of their own CFL: today's camps, pending reports, submitted/locked camps, and the next 7 days.
- Report a camp with status (Done / Cancelled / Postponed), attendees (M / F / Others), venue, touchpoint, topics, training method, co-trainers and a camera/gallery photo.
- A report must be filed within a 7-day window, after which the camp is locked until an admin reopens it. The first report wins; later corrections go through the CFL Admin.
- Unsaved entries are kept as a draft if the network drops.
- WhatsApp reminder to the team for overdue reports.
- "My Work" shows imported historical camps.

**CFL Admins (scoped to one CFL)**
- Publish and edit the plan, add, reschedule, cancel and reopen camps, and copy a month's plan to another month.
- Add trainers and Block Coordinators, reset PINs, change mobile numbers, deactivate accounts, and manage the CFL's villages.

**Head-office Admins**
- Everything above for all CFLs, plus a dashboard with filters (CFL, block, status, dates), KPIs, charts, an Action Centre (pending reports, calendar, WhatsApp shares) and CSV / Excel export with summaries.
- Upload a monthly or multi-month plan (.xlsx / .csv), with cleaning and validation before publishing.
- Import historical camp records, and a data check that fixes wrongly spelled CFL names.
- Manage all accounts: edit name, edit mobile, reset PIN, deactivate/reactivate, remove.
- The two main Admins (`ADMIN01`, `ADMIN02`) can additionally add head-office Admins and manage Admin accounts. They cannot be deactivated or removed.

Every change is written to an audit log.

## Roles

| Role | Sees | Can do |
|---|---|---|
| Trainer / Block Coordinator | Own CFL's camps | Report camps |
| CFL Admin | Own CFL only | Plan, report, manage own CFL's people and villages |
| Admin (head office) | All CFLs | Everything except managing Admin accounts |
| Main Admin (`ADMIN01`, `ADMIN02`) | All CFLs | Everything, including adding and managing Admins |

## Project structure

```
index.html          Whole front end (UI, dashboard, plan upload, exports)
api.php             JSON API: login, bootstrap, camps, plans, accounts, locations
config.php          Paths, report window (days), timezone, SQLite connection and CFL name cleanup
sw.js               Service worker (installable PWA; never caches API, uploads or data)
manifest.json       PWA manifest
.htaccess           Disables directory listing and blocks direct access to *.sqlite / *.db
icons/              icon-192.png, icon-512.png, apple-touch-icon.png
data/               SQLite database lives here (not in the repository)
uploads/            Camp photos (not in the repository)
roster_import.php   One-time roster import (self-deleting, admin only)
```

## Requirements

- PHP 8.0 or newer with the `pdo_sqlite` extension
- Apache (or any server that honours the `.htaccess` rules, or an equivalent rule)
- HTTPS

## Setup

1. Upload the files to a folder on the server, for example `/cfl/`.
2. Create `data/` and `uploads/` and make them writable by PHP (755 normally works, else 775).
3. Put your SQLite database at `data/cfl_camp.sqlite` (upload in **binary** mode). The portal adds the extra columns it needs automatically on first request.
4. Check that:
   - `/cfl/` shows the login page.
   - `/cfl/api.php?action=session` returns JSON.
   - `/cfl/data/cfl_camp.sqlite` returns **403**. If it downloads, fix this immediately.
5. Sign in as `ADMIN01`, then change the PIN from **My Profile**.

If login shows "Server error", check that `data/` and the database file are writable by PHP.

## Configuration

In `config.php`:

| Setting | Default | Meaning |
|---|---|---|
| `DB_PATH` | `data/cfl_camp.sqlite` | Database file |
| `UPLOAD_DIR` | `uploads/` | Camp photos |
| `REPORT_WINDOW_DAYS` | `7` | Days after a camp during which it can be reported |
| Timezone | `Asia/Kolkata` | Used for "today" and lock calculations |

The list of official CFL names is in `merge_cfl_spellings()` in `config.php` and in `ALL_CFLS` in `index.html`.

## Login

Staff sign in with their **10-digit mobile number** (or Login ID / username) and a **4-digit PIN**. PINs are stored hashed. After 5 wrong attempts a login is blocked for 15 minutes.

## Plan upload format

Upload an `.xlsx` (one sheet per block, with a "CFL center - NAME" line above the header) or a `.csv`. Rows are checked against the known CFLs. A spelling difference such as Ghattiya / Ghatiya is matched automatically, and a plan for another CFL is blocked. Duplicate camps (same CFL, date and village) are skipped. You can choose to add new camps only, or replace camps that have not been reported yet. Reported camps and photos are never changed.

## Security notes

- Never publish `data/`, `uploads/` or any `.sqlite` file. They contain staff names, mobile numbers and photos.
- Never publish files containing PINs, such as login sheets or `credentials.php`.
- Sessions use an HttpOnly, SameSite=Lax cookie (Secure over HTTPS). Every write request needs a CSRF token.
- Every query is parameterised, and all output is HTML-escaped. CSV export neutralises spreadsheet formulas.
- Delete one-time scripts (`roster_import.php` and similar) after use. They remove themselves when they succeed.

Suggested `.gitignore`:

```
data/
uploads/
*.sqlite
*.sqlite3
*.db
credentials.php
*PRIVATE*
```

## Backups

Before every update, download `data/` and `uploads/`. The one-time admin scripts also save a timestamped copy of the database in `data/` before changing anything.

## Updating

Replace `index.html`, `api.php` and `sw.js` (and `config.php` when it changed), then hard-refresh the browser with Ctrl+Shift+R, because the service worker caches the page shell.

## License

Internal tool for PriyaSakhi Mahila Sangh. Add a licence here if you make the repository public.
