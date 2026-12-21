---
description: Keep cross-device Antigravity project memory synchronized via PROJECT_MEMORY.md and Git.
---

> **PRODUCTION RULES:** The ERP is LIVE with REAL data. Never run or suggest `migrate:fresh`, `migrate:reset`, `db:wipe`, `truncate` or any data-deleting command for production. Every migration must be safe for existing data (new columns nullable or with a default; never drop/rename columns or tables or change types without asking me first). The repo is PUBLIC: never commit `.env`, passwords, keys or customer data. Run all tests before pushing to `main`. Work on `'dev'`; `'main'` is what goes live.

# Cross-Device Living Memory Rule

1. At the start of any new conversation or task in this repository, read `PROJECT_MEMORY.md` to restore complete context (roles, order/QC/delivery workflow, money/stock invariants, notifications, performance pipeline, and verification status).
2. Whenever you implement a feature, fix a bug, add a migration, or change workflows/deployment config, update `PROJECT_MEMORY.md` with concise, verified facts (exact file paths, migration names, test counts, and dates in `Asia/Dhaka`).
3. Never rely on unverified chat assumptions across devices — verify symbol names, routes, and passing test counts directly from files and command outputs before recording them in `PROJECT_MEMORY.md`.
