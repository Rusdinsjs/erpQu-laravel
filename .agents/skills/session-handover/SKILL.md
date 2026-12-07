---
name: session-handover
description: >-
  Saves or resumes cross-PC project context and session progress using .agents/handover.md and AGENTS.md.
  Use this skill when the user wants to switch PCs, wrap up a coding session, save handover notes ("simpan progres",
  "update handover", "mau pindah PC"), or resume work on another PC ("lanjutkan progres", "lanjut dari PC sebelumnya").
---

# Session Handover Workflow (Cross-PC Continuity)

Gunakan prosedur ini untuk menjaga kesinambungan pembahasan dan pekerjaan `erpQu` saat user berpindah antar PC.

## Mode A: Sebelum Pindah PC (Simpan Konteks / Update Handover)

1. **Periksa Perubahan Project:**
   - Cek file apa saja yang telah dibuat atau diubah selama sesi ini (gunakan `git status` dan `git diff` bila Git aktif).
2. **Perbarui Aturan Permanen (Bila Ada):**
   - Jika dalam sesi ini ada keputusan arsitektur baru, perubahan kontrak `contracts/`, skema RLS baru, atau konvensi permanen, perbarui [AGENTS.md](../../../AGENTS.md).
3. **Perbarui `.agents/handover.md`:**
   - Perbarui [handover.md](../../handover.md) secara ringkas, akurat, dan mutakhir mencakup:
     - **Status Terakhir:** Tanggal, milestone aktif, & kondisi terkini komponen (`contracts/`, `database/`, `engines-rs/`, `backend-laravel/`, `apps/`, `deploy/`).
     - **Keputusan & Pembahasan Penting:** Poin diskusi penting yang disepakati bersama user agar tidak perlu diulang di PC lain.
     - **Pekerjaan yang Sudah Selesai:** Checklist fitur/modul/migrasi yang sudah beres.
     - **Sedang Dikerjakan / Langkah Selanjutnya:** Instruksi spesifik tentang apa yang harus langsung dilanjutkan di PC berikutnya (sertakan path file terkait).
     - **Catatan Setup di PC Baru:** Beri tahu apakah di PC tujuan perlu menjalankan ulang Docker Compose, `./deploy/scripts/migrate-and-verify.sh`, `composer install`, `cargo build`, `npm install`, atau menambahkan key baru dari `.env.example` ke `.env`.
4. **Verifikasi Keamanan & Git:**
   - Pastikan **tidak ada** password, token, kunci privat (`*.pem`/`*.key`), atau isi `.env` rahasia yang tertulis di `handover.md` atau `AGENTS.md`.
   - Ingatkan (atau bantu jika diminta) user untuk melakukan `git add`, `git commit`, dan `git push`.

## Mode B: Saat Baru Pindah ke PC Lain (Lanjutkan Sesi)

1. **Baca Konteks:**
   - Baca [AGENTS.md](../../../AGENTS.md) dan [handover.md](../../handover.md).
2. **Cek Sinkronisasi Lingkungan Lokal:**
   - Lihat bagian **Catatan Setup & Sinkronisasi Lingkungan di PC Baru** di `handover.md`. Ingatkan atau bantu jalankan langkah sinkronisasi lokal bila diperlukan (seperti container Docker, migrasi SQL/RLS, Composer/Cargo/NPM, atau variabel `.env` baru).
3. **Konfirmasi & Lanjutkan:**
   - Sampaikan ringkasan singkat (3-5 poin) mengenai posisi terakhir pekerjaan dan tanyakan konfirmasi untuk langsung mengeksekusi item pertama pada **Langkah Selanjutnya**.
