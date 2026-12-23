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

### Season 2027 on production (prepared 8. 12. 2026, not launched)

The split is merged: PR #32 made `main` identical to `stage` (season 2027, camp 9, `registration.status` `open`, binding reservation). Production still runs the 2026 theme. `main` is 2027, so a production fix before the launch goes on a branch from the 2026 production commit (cherry-pick from `stage`, keep only the fix, keep the 2026 look) and its ZIP is built from that branch with a scratch copy of the release script that accepts any local branch. Last one: `change/2026-12-09-poradi-lidi-prod` (team order), ZIP `releases/taborovajizda-theme-prod2026-2026-12-09-de73eb88.zip` (team order by the first role), on production since 9. 12. 2026 and now the rollback (before it, `releases/taborovajizda-theme-main-2026-12-06-b7896a13.zip`). The launch must also bring the team order: it is on `stage`, so mirroring stage → main carries it. Uploading a `main` ZIP opens the 2027 registrations at once, so it happens only on the user's explicit request (planned with the announced start of registrations, 24. 12. 2026). Launch day:

1. **Branches still mirrored:** `git fetch -q origin; git diff origin/main stage --stat` is empty. If stage got more commits, mirror again (section 2) before building.
2. **The user backs up production** (Backup Migration plugin) and keeps the rollback ZIP above.
3. **Test registrations from stage:** they sit in the real database under camp 9. The user deletes them in Seznam dětí before the launch.
4. **Build:** `.\scripts\create-theme-release.ps1 -SourceBranch main`; report the ZIP, commit and SHA-256.
5. **Upload** it on production as in section 6.
6. **Content:** nothing left. Page 289 (the reservation texts, `$tj-migrate-content`) went to production on 8. 12. 2026, ahead of the theme; any content changed later goes per `$tj-migrate-content`.
7. **Production mail settings, look only** (each environment keeps its own): Pošta → Po přihlášce has `{platba}` in the saved text; Platba has „Posílat platbu“ off, so the season's reservation applies, and its „Když je platba vypnutá“ text speaks about the reservation (compare with stage). Change nothing without the user's request.
8. **Verify** (section 6): homepage shows 2027; `/wp-content/themes/taborovajizda/config/season.json` has year 2027, status `open`, key `9`; `/e-prihlaska/` shows the note „Letos formou závazné rezervace“ and the form; Informace pro rodiče has the reservation texts. Do not send a registration on production unless the user does a real one.
9. **Afterwards:** update the status line of this section.

Rollback: upload the previous `main` ZIP. Page 289 can stay: its texts fit the 2026 theme too.

## 6. Upload and check: Claude does it in the user's Chrome

The user wants nothing done by hand: Claude uploads, runs content scripts, clears caches and checks, through Claude in Chrome (`mcp__claude-in-chrome__*`, the user's own Chrome, already signed in to both admins). "Nasaď" (or naming the environments) is the go-ahead for all of it, production included; the season split rules above still decide which ZIP goes where.

1. Open a new tab: `https://taborovajizda.cz/test/wp-admin/theme-install.php?upload` (stage) or `https://taborovajizda.cz/wp-admin/theme-install.php?upload` (production).
2. `find` the file input "ZIP soubor šablony" and `file_upload` the ZIP (absolute path in `releases/`). Do not click the input: it opens a native picker.
3. With `javascript_tool`: check `#themezip` holds the expected file name and the path is the expected environment, enable `#install-theme-submit` and click it.
4. On the "Tato verze již byla nainstalována" page check the file name again and go to the href of the link „Nahradit nainstalované nahraným“. Wait until „Šablona byla úspěšně aktualizována.“
5. Content changes (console scripts in `$tj-migrate-content`, title fixes …): run them with `javascript_tool` in the admin tab. Never let a script call `window.confirm`/`alert`: a dialog freezes the extension. Strip the confirm, print the planned changes, save, read back.
6. Production only: from the Nástěnka (`/wp-admin/`, not from the upload page, where the purge link re-opens the expired install link) click „LiteSpeed Cache – Vyprázdnit mezipaměť“ in the admin bar, then „Smazat soubory cache Super Cache“.
7. Check with `javascript_tool` `fetch` (`cache: 'no-store'`): production with `credentials: 'omit'` (what visitors get), stage with the session (WP Staging shows a login wall otherwise). Homepage season and the changed part, `/e-prihlaska/`, `/informace-pro-rodice/`, `/kuchyne/` load with 200 and no PHP error; production `/wp-content/themes/taborovajizda/config/season.json` has the expected year. Stage pages need `index.php` in the URL (`/test/index.php/e-prihlaska/`).
8. Close the tabs Claude opened and report what was uploaded and checked, with the rollback ZIP.

On production only look beyond the change: opening a mail in Pošta marks it read, saving or sending other things is off limits. If Chrome is not connected or a site is not allowed, say so and wait; do not fall back to asking the user to upload.
