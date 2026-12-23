---
name: tj-migrate-content
description: Migrate WordPress content edits (pages, posts, featured images, SEO descriptions, documents) from the LocalWP copy of Táborová jízda to stage (`/test/`) or production, together with a theme release. Use when a redesign or editorial round made in LocalWP must reach stage or production without copying the database.
---

# Migrate content and theme release

Content lives in the WordPress database, the theme in Git. Never copy a whole database between environments (`WORDPRESS-CONTENT.md`): the targets have their own posts, plugins, users, form data and media. Migrate only the reviewed difference, object by object, and keep everything reversible through WordPress revisions and a fresh backup.

Read `AI-README.md` first. Production is changed only after a separate explicit request; show the full change list and wait for confirmation before every write to stage or production.

## Environments

| | LocalWP | Stage | Production |
| --- | --- | --- | --- |
| Home URL | `http://taborovajizda-local.local` | `https://taborovajizda.cz/test` | `https://taborovajizda.cz` |
| Admin | `/wp-admin/` | `/test/wp-admin/` (WP Staging login first) | `/65e43gerg534e/` |
| `WP_ENVIRONMENT_TYPE` | `local` | `staging` | `production` |
| Permalinks | `/%postname%/` | `/index.php/%postname%/` | `/%postname%/` |
| Uploads | local disk, missing files proxied read-only from production by LocalWP nginx | own copy from the WP Staging clone | origin |
| Forms | simulated | simulated | real e-mails and external DB |

Stage uses index.php permalinks because the server nginx sends every non-existing path under `/test/` to the production WordPress, and only `/test/index.php/...` reaches stage PHP. Nobody on the project has access to that nginx config. The theme (`app/IndexPermalinks.php`) adds `index.php/` to template, content, menu and widget links while those permalinks are active; on production it does nothing. Never change stage back to "Post name" permalinks, and never set index.php permalinks on production.

Credentials are never typed by the agent. The user signs in to stage or production in the built-in browser pane; the agent then works in that session. Read `WP_ENVIRONMENT_TYPE` in Tools → Site Health → Info before any form test.

## 1. Inventory the local change

1. Use the LocalWP MySQL from `%APPDATA%\Local\sites.json` (port, `root`/`root`, database `local`, prefix `wp_`).
2. Pick the baseline: the last `Local Sites/taborovajizda-local/backups-claude/pre-*.sql` taken before the editorial round. Load it into a temporary database, e.g. `tj_baseline`, and drop it at the end.
3. Diff against the live local database:
   - `wp_posts` (excluding `revision`, `auto-draft`): `post_content`, `post_title`, `post_status`, `post_excerpt`;
   - `wp_postmeta`: new or changed rows, ignoring `_edit_lock`, `_edit_last`, `stackable_optimized_css*`; `_thumbnail_id` and `ssp_meta_description` matter;
   - `wp_term_relationships`, `wp_terms`;
   - `wp_options`: `widget_*`, `sidebars_widgets`, `nav_menu*`, `sticky_posts`, `page_on_front`, SEO options.
4. Drop local artefacts from the list: changes that only repair the LocalWP restore (e.g. `facebook.com/taborovajizda-local.local`, `@taborovajizda-local.local` e-mails, `http://category/...`). Check the target instead; it usually has the right value already.
5. Write the list as a table: object, ID, what changes, target status. Show it to the user.

## 2. Check the target before overwriting

Read every object on the target through the REST API in the signed-in browser (`/?rest_route=/wp/v2/pages/<id>&context=edit`; nonce from `wp-admin/admin-ajax.php?action=rest-nonce`, header `X-WP-Nonce`). The plain `/wp-json/` path is blocked.

- Normalise URLs (target home ↔ local home) and compare the target with the **baseline**, not with the new local version.
- Target equals baseline → safe to overwrite.
- Target differs → someone edited it there. Do not overwrite; show the difference and let the user decide. Keep target-only edits (for example a renamed title) unless told otherwise.
- Already equal to the new local version → skip.
- Confirm all referenced attachment IDs (featured images, `wp-image-*`, `data-id`) exist on the target (`/wp/v2/media&include=...`).

## 3. Map URLs

- Replace `http(s)://taborovajizda-local.local` with the target home URL. For stage that is `https://taborovajizda.cz/test` (the theme adds `index.php/` at render time); for production `https://taborovajizda.cz`.
- Root-relative links (`/wp-content/...`, `/e-prihlaska/`) break on stage because `/` is production. Store absolute target URLs.
- Documents link straight to the PDF in uploads, never to an attachment page.
- After mapping, the payload must contain no `taborovajizda-local`, no `href="/`, and no link to another environment.

## 4. Documents

The parents' documents (zmocnění, bezinfekčnost a souhlas, potvrzení lékaře) are attachments with `_wp_attached_file` under `uploads/`. LocalWP does not have the files; it proxies them from production.

1. Download every non-image attachment from production into a fresh temporary folder and copy the missing ones into the local `wp-content/uploads/`. Uploads are not in Git.
2. Check the local site serves them from disk: response `ETag` differs from production.
3. On stage the files exist from the clone; verify each linked PDF returns 200 with the stage `ETag`, not the production one.
4. A new document is uploaded to the target media library by the user (file pickers cannot be filled by the agent). Then use its target URL in the content.

## 5. Apply

Before production: the user makes a backup (Backup Migration plugin) and keeps the previous theme ZIP for rollback.

- Page and post content and titles: `POST /wp/v2/pages/<id>` or `/wp/v2/posts/<id>` with `content` / `title` / `status`. WordPress stores a revision, which is the rollback.
- Featured images: `POST /wp/v2/posts/<id>` with `featured_media`.
- SEO SIMPLE PACK description (`ssp_meta_description`) is not in REST: post the block editor meta-box form (`metabox-base-form` and `metabox-location-*` inputs, override `ssp_meta_description`) to the edit page's meta-box loader URL, then re-read the field. Check the post content length did not change.
- Widgets and menus: apply only real content changes, through Appearance in the admin or `/wp/v2/widgets`.
- Read every object back and compare it with the payload.

## 6. Theme

1. Merge the tested theme into the source branch, then use `$tj-create-release` (`stage` for stage, `main` for production).
2. The user uploads the ZIP in Appearance → Themes → Add → Upload and chooses "Replace current with uploaded". The agent cannot attach the file.
3. Verify the target loads the CSS asset name from the release manifest's build (`public/build/assets/app-*.css`).
4. Production: purge LiteSpeed Cache and the browser cache.

## 7. Verify

On the target, logged in:

- homepage, `#dokumenty`, Dokumenty, Informace pro rodiče, Kontakt, Přihláška, one category and one post return 200 without `Fatal error`;
- stage: no link on these pages leads outside `https://taborovajizda.cz/test/` (except external sites); pages open under `/test/index.php/...`;
- every PDF link returns 200 from the target itself;
- stage only: the registration form is visible (debug display) and a test submit shows the simulated success; production forms are tested only with one controlled real registration agreed with the user (`FORMS-AND-EMAILS.md`);
- desktop and 360 px.

Report the migrated objects, skipped objects with the reason, release ZIP and SHA-256, verification results, and what is left for the user.

## Redesign 2027 content set

The 11. 11. 2026 editorial round in LocalWP (baseline `pre-content-redesign-20261111-140339.sql`) changed:

| Object | Change | Stage (12. 11. 2026) |
| --- | --- | --- |
| Page 432 homepage | timeless intro text, group photo, no 2026/2025 blocks | migrated; stage title "…VERZE 2" kept |
| Page 20 Dokumenty | working links to bezinfekčnost, potvrzení lékaře, zmocnění 2026 | migrated |
| Page 289 Informace pro rodiče | FAQ links to `#dokumenty`, `#kontakt`, přihláška, PDFs; hlavní vedoucí Matěj Vašek | migrated |
| Page 4917 Kontakt | hlavní vedoucí Matěj Vašek | migrated |
| Page 28, 4917 | `ssp_meta_description` | migrated |
| 12 activity posts (313–341) | featured image from their gallery | migrated |
| 12 people posts (239, 345, 368, 419, 421, 442, 3629, 3643, 4138, 4396, 5064, 5086) | featured photo | migrated |
| Post 3616 Matěj Vašek | title "(hlavní vedoucí)" | already on stage |
| Post 219 Martin Vojtěch | hidden (local draft) | already private on stage |
| Posts 2309, 5325, 5708 | local restore artefacts only | not needed |

A Czech proofreading round on 12. 11. 2026 (baseline `pre-proofread-20261112-071008.sql`) then fixed spelling, punctuation and typography in pages 3, 20, 43, 289, 432, 4372, 4917, the people posts (239, 345, 368, 419, 421, 442, 829, 2261, 3616, 3629, 3643, 3660, 4138, 4396, 5064, 5086, 5106; quotes „…“ and lowercase role in six titles), the activity posts (311, 313, 317, 324, 331, 334, 336) and the 2026 posts (5572, 5603, 5613, 5701, 5708). The homepage line "A baví nás to (snad je to vidět)" became "A baví nás to. Přesvědčte se sami v ohlédnutí za minulými ročníky." with a link to `#minule-rocniky`. A second round (baseline `pre-proofread2-20261112-073100.sql`) ran a Hunspell cs_CZ check over all published content and fixed the real misspellings in posts 1555, 1986, 2123, 2309, 2346, 2379, 2856, 2894, 3835, 4396, 4760, 5136, 5327, 5528 and 5538. Historical posts got only this dictionary check, not a full manual read. Stage got all changes as exact old → new replacements applied to its own content; do the same on production and report any replacement that is not found instead of overwriting the post.

Later feedback rounds on 12. 11. 2026 also changed (local and stage): capital "Vás/Vám/Vaše" for parents in pages 289 and 4372 and posts 5572 and 5603; the 1085-character `aria-label` removed from the document links in page 289; post 368 (Matěj Novotný): "Od té doby nenastal rok…", "Stal se součástí…" and "jsem ročník ’98 a pracuji jako webový vývojář." Profile texts contain non-breaking spaces, so match `[\s\xa0]+` between words instead of plain spaces.

Photonic galleries from Google Photos (51 posts, 2019–2026) are gone for good: Google closed the API and the original albums are no longer available. `app/GoogleGalleries.php` hides their dead "Zobrazit galerii" button and empty stream; do not try to restore or migrate them.

The season font `theme/fonts/third-man.otf` originally drew "Ě/ě" exactly like "É/é" (homepage showed "SPOLEČNÉ"). Its Ecaron/ecaron glyphs were rebuilt from E/e plus the caron of Č/č; the change ships with the theme release, no content migration is needed.

Production has this set too (checked 6. 12. 2026: homepage intro, no em-dash titles).

## Unreachable content cleanup (12. 11. 2026)

Everything the redesign no longer links to was moved to the trash (not deleted permanently), locally (backup `pre-cleanup-20261112-122516.sql`) and on stage:

- pages 43 Minulé ročníky, 803 Přihlašování uzavřeno, 2123, 2459, 2473, 2589 (2020–2021 season pages) and 4917 Kontakt (`/kontakt-2/`); the theme no longer has `page-kontakt-2.php` or `page-minule-rocniky.php`, and its footer and archive links point to the homepage anchors;
- 26 old news posts: 1194, 1352, 1518, 1535, 1852, 2068, 2145, 2270, 2292, 2304, 2309, 2346, 2379, 2527, 2538, 2560, 2604, 2628, 2669, 2985, 2988, 3220, 3576, 3670, 3741, 4090;
- plugins deactivated and deleted: fluentform, jquery-t-countdown-widget, insert-php-code-snippet, gutenberg, copy-delete-posts, wow-media-library-fix, ajax-thumbnail-rebuild, media-library-organizer, svg-vector-icon-plugin (WP SVG Icons). Fluent Forms has no uninstall routine, so its `wp_fluentform_*` tables with the old submissions stay in the database.

Photonic stays: the 2025 and 2026 posts (5251, 5257, 5259, 5355, 5440, 5581, 5613, 5701) show galleries of their own media through `wp:photonic/gallery` blocks. Do not remove it until those blocks are converted to core galleries.

On production, check each ID and title first, then trash with `POST /?rest_route=/wp/v2/<pages|posts>/<id>&_method=DELETE` (the server nginx answers a real `DELETE` with 405), and deactivate (`POST /wp/v2/plugins/<plugin>` with `{"status":"inactive"}`) before deleting each plugin (`POST …/plugins/<plugin>&_method=DELETE`). Keep `wp-staging` and any plugin not listed here. Release the theme together with the cleanup, so no template links to a trashed page.

## Legacy removal (12. 11. 2026, local only)

The theme no longer has the legacy layout (sidebar, menus, widgets, countdown, newsletter). Locally (full dump before the cleanup in the session scratchpad, not in Git) WordPress was cleaned to match:

- all sidebar widgets and the `sidebars_widgets` assignment, the menu "Hlavní menu" with its 15 items, its theme locations and the `wp_navigation` post;
- the trash emptied permanently (including the 26 news posts and 8 pages trashed in the previous cleanup), all revisions and auto-drafts;
- posts of unregistered types left by removed plugins (NextGEN, FooGallery, Advanced Gutenberg, …);
- tables of removed plugins (`wp_fluentform_*` with the old submissions, `wp_yoast_*`, `wp_ngg_*`, `wp_bwg_*`, `wp_modula*`, `wp_unitegallery_*`, `wp_gdgallery*`, `wp_gg_*`, `wp_easy_gallery*`, `wp_xcloner_*`, `wp_tm_task*`, `wp_way2enjoy_*`, `wp_ewwwio_*`, `wp_ff_*`) and the unused old `tj_*` table set;
- options of removed plugins (Yoast, W3 Total Cache, UpdraftPlus, Smush, TinyPNG, EWWW, XCloner, Fluent Forms, …) and all transients;
- plugins Query Monitor and WP Crontrol.

Stage (12. 11. 2026, after a Backup Migration backup of the database and plugins and with release `taborovajizda-theme-stage-2026-11-12-91f39278.zip` installed) got the same cleanup through the REST API: all 11 widgets, menu 2 "Hlavní menu", navigation 4892, the trash (26 posts, pages 43, 803, 2123, 2459, 2473, 2589, 4917, 5606) and the plugins Query Monitor, WP Crontrol and the inactive WPvivid Backup. A crawl of all 146 public stage URLs afterwards found no link leaving `/test/index.php/` and no PHP error.

Not possible without database access, so still on stage: 575 revisions (REST answers `rest_cannot_delete`, nginx refuses a real `DELETE`), the old `tj_*` tables and the options of removed plugins.

All In One Login "Change Login URL" is switched off on stage: its custom slug (the production `65e43gerg534e`) is not a real file under `/test/`, so nginx sent it, and every login link of WP Staging, to the production site. Stage login is now `/test/wp-login.php`, still behind the WP Staging login. Production keeps the custom slug; do not switch it off there.

Stage testers (6. 12. 2026): the theme adds the stage-only role "Tester" (`app/StageTesters.php`), which passes the WP Staging login wall and has only `read`. Account `tester` (stage user 6) has it; the user sets its password. A fresh WP Staging clone copies the production users over the stage ones, so the account is lost then (the role comes back with the theme): create it again in Uživatelé → Přidat uživatele with role Tester.

Production got the same cleanup with the launch (checked 6. 12. 2026: the pages above are gone, no widgets or menus, none of the removed plugins installed). Old plugin tables and options there were not checked; that needs database access.

## Redesign copy round (13. 11. 2026, local and stage)

Together with the theme redesign (branch `change/2026-11-13-redesign`), two editorial changes were made in LocalWP (backup `pre-redesign-copy-20261113-*.sql`). Stage got both on 13. 11. 2026 as exact old → new replacements (page 432 and all 39 titles matched and were read back); production has them as well (checked 6. 12. 2026):

- Page 432 homepage, first sentence: "Doputovali jste na stránky Táborové jízdy. Již od roku 2014 pořádáme tradiční letní tábory pro děti." → "Táborová jízda pořádá letní tábory pro děti už od roku 2014." (still inside `<em>`, the rest of the paragraph unchanged).
- 39 post titles: the spaced em dash " — " became a spaced en dash " – " (Egypt 2021, Strážci Galaxie 2022, Tábor 2023–2026, La Puerta 2024, post 4690). Slugs and content are unchanged.

The capital "Vás/Vám/Vaše" for parents stays (feedback of 12. 11. 2026); the theme's own texts follow it.

## Kitchen (4. 12. 2026; on stage and production 6. 12. 2026)

Target IDs (all four real photos since 6. 12. 2026): stage page 5950, photos 5954 Adam, 5956 Michal, 5945 Lukáš, 5955 Libor; production page 5939, photos 5941 Adam, 5942 Michal, 5932 Lukáš, 5943 Libor. The test portraits (stage 5942–5944, production 5930, 5931, 5933) are no longer used. Replacing a photo later: upload it on the target and swap its ID and URL in the gallery block.

The kitchen tile at the end of the people grid (`Home::kitchen()`) shows only when the page `kuchyne` is published, so the theme can go live before its content. Content to apply on stage and production, after the theme:

- new page "Táborová kuchyně", slug `kuchyne` (local ID 5794): one core gallery whose photos are the cooks (caption "Name (role)"), then the text. The photos, in order:
  - Adam: `2026/12/adam-tobiska-kuchar.jpg` (local attachment 5817): chef's hat, apron with the camp logo, a plush bird on a baking tray;
  - Michal: `2026/12/michal-honskus-kuchar.jpg` (5818): chef's hat, knife and a vegetable-chopper grid by his eye;
  - Lukáš: `2026/12/lukas-trenkler-kuchar.jpg` (5812): paper cook's cap, a cleaver and a meat mallet;
  - Libor: `2026/12/libor-bartos-kuchar.jpg` (5820): chef's hat and jacket, a knife, by the oven (the phone's date stamp cropped off).

  All four are the cooks' own photos, chosen to match: hat, a tool in hand, looking at the camera, cropped 4:5 to 1200 × 1500 with the head about a third of the height, slightly brightened.

  Upload them to the target media library and use the target IDs in the gallery. Production only once the user approves the photos;
- post 239 Lukáš Trenkler: `private` (he is a cook, not a leader);
- post 829 "...a další": `private`;
- page 289: in "Jak je to s jídlem" the words "sehraný tým pod vedením Adama Tobišky" link to `/kuchyne/`.

Local backup before the change: `pre-kitchen-20261204-123937.sql`.

## Miluška (5. 12. 2026; on stage and production 6. 12. 2026)

New people post "Miluše „Miluška“ Kosková (zdravotnice)", slug `miluse-miluska-koskova-zdravotnice` (local ID 5806), category 4 like the other people, date `2018-11-18 13:50:00` so it sits after Elen and before the kitchen tile. Featured image `2026/12/miluse-koskova.jpg` (local attachment 5807): the right-hand woman cropped from the user's photo of two medics, 780 × 975. Text (two paragraphs): "Ahoj! Jsem Miluška a na tábor jezdím jako zdravotnice už skoro dvacet let." / "Jsem máma jednoho puberťáka a dvou amazonek. Všichni tři se mnou na tábor jezdí, odkdy jim byl rok, takže je to u nás rodinná tradice. Tábor je pro mě léto a léto znamená tábor – jedno bez druhého si prostě neumím představit."

## Podmínky přihlášky (5. 12. 2026; on stage and production 6. 12. 2026)

The registration form requires the box `souhlas_podminky`, which links to `/podminky-prihlasky/`, so this page must exist on stage and production before (or with) the theme that has the box. New page "Podmínky přihlášky", slug `podminky-prihlasky` (local ID 5808): an intro paragraph, then headings Platba (deadline end of May, this year's "závazná rezervace" note until the association is registered, FKSP invoices), Odhlášení a storno poplatky (a list: 21+ days 0 %, 7–20 days 50 %, under 7 days 75 %, no-show 100 %; changed 6. 12. 2026 from 14 / 7–13 days and end of June) and Zdravotní stav dítěte (no refund when health data were knowingly concealed or distorted and the child cannot stay). Copy the content from the local page. The "Letos přihláška slouží jako závazná rezervace" paragraph goes away once the registration in the register is done, together with the same sentence in the parents' FAQ (page 289).

## Documents frozen until the association's forms (6. 12. 2026; on stage and production the same day)

The parents' forms will need the association's official letterhead, so they are off the web until the new versions exist. Content only, so it can go to stage and production at once, without waiting for a theme release; the theme's tinted note panel for a Dokumenty page without downloads (`front-page.php`) comes with the next release, before it the note shows as plain text.

Apply on the target:

1. Page `dokumenty` (local ID 20): replace the whole content with the local one: the `zvyraznit` paragraph "**Formuláře k odevzdání zveřejníme, až bude hotový náš zápis do spolkového rejstříku.** Dáme Vám vědět e-mailem." and the Obsah táborového kufru paragraph, with the target's own URLs. WordPress keeps the old content as a revision; the PDFs stay in the media library.
2. FAQ page 289:
   - "Všechny potřebné písemnosti naleznete v sekci dokumenty." becomes "Formuláře k odevzdání zveřejníme v sekci dokumenty, až bude hotový náš zápis do spolkového rejstříku. Dáme Vám vědět e-mailem." (the link stays);
   - the payment answer says "do konce května";
   - the storno answer is rewritten to 21 days / 7–20 days 50 % / under a week 75 % / no-show 100 %, with a link to the Podmínky přihlášky page.
   Copy the paragraphs from the local page.
3. Přihlášky → E-mail po přihlášce on that environment (its saved text does not follow the code defaults):
   - in the body, "Formuláře jsou ke stažení v dokumentech." becomes "Formuláře k odevzdání zveřejníme v dokumentech na webu, až bude hotový náš zápis do spolkového rejstříku, a dáme Vám vědět e-mailem." (the link stays);
   - in Platba: due date 31. 5. 2027; the last sentence of the payment text is "Do kdy zaplatit a jak funguje storno, najdete v podmínkách přihlášky." linking `https://taborovajizda.cz/podminky-prihlasky/` (instead of storno in informace pro rodiče); the text for switched-off payment gets the same sentence after "Zatím prosím nic neplaťte.";
   - Uložit, then send a test e-mail.
4. The Podmínky přihlášky page needs the May deadline and the 21-day storno too (section above).

Undo, once the forms with the letterhead are ready:

- upload the new PDFs (the user does it, section 4) and rebuild the Dokumenty page as a list of links like the revision before 6. 12. 2026 (labels with "(pdf)" and the "– odevzdat v den odjezdu" hint; the 24-hour and two-year notes below);
- put back "naleznete v sekci dokumenty" in FAQ 289 and "Formuláře jsou ke stažení v dokumentech." in the saved e-mail on each environment and in the code default (`app/Forms/RegistrationEmail.php`);
- check the list "Co dítě odevzdá v den odjezdu" in the e-mail still matches the new forms;
- then delete this section.

## Zásady ochrany osobních údajů (7. 12. 2026; on stage and production the same day)

Page `ochrana-osobnich-udaju` (local ID 3) was rewritten to match the current flow: controller Matěj Vašek (head leader, contact info@taborovajizda.cz, no address), the data of today's registration form with their legal grounds, variable symbol = registration number, e-mails without health data or personal IDs, the Pošta mailbox, deletion after half a year / three years (`app/Retention.php`), processors martin-web.cz and Seznam.cz Email Profi, no analytics cookies. Removed: Martin Vojtěch as controller, the newsletter, the local URL, the health-insurance field, the 10-year retention. `ZASADY-OCHRANY-OSOBNICH-UDAJU.md` lists what the text depends on.

Stage and production (page ID 3 on both) got the whole local content on 7. 12. 2026 (the Dokumenty link mapped to the target home URL); both had the old text unchanged before, and WordPress keeps it as a revision.

Once the association is registered in the register (spolkový rejstřík), the association will likely want to adjust the text. Then:

- controller: the association's name, registered office and IČO instead of Matěj Vašek (contact e-mail stays unless they say otherwise); "pořadatel tábora" is the association;
- recipients: add the association's members/bodies who see the data, if they name any; check whether the association has its own insurance or accountant to list as a recipient or processor;
- legal ground and wording: let the association review the whole text (they may have their own GDPR template);
- the date at the end ("Tyto zásady platí od …");
- the same controller change in Podmínky přihlášky if it names the organiser, and in the e-mail footers if they show it;
- update `ZASADY-OCHRANY-OSOBNICH-UDAJU.md` and this section.

## Informace pro rodiče and the binding reservation (7. 12. 2026; on stage the same day, on production 8. 12. 2026)

Page `informace-pro-rodice` (ID 289) was checked section by section against this year's binding reservation. The section "Documents frozen until the association's forms" above must already be on the target (it is on stage and production since 6. 12. 2026). Local baseline: `pre-parents-reservation-20261207-161448.sql`.

The ready console script `console/page-289-reservation.js` (next to this skill) does all of it on stage or production: it checks every old text, lists the changes, saves only after a confirm dialog and reads the page back. Production got it on 8. 12. 2026 (the user ran the script in the production admin; the public page was checked afterwards).

Apply as exact old → new replacements on the target's own content, through the REST API from a signed-in page. Report any old text that is not found instead of overwriting the page. The PDF links carry the target's own host, so match their `href` by the path (`/wp-content/uploads/2024/05/zdravotni_zpusobilost.pdf`, `/wp-content/uploads/2020/06/bezinfekcnost_souhlas_rodicu.pdf`) and replace the whole `<a …>…</a>`.

1. Co jsme zač, after "a jehož základnu také využíváme.", insert: " Po dvanácti letech táborů jsme se rozhodli pro zápis do spolkového rejstříku a tábory budeme pořádat jako vlastní spolek." (as told in the news "Do roku 2027 s novinkami").
2. Jak se přihlásit, intro:
   - "Není na tom nic složitého. Formuláře k odevzdání" → "Není na tom nic složitého. Letos přihláška slouží jako `<strong>`závazná rezervace`</strong>` místa na táboře. Formuláře k odevzdání";
   - "Dáme Vám vědět e-mailem.`<br></p>`" → "Dáme Vám vědět e-mailem.`</p>`".
3. Jak se přihlásit, first bullet: "Po odeslání přihlášky Vám přijde na vyplněnou adresu e-mail s instrukcemi k platbě. Pokud by se stalo, že e-mail nedorazí" → "Po odeslání přihlášky Vám na vyplněnou adresu přijde e-mail, který rezervaci potvrdí. Pokyny k platbě pošleme zvlášť, až bude zápis do spolkového rejstříku hotový, do té doby prosím nic neplaťte. Pokud by se stalo, že potvrzovací e-mail nedorazí".
4. Jak se přihlásit, second and third bullets, no links to the old PDFs:
   - `<a …zdravotni_zpusobilost.pdf…>potvrzení o zdravotní způsobilosti dítěte</a> zúčastnit se letního dětského tábora potvrzené lékařem.` → `potvrzení o zdravotní způsobilosti dítěte zúčastnit se letního dětského tábora potvrzené lékařem (na podobě formuláře právě pracujeme).`;
   - `<a …bezinfekcnost_souhlas_rodicu.pdf…>potvrzení o bezinfekčnosti</a>.` → `potvrzení o bezinfekčnosti (i na tomto formuláři pracujeme).`.
5. Jak to bude s placením, first paragraph, the reservation first: replace the start up to "I letos platí," with "`<p>`Letos přihláška slouží jako `<strong>`závazná rezervace`</strong>`: pokyny k platbě (číslo účtu, variabilní symbol) Vám pošleme e-mailem hned, jak bude náš zápis do spolkového rejstříku úředně hotový. Do té doby prosím nic neplaťte. Aktuální cenu tábora najdete na hlavní stránce i v potvrzovacím e-mailu přihlášky a uhradit ji bude potřeba nejpozději do konce května. I letos platí,". The old start was "`<p>`Cenu tábora je nutné uhradit nejpozději do konce května. Letos přihláška slouží jako `<strong>`závazná rezervace`</strong>`: aktuální cenu tábora najdete na hlavní stránce i v potvrzovacím e-mailu přihlášky a pokyny k platbě (číslo účtu, variabilní symbol) Vám pošleme e-mailem hned, jak bude náš zápis do spolkového rejstříku úředně hotový. Do té doby prosím nic neplaťte. I letos platí,".

Checked and left as they are: Co Vaše dítě na táboře čeká, Nakládka a vykládka, Co si vzít na tábor (the list of documents matches the forms), Co si na tábor nebrat, Návštěvy, Jak je to s jídlem, Kdo se postará… and Pojištění. Pojištění says the price includes accident insurance: once the association exists, check that it has its own insurance and update the text if not.

Verify: the page and the homepage FAQ show the new texts, no `.pdf` link is left on the page, the accordions still open.

Undo, once the association is registered (together with `$tj-reservation-to-registration`, step 6, which lists the wording to put back):

- Jak se přihlásit: drop the "Letos přihláška slouží jako závazná rezervace místa na táboře." sentence; the first bullet says again that the e-mail after the registration brings the payment instructions;
- bullets 2–3 link the new PDFs on the Dokumenty page instead of the "(na podobě formuláře právě pracujeme)" and "(i na tomto formuláři pracujeme)" notes (with the section "Documents frozen…" undo);
- Jak to bude s placením: the paragraph from the reservation skill;
- Co jsme zač: "budeme pořádat" → "pořádáme" (or the association's own wording);
- update this section.

## Informace pro rodiče: paramedic answer and a stray "a" (8. 12. 2026; on stage and production the same day)

Page 289, both environments, with `console/page-289-bubu-a.js` (same use as the reservation script):

- Kdo se postará…: "stará Miluška Kosková, v posledních letech v tandemu s Janou Bublákovou." → "stará Miluška Kosková." with the name linking to her profile (the only paramedic among the people);
- Co Vaše dítě na táboře čeká: "posouvají jednotlivé skupiny v ději a směrem" → "… v ději směrem".

"Nejzkušenější harcovník" is intended, not a typo.

## Team order: the profiles' dates (9. 12. 2026)

The homepage team list goes by role groups (hlavní vedoucí, kuchyně, zdravotnice, fotograf, vedoucí; `Home::people()`) and, within a group, oldest date first, so a new profile comes last. The old profiles had hand-set dates of 18. 11. 2018 meant for newest-first, so they were mirrored once (the latest profile time goes to the earliest; the old dates are that mirror back). Local done 9. 12. 2026. Hlavní vedoucí keeps his 2021 date.

Stage and production: upload the theme with the date-ascending order, then run `console/people-order-dates.js` in the admin console (same use as the page 289 scripts: finds the profiles by slug, shows a table, saves after a confirm, reads back). Until the script runs, the leaders show in reverse order. Status: stage and production done 9. 12. 2026 (theme uploaded, 18 dates changed, Emma already matched; homepage order checked against local).

The group comes from the role named first in the title. Elen Cholevová's title became „Elen Cholevová (vedoucí a fotografka)“ (was „fotografka a vedoucí“), local, stage and production, 9. 12. 2026; slug unchanged.

Console scripts here are written for pasting by hand and ask with `window.confirm`. Claude runs them itself in the user's Chrome (`$tj-deploy` section 6) with the confirm stripped, since a dialog freezes the browser extension.

## Packing list year and the climbing title (9. 12. 2026)

Local, stage and production, done 9. 12. 2026 (Claude, REST in the user's Chrome): page `obsah-taboroveho-kufru` „<strong>2026:</strong> Bílé tričko“ → „<strong>2027:</strong> Bílé tričko“ in the red "Extra potřeby" list (the 2027 look shows red-marked lists as a yellow note box); post `horolezectvi` title „Horolezectví“ without the quotes. Change the year again at the next season migration.
