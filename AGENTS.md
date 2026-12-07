# Project Rules & Cross-PC Continuity Guide (ErpQu)

Dokumen ini dibaca otomatis oleh Antigravity di setiap sesi dan setiap PC.

## 1. Kontinuitas Antar-PC (Wajib Dibaca Agent)

- **Saat Memulai Sesi Baru / Pindah PC:** Selalu baca file [`.agents/handover.md`](.agents/handover.md) terlebih dahulu untuk memahami konteks pembahasan terakhir, keputusan arsitektur, progres milestone, dan langkah selanjutnya.
- **Saat User Ingin Pindah PC / Menutup Sesi:** Gunakan skill `session-handover` (di `.agents/skills/session-handover/SKILL.md`) untuk memperbarui [`.agents/handover.md`](.agents/handover.md) sebelum di-*commit* dan di-*push* ke Git.
- **Perubahan Aturan Permanen:** Jika ada kesepakatan arsitektur baru yang bersifat permanen, catat langsung di dokumen `AGENTS.md` ini, bukan hanya di `handover.md`.

## 2. Profil & Arsitektur Project (`ErpQu`)

- **Deskripsi Singkat:** Platform Composable ERP generasi baru (menggabungkan modularitas komersial bergaya Odoo, *metadata & developer velocity* bergaya ERPNext, serta *enterprise governance & high-integrity ledger* bergaya SAP).
- **Pola Arsitektur:** *Dual-Engine Modular Monolith*
  - `contracts/` — Kontrak Protobuf/gRPC lintas bahasa (`Laravel <-> Rust`)
  - `database/` — Single-Owner SQL Migrations (`PostgreSQL 17` + Mandatory RLS + Partitioning)
  - `engines-rs/` — Rust Core Engines (GL Posting, FIFO/MovingAvg & Reposting, 3-Way Match, POS Sync)
  - `backend-laravel/` — `Laravel 12` + FrankenPHP/Octane (Kernel, Domain Modules, Auto-Bridges, Print/PDF)
  - `apps/` — `React 19` Web Admin, Offline-First Retail POS, & Expo Mobile
  - `deploy/` — Docker Compose & skrip inisialisasi infrastruktur

### Empat Aturan Besi Arsitektur ErpQu (Wajib Dipatuhi)
1. **Single Migration Owner:** Seluruh DDL database dikelola satu pintu di `database/migrations/`.
2. **Zero Cross-Module Coupling:** Modul sejajar di `backend-laravel/modules/*` dilarang saling meng-import. Integrasi otomatis terjadi di `backend-laravel/bridges/*` saat lisensi kedua modul aktif di `kernel.tenant_modules`.
3. **Single-Transaction Ledger Executor:** Laravel mengelola dokumen berstatus `DRAFT` hingga `APPROVED`. Saat dokumen di-`POST`/`SUBMIT`, **Rust Engine** mengeksekusi validasi, mutasi `stock_ledger_entries`, evaluasi *Account Determination Matrix*, penulisan `gl_entries`, dan perubahan status menjadi `POSTED` dalam **satu transaksi PostgreSQL atomik**.
4. **Fail-Closed Row-Level Security (RLS):** Runtime aplikasi berjalan menggunakan role *least-privilege* `erpqu_app` (`NOSUPERUSER NOBYPASSRLS`). Setiap transaksi wajib memanggil `SELECT kernel.set_rls_context(tenant_id, company_id, branch_id)`.

## 3. Konvensi Kode & Keamanan

- Ikuti standar PSR-12 untuk PHP/Laravel, idiomatik Rust (`clippy` bersih) untuk `engines-rs/`, dan TypeScript ketat untuk `apps/`.
- **Jangan pernah** menulis kredensial rahasia, API key, isi `.env`, `*.pem`, atau `*.key` ke dalam `AGENTS.md` maupun `.agents/handover.md`. Jika ada penambahan variabel environment baru, perbarui `.env.example` (tanpa nilai rahasia) dan catat nama variabelnya saja di bagian *Catatan Setup Antar-PC* pada `.agents/handover.md`.
