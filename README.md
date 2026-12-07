# ErpQu — Composable Enterprise Resource Planning

**ErpQu** adalah platform ERP modular generasi baru yang menggabungkan tiga kekuatan utama:
1. **Odoo DNA (Commercial Modularity):** Penjualan modul secara *a la carte* (*plug-and-play*) dengan **Auto-Bridge Modules** tanpa *cross-module coupling* dan pemisahan `Invoicing (Lite)` dari `Accounting (Full FI/CO)`.
2. **ERPNext DNA (Metadata & Developer Velocity):** Siklus dokumen standar (`Draft → Submitted → Posted → Cancelled`), *Custom Fields* berbasis `JSONB` metadata, *Dynamic Approval Matrix*, dan *HTML/Blade Print Designer*.
3. **SAP DNA (Enterprise Governance & High-Integrity Ledger):** Hierarki organisasi penuh (`Tenant → Company → Branch/Store → Warehouse → Storage Location`), pemisahan FI/CO, *3-Way Matching*, dan **Account Determination Matrix** yang dieksekusi oleh **Rust Core Engines**.

---

## Arsitektur "Dual-Engine Modular Monolith"

```text
erpQu/
├── contracts/          # Kontrak Protobuf/gRPC lintas bahasa (Laravel <-> Rust)
├── database/           # Single-Owner SQL Migrations (PostgreSQL 17 + Mandatory RLS + Partitioning)
├── engines-rs/         # Rust Core Engines (GL Posting, FIFO/MovingAvg & Reposting, 3-Way Match, POS Sync)
├── backend-laravel/    # Laravel 12 + FrankenPHP/Octane (Kernel, Domain Modules, Auto-Bridges, Print/PDF)
├── apps/               # React 19 Web Admin, Offline-First Retail POS, & Expo Mobile
└── deploy/             # Docker Compose & skrip inisialisasi infrastruktur
```

### Empat Aturan Besi Arsitektur ErpQu
1. **Single Migration Owner:** Seluruh DDL database dikelola satu pintu di `database/migrations/`.
2. **Zero Cross-Module Coupling:** Modul sejajar di `backend-laravel/modules/*` dilarang saling meng-import. Integrasi otomatis terjadi di `backend-laravel/bridges/*` saat lisensi kedua modul aktif di `kernel.tenant_modules`.
3. **Single-Transaction Ledger Executor:** Laravel mengelola dokumen berstatus `DRAFT` hingga `APPROVED`. Saat dokumen di-**POST/SUBMIT**, **Rust Engine** mengeksekusi validasi, mutasi `stock_ledger_entries`, evaluasi *Account Determination Matrix*, penulisan `gl_entries`, dan perubahan status menjadi `POSTED` di dalam **satu transaksi PostgreSQL atomik**.
4. **Fail-Closed Row-Level Security (RLS):** Runtime aplikasi berjalan menggunakan role *least-privilege* `erpqu_app` (`NOSUPERUSER NOBYPASSRLS`). Setiap transaksi wajib memanggil `SELECT kernel.set_rls_context(tenant_id, company_id, branch_id)`.

---

## Menjalankan Infrastruktur Development (Milestone 1)

1. Salin konfigurasi environment:
   ```bash
   cp .env.example .env
   ```
2. Nyalakan infrastruktur database, cache, dan event broker:
   ```bash
   docker compose -f deploy/docker-compose.dev.yml --env-file .env up -d
   ```
3. Jalankan migrasi database Gelombang 1 (`0001` s/d `0800`) dan verifikasi cakupan RLS:
   ```bash
   ./deploy/scripts/migrate-and-verify.sh
   ```
