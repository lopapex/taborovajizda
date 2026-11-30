---
name: tj-new-season
description: Prepare a new Táborová jízda camp season in Git by updating validated season data, checking yearly references, and coordinating the visual brief. Use when starting or revising the next annual camp theme.
---

# Prepare a new camp season

Read `AI-README.md` and treat Git as the source of truth for active season data and visuals.

1. Inspect `theme/config/season.json`, including `contactEmail`, `theme/theme.json`, current season assets, the branch, and Git status.
2. Ask only for missing facts that cannot be inferred: year, slug, public title, confirmed dates, price, registration state, optional manually maintained remaining-place count, external database season key, and visual brief. Never invent them. Use `null` when the remaining-place count should not be displayed.
3. Use `scripts/new-season.ps1` without `-Apply` to preview changes. Show the proposed branch, configuration, fixed `hero.jpg` path, and references to the previous year.
4. Before `-Apply`, require confirmation. The script refuses a dirty tree and creates `season/<year>-<slug>` when run from `main`.
5. Replace `theme/resources/assets/season/hero.jpg`, rename the `.season-<year>` accent class in `season.css`, update active design tokens in `theme/theme.json`, and keep only annual effects in `theme/resources/css/season.css`. Asset paths do not belong in `season.json`. Keep layout in prefixed Tailwind utilities; do not create another copied annual stylesheet or move component layout back into season CSS.
6. For visual design, read the repository skill `$design-taste-frontend`; preserve URLs, navigation, form fields, logo, and content voice unless explicitly authorized.
7. Keep the parents' e-mails in step with the season (see `FORMS-AND-EMAILS.md`, Platba):
   - `season.json` `price.amount` and `price.siblingDiscount` feed the e-mails and the payment QR code; ask for them, never guess.
   - When the visual design changes, update the palette and logo in `theme/app/MailLayout.php` (constants at the top, `logoUrl()`) so both e-mails match the new design; keep tables and inline styles. Check the result in Přihlášky → E-mail po přihlášce (preview) and Napsat rodičům (preview).
   - Review the default texts in `theme/app/Forms/RegistrationEmail.php` (`defaults()`) and `theme/app/Payment.php` (`defaults()`): dates, place, documents, links, account. The default account is only the starting value; the real one lives in each environment's payment settings, separately for the registration e-mail (`tj_payment`) and Napsat rodičům (`tj_payment_bulk`, the last values used).
   - Remind the user that environments with a saved text (`tj_registration_email`) or saved payment texts (`tj_payment`) keep them: use „Obnovit výchozí text“ there, check that the e-mail still has `{platba}`, and set the account, deadline and „Posílat platbu s QR kódem v tomto e-mailu“ in the Platba part of E-mail po přihlášce on production when the account is ready. Do not change production settings yourself.
8. Run `npm run check` from `theme/`, PHP syntax checks, all `theme/tests/*Test.php`, and the LocalWP checklist. Do not commit, push, release, or deploy without separate authorization.

During visual work keep `npm run dev` running so CSS, TypeScript, and season assets rebuild automatically. PHP and template changes need only a browser refresh.

Keep old seasons in Git history, not as active runtime variants. Do not delete old assets until their references have been audited and the user approves removal.

