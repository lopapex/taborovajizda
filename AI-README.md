# Instrukce pro AI asistenty

Tento soubor je autoritativní společná dokumentace pro Codex, Claude, GitHub Copilot a další agenty. Produktové vstupní soubory na něj pouze odkazují.

## Neměnné hranice

- `theme/` je jediný verzovaný zdroj vlastní WordPress šablony.
- LocalWP používá `theme/` přímo přes Windows junction.
- Do Gitu nepatří databáze, WordPress core, pluginy, `uploads`, zálohy, hesla, `.env`, `wp-config.php`, logy ani `.localwp.json`.
- Produkční release je pouze theme ZIP.
- Neměň produkci, databázi ani externí služby bez samostatného výslovného požadavku.
- Zachovej uživatelské změny. Nestashuj je, nezahazuj je a nepoužívej destruktivní Git příkazy.
- Před přesunem, odstraněním, commitem, pushem nebo nasazením ukaž dopad a vyžádej potvrzení odpovídající riziku.

## Setup po branách

Každou bránu nejprve ověř. Pokud uživatel musí instalovat program nebo dokončit GUI krok, dej jedinou přesnou instrukci, zastav se a čekej na potvrzení. Potom stav znovu ověř.

### 1. Programy

```powershell
git --version
code --version
node --version
npm --version
Test-Path "$env:LOCALAPPDATA\Programs\Local\Local.exe"
```

Požadavky: Git, VS Code, LocalWP, Node.js LTS a npm. Composer není potřeba.

### 2. Repozitář

Ověř `git rev-parse --show-toplevel`, vzdálený repozitář a `theme/style.css`. Klon:

```powershell
git clone https://github.com/lopapex/taborovajizda.git
cd taborovajizda
code .
```

### 3. LocalWP

Pokud web neexistuje, uživatel v GUI vytvoří `taborovajizda-local` s prostředím Preferred. Po potvrzení ověř `wp-admin`, `wp-content`, `wp-includes` a `wp-config.php`.

Obnova produkční zálohy je volitelná. Nespouštěj ji automaticky.

### 4. Lokální konfigurace a junction

Cestu odvoď ze skutečného webu a nastav v ignorovaném `.localwp.json`. Ověř:

```powershell
git check-ignore -v .localwp.json
.\scripts\connect-localwp-theme.ps1
```

Před `-Apply` ukaž zdroj, cíl a zálohu a počkej na potvrzení. Původní LocalWP šablonu nikdy nemaž.

### 5. Build

```powershell
cd theme
npm install
npm run build
cd ..
```

Ověř existenci `theme/public/build/manifest.json`. Build je ignorovaný; `package-lock.json` je verzovaný.

## Architektura

- `app/`: malé namespaced moduly pro theme, roční data, data homepage (`Home.php`) a oddělené formulářové handlery;
- `config/season.json`: aktivní roční provozní data;
- `config/archive-seasons.json`: ověřené historické ročníky, trailery a explicitní vazby na rubriky; bez historických cen a termínů;
- `resources/css/app.css`: Tailwind vstup, barevné a stínové tokeny a komponenty použité alespoň třikrát; vlastní markup používá přímo `tj:` utility bez `@apply`; barvy pouze jako tokeny a CSS proměnné. Paleta „Večer u ohně“: papír, večerní modř a čtyři barvy loga jako plné pruhy sekcí (`.tj-vivid` + `--tj-band`). Jedna nadpisová škála `.tj-h1`–`.tj-h3`, jedna karta `.tj-card`, jeden rámeček fotky `.tj-frame`;
- `resources/css/content.css`: písma (Figtree pro text, Bricolage Grotesque pro nadpisy, obě variabilní z `fonts/`, licence OFL) a dynamický WordPress/plugin markup;
- `resources/css/season.css`: pouze aktivní roční vzhled: roční paleta (přepis barevných tokenů na `.season-<rok>`; pruh pod hlavičkou drží barvy loga), ilustrace hera, název ročníku pod ilustrací (`.tj-season-name`, pro rok 2027 žlutý šíp) a roční písmo, které se používá jen pro název aktivního ročníku (pruh minulých ročníků je stálý filmový pás s perforacemi a písmem Bebas Neue, OFL, `fonts/OFL-bebas-neue.txt`, styl v `app.css`); pro rok 2027 také komiksová vrstva (nadpisy `.tj-h1`, `.tj-h2` a `.tj-h3`, titulky aktualit `tj-news-title`, jména vedoucích `tj-person-name`, názvy minulých ročníků `tj-season-title` a navigace písmem Bangers, OFL, `fonts/OFL-bangers.txt`, jednička v latin woff2 je překreslená s patkou, aby nesplývala se sedmičkou; pásy seříznuté šikmo s inkoustovou linkou a rastrem, fotky, karty, tlačítka, dialogy a videa jako orámované panely s tvrdým stínem, tlačítka v úvodu a přihlášení v hlavičce písmem Bangers s červeným stínem, hlavička s pruhem inkoust–žlutá–inkoust, žlutým zvýrazňovačem aktuální sekce a od 48rem větším logem `tj-logo`, ikony sítí v úvodní obrazovce, menu, patičce i v boční liště (ta je jen od 96rem, kde má vedle obsahu místo; media query počítá rem jako 16 px, stránka 18 px, a na úvodní stránce se vysune až po opuštění úvodní obrazovky) jako inkoustové samolepky `tj-social`, všechna tlačítka, „Číst dál“ (`tj-cue`) a jména sousedů dole v dialozích písmem Bangers, v přihlášce hlavní tlačítko se žlutou výplní a červeným stínem, časté otázky jako panely (zavřené tenčí a bez stínu), šíp místo vlnovky pod nadpisy sekcí, úvodní věta sekce jako vypravěčský rámeček (vždy papírový), nejnovější aktualita s výbuchem „Novinka!“ `tj-burst` (nejvýš 6 týdnů a jen dokud ji návštěvník neotevře; otevřené aktuality si pamatuje localStorage `tj-news-read`, `initialiseNewsBadge`), šíp názvu ročníku se po dopadu zachvěje, další aktuality `tj-news-list` jako papírové panely (na počítači lícují s nejnovější aktualitou nahoře i dole: jedna až tři `tj-news-open` s ukázkou textu, do osmi jako řádky, u delšího seznamu se karta `tj-news-sticky` drží při scrollování), skupiny programu `tj-program` jako panely s nadpisem `tj-program-title` ve žlutém rámečku, pozice v dialogu („2 / 21“) jako inkoustový štítek, hranatá tlačítka, popisek na mapě jako komiksová bublina `tj-map-label`, na počítači s myší úzký inkoustový posuvník stránky a dialogů; ztmavení pod otevřeným mobilním menu (`tj-menu-scrim`) má stejný tečkovaný rastr jako pozadí dialogů; lišta kroků přihlášky je přilepená pod výškou hlavičky, při změně loga nebo hlavičky ji uprav). Třídy `tj-about-photo`, `tj-panel`, `tj-news-list`, `tj-news-open`, `tj-news-sticky`, `tj-burst`, `tj-program`, `tj-program-title`, `tj-portrait`, `tj-news-title`, `tj-person-name`, `tj-season-title`, `tj-cue`, `tj-map-label`, `tj-map-tail`, `tj-map-dot` a `tj-contact-btn` (tlačítka kontaktu na telefonu; údaje v sekci Kontakt zůstávají mimo Bangers, aby se daly přečíst na první pohled) ve `front-page.php`, `tj-logo` v `header.php` a `tj-social` v `template-parts/social-links.php` jsou jen háčky pro roční vzhled a samy žádný styl nenesou;
- `resources/ts`: TypeScript bez Reactu;
- `template-parts/`: pouze skutečně sdílené části (dialog, nadpis sekce, fakta, sociální sítě, notifikace formulářů); jednorázový markup zůstává ve WordPress entrypointu;
- obsah příspěvku (aktualita, člověk, aktivita, stránka) vykresluje `Home::article()` stejně na vlastní stránce (`index.php`) i v dialogu homepage; dialog má vždy vlastní adresu (skutečná URL příspěvku, nebo `#rocnik-2025`, `#trailer`, `#pribeh`) a zavírá ho tlačítko Zpět. Dialog stojí u horního okraje (obsah načtený nebo rozbalený později ho jen prodlouží dolů). Seznamy s `data-dialog-sequence` (aktuality, program, lidé, minulé ročníky; `data-sequence-title` dává název, když text odkazu obsahuje víc) se v dialogu listují šipkami v hlavičce, klávesami ← → a na dotyku swipem do strany (obsah `[data-dialog-slide]` odjede a další přijede, hlavička stojí; výška dialogu na novou délku plynule přejde, `easeHeight`; stisky během kroku se nezahodí, ale listují dál), bez zavření a bez nových záznamů historie;
- pohyb: nic nečeká na scroll skriptem. Hero vstoupí jednou, bloky s `.tj-flow` najíždějí přes CSS `animation-timeline: view()`, hover efekty jsou jen pro myš, při omezeném pohybu zůstává jen prolínání. Karusely ani scroll reveal přes JavaScript nevracej;
- `theme.json`: společné design tokeny;
- kořenové WordPress templates: `front-page.php`, `page-e-prihlaska.php`, `index.php` (vše ostatní včetně rubrik a 404), `header.php`, `footer.php`. Legacy layout, sidebar, menu, widgety, odpočet ani newsletter už neexistují; nevracej je. Homepage: hero, aktuality aktuálního roku (vždy hned pod herem, všechny; jediná bez fotky zabírá celý pás), o táboře, program, lidé (mřížka všech a kuchaři ze stránky `kuchyne`), pro rodiče, minulé ročníky, kontakt.

PHP 8.2 a WordPress 6.5 jsou minimum. Používej namespace `TaborovaJizda\Theme`. Nevytvářej globální legacy soubor, vlastní image pipeline ani kopie jednorázových templates.

## Vývoj a kontrola

Spusť LocalWP a `npm run dev` v `theme/`. Po změně spusť `npm run check` a PHP syntax přes PHP dodané LocalWP. Ověř homepage, přihlášku, dokumenty, kontakt, jednu rubriku, jeden příspěvek a administraci.

`npm run dev` je watch build: změny v `resources/css`, `resources/ts` a jejich assetech automaticky přegeneruje do `public/build/`; uživatel potom pouze obnoví stránku. PHP a `template-parts` se projeví po refreshi bez buildu. Nepožaduj po uživateli ruční `npm run build` po každé změně.

Zachovej URL, slugy, navigaci, názvy a pořadí formulářových polí, logo a obsahový hlas, pokud uživatel výslovně neschválí změnu.

Lokální formulářové testy nesmí zapisovat do externí produkční databáze ani posílat skutečné e-maily.

Newsletter je zrušený. Dotazový formulář je zrušený (5. 12. 2026); sekce Kontakt ukazuje jen kontakty a mapu.

## Roční změna

Git je zdroj pravdy pro aktivní rok, název, datum, cenu, kontaktní e-mail, stav registrace a explicitní externí season key. Nepotvrzené hodnoty nech `null`; nevymýšlej je. `contactEmail` je povinná platná adresa a používá se jako provozní odesílatel e-mailů.

Použij `$tj-new-season` nebo nejdřív spusť `scripts/new-season.ps1` bez `-Apply`. Nevytvářej kopii celého ročního stylesheetu. Provozní data měň v `season.json`; `registration.remainingPlaces` je ručně spravovaný počet volných míst a `null` jej skryje. Nahraď pevně pojmenované `resources/assets/season/hero.jpg`; roční kresbu loga `web_images/season-logo.png` (hlavička a e-maily ji berou přes `Home::logo()`, bez ní platí stálé `logo_color_320.png`; patička má vždy stálé logo) pro nový ročník nahraď, nebo smaž; roční paletu (tokeny na `.season-<rok>`) a roční efekty měň v `resources/css/season.css`; písma prvního zobrazení, která se načítají předem (`PRELOAD_FONTS` v `app/Theme.php`, jinak hlavička a hero při načtení problikne záložním písmem), uprav podle ročních písem; e-maily rodičům mají stejný roční vzhled v konstantách `app/MailLayout.php` (název ročníku na žlutém pásu se bere ze `season.json`, barvy uprav s novou paletou); `theme.json` a `app.css` drží stálou paletu podle loga. Sémantickou CSS komponentu vytvářej pouze pro vzor použitý alespoň třikrát; nepoužívej `@apply`.


Při redesignu nejprve načti repozitářový `$design-taste-frontend`, proveď audit a zachovej SEO a informační architekturu.

## Nasazení na stage a produkci

Stage a produkce jsou buď zrcadlené (PR `stage` → `main`), nebo rozdělené (stage má už další ročník, produkce dostává jen vybrané opravy přes větev z `main` a cherry-pick). Postup je ve skillu `$tj-deploy` (`.agents/skills/tj-deploy/SKILL.md`); dokud se `theme/config/season.json` na větvích liší, PR `stage` → `main` nedělej.

Závazná rezervace místo přihlášky (`registration.bindingReservation` v `season.json`, platí jen při vypnuté platbě) a přechod na běžné přihlášky s platbou: skill `$tj-reservation-to-registration` (`.agents/skills/tj-reservation-to-registration/SKILL.md`).

## Uložení změn

1. Ukaž `git status --short` a relevantní diff.
2. Změny na `main` ulož na větev `change/YYYY-MM-DD-<slug>`; roční změny na `season/<rok>-<slug>`.
3. Před commitem a pushem vyžádej potvrzení.
4. Commituj pouze zamýšlené soubory.
5. Pushni pracovní větev a vrať URL pro pull request.
6. Pull request automaticky nevytvářej ani neslučuj bez dalšího požadavku.

Použij `$tj-save-changes`, když odpovídá rozsahu.

## Release

Release vzniká pouze z čistého otestovaného commitu:

```powershell
.\scripts\create-theme-release.ps1 -SourceBranch stage
.\scripts\create-theme-release.ps1 -SourceBranch main
```

Zdrojová větev je povinná a může být pouze `stage` nebo `main`. Skript musí exportovat commit explicitně zvolené lokální větve, spustit `npm ci` a `npm run build`, zabalit pouze runtime whitelist a ověřit jediný kořen `taborovajizda/`. Reportuj větev, ZIP, manifest, commit, tag, velikost, počet položek a SHA-256.

Release artefakty necommituj a nenasazuj bez požadavku uživatele („nasaď“ nebo jmenovaná prostředí). Použij `$tj-create-release`.

## Produkční nasazení

Nasazení dělá Claude sám v Chromu uživatele (Claude in Chrome, přihlášená administrace): nahraje ZIP přes Vzhled → Šablony → Instalovat → Nahrát, spustí obsahové skripty, vyčistí cache a provede smoke test. Uživatel nic nedělá ručně. Postup je ve skillu `$tj-deploy`, sekce 6. Po nasazení nahlas ZIP, kontrolu a rollback ZIP.

## Migrace obsahu a stage

Redakční změny z LocalWP se na stage i produkci přenášejí po jednotlivých objektech, nikdy kopií databáze. Postup, mapování URL, dokumenty, ověření a seznam obsahu redesignu 2027 jsou ve skillu `$tj-migrate-content` (`.agents/skills/tj-migrate-content/SKILL.md`).

Stage (`https://taborovajizda.cz/test/`, WP Staging) má trvalé odkazy `/index.php/%postname%/`, protože nginx serveru posílá ostatní cesty pod `/test/` na produkční WordPress a ke konfiguraci serveru nemáme přístup. Šablona v tom režimu sama doplňuje `index.php/` do odkazů (`app/IndexPermalinks.php`); na produkci nic nemění. Stage má `WP_ENVIRONMENT_TYPE` `staging`, zobrazuje ladicí přihlášku a přihlášku zpracuje naostro: zapíše ji do sdílené databáze přihlášek a pošle potvrzení a zkušební e-maily na zadanou adresu (ostatní e-maily jen simuluje), aby test na stage ověřil produkci. Testovací přihlášky ze stage se před spuštěním ročníku mažou. Testeři mají na stage roli „Tester“ (`app/StageTesters.php`): projdou přihlašovací zdí WP Staging, ale v administraci vidí jen svůj profil. Na produkci role neexistuje.
