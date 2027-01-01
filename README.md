# SOSPet (ساس‌پت)

A Persian (RTL) web application for reporting, searching, and matching **lost**, **found**, and **adoption** pets in Iran.

## Tech Stack

- **Backend:** PHP 8.4 (`^8.3`), Laravel 13, Laravel Fortify (with 2FA support)
- **UI & Reactivity:** Livewire 4 (single-file `⚡` components), Flux UI v2, Alpine.js, Tailwind CSS v4
- **Maps:** Leaflet + Neshan Maps (`@neshan-maps-platform/leaflet`)
- **Build & Tooling:** Vite 8, SQLite (default local database), Pest 4, Laravel Pint, Laravel Boost

## Getting Started

1. Run the setup script (installs Composer/npm dependencies, creates `.env` if missing, generates `APP_KEY`, runs migrations, and builds frontend assets):

```bash
composer run setup
```

2. Configure Neshan Maps environment variables in `.env` (used in `resources/js/app.js` for map rendering and reverse geocoding):

```dotenv
VITE_NESHAN_MAP_API_KEY=
VITE_NESHAN_SERVICE_API_KEY=
```

3. Start the local dev stack (PHP server, queue listener, and Vite):

```bash
composer run dev
```

## Key Commands

| Task | Command |
| --- | --- |
| Run full checks (config clear, Pint check, Pest) | `composer run test` |
| Run tests directly | `php artisan test --compact` |
| Run a single test file | `php artisan test --compact tests/Feature/SeoTest.php` |
| Format modified PHP files | `vendor/bin/pint --dirty --format agent` |
| Build frontend assets | `npm run build` |
| Rebuild frontend in dev mode | `npm run dev` |

## Project Structure

- **Routes:** `routes/web.php` (public pages, listings, pet details, matching, admin panel, sitemap/robots), `routes/settings.php` (Fortify-backed profile/appearance/security settings)
- **Models:**
  - `app/Models/Pet.php` — lost/found/adoption listings, `slug` route binding, geolocation scopes (`withinRadiusKm`), resolution/visibility flags (`is_resolved`, `is_hidden`), SEO metadata, and cache flushing
  - `app/Models/PetImage.php` — pet photos served from `storage/`
  - `app/Models/User.php` — `first_name`, `last_name`, `mobile`, `role` (`admin` / user)
- **Admin Panel (`/admin`):** guarded by `app/Http/Middleware/EnsureUserIsAdmin.php` with Livewire pages under `resources/views/pages/admin/` (`dashboard`, `users`, `pets`, `seo`)
- **SEO & Settings:**
  - `app/Support/Seo/SeoManager.php` — titles, meta descriptions, canonicals, `robots`, Open Graph, JSON-LD
  - `app/Support/Seo/SitemapBuilder.php` & `app/Http/Controllers/SitemapController.php` — version-cached XML sitemap index split into pages, locations, and chunked pets (5,000/page)
  - `app/Support/Settings/SettingsRepository.php` — cached JSON key-value DB settings store
- **Livewire Components:** single-file `⚡` components under `resources/views/components/` (`home`, `pet-listings`, `pet-details`, `match-pets`, `report-pet`, `user-profile`, `auth-modal`) and `resources/views/pages/`
- **Tests:** Pest feature tests in `tests/Feature/` (`MatchPetsTest`, `PublicPagesTest`, `ReportEditTest`, `SeoTest`, `Admin/AdminPanelTest`, `Admin/AdminSeoTest`, plus auth/settings suites)

## Development Notes

- **OTP Auth (stubbed):** Login/registration uses the mobile-number OTP modal (`resources/views/components/⚡auth-modal.blade.php`) with a hardcoded test code `1234` until an SMS gateway is wired up.
- **Debug Route:** `routes/web.php` currently exposes `/temp-test` (disallowed in `/robots.txt`).
- **Laravel Boost:** `.agents/mcp_config.json` and `boost.json` configure Laravel Boost for AI assistants (`php artisan boost:mcp`).
