---
name: tj-deploy
description: Deploy Táborová jízda theme changes to stage and production, either mirrored (stage → main) or split (stage ahead with the next season, production gets only chosen fixes). Use whenever the user says "nasaď", asks to put a change on stage and/or production, or before any stage → main pull request.
---

# Deploy to stage and production

Read `AI-README.md` first. Ask before commit, push or deploy unless the user said "Ano, nasaď" (or named the environments). Release ZIPs come from `scripts/create-theme-release.ps1` (needs a clean tree: `git stash` unrelated work, build, `git stash pop`).

## 1. Pick the mode

Compare the branches first:

```powershell
git fetch -q origin main:main
git diff main stage --stat
git diff main stage -- theme/config/season.json
```

- **Mirror**: `stage` and `main` should end up identical (no next-season data on stage). Normal flow.
- **Split**: `stage` carries something production must not get yet, typically the next season in `theme/config/season.json` (year, title, `registration.status`, `externalSeasonKey`) and `theme/resources/css/season.css`. Production gets only the fixes the user names. If `season.json` differs between the branches, it is split; never open a stage → main PR then.

When unsure which one the user wants, ask (one question: both environments, or stage only / production only).

## 2. Mirror (stage → main)

1. Commit on `stage`, push.
2. `gh pr create --base main --head stage …`
3. Wait until CI really started, then watch it:
   `for i in $(seq 1 20); do n=$(gh pr checks N | wc -l); [ $n -gt 0 ] && break; sleep 6; done; gh pr checks N --watch`
4. `gh pr merge N --merge`, `git fetch -q origin main:main`.
5. Build both ZIPs: `-SourceBranch main` (production) and `-SourceBranch stage`.

## 3. Split (fix to both, season only on stage)

1. Commit the fix on `stage` as its own commit (nothing season-related in it), push. That commit is what goes to stage.
2. Branch from `main`: `git switch -c change/YYYY-MM-DD-<slug> main`, `git cherry-pick <fix commit>`, push, PR into `main` (say in the body that it is the fix only, without the stage season).
3. CI as above, merge, `git switch stage`, `git fetch -q origin main:main`.
4. Check `git show main:theme/config/season.json` still holds the production season.
5. Build `-SourceBranch main` and `-SourceBranch stage`.

A fix only for stage: commit and push `stage`, build only the stage ZIP. A fix only for production: branch from `main` as in step 2, without committing it to `stage` (cherry-pick it to `stage` later if stage needs it).

Keep fixes and season changes in separate commits, so any fix can be cherry-picked alone.

## 4. Season and the registration database

Stage and production share one external registration database (`tabory`, `prihlasky`). Every season in `season.json` must set `registration.externalSeasonKey` to its `tabory.id`; with `null` the newest row wins, so adding next year's row would switch production too. Add a new `tabory` row only after production is pinned to its own id. Test registrations sent from stage land in the real database: delete them afterwards in Seznam dětí.

## 5. Ending the split

When the user wants the next season live on production: mirror (stage → main PR). Before that, confirm that `season.json` on stage is what production should show (title, dates, price, registration state, key).

## 6. After upload

The user uploads the ZIPs and says "Nahráno, zkontroluj". Verify in the browser:
- production: `https://taborovajizda.cz/` and `/wp-content/themes/taborovajizda/config/season.json`;
- stage: `https://taborovajizda.cz/test/`; stage pages need `index.php` in the URL (`/test/index.php/e-prihlaska/`), `/test/e-prihlaska/` redirects to production.
On production only look; opening a mail in Pošta marks it read, saving or sending is off limits during checks.
