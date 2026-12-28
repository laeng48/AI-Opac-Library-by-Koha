# Changelog

All notable changes to **AI-Powered Library Discovery & Recommendation System (Next-Gen AI OPAC)** are documented in this file.

## [1.1.1] - 2026-12-28

### Added
- **Koha Item-Level Shelf Map Image Integration**:
  - Added `App\Services\KohaItemImageService` and `GET /api/v1/items/{item_id}/image` proxy with 7-day disk caching, 43-byte placeholder filtering, and SSRF-safe item URI (`952$u`) fallback.
  - Upgraded `GET /api/v1/books/{id}/shelf-map` to resolve real Koha item-level floor/shelf map images (`opac-image.pl?itemnumber=...`) into `koha_item_maps`.
  - Upgraded the **Shelf Map** card on Book Detail (`/books/{id}`) and mobile Call Number Slip (`/books/{id}/slip`) to display real Koha item map images with item switcher pills, click-to-zoom lightbox modal, and automatic fallback to the Interactive SVG Zone Map.
- **Zotero / Mendeley 1-Click Citation Detection (COinS + Bibliographic Meta Tags)**:
  - Added `App\Support\CoinsMetadata` generating OpenURL 1.0 COinS (`<span class="Z3988">`), Highwire Press (`citation_*`), and Dublin Core (`DC.*`) `<meta>` tags for Books, Serials/Journals, and Theses.
  - Embedded `<meta>` tags and COinS spans on Book Detail pages (`/books/{id}`), plus dynamic COinS injection with `ZoteroItemUpdated` event dispatch on Search Results (`/search`) and Shared Reading Lists (`/lists/{token}`).
- **QR Call Number Slip & Library Kiosk Mode**:
  - Added mobile-friendly & printable Call Number Slip view (`GET /books/{id}/slip`) displaying large Call Number with 1-tap copy, live shelf location, and real-time Koha availability.
  - Added **QR Call Number Slip Modal** on Book Detail pages (`/books/{id}`) generating scannable SVG QR codes linking directly to `/books/{id}/slip` with print and link-copy actions.
  - Added distraction-free **Library Kiosk Mode** (`GET /kiosk` & `?kiosk=1`) with touch-friendly search UI, top status bar, configurable inactivity auto-reset countdown (warning modal at 15s), automatic cart clear & session logout on timeout.
- **Smart Typo & Thai-English Keyboard Layout Fixer**:
  - Added `App\Support\SmartQueryHelper` with bidirectional Thai Kedmanee ↔ US QWERTY wrong-layout detection, academic Thai-English transliteration dictionary, and UTF-8 Levenshtein fuzzy "Did You Mean?" suggestions.
  - Integrated automatic layout/transliteration recovery into `GET /api/v1/search` (with `?exact=1` override) and `GET /api/v1/search/suggest`, plus an interactive correction & "Did You Mean?" banner on Search Results.
- **Batch Online Renewal & Patron Purchase Suggestions**:
  - Added `POST /api/v1/member/checkouts/renew-all` and a 1-click **"ต่ออายุทั้งหมด (Renew All)"** action on `/member/checkouts` with per-item Koha renewal results.
  - Added `database/migrations/007_purchase_suggestions.sql`, `PurchaseSuggestionRepository`, and `PurchaseSuggestionController` (`GET/POST/DELETE /api/v1/member/suggestions`, `GET /api/v1/suggestions/isbn-lookup` via OpenLibrary, and Admin RBAC `GET/PATCH /api/v1/admin/suggestions`).
  - Added Member Purchase Suggestion portal (`/member/suggestions`), Admin approval queue (`/admin/suggestions`), navigation links, and a direct **"เสนอซื้อหนังสือเล่มนี้เข้าห้องสมุด"** CTA on Zero-Results search screens.
- **Next-Gen Grounded AI Discovery Suite (Reading Pack, Book Comparator & Collection Gap Advisor)**:
  - **AI Reading Pack Generator** (`GET /ai-reading-pack`, `POST /api/v1/ai/reading-pack`): Curates 100% real catalog books from a research topic or Course Syllabus into 3 progressive tiers (Foundations → Core & Deep Dive → Applied & Research) with 1-click Save as Shareable Reading List, Add All to Cart, and Batch Citation Export.
  - **AI Book Comparator** (`POST /api/v1/ai/compare-books`): Side-by-side comparison modal right inside the Book Cart drawer (for 2–4 selected books) comparing difficulty level, scope, recency, strengths, and best-for recommendations.
  - **AI Collection Gap Advisor** (`POST /api/v1/admin/analytics/collection-gap-advisor`): Integrated into Admin Zero-Result Queries (`/admin/zero-results`) to cluster missed searches and pending purchase suggestions into prioritized acquisition recommendations for librarians.
- **Separate New Books & New Journals on Home Discovery Hub**:
  - Updated `GET /api/v1/discovery/hub` (`EngagementRepository::getNewArrivals` & `getNewJournals`) to cleanly separate new books (`new_arrivals`) from new journals/serials (`new_journals`, matching Koha serial item types and `serial_holdings` with latest issue badge).
  - Added dedicated **วารสารมาใหม่ (New Journals & Serials)** auto-scrolling carousel section on the Home page (`/`).

## [1.1.0] - 2026-12-25

### Added
- **System Update & Auto-Migration Manager (WordPress-Style)**:
  - Automatic update checker via GitHub Releases API (`laeng48/AI-Opac-Library-by-Koha`) with 6-hour caching and Admin sidebar notification badge.
  - Database Migration Runner (`schema_migrations`) with automatic bootstrap for existing installations and 1-click pending migration execution.
  - 1-Click Updater supporting both Git (`git fetch --tags` / `git pull --ff-only`) and GitHub Release ZIP packages while preserving `.env`, `web/storage/`, `data/`, and `ai-service/data/`.
  - Pre-flight environment checks, automatic database & code backup, Maintenance Mode (`web/storage/maintenance.flag`), rollback support, audit history (`system_update_logs`), and CLI updater (`web/scripts/opac_update_cli.php`).
- **OPAC Home & Dedicated Search Page**:
  - Dedicated `/search` results view with faceted filters and automatic redirect from Home search queries.
  - Full-width Discovery Hub showcase with **Recommended Reads** section and seamless scrollbar-free auto-scrolling carousels.

### Fixed
- **Koha Manual Sync**: Added automatic `/api/v1/items` + `/api/v1/biblios/{id}` fallback for Koha versions without `GET /api/v1/biblios`, plus OAI-PMH endpoint notice and web timeout protection.
- **Citation Generator Copy**: Fixed clipboard copy inside Bootstrap 5 modals on HTTP origins (APA 7th, MLA 9th, Chicago, IEEE).

---

## How to Publish a New Release on GitHub

1. Add any new database schema changes as a numbered SQL file in `database/migrations/` (e.g., `007_new_feature.sql`).
2. Update `version` and `released_at` in `version.json` and document changes in `CHANGELOG.md`.
3. Commit and push to `main`:
   ```bash
   git add -A
   git commit -m "Release v1.2.0"
   git push origin main
   ```
4. Create a **GitHub Release** tagged `v1.2.0` with the release notes. All installed OPAC instances will detect the update automatically in `/admin/system`.
