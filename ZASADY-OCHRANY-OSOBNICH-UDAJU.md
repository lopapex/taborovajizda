# Zásady ochrany osobních údajů

Text žije ve WordPressu na stránce `/ochrana-osobnich-udaju/` (lokálně ID 3), ne tady. Od 7. 12. 2026 odpovídá tomu, co web a nástroje v administraci opravdu dělají. Při změně některé z těchto věcí uprav i stránku:

- správce: hlavní vedoucí (Matěj Vašek), kontakt info@taborovajizda.cz; po zápisu spolku se správcem stane spolek (postup ve skillu `$tj-migrate-content`, sekce Zásady ochrany osobních údajů);
- údaje z přihlášky a jejich právní důvody (`page-e-prihlaska.php`, `souhlas_zdravi` pro zdravotní údaje);
- variabilní symbol = číslo přihlášky (`PaymentQr::symbol()`);
- e-maily bez zdravotních údajů a rodných čísel, Pošta ukazuje kontakt z přihlášky (`app/Mailbox.php`);
- mazání: citlivé údaje (`Retention::SENSITIVE_COLUMNS`: rodné číslo, adresa, poznámka, spolubydlící, telefon) půl roku po táboře, celý ročník po třech letech (`app/Retention.php`);
- zpracovatelé: server martin-web.cz (web a databáze přihlášek, ČR), Seznam.cz Email Profi (schránka info@);
- web bez analytických cookies, YouTube až po kliknutí z youtube-nocookie.com, statická mapa z OpenStreetMap.
