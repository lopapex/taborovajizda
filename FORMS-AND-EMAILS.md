# Přihlášky a e-maily

Tento dokument popisuje produkční chování formulářů. Externí databáze není součástí WordPress databáze ani Gitu a její přístupové údaje se ukládají pouze do neverzované konfigurace WordPressu.

## Konfigurace aktivního ročníku

Soubor `theme/config/season.json` určuje aktivní ročník a obsahuje také:

- `registration.externalSeasonKey` — ID odpovídajícího řádku v externí tabulce `tabory`;
- `location`, `ageRange`, `mapCoordinates` — místo, věk a bod na mapě zobrazené v hero a kontaktu (formuláře je nepoužívají);
- `contactEmail` — provozní adresa použitá jako odesílatel a interní příjemce formulářových zpráv;
- `price.amount` a `price.siblingDiscount` — cena tábora a o kolik méně platí každý další sourozenec (bez hodnoty 500 Kč); obě jdou přepsat v nastavení platby každého e-mailu (rozbalovací část Platba).

Na produkci má být `externalSeasonKey` nastaven explicitně. Hodnota `null` použije poslední řádek tabulky `tabory`, což je pouze nouzová zpětná kompatibilita.

## Elektronická přihláška

Jedna přihláška může mít víc dětí: tlačítko „+ Přidat sourozence“ v prvním kroku přidá další kartu dítěte (jméno, příjmení, narození, rodné číslo, stan, nástup, výstup), kolikrát je potřeba (nejvýš 10 dětí); zdravotní potřeby má každé dítě vlastní v kroku Zdraví a kontrola je vypíše všechny. Adresa a kontakt jsou společné. Bez JavaScriptu formulář přihlásí jedno dítě. Sourozenci se posílají jako `sourozenci[n][…]`.

1. Handler ověří nonce, adresu, e-mail a u každého dítěte povinná pole a rodné číslo; stejné rodné číslo dvakrát v jedné přihlášce odmítne (chyba 16).
2. Podle `externalSeasonKey` načte ročník z tabulky `tabory`.
3. Když už je některé z dětí na ročník přihlášené (porovnávají se jen číslice rodného čísla, s lomítkem i bez), neuloží nic (chyba 5).
4. Do tabulky `prihlasky` vloží jeden záznam za každé dítě, v jedné transakci; když řádek selže, smaže i ty před ním, aby rodina nezůstala přihlášená napůl. Unikátní index `id_tabora + rc` zůstává pojistkou.
5. Na kontaktní e-mail z formuláře odešle jedno potvrzení za celou přihlášku (a platbu s QR kódem pro každé dítě, když je zapnutá).
6. Kopii zprávy odešle na `contactEmail`.
7. Po úspěchu zobrazí potvrzení; při chybě zápisu nebo duplicitě vrátí odpovídající chybový stav.

Text e-mailu z kroku 5 se upravuje v administraci: Přihlášky → E-mail po přihlášce (`app/Forms/RegistrationEmail.php`). Editor umí formátování (tučné, seznamy, odkazy, nadpisy) a e-mail odchází jako HTML. Zástupné texty jako `{jmeno_ditete}`, `{termin}` nebo `{cena}` se nahradí údaji z přihlášky a ročníku (HTML-escapované, prázdné jako „-“); seznam je na stránce pod editorem. Údaje tábora (`{tabor}`, `{rok}`, `{termin}`, `{misto}`, `{mapa}` a `{mapa_cz}` (odkaz na tábořiště v Google Mapách a na Mapy.cz z `Home::mapLinks()`, stejné jako na úvodní stránce), `{cena}`, `{cena_sourozenec}`, `{ucet}`, `{splatnost}`, `{email_tabora}`, `{web}`, `RegistrationEmail::CAMP_PLACEHOLDERS`) jsou stejné v obou e-mailech, `{pocet_deti}` říká, kolik dětí rodič přihlásil; `{obsazeno}` vloží zvláštní text jen pro plný tábor a předmět pak dostane „(TÁBOR JIŽ OBSAZEN)“. Stránka má náhled s ukázkovou přihláškou, zkušební e-mail na libovolnou adresu (pole hned vedle tlačítka; poslední použitá adresa se pamatuje u uživatele v `tj_test_email`) a návrat k původnímu textu. Upravený text je ve volbě `tj_registration_email` daného prostředí; bez ní platí výchozí text v kódu, shodný s původním e-mailem. Úprava na stage se na produkci nepřenáší.

Výchozí text (v kódu, platí ve všech prostředích, dokud v nich někdo neuloží vlastní) odpovídá aktuální přihlášce: potvrzení přijetí s termínem a místem, které je odkazem do Google Map (`<a href="{mapa}">{misto}</a>`), `{platba}` (viz Platba níže), dokumenty k odevzdání s odkazy na Dokumenty a Obsah táborového kufru, shrnutí přihlášky (`{souhrn_deti}`: odstavec za každé dítě bez zdravotních údajů, ty jsou zvláštní kategorie podle čl. 9 GDPR a e-mail není šifrovaný; `{poznamka}` zůstává k dispozici, ale výchozí text ho nepoužívá) a výzva k opravě chyb odpovědí. U víc dětí v jedné přihlášce je `{jmeno_ditete}` „Anna, Petr a Ema“ a ostatní údaje dítěte (`{nastup}`, `{poznamka}`…) se vypíšou jednou, když jsou stejné, jinak řádek za každé dítě; náhled ukazuje i variantu pro dva sourozence. Nástup a výstup ukazuje názvy míst místo kódů z formuláře (`RegistrationHandler::ARRIVALS`, `DEPARTURES`). Rodné číslo ani adresu výchozí text neobsahuje: rodiče je znají a e-mail není šifrovaný; zástupné texty `{rodne_cislo}` a `{adresa}` zůstávají k dispozici. Když prostředí má uložený vlastní text, nový výchozí se v něm projeví až po „Obnovit výchozí text“.

## Platba

Platba se nastavuje zvlášť v každém e-mailu, v rozbalovací části Platba na jeho stránce (samostatná stránka Přihlášky → Platba už není; její staré odkazy otevřou E-mail po přihlášce na `#platba`). Obě nastavení mají stejné výchozí hodnoty z `Payment::defaults()` (`app/Payment.php`): číslo účtu, termín „zaplatit nejpozději do“ (výchozí 30. 6. roku ročníku), cena a cena za sourozence (prázdné = z `season.json`, jinak `tabory.cena`; sourozenec o `price.siblingDiscount` méně) a text sekce.

- E-mail po přihlášce: navíc zapínač „Posílat platbu s QR kódem v tomto e-mailu“ a text pro vypnutou platbu; ukládá se tlačítkem Uložit spolu s e-mailem do volby `tj_payment` daného prostředí a Náhled bez uložení ukáže i neuložené nastavení platby. Zaškrtnutí platby vloží `<p>{platba}</p>` za odstavec s `{obsazeno}` (jinak za první odstavec), když v textu chybí; odškrtnutí ho z textu odebere. Sekce přijde místo `{platba}` jen zapnutá a s vyplněným účtem a cenou (jinak stránka řekne, co chybí); vypnutá pošle větu, že pokyny přijdou; obsazený tábor nedostane ani jedno (náhradníci neplatí). Obnovit výchozí text vrátí i texty platby, účet a ceny zůstanou. ID přihlášek, jejichž potvrzení platbu mělo, si web pamatuje v `tj_payment_sent`.
- Napsat rodičům: zaškrtávátko „Přidat platbu s QR kódem pro každé dítě“ otevře vlastní nastavení platby jen pro tuto zprávu a „Vynechat děti, kterým platba už přišla v potvrzení přihlášky“. Hodnoty z posledního rozesílání s platbou se pamatují v `tj_payment_bulk` a předvyplní příště. Typický postup: přihlášky bez platby → až je účet připravený, zapnout platbu v e-mailu po přihlášce → všem dřívějším rodičům ji poslat hromadně, ti s platbou v potvrzení se vynechají.
- Sourozence web pozná sám: dítě, před kterým už je na stejný ročník přihláška se stejným kontaktním e-mailem nebo telefonem (posledních 9 číslic), platí cenu pro sourozence a e-mail u něj napíše „(sourozenec)“ s vysvětlením.
- QR kód (QR Platba, SPD 1.0, `app/PaymentQr.php` a vlastní kodér `app/QrCode.php` bez externí služby) obsahuje IBAN účtu, částku, variabilní symbol = číslo přihlášky dítěte (`prihlasky.id`, nikdy rodné číslo: to by skončilo v e-mailu i ve výpisech z banky, zákon 133/2000 Sb. § 13c) a zprávu „Tabor jméno příjmení“. Datum v kódu není, takže banka pošle platbu hned; termín (konec června) je jen v textu e-mailu. Obrázek kreslí web na úvodní adrese `/?tj_payment_qr=1` (ne přes `admin-post.php`, který produkce nepřihlášeným přesměruje na úvod); odkaz nese jen číslo přihlášky, účet a částku s HMAC podpisem (`wp_salt('auth')`), rodné číslo v odkazu není. Upravený odkaz vrátí 404. Variabilní symbol (rodné číslo bez lomítka) je v e-mailu napsaný i číslem, aby šlo zaplatit bez QR: u jednoho dítěte v textu místo `{variabilni_symbol}` (starší uložené texty s „rodné číslo dítěte bez lomítka“ ho dostanou taky), u více dětí pod každým kódem; Napsat rodičům ho čte z databáze až při odeslání, takže se rodná čísla neukládají k rozesílce.
- Před zapnutím načtěte QR kód z náhledu svou bankou a zkontrolujte účet a částku (nic neplaťte).

Oba e-maily rodičům (po přihlášce i hromadný) mají společný vzhled z `app/MailLayout.php`: logo, čtyřbarevný proužek z loga, text na bílé kartě a tmavá patička s webem, `contactEmail`, telefonem, ikonami YouTube, Instagram a Facebook (odkazy z `taborovajizda_social_links()`, PNG 96 px v `web_images/mail-*.png` zobrazené na 32 px, protože poštovní klienti neukazují SVG) a větou, proč e-mail přišel. Tabulky a inline styly kvůli poštovním klientům, barvy z palety webu.

## Hromadné e-maily rodičům

Nástroje nad přihláškami jsou v administraci v samostatném menu Přihlášky, jen pro administrátory, a menu má jen dvě položky: Seznam dětí a Pošta. Pošta má záložky Schránka, Nový e-mail, Všem rodičům (dřív Napsat rodičům, `tj-kontakty-rodicu`) a Po přihlášce (dřív E-mail po přihlášce, `tj-email-po-prihlasce`); ty dvě stránky zůstaly ve WordPress menu kvůli oprávněním a titulku, ale jejich položky skrývá CSS (`Mailbox::hideTabEntries`) a zvýrazněná je Pošta. Adresy stránek se nezměnily. Staré adresy `tools.php?page=…` přesměrují na nové.

Přihlášky → Napsat rodičům (`app/ParentContacts.php`, adresa `admin.php?page=tj-kontakty-rodicu` zůstala) má hromadný e-mail s adresami v kroku 3 Rozešlete (bez vybraného ročníku nebo při přerušeném rozesílání statický seznam Adresy rodičů): výběr ročníku z tabulky `tabory` (výchozí je aktivní ročník), nebo všechny ročníky; sourozenci se stejným e-mailem jsou sloučení do jedné adresy. Tabulka adres má e-mail, telefon, kontaktní osobu a děti; kliknutí na buňku s e-mailem nebo telefonem ho zkopíruje a vedle se krátce ukáže „Zkopírováno“ (zbytek řádku nic nedělá). Tlačítko Kopírovat adresy je pro pole Skrytá kopie (Bcc) při posílání z vlastní pošty; Stáhnout CSV (`email;jmeno;deti`, UTF-8 s BOM) je pro import do rozesílací služby. Databázi přihlášek stránka jen čte a funguje tam, kde jsou definované konstanty `TJ_DB_*`; jinde ukáže, že databáze není dostupná.

Napsat rodičům (`app/ParentMail.php`) na téže stránce rozešle organizační zprávu rodičům jednoho ročníku přímo z webu:

- každá adresa dostane vlastní e-mail ve společném vzhledu přes `wp_mail()` od `contactEmail` (stejný odesílatel jako potvrzení přihlášky, `Reply-To` tamtéž), takže nikdo nevidí ostatní adresy; zástupné texty rodiny (`{deti}`, `{pocet_deti}`, `{kontakt_jmeno}`, `{kontakt_telefon}`, `{kontakt_email}`, `{adresa}`, `{nastup}`, `{vystup}`, `{spolubydlici}`; u víc dětí s různou hodnotou řádek za každé dítě) a tábora (stejné jako v e-mailu po přihlášce) se nahradí, seznam je na stránce; rodné číslo a zdravotní poznámky do hromadného e-mailu nejdou. Text z pole se převede na odstavce s klikacími odkazy a Náhled ukáže e-mail pro první rodinu i bez vyplněného předmětu. Náhled se načte hned po otevření a obnoví se sám při psaní předmětu, textu i adres, při změně Komu a platby. Zaškrtnutí platby vloží `{platba}` před „Těšíme se“ (nebo na konec), když v textu chybí; odškrtnutí vrátí text, jak byl, nebo `{platba}` odebere. Naopak napsání `{platba}` do textu (i ve výchozím textu po otevření) platbu zaškrtne a smazání ji odškrtne, text zůstane, jak je napsaný;
- obrazovka má tři kroky: napsat zprávu (volitelně s platbou), zkontrolovat (Náhled, zkušební e-mail na libovolnou adresu z pole vedle tlačítka; hlášky se ukážou hned u tlačítka) a rozeslat s volbou Komu: Všem rodinám, u ročníku, který neskončil, i rodinám s nezaplaceným nebo zaplaceným dítětem (viz Zaplaceno), nebo Vlastní adresy. Vlastní adresy (nejvýš 200, oddělené čárkou, středníkem nebo novým řádkem, bez duplicit) dostanou e-mail každá zvlášť: adresa rodiny z ročníku s jejími dětmi, údaji a platbou, jiná adresa bez dětí a bez platby; neplatná adresa rozesílání zastaví. Pod volbou Komu je pole Adresy a tabulka adres podle výběru (s Kopírovat adresy, Stáhnout CSV a tlačítkem Rozeslat vlevo); Vlastní adresy pokaždé předvyplní všechny rodiny ročníku a pole jde upravit („Vrátit všechny adresy rodin“). Adresa mimo tabulku rodin dostane žluté varování nad tabulkou, řádek „Není v tabulce“ a je vypsaná i v potvrzení před rozesláním. Náhled a zkušební e-mail berou první adresu výběru;
- adresy se před startem znovu načtou z databáze; když se jejich počet od potvrzení změnil, rozesílání nezačne;
- prohlížeč posílá po dávkách 10 e-mailů s pauzou 1 s; stav se ukládá po každém e-mailu do volby `tj_parent_mail_job`, takže po zavření stránky nebo chybě jde pokračovat a nikdo nedostane zprávu dvakrát. Najednou běží jediné rozesílání (zámek `tj_parent_mail_lock`);
- po dokončení nebo zastavení odejde na `contactEmail` shrnutí s počty, neúspěšnými adresami a textem zprávy; stránka ukazuje posledních 20 rozesílání bez adres (`tj_parent_mail_log`);
- všem ročníkům najednou web nerozesílá: na to je Kopírovat adresy (Skrytá kopie) nebo CSV pro rozesílací službu.

Mimo produkci se e-maily jen simulují (viz níže), stránka přesto hlásí odeslání. Limit odeslaných e-mailů za hodinu určuje hosting nebo SMTP; neúspěšná odeslání shrnutí vypíše.

## Seznam dětí

Přihlášky → Seznam dětí (`app/ChildrenList.php`) ukazuje přihlášené děti jednoho ročníku tak, jak je potřebuje hlavní vedoucí, v pořadí přihlášení: číslo, dítě, věk k prvnímu dni tábora (`tabory.termin_od`), holka/kluk podle rodného čísla (u dívek je k měsíci přičteno 50, od roku 2004 případně 70), nástup, výstup, ve stanu s, zdraví a poznámky, rodič s telefonem a e-mailem (odkaz mailto) a u ročníku, který ještě neskončil, Zaplaceno. Nahoře je přehled (počet dětí, holky, kluci, věk; Zaplaceno X z Y; Zbývá vybrat v Kč), filtr Všichni / Zaplaceno / Nezaplaceno (`?zaplaceno=ano|ne`) a pole Hledat jméno nebo e-mail, které v prohlížeči nechá jen řádky, kde se dítě, rodič nebo e-mail shoduje se všemi napsanými slovy (bez ohledu na diakritiku, hledaný text nejde do adresy stránky). Všechny sloupce se řadí kliknutím v prohlížeči. Rodné číslo a adresa v tabulce nejsou. Stáhnout CSV se všemi údaji dá všechno z tabulky `prihlasky` včetně rodného čísla, variabilního symbolu, adresy, e-mailu, sourozence, ceny a stavu platby, platby v potvrzení a odhlášených dětí (sloupec Stav), plus každý další sloupec databáze pod vlastním názvem (UTF-8 s BOM, středníky, české telefony jako „777 111 222“). Společný přístup k databázi obou stránek je v `app/Registrations.php` (název ročníku bere z `tabory.nazev`).

Odhlásit u dítěte ho odhlásí bez zásahu do databáze přihlášek: web si ID přihlášky zapíše do volby `tj_unregistered` (kdy a kdo) daného prostředí. Odhlášené dítě není v seznamu, počtech ani v Adresách rodičů (v CSV je se stavem odhlášen(a)), nedostane Napsat rodičům a nepočítá se jako sourozenec. Sekce Odhlášené děti pod tabulkou ho umí Znovu přihlásit. Řádek v tabulce `prihlasky` zůstává, takže stejné dítě nejde přihlásit formulářem znovu (chyba 5) a vrací ho administrátor. Odhlášení platí jen v prostředí, kde se udělalo (na produkci se dělá na produkci), a v phpMyAdminu ho nevidíte.

### Zaplaceno

Stav platby počítá `app/PaidStatus.php` jen pro ročník, který ještě neskončil (`tabory.termin_do`); u starších ročníků se platby nesledují a sloupec ani filtr se neukážou. Zaplaceno je dítě označené ručně, nebo když platby dosáhnou ceny (cena a cena pro sourozence jako u QR kódu); Částečně, když přišlo méně (ve filtru se počítá jako nezaplacené); jinak Nezaplaceno.

- Platby z banky web jen čte z tabulky `platby` databáze přihlášek (na produkci už existuje, zatím prázdná): podle `id_prihlasky`, jinak podle `vs` = číslo přihlášky (`prihlasky.id`), jen od roku před táborem do tří měsíců po něm. Napojení na účet popisuje skill `$tj-bank-payments` (`.agents/skills/tj-bank-payments/SKILL.md`).
- Označit zaplaceno u dítěte (hotovost, platba, kterou banka nespáruje) zapíše ID přihlášky do volby `tj_paid` (kdy a kdo) daného prostředí; Zrušit ruční označení ho smaže.
- Napsat rodičům má v kroku 3 Rozešlete volbu Komu: všem rodinám, rodinám s nezaplaceným dítětem, nebo se zaplaceným dítětem (s počty; Náhled a zkušební e-mail berou stejný výběr). E-mail pak má jména, zástupné texty i QR kódy jen za děti z výběru a při částečné platbě QR kód na zbývající částku („doplatek“). Historie rozesílání u ročníku napíše i výběr.

## Pošta

Přihlášky → Pošta (`app/Mailbox.php`, `admin.php?page=tj-posta`) čte schránku tábora (info@ na Seznam Email Profi) přes IMAP a odpovídá v šabloně webu. PHP na hostingu (8.5) nemá rozšíření imap, proto je klient v čistém PHP přes TLS socket (`app/Mail/ImapClient.php`), rozbor e-mailů (MIME, windows-1250, ISO-8859-2, RFC 2047/2231) v `app/Mail/MimeMessage.php` a kopie odeslaného e-mailu v `app/Mail/MimeBuilder.php`.

- Přihlášení je jen ve `wp-config.php` daného prostředí: `TJ_MAIL_USER` a `TJ_MAIL_PASSWORD` (heslo pro aplikace ze Seznamu), volitelně `TJ_MAIL_IMAP` (výchozí `ssl://imap.seznam.cz:993`). Bez nich stránka ukáže návod. Heslo nepatří do databáze, Gitu ani chatu.
- Vlevo složky ze serveru (Doručené, Odeslané, Koncepty, vlastní složky, Spam, Koš), vpravo 30 zpráv na stránku, nejnovější nahoře; nepřečtené tučně s tečkou, ikonka u zodpovězených a u zpráv s přílohou. Hledat (IMAP TEXT, i s diakritikou) se posílá metodou POST, aby jména nebyla v adrese a v logu serveru.
- U každé zprávy (Od, Komu, Kopie i Odpovědět na) se adresy porovnají s rodiči aktuálního ročníku z databáze přihlášek: v seznamu je sloupec Rodič s dětmi a telefonem, v detailu a v odpovědi zelený řádek s jménem, telefonem a dětmi. Bez databáze (lokál) se sloupec jen nevyplní.
- Detail zprávy: HTML v iframe se `sandbox` (bez skriptů, formulářů a přístupu k administraci), odkazy do nového okna, vložené obrázky (`cid:`) se ukážou, obrázky z internetu až po „Zobrazit obrázky“ (CSP v rámci), aby odesílatel nepoznal otevření. Přílohy se stahují přes `admin-post.php?action=tj_mail_file` vždy jako soubor (`application/octet-stream`, `nosniff`). Otevření zprávy na produkci ji označí jako přečtenou; mimo produkci se schránka jen čte (EXAMINE, BODY.PEEK).
- Napsat e-mail a Odpovědět: Komu a Kopie (víc adres čárkou, nabízí rodiče ročníku), předmět (u odpovědi „Re: …“), text s podpisem, volitelně původní zpráva v citaci, přílohy dohromady nejvýš 20 MB (nebo limit nahrávání serveru). Náhled ukáže e-mail v šabloně (`MailLayout::wrap`, bez věty v patičce). Odešle se přes `wp_mail()` od `contactEmail`, u odpovědi s `In-Reply-To` a `References`, takže zůstane ve vlákně. Na produkci se pak kopie uloží přes IMAP APPEND do složky Odeslané (podle `\Sent`, jinak podle názvu) a původní zpráva dostane `\Answered`; když se kopie nepovede, stránka to řekne. Mimo produkci se nic neodešle ani neuloží.
- Z obsahu schránky web nic neukládá (žádná cache, žádná volba); každé zobrazení se znovu připojí k serveru. Nahrané přílohy leží jen v dočasné složce do odeslání.
- Testy: `php theme/tests/MailboxTest.php` (IMAP odpovědi, MIME, párování rodičů, kopie do Odeslaných).

## Newsletter

Newsletter byl 12. 11. 2026 zrušen: web už adresy nesbírá, při publikaci aktuality nic nerozesílá a staré ověřovací ani odhlašovací odkazy nefungují. Tabulka `newsletter` v externí databázi zůstala beze změny; její smazání je samostatný krok správce databáze.

## E-mailová doprava

Šablona používá WordPress funkci `wp_mail()`. Konkrétní SMTP server nastavuje WordPress nebo serverové prostředí; přístupové údaje nepatří do šablony ani do `season.json`.

## LocalWP a stage

V prostředí, jehož `wp_get_environment_type()` není `production`, se po stejné vstupní validaci:

- nezapisuje do externí produkční databáze;
- neposílají skutečné e-maily;
- vrací simulovaný úspěšný výsledek a zapisuje diagnostiku do lokálního PHP logu.

Stage musí mít `WP_ENVIRONMENT_TYPE` nastavený na `staging`. Jinak by se mohl chovat jako produkce.

V prostředích `local` a `staging` je přihláška vidět i při uzavřeném ročníku (ladicí zobrazení), aby šla otestovat; vypnout ji lze `define('TJ_DEBUG_REGISTRATION_CTA', false);`. Na stage formuláře odesílají na `/test/index.php/odeslat-dotaz/`, protože jiné cesty pod `/test/` obsluhuje produkční server.

## Příprava roku 2027

1. V externí tabulce `tabory` vytvořit řádek s rokem, názvem, cenou a termínem.
2. Zapsat jeho přidělené ID jako řetězec do `registration.externalSeasonKey`.
3. Zkontrolovat `contactEmail`, `price.amount` a `price.siblingDiscount`.
4. V E-mail po přihlášce na produkci v části Platba zkontrolovat účet a termín a platbu zapnout, až je účet připravený; zkontrolovat, že text má `{platba}` (jinak „Obnovit výchozí text“). Napsat rodičům má vlastní nastavení platby, předvyplněné z posledního rozesílání.
5. Otestovat přihlášku mimo produkci v simulačním režimu.
6. Po nasazení provést jednu kontrolovanou produkční přihlášku a ověřit databázový řádek i doručení zpráv.

## Ochrana osobních údajů v nástrojích

- Variabilní symbol plateb je číslo přihlášky, ne rodné číslo (`PaymentQr::symbol()`); stejně tak párování plateb v `PaidStatus::received()`.
- Potvrzení přihlášky neposílá zdravotní údaje; rodné číslo ani adresu výchozí texty neobsahují.
- Seznam dětí: CSV se všemi údaji (rodná čísla, zdraví) stahuje až po potvrzení varování; ukládat jen do zabezpečeného úložiště a po táboře smazat.
- Přihláška má v kroku Zdraví povinné nezaškrtnuté políčko `souhlas_zdravi` (výslovný souhlas zákonného zástupce se zdravotními údaji, čl. 9 GDPR); bez něj handler vrátí chybu 18. Věta pod formulářem souhlas nenahrazuje, jen odkazuje na zásady.
- Uchování (`app/Retention.php`): půl roku po konci tábora nabídne Seznam dětí „Smazat citlivé údaje“ (rodné číslo, adresa, zdravotní poznámky, spolubydlící, telefon se vyprázdní), tři roky po konci „Smazat ročník“ (přihlášky se smažou, platby v `platby` zůstanou bez odkazu na přihlášku). Nic se nemaže samo; tlačítko se objeví, až je krok na řadě, a ptá se na potvrzení. Databázový uživatel webu potřebuje práva UPDATE a DELETE na `prihlasky`.
- Text zásad ochrany osobních údajů odpovídající těmto nástrojům je v `ZASADY-OCHRANY-OSOBNICH-UDAJU.md` (návrh ke kontrole správcem, pak na stránku `/ochrana-osobnich-udaju/`).
- Po SMTP na produkci nemá zapnuté protokolování e-mailů (ukládalo celé texty včetně údajů o dětech); nezapínat ho natrvalo.
- Úvodní stránka bere náhledy videí z `web_images/youtube/<id>.jpg`, když tam jsou (jinak z `i.ytimg.com`), a přehrávač se načte až po kliknutí z `youtube-nocookie.com`.
