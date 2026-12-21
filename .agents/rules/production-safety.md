---
description: Mandatory production data-safety, public-repo secret protection, and dev->main branch rules.
---

# Production Safety & Public Repo Rules (MANDATORY)

The ERP is LIVE with REAL data. Never run or suggest `migrate:fresh`, `migrate:reset`, `db:wipe`, `truncate` or any data-deleting command for production. Every migration must be safe for existing data (new columns nullable or with a default; never drop/rename columns or tables or change types without asking me first). The repo is PUBLIC: never commit `.env`, passwords, keys or customer data. Run all tests before pushing to `main`. Work on `'dev'`; `'main'` is what goes live.
