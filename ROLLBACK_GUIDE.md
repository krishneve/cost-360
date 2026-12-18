# COST360 – Git Rollback Guide

## Current Release Reference

- **Branch:** `main` (`origin`: `https://github.com/krishneve/cost-360.git`)
- **Latest Commit:** `42f55db` — `fix(upload-centre): plant-scoped trial balance append, worksheet group toggle, and signed dynamic summary`
- **Previous Working Commit:** `250c792` — `feat(upload-centre): add group data identification and empty/total row exclusion`
- **Backup Tag on Previous Commit:** `backup-before-multiplant` (points to `250c792`)

---

## Option 1: Safe Rollback (Recommended for Shared Teams)

Creates a new commit that cleanly undoes `42f55db` and restores `250c792` without rewriting Git history:

```powershell
git checkout main
git pull origin main
git revert 42f55db --no-edit
git push origin main
```

Team members then simply run:
```powershell
git pull origin main
```

---

## Option 2: Hard Reset to Backup Tag

Resets `main` directly back to `250c792` (rewrites history on `origin/main`):

```powershell
git checkout main
git reset --hard backup-before-multiplant
git push --force origin main
```

---

## Verify Current Commit After Rollback

```powershell
git log -n 3 --oneline
```
