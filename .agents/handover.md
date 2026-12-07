# Session Handover & Progress Log — ErpQu

> File ini berfungsi sebagai jembatan konteks percakapan Antigravity saat berpindah PC melalui Git.

## Status Terakhir
- **Terakhir Diperbarui:** 2026-12-07
- **Lingkungan Aktif:** WSL2 (`archlinux` — `/home/rus/projects/erpQu`, `networkingMode=mirrored`)
- **Ringkasan Kondisi Saat Ini:** Sistem kontinuitas konteks & handover antar-PC (`AGENTS.md`, `.agents/handover.md`, dan skill `session-handover`) telah dipasang di root project `erpQu` dan disesuaikan dengan arsitektur *Dual-Engine Modular Monolith* ErpQu.

---

## Keputusan & Pembahasan Penting
- Kontinuitas sesi Antigravity antar-PC dikelola melalui Git menggunakan `AGENTS.md` (aturan & arsitektur permanen) serta `.agents/handover.md` (status sesi & serah-terima progres).
- Pengembangan di Windows disarankan terhubung langsung ke distro WSL `archlinux` (`/home/rus/projects/erpQu`) melalui Remote WSL / `agy` CLI di WSL, dengan `networkingMode=mirrored` aktif.

---

## Pekerjaan yang Sudah Selesai
- [x] Memasang `AGENTS.md` dengan profil dan Empat Aturan Besi Arsitektur ErpQu.
- [x] Memasang `.agents/handover.md` untuk pencatatan progres lintas PC.
- [x] Memasang skill `.agents/skills/session-handover/SKILL.md` untuk otomasi serah-terima sesi.
- [x] Memverifikasi `networkingMode=mirrored` aktif pada WSL2 (`archlinux`).

---

## Sedang Dikerjakan / Langkah Selanjutnya (Next Steps)
- [ ] Buka workspace `/home/rus/projects/erpQu` langsung di dalam koneksi WSL (`archlinux`) pada Antigravity.
- [ ] Lanjutkan pengerjaan Milestone aktif `erpQu` dan jalankan update *handover* sebelum *commit* & *push* saat hendak berpindah PC.

---

## Catatan Setup & Sinkronisasi Lingkungan di PC Baru
*(Catat hal yang perlu dijalankan manual setelah `git pull` di PC lain, karena tidak ikut ter-commit di Git)*
- **Docker / Infrastruktur:** `cp .env.example .env` (bila belum ada), lalu `docker compose -f deploy/docker-compose.dev.yml --env-file .env up -d`
- **Database Migration & RLS:** `./deploy/scripts/migrate-and-verify.sh`
- **Composer / Cargo / NPM:** *(Catat perubahan dependency baru di sini sebelum pindah PC)*
- **Variabel `.env` Baru (cek `.env.example`):** *(Belum ada perubahan baru)*
