# Session Handover & Progress Log — ErpQu

> File ini berfungsi sebagai jembatan konteks percakapan Antigravity saat berpindah PC melalui Git.

## Status Terakhir
- **Terakhir Diperbarui:** 2026-12-08
- **Lingkungan Aktif:** Linux (`/home/rus/Projects/erpQu-laravel`) — Docker Compose (`erpqu-postgres` PG17, `erpqu-redis` Redis 7, `erpqu-nats` NATS 2.10 JetStream, `erpqu-laravel` FrankenPHP v1.14 / PHP 8.4)
- **Milestone Aktif:** **Audit & Remediasi Enterprise Fase P0 → P1 → P2 → P3 — 100% SELESAI & TERVERIFIKASI**
- **Kondisi Terkini per Komponen:**
  - `contracts/` — Kontrak Protobuf/gRPC (`gl_engine.proto`, `stock_engine.proto`) sinkron 1:1 dengan HTTP-RPC internal (`engine-daemon`).
  - `database/` — 14 migrasi tunggal (`0001`–`0935`), 5/5 gerbang Fail-Closed RLS + 100% Append-Only Immutability (`assert_rls_coverage.sql`), constraint anti-overlap periode akuntansi (`btree_gist`), partisi bulanan otomatis 18 bulan ke depan, & akun PSAK Realized FX Gain/Loss (`710100`).
  - `engines-rs/` — Rust Core Engines (`erpqu-gl-engine`, `erpqu-stock-engine`, `erpqu-p2p-matcher`, `engine-daemon`, `pos-sync-gateway`) bersih `cargo clippy -- -D warnings`, 8/8 tes Rust live PG17 lulus (termasuk konkurensi stok, FIFO backdated repost, cross-tenant RLS probe, & Realized FX), plus NATS Outbox Relay & Prometheus `/metrics`.
  - `backend-laravel/` — Laravel 12 + Native FrankenPHP Worker Mode (`public/frankenphp-worker.php`), Twig Sandbox Print Engine, Multi-Company/Branch RBAC fail-closed, Domain Exception Hierarchy (`422`/`409`/`403`), Pagination standar, Immutable Audit Trail, OpenAPI 3.1 (`/api/v1/openapi.json`), Telemetry `X-Request-Id`, Readiness Probe (`/api/v1/health`), & `/api/v1/metrics`. Pint PSR-12 **62/62 PASS**, PHPUnit **335 assertions, 0 failures**.
  - `apps/` — `apps/web-admin` termodularisasi penuh (`src/features/*` dengan CRUD, 1-Click Auto-Bridge, Company/Branch Switcher, Dynamic Custom Fields, Twig Sandbox Preview, & Audit Trail); `apps/pos-terminal` menjadi true Offline-First PWA (Service Worker, Web Manifest, IndexedDB anti race-condition, fixed-point money, pajak dinamis, Multi-Tender Split Payment, & Shift Settlement). Keduanya lulus `tsc -b && vite build`.
  - `deploy/` & `.github/` — Production Dockerfiles (`laravel.prod`, `engines-rs.prod`, `frontend.prod`), `Caddyfile.prod`, `opcache-prod.ini`, `nginx/spa.conf`, `docker-compose.prod.yml`, skrip `rollover-partitions.sh`, `backup-db.sh`, `verify-backup-restore.sh`, dan 4-gate GitHub Actions CI (`.github/workflows/ci.yml`).

---

## Keputusan & Pembahasan Penting
- Seluruh keputusan arsitektur permanen (#1–#8) telah dikunci dan dicatat di [`AGENTS.md`](../AGENTS.md):
  1. Single Migration Owner (`database/migrations/` saja; migrasi default Laravel telah dihapus).
  2. Zero Cross-Module Coupling (dijaga `ZeroCrossModuleCouplingTest` mencakup `modules/`, `bridges/`, & `platform/`).
  3. Single-Transaction Rust Ledger Executor (Stock, Invoice, Payment, Landed Cost, & POS Sync seluruhnya atomik di Rust).
  4. Fail-Closed Row-Level Security (`erpqu_app` `NOBYPASSRLS`, transaction-local `TenantDb::transaction()`).
  5. Sandboxed Studio Print Designer (Twig Sandbox `twig/twig` + `SecurityPolicy`, nol `Blade::render()`).
  6. Transport Kanonikal Laravel ↔ Rust: HTTP-RPC internal (`engine-daemon:50052`) sinkron 1:1 dengan Protobuf gRPC (`:50051`).
  7. 100% Append-Only Immutable Ledger (`REVOKE UPDATE, DELETE` + trigger pada `gl_entries`, `stock_ledger_entries`, `audit_logs`).
  8. Nol `env()` di luar `config/*.php` (termasuk `routes/console.php` melalui `config/erpqu.php`) & Multi-Company/Branch RBAC fail-closed.
- **Native FrankenPHP Worker Mode:** Menggunakan `backend-laravel/public/frankenphp-worker.php` + `deploy/Caddyfile.prod` (tanpa bergantung pada paket pihak ketiga tambahan) dengan reset eksplisit `TenantContext` dan `forgetScopedInstances()` di blok `finally` setiap request.
- **Multi-Currency Realized FX (PSAK 10 / IAS 21):** `post_payment_in_tx` melunasi AR/AP Control menggunakan kurs historis invoice asal dan membukukan selisih kurs otomatis ke `FX_GAIN_LOSS` (COA `710100`) agar rekonsiliasi sub-ledger vs GL selalu `0.0000`.
- **Determinisme Build:** `engines-rs/Cargo.lock` dilacak di Git; `*.tsbuildinfo` diabaikan melalui `.gitignore`.

---

## Pekerjaan yang Sudah Selesai
- [x] **Fase P0 (Security & Blocker Fixes):** Tutup SSTI/RCE dengan Twig Sandbox (`PrintTemplateEngine`), perbaiki bug migration runner `migrate-and-verify.sh`, sentralisasi `config/erpqu.php` + fail-fast secret validation, implementasi Multi-Company/Branch RBAC & `RequirePermissionMiddleware` (`0900`), rate limiting login, dan bungkus seluruh multi-write/lock ke `TenantDb::transaction()`.
- [x] **Fase P1 (Financial & Ledger Integrity):** Migrasi `0910` (append-only immutability, FIFO consumption audit, partial unique indexes, 48 partisi), atomic single-tx Rust executor untuk Invoice/Payment/Landed Cost, perbaikan FIFO layer restoration & COGS repost, perbaikan 3-Way Match UoM/diskon/non-item bypass, perbaikan POS Shift Settlement (refund & multi-tender), serta tes `p1_ledger_integrity.rs` & `LiveP1LedgerIntegrityTest.php`.
- [x] **Fase P2 (Platform Completeness & UX):** Domain Exception Hierarchy (`422`/`409`/`403`), Pagination standar, `AuditLogger` + `0920` (`kernel.audit.read`), OpenAPI 3.1 (`/api/v1/openapi.json`), Fail-Closed RLS Outbox Relay → NATS JetStream (`outbox_relay.rs`), upgrade `apps/pos-terminal` ke Offline-First PWA + IndexedDB + Multi-Tender + Shift Settle, modularisasi penuh `apps/web-admin` (`src/features/*`), & `LiveP2PlatformAndUxTest.php`.
- [x] **Fase P3 (Enterprise Production Readiness):** Tracing `X-Request-Id`, `/api/v1/health`, Prometheus `/metrics` (Laravel + Rust), migrasi `0930` (anti-overlap `btree_gist` & partition rollover) & `0935` (Realized FX Gain/Loss `710100`), skrip backup/restore terverifikasi RLS, FrankenPHP Worker Mode + Production Dockerfiles & `docker-compose.prod.yml`, GitHub Actions CI (`.github/workflows/ci.yml`), serta tes konkurensi & FX (`p3_concurrency_and_fx.rs`, `LiveP3ProductionReadinessTest.php`).

---

## Sedang Dikerjakan / Langkah Selanjutnya (Next Steps)
Seluruh fase remediasi P0–P3 sudah tuntas. Opsi pengembangan Wave 2 berikutnya yang siap dipilih user:
- [ ] **Deploy & Uji Staging Produksi:** Uji `docker compose -f deploy/docker-compose.prod.yml up --build` dengan `.env.prod` (secret produksi acak min 32 karakter) untuk memverifikasi seluruh container produksi secara live.
- [ ] **Aplikasi Mobile (`apps/mobile-expo`):** Inisialisasi aplikasi Expo React Native (Sales Force / Approval Mobile / Warehouse Barcode Scanner) yang terhubung ke kontrak OpenAPI 3.1 `/api/v1/*`.
- [ ] **Kepatuhan Pajak Indonesia & Wave 2 Modules:** Export CSV/XML e-Faktur / CoreTax dari `invoicing.invoices`, modul `Manufacturing / BOM`, `HR & Payroll (PPh 21 TER / BPJS)`, atau `Multi-Warehouse Transfer Automation`.
- [ ] **User & Role Management UI:** Tambahkan halaman manajemen user, role, dan `user_role_scopes` di `apps/web-admin/src/features/studio/`.

---

## Catatan Setup & Sinkronisasi Lingkungan di PC Baru
*(Jalankan langkah berikut setelah `git pull` di PC lain)*
1. **Environment & Infrastruktur:**
   - Salin `.env.example` ke `.env` (jika belum ada) dan pastikan variabel baru berikut telah ada di `.env` (isi nilai sesuai lingkungan lokal, jangan commit `.env`):
     - `ENGINE_HTTP_RPC_TIMEOUT`, `POS_GATEWAY_TIMEOUT`
     - `JWT_SECRET`, `JWT_EXPIRY_HOURS`, `ERPQU_ALLOW_DEV_SECRETS`, `ERPQU_LOGIN_RATE_LIMIT`
     - `FRANKENPHP_WORKERS`, `FRANKENPHP_NUM_THREADS`, `ERPQU_WORKER_MAX_REQUESTS`
     - `WEB_ADMIN_PORT`, `POS_TERMINAL_PORT`, `PUBLIC_POS_URL`
   - Jalankan container dev: `docker compose -f deploy/docker-compose.dev.yml --env-file .env up -d`
2. **Database Migrations, Seeds & RLS Audit:**
   - `./deploy/scripts/migrate-and-verify.sh` (menerapkan `0001`–`0935`, menyinkronkan seed helper `001_indonesia_retail_dist_preset.sql`, dan memverifikasi 5/5 gerbang RLS & Immutability).
3. **Backend PHP / Composer (Dependensi baru: `twig/twig`):**
   - `docker exec erpqu-laravel composer install --no-interaction`
4. **Rust Core Engines (`engines-rs/Cargo.lock` kini terlacak di Git):**
   - `(cd engines-rs && cargo build --bins)`
5. **Frontend Web Admin & POS PWA:**
   - `(cd apps/web-admin && npm install && npm run build)`
   - `(cd apps/pos-terminal && npm install && npm run build)`
6. **Verifikasi Penuh 1-Perintah:**
   - `./deploy/scripts/verify-all.sh`
