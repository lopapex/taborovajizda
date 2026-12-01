<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme\Forms;

use TaborovaJizda\Theme\ExternalDatabase;
use TaborovaJizda\Theme\Home;
use TaborovaJizda\Theme\MailLayout;
use TaborovaJizda\Theme\Payment;
use TaborovaJizda\Theme\PaymentQr;
use TaborovaJizda\Theme\Registrations;
use TaborovaJizda\Theme\Season\Season;

/**
 * The e-mail parents get after the registration, and Přihlášky → E-mail po
 * přihlášce to edit and format it. The text lives in the WordPress option
 * `tj_registration_email` of each environment; without it the default below
 * is used. Placeholders such as {jmeno_ditete} are replaced with HTML-escaped
 * values from the registration, and MailLayout adds the logo and the footer.
 */
final class RegistrationEmail
{
    private const OPTION = 'tj_registration_email';
    public const PAGE = 'tj-email-po-prihlasce';
    private const ACTION = 'tj_registration_email';
    private const FULL_SUFFIX = ' (TÁBOR JIŽ OBSAZEN)';
    private const NOTE = 'Tento e-mail jste dostali, protože jste adresu uvedli v elektronické přihlášce na tábor. Odpovědět můžete přímo na něj.';
    /**
     * Switch of each environment: the form takes binding reservations instead of registrations
     * (while the association is being registered and payments are not ready) and the e-mail
     * uses the reservation text. Kept apart from the text, so "Obnovit výchozí text" leaves it.
     */
    public const RESERVATION = 'tj_registration_reservation';

    /** The per-child summary block of the e-mail (HTML from summary()). */
    public const SUMMARY = '{souhrn_deti}';
    /** Placeholders with a value per child; with siblings they list every child. */
    private const PER_CHILD = ['{jmeno_ditete}', '{datum_narozeni}', '{rodne_cislo}', '{spolubydlici}', '{nastup}', '{vystup}', '{poznamka}'];

    /** Placeholders of the camp, the same in both e-mails (this one and Napsat rodičům). */
    public const CAMP_PLACEHOLDERS = [
        '{tabor}' => 'název tábora',
        '{rok}' => 'rok',
        '{termin}' => 'termín, např. 15. 8. – 28. 8.',
        '{misto}' => 'místo tábora',
        '{mapa}' => 'odkaz na tábořiště v Google Mapách (jako na webu)',
        '{mapa_cz}' => 'odkaz na tábořiště na Mapy.cz (jako na webu)',
        '{cena}' => 'cena tábora v Kč',
        '{cena_sourozenec}' => 'cena za dalšího sourozence (sleva podle ročníku)',
        '{ucet}' => 'číslo účtu z nastavení platby tohoto e-mailu',
        '{splatnost}' => 'termín platby z nastavení platby tohoto e-mailu, např. 30. 6. 2027',
        '{email_tabora}' => 'e-mail tábora',
        '{web}' => 'adresa webu',
    ];

    /** Placeholder => what it shows, in the order of the form. */
    public const PLACEHOLDERS = self::CAMP_PLACEHOLDERS + [
        '{jmeno_ditete}' => 'jméno a příjmení dítěte (u víc dětí všechna jména)',
        '{pocet_deti}' => 'kolik dětí rodič přihlásil',
        '{datum_narozeni}' => 'datum narození',
        '{rodne_cislo}' => 'rodné číslo',
        '{adresa}' => 'adresa bydliště',
        '{kontakt_jmeno}' => 'jméno kontaktní osoby',
        '{kontakt_telefon}' => 'telefon',
        '{kontakt_email}' => 'e-mail',
        '{spolubydlici}' => 's kým chce být ve stanu',
        '{nastup}' => 'kde se připojí (Žamberk, Hradec Králové…)',
        '{vystup}' => 'kam pojede z tábora',
        '{poznamka}' => 'zdravotní potřeby a poznámky (zdravotní údaje, do e-mailu je raději nedávejte)',
        '{souhrn_deti}' => 'shrnutí za každé dítě: jméno, narození, stan, nástup a výstup (bez zdravotních údajů)',
        '{platba}' => 'sekce Platba s QR kódem z rozbalovací části Platba níže (když je vypnutá, věta, že pokyny přijdou)',
        '{obsazeno}' => 'text pro obsazený tábor (jinak nic)',
    ];

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    public function addPage(): void
    {
        // A tab of Pošta (Mailbox::TABS); its menu entry is hidden.
        add_submenu_page(Registrations::MENU, 'Pošta – po přihlášce', 'Po přihlášce', 'manage_options', self::PAGE, [$this, 'render']);
    }

    /** Whether the form takes binding reservations (the switch in Pošta → Po přihlášce). */
    public static function reservation(): bool
    {
        return function_exists('get_option') && (bool) get_option(self::RESERVATION, false);
    }

    /** @return array{subject: string, body: string, full: string, reservation_subject: string, reservation_body: string} */
    public static function defaults(): array
    {
        return [
            'subject' => 'Přihláška přijata: {jmeno_ditete} – {tabor} {rok}',
            'body' => <<<'HTML'
<h2>Přihlášku jsme přijali</h2>
<p>Dobrý den,<br>děkujeme, přihláška pro <strong>{jmeno_ditete}</strong> na tábor <strong>{tabor}</strong> ({termin} {rok}, <a href="{mapa}">{misto}</a>) k nám v pořádku dorazila.</p>
<p>{obsazeno}</p>
<p>{platba}</p>
<h3>Co dítě odevzdá v den odjezdu</h3>
<ul>
<li><strong>Potvrzení lékaře o zdravotní způsobilosti</strong> – platí dva roky, poslouží i potvrzení ze školní akce nebo jiného tábora.</li>
<li><strong>Prohlášení o bezinfekčnosti a souhlas s fotografiemi</strong> – datum nesmí být starší než 24 hodin.</li>
<li><strong>Zmocnění pro zdravotníka</strong></li>
<li><strong>Kopii kartičky zdravotní pojišťovny</strong></li>
</ul>
<p>Formuláře jsou ke stažení v <a href="https://taborovajizda.cz/dokumenty/">dokumentech</a>. Co zabalit, poradí <a href="https://taborovajizda.cz/obsah-taboroveho-kufru/">obsah táborového kufru</a>. Časy vlaků zveřejníme na webu nejpozději 14 dní před odjezdem.</p>
<h3>Shrnutí přihlášky</h3>
<p>{souhrn_deti}</p>
<p>Kontakt: {kontakt_jmeno}, {kontakt_telefon}, {kontakt_email}</p>
<p>Je v přihlášce chyba? Odpovězte na tento e-mail (<a href="mailto:{email_tabora}">{email_tabora}</a>) a opravíme ji.</p>
<p>Těšíme se na viděnou<br>Tým Táborové jízdy</p>
HTML,
            'full' => '<p><strong>Tábor je už plně obsazený.</strong> Přihlášku jsme zařadili mezi náhradníky, a když se uvolní místo, ozveme se. <strong>Zatím prosím neplaťte.</strong></p>',
            'reservation_subject' => 'Rezervace přijata: {jmeno_ditete} – {tabor} {rok}',
            'reservation_body' => <<<'HTML'
<h2>Rezervaci jsme přijali</h2>
<p>Dobrý den,<br>děkujeme, závazná rezervace pro <strong>{jmeno_ditete}</strong> na tábor <strong>{tabor}</strong> ({termin} {rok}, <a href="{mapa}">{misto}</a>) k nám v pořádku dorazila.</p>
<p>{obsazeno}</p>
<h3>Proč letos rezervace</h3>
<p>Po dvanácti letech pořádání táborů se zapisujeme do spolkového rejstříku. Úřední postupy chvíli trvají, a proto letos místo tradiční přihlášky přijímáme <strong>závazné rezervace</strong>. Všechny dokumenty a pokyny k platbě Vám pošleme e-mailem hned, jak bude zápis úředně hotový. <strong>Zatím prosím nic neplaťte.</strong></p>
<h3>Co dítě odevzdá v den odjezdu</h3>
<ul>
<li><strong>Potvrzení lékaře o zdravotní způsobilosti</strong> – platí dva roky, poslouží i potvrzení ze školní akce nebo jiného tábora.</li>
<li><strong>Prohlášení o bezinfekčnosti a souhlas s fotografiemi</strong> – datum nesmí být starší než 24 hodin.</li>
<li><strong>Zmocnění pro zdravotníka</strong></li>
<li><strong>Kopii kartičky zdravotní pojišťovny</strong></li>
</ul>
<p>Formuláře Vám pošleme spolu s pokyny k platbě. Co zabalit, poradí <a href="https://taborovajizda.cz/obsah-taboroveho-kufru/">obsah táborového kufru</a>. Časy vlaků zveřejníme na webu nejpozději 14 dní před odjezdem.</p>
<h3>Shrnutí rezervace</h3>
<p>{souhrn_deti}</p>
<p>Kontakt: {kontakt_jmeno}, {kontakt_telefon}, {kontakt_email}</p>
<p>Je v rezervaci chyba? Odpovězte na tento e-mail (<a href="mailto:{email_tabora}">{email_tabora}</a>) a opravíme ji.</p>
<p>Těšíme se na viděnou<br>Tým Táborové jízdy</p>
HTML,
        ];
    }

    /** @return array{subject: string, body: string, full: string, reservation_subject: string, reservation_body: string} */
    public static function template(): array
    {
        $saved = get_option(self::OPTION);

        return is_array($saved) ? array_intersect_key($saved, self::defaults()) + self::defaults() : self::defaults();
    }

    /** The camp row of the active season; the last one when the season has no key. */
    public static function camp(\mysqli $connection, Season $season): ?array
    {
        $key = $season->externalSeasonKey();
        if ($key !== null) {
            $statement = $connection->prepare('SELECT * FROM tabory WHERE id = ? LIMIT 1');
            $id = (int) $key;
            $statement->bind_param('i', $id);
            $statement->execute();
            $result = $statement->get_result();
        } else {
            $result = $connection->query('SELECT * FROM tabory ORDER BY id DESC LIMIT 1');
        }
        $camp = $result ? $result->fetch_assoc() : null;

        return is_array($camp) ? $camp : null;
    }

    /**
     * @param array{subject: string, body: string, full: string} $template
     * @param array<string, string> $values Placeholder => plain-text value.
     * @return array{subject: string, html: string}
     */
    public static function compose(array $template, array $values, bool $full, array $blocks = [], bool $reservation = false): array
    {
        if ($reservation) {
            $template = ['subject' => $template['reservation_subject'] ?? '', 'body' => $template['reservation_body'] ?? ''] + $template;
        }
        $html = [];
        foreach ($values as $placeholder => $value) {
            $html[$placeholder] = $value === '' ? '-' : nl2br(esc_html($value), false);
        }
        $notice = $full ? $template['full'] : '';
        $body = str_replace(['<p>{obsazeno}</p>', '{obsazeno}'], $notice, $template['body']);
        // Blocks are HTML (the payment section), so they replace a paragraph of their own and are not escaped.
        foreach ($blocks + [Payment::PLACEHOLDER => '', self::SUMMARY => ''] as $placeholder => $block) {
            $body = str_replace(['<p>' . $placeholder . '</p>', $placeholder], $block, $body);
        }
        $body = strtr($body, $html);
        $subject = strtr($template['subject'], $values + ['{obsazeno}' => '']) . ($full ? self::FULL_SUFFIX : '');

        return ['subject' => trim(preg_replace('/\s+/u', ' ', $subject) ?? ''), 'html' => MailLayout::wrap($body, self::NOTE)];
    }

    /**
     * The active season when the camp row is its camp, else null (an older camp
     * in Napsat rodičům, whose values then come from the row).
     */
    public static function seasonOf(?array $camp): ?Season
    {
        $season = Season::current();
        $key = $season->externalSeasonKey();
        if ($camp === null || $key === null || (int) $key === (int) ($camp['id'] ?? 0)) {
            return $season;
        }

        return null;
    }

    /**
     * CAMP_PLACEHOLDERS: from the season when it is the camp's, else from the
     * camp row, with the price and account from the e-mail's payment settings
     * (the registration e-mail's when none are given).
     *
     * @return array<string, string>
     */
    public static function campValues(?Season $season, ?array $camp, ?array $settings = null): array
    {
        $settings ??= Payment::settings();
        [$price, $sibling] = Payment::amounts($settings, $camp, $season);
        $date = static fn (?\DateTimeInterface $seasonDate, string $column): string => $seasonDate?->format('j. n.')
            ?? (($campDate = date_create_immutable_from_format('!Y-m-d', (string) ($camp[$column] ?? ''))) ? $campDate->format('j. n.') : '');
        $start = $date($season?->startDate(), 'termin_od');
        $end = $date($season?->endDate(), 'termin_do');
        $year = $season?->year() ?? (isset($camp['rok']) && (int) $camp['rok'] > 0 ? (int) $camp['rok']
            : ((date_create_immutable_from_format('!Y-m-d', (string) ($camp['termin_od'] ?? '')) ?: null)?->format('Y')));

        $map = $season !== null ? Home::mapLinks($season) : [];

        return [
            '{tabor}' => Home::dashes($season?->title() ?? trim((string) ($camp['nazev'] ?? ''))),
            '{rok}' => (string) ($year ?? ''),
            // The invisible joiner keeps Gmail from reading "Splzov (15. 8." as a street address and linking a map.
            '{termin}' => $start !== '' && $end !== '' ? "\u{200C}$start – $end" : '',
            '{misto}' => (string) ($season?->location() ?? ''),
            '{mapa}' => (string) ($map['google'] ?? ''),
            '{mapa_cz}' => (string) ($map['mapy'] ?? ''),
            '{cena}' => $price === null ? '' : (string) $price,
            '{cena_sourozenec}' => $sibling === null ? '' : (string) $sibling,
            '{ucet}' => (string) $settings['account'],
            '{splatnost}' => Payment::due($settings)->format('j. n. Y'),
            '{email_tabora}' => Season::current()->contactEmail(),
            '{web}' => function_exists('home_url') ? home_url('/') : '',
        ];
    }

    /** @return array<string, string> */
    public static function values(Season $season, ?array $camp, array $registration): array
    {
        $birth = date_create_immutable_from_format('!Y-m-d', (string) ($registration['birthDate'] ?? ''));

        return self::campValues($season, $camp) + [
            '{jmeno_ditete}' => trim(($registration['firstName'] ?? '') . ' ' . ($registration['lastName'] ?? '')),
            '{pocet_deti}' => '1',
            '{datum_narozeni}' => $birth ? $birth->format('j. n. Y') : (string) ($registration['birthDate'] ?? ''),
            '{rodne_cislo}' => (string) ($registration['personalId'] ?? ''),
            '{adresa}' => (string) ($registration['address'] ?? ''),
            '{kontakt_jmeno}' => (string) ($registration['contactName'] ?? ''),
            '{kontakt_telefon}' => Registrations::phone((string) ($registration['contactPhone'] ?? '')),
            '{kontakt_email}' => (string) ($registration['email'] ?? ''),
            '{spolubydlici}' => (string) ($registration['roommate'] ?? ''),
            '{nastup}' => RegistrationHandler::ARRIVALS[$registration['arrival'] ?? ''] ?? (string) ($registration['arrival'] ?? ''),
            '{vystup}' => RegistrationHandler::DEPARTURES[$registration['departure'] ?? ''] ?? (string) ($registration['departure'] ?? ''),
            '{poznamka}' => (string) ($registration['note'] ?? ''),
        ];
    }

    public function handle(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění upravit e-mail po přihlášce.', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);

        $step = sanitize_key(wp_unslash((string) ($_POST['step'] ?? '')));
        $back = admin_url('admin.php?page=' . self::PAGE);
        if ($step === 'reset') {
            delete_option(self::OPTION);
            // The payment texts go back too; the account, prices and the switch stay.
            Payment::save(Payment::CONFIRMATION, array_intersect_key(Payment::defaults(), ['text' => 1, 'off' => 1]) + Payment::settings());
            delete_transient(self::draftKey());
            wp_safe_redirect(add_query_arg('tj_done', 'reset', $back));
            exit;
        }

        $draft = [
            'subject' => trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', wp_unslash((string) ($_POST['subject'] ?? ''))) ?? ''),
            'body' => wp_kses_post(wp_unslash((string) ($_POST['body'] ?? ''))),
            'full' => wp_kses_post(wp_unslash((string) ($_POST['full'] ?? ''))),
            'reservation_subject' => trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', wp_unslash((string) ($_POST['reservation_subject'] ?? ''))) ?? ''),
            'reservation_body' => wp_kses_post(wp_unslash((string) ($_POST['reservation_body'] ?? ''))),
            'reservation' => ! empty($_POST['reservation']),
            'payment' => Payment::fromRequest(Payment::settings()),
        ];
        foreach (['reservation_subject', 'reservation_body'] as $key) {
            if (trim(wp_strip_all_tags($draft[$key])) === '') {
                $draft[$key] = self::defaults()[$key];
            }
        }
        if ($draft['subject'] === '' || trim(wp_strip_all_tags($draft['body'])) === '') {
            set_transient(self::draftKey(), $draft, DAY_IN_SECONDS);
            wp_safe_redirect(add_query_arg(['tj_done' => 'empty', 'tj_draft' => 1], $back));
            exit;
        }

        if ($step === 'save') {
            $payment = $draft['payment'];
            if ($payment['enabled'] && Payment::problem($payment, Payment::camp()) !== null) {
                set_transient(self::draftKey(), $draft, DAY_IN_SECONDS);
                wp_safe_redirect(add_query_arg(['tj_done' => 'payment-invalid', 'tj_draft' => 1], $back) . '#platba');
                exit;
            }
            update_option(self::RESERVATION, $draft['reservation'], false);
            unset($draft['payment'], $draft['reservation']);
            Payment::save(Payment::CONFIRMATION, $payment);
            update_option(self::OPTION, $draft + ['updated' => time(), 'user' => (string) wp_get_current_user()->display_name], false);
            delete_transient(self::draftKey());
            wp_safe_redirect(add_query_arg('tj_done', 'saved', $back));
            exit;
        }

        set_transient(self::draftKey(), $draft, DAY_IN_SECONDS);
        $done = 'preview';
        if ($step === 'test') {
            $mail = self::sample($draft, 1, false);
            // The test shows the text of the chosen mode.
            $to = MailLayout::requestedTestAddress();
            $from = Season::current()->contactEmail();
            $sent = $to !== '' && wp_mail($to, '[Zkouška] ' . $mail['subject'], $mail['html'], [
                "From: Táborová jízda <$from>",
                'Content-Type: text/html; charset=UTF-8',
            ]);
            $done = $sent ? 'tested' : 'test-failed';
        }
        wp_safe_redirect(add_query_arg(['tj_done' => $done, 'tj_draft' => 1], $back));
        exit;
    }

    public function render(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění upravit e-mail po přihlášce.');
        }

        $saved = get_option(self::OPTION);
        $draft = isset($_GET['tj_draft']) ? get_transient(self::draftKey()) : false;
        $template = is_array($draft) ? $draft : self::template();
        $template['payment'] = is_array($draft['payment'] ?? null) ? $draft['payment'] + Payment::defaults() : Payment::settings();
        $template['reservation'] = is_array($draft) ? ! empty($draft['reservation']) : self::reservation();
        $template += self::defaults();
        $camp = Payment::camp();
        $paymentProblem = Payment::problem($template['payment'], $camp);
        $done = sanitize_key(wp_unslash((string) ($_GET['tj_done'] ?? '')));
        $to = MailLayout::testAddress();
        $notices = [
            'saved' => ['success', self::reservation() ? 'Uloženo. Formulář teď přijímá závazné rezervace a další rezervace dostanou text rezervace.' : 'Uloženo. Další přihlášky dostanou tento e-mail.'],
            'reset' => ['success', 'Obnoven výchozí text e-mailu.'],
            'tested' => ['success', "Zkušební e-mail s ukázkovou přihláškou odešel na $to. Text zatím není uložený."],
            'test-failed' => ['error', 'Zkušební e-mail se nepodařilo odeslat; zkontrolujte adresu. Text zatím není uložený.'],
            'preview' => ['warning', 'Náhled ukazuje neuložený návrh.'],
            'empty' => ['error', 'Předmět ani text e-mailu nesmí být prázdný. Nic se neuložilo.'],
            'payment-invalid' => ['error', 'Neuloženo: ' . ($paymentProblem ?? '') . ' Platbu bez toho nejde zapnout.'],
        ];
        $preview = self::sample($template, 1, false);
        $previewSiblings = self::sample($template, 2, false);
        $previewFull = self::sample($template, 1, true);
        $payment = Payment::settings();
        $paymentOn = Payment::confirmationHasPayment($camp);
        $paymentUrl = '#platba';
        // The preview opens by itself after "Náhled" (the draft is saved on the server, so it is exactly what is written).
        $previews = [
            'one' => ['Jedno dítě', $preview],
            'siblings' => ['Dva sourozenci', $previewSiblings],
            'full' => ['Obsazený tábor', $previewFull],
        ];
        \TaborovaJizda\Theme\Mailbox::shellStyles();
        ?>
        <div class="wrap tj-mailbox tj-mail-tool tj-confirmation">
            <?php \TaborovaJizda\Theme\Mailbox::renderTabs('potvrzeni'); ?>
            <p class="tj-lead">
                Co rodič dostane hned po odeslání přihlášky.
                <?php
                echo Registrations::tip( // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in tip()
                    'Kopie jde na ' . Season::current()->contactEmail() . '. '
                    . (is_array($saved) && isset($saved['updated']) ? 'Naposledy upravil(a) ' . $saved['user'] . ', ' . wp_date('j. n. Y H:i', (int) $saved['updated']) . '.' : 'Zatím se posílá výchozí text.')
                );
                ?>
            </p>
            <?php if (isset($notices[$done])) : ?>
                <div class="notice notice-<?php echo esc_attr($notices[$done][0]); ?> inline"><p><?php echo esc_html($notices[$done][1]); ?></p></div>
            <?php endif; ?>
            <?php if (wp_get_environment_type() !== 'production') : ?>
                <div class="notice notice-warning inline"><p>Text se ukládá jen do tohoto prostředí (<?php echo esc_html(wp_get_environment_type()); ?>) a e-maily se tu jen simulují. Na produkci ho upravte v její administraci.</p></div>
            <?php endif; ?>

            <?php if (! str_contains($template['body'], Payment::PLACEHOLDER) && ! $template['payment']['enabled']) : ?>
                <div class="tj-state"><strong>Platba je vypnutá a <code><?php echo esc_html(Payment::PLACEHOLDER); ?></code> v textu není:</strong> e-mail bude bez platby i bez věty, že pokyny přijdou. Zaškrtnutí „Posílat platbu“ ho do textu vrátí. <a href="<?php echo esc_url($paymentUrl); ?>">Nastavit platbu</a></div>
            <?php elseif (! str_contains($template['body'], Payment::PLACEHOLDER)) : ?>
                <div class="tj-state is-warn"><strong>V textu chybí <code><?php echo esc_html(Payment::PLACEHOLDER); ?></code>, takže se do e-mailu nedostane platba.</strong> Vložte ho tam, kde má být sekce Platba, nebo obnovte výchozí text.</div>
            <?php elseif ($paymentOn) : ?>
                <div class="tj-state is-on"><strong>Platba je zapnutá:</strong> místo <code><?php echo esc_html(Payment::PLACEHOLDER); ?></code> je sekce s QR kódem (<?php echo esc_html($payment['account']); ?>). <a href="<?php echo esc_url($paymentUrl); ?>">Upravit platbu</a></div>
            <?php else : ?>
                <div class="tj-state"><strong>Platba je vypnutá:</strong> místo <code><?php echo esc_html(Payment::PLACEHOLDER); ?></code> je věta, že pokyny přijdou. <a href="<?php echo esc_url($paymentUrl); ?>">Nastavit a zapnout platbu</a></div>
            <?php endif; ?>

            <form method="post" id="tj-email-form" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="tj-card">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <?php wp_nonce_field(self::ACTION); ?>
                <div class="tj-state<?php echo $template['reservation'] ? ' is-on' : ''; ?> tj-reservation-switch">
                    <label><input type="checkbox" name="reservation" value="1" <?php checked($template['reservation']); ?>> <strong>Závazná rezervace místo přihlášky</strong></label>
                    <span class="description">Formulář na webu bude „Závazná rezervace na tábor“ a rodiče dostanou text rezervace níže (dokumenty a platba přijdou e-mailem později). Vypněte, až bude platba připravená. Platí jen pro toto prostředí, změna se projeví po uložení.</span>
                </div>
                <p>
                    <label for="tj-email-subject">Předmět <?php echo Registrations::tip('Když je tábor obsazený, přidá se na konec „' . trim(self::FULL_SUFFIX) . '“.'); // phpcs:ignore WordPress.Security.EscapeOutput ?></label>
                    <input type="text" id="tj-email-subject" name="subject" class="large-text" value="<?php echo esc_attr($template['subject']); ?>" required>
                </p>
                <label for="tj_email_body">Text e-mailu</label>
                <?php wp_editor($template['body'], 'tj_email_body', Payment::editorSettings('body', 22)); ?>
                <details class="tj-more">
                    <summary>Zástupné texty: v e-mailu se nahradí údaji z přihlášky</summary>
                    <table class="widefat striped" style="margin-top:.5rem">
                        <tbody>
                            <?php foreach (self::PLACEHOLDERS as $placeholder => $label) : ?>
                                <tr><td style="width:12rem"><code><?php echo esc_html($placeholder); ?></code></td><td><?php echo esc_html($label); ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="description">Prázdný údaj se ukáže jako „-“. Přihlásí-li rodič víc dětí najednou, dostane jeden e-mail: <code>{souhrn_deti}</code> a <code>{platba}</code> ukážou každé dítě zvlášť a ostatní údaje dítěte vypíšou všechny děti. Rodné číslo, adresa ani zdravotní údaje ve výchozím textu nejsou: rodiče je znají, e-mail není šifrovaný a při překlepu v adrese by je dostal cizí člověk. Logo nahoře a patičku s kontakty přidá web sám.</p>
                </details>
                <details class="tj-more" id="rezervace"<?php echo $template['reservation'] ? ' open' : ''; ?>>
                    <summary>Text e-mailu při závazné rezervaci <?php echo $template['reservation'] ? '(používá se)' : '(nepoužívá se)'; ?></summary>
                    <p class="description">Posílá se místo textu výše, když je zapnutá závazná rezervace. Zástupné texty jsou stejné; <code>{platba}</code> do něj nedávejte, platba přijde později.</p>
                    <p>
                        <label for="tj-email-reservation-subject">Předmět</label>
                        <input type="text" id="tj-email-reservation-subject" name="reservation_subject" class="large-text" value="<?php echo esc_attr($template['reservation_subject']); ?>">
                    </p>
                    <?php wp_editor($template['reservation_body'], 'tj_email_reservation_body', Payment::editorSettings('reservation_body', 18)); ?>
                </details>
                <details class="tj-more">
                    <summary>Text pro obsazený tábor</summary>
                    <p class="description">Vloží se místo <code>{obsazeno}</code>, jen když je tábor plný. Platba se pak neposílá.</p>
                    <?php wp_editor($template['full'], 'tj_email_full', Payment::editorSettings('full', 5)); ?>
                </details>
                <?php $paymentBlocked = $template['payment']['enabled'] && $paymentProblem !== null; ?>
                <details class="tj-more" id="platba"<?php echo $paymentBlocked ? ' open' : ''; ?>>
                    <summary>Platba <?php echo $paymentOn ? '(zapnutá)' : '(vypnutá)'; ?></summary>
                    <?php if ($paymentBlocked) : ?>
                        <div class="tj-state is-warn"><strong>Platba se zatím neposílá:</strong> <?php echo esc_html($paymentProblem); ?> Do té doby rodiče dostanou text „Když je platba vypnutá“.</div>
                    <?php endif; ?>
                    <ol class="tj-steps">
                        <li>Vyplňte účet a cenu a dejte <em>Náhled</em> (text se neuloží).</li>
                        <li>QR kód z náhledu načtěte bankovní aplikací a zkontrolujte účet a částku. <strong>Nic neplaťte.</strong></li>
                        <li>Zaškrtněte <em>Posílat platbu</em> a uložte. Od té chvíle ji dostane každá nová přihláška.</li>
                    </ol>
                    <p class="tj-switch">
                        <label><input type="checkbox" name="payment_enabled" value="1" <?php checked($template['payment']['enabled']); ?>> <strong>Posílat platbu s QR kódem v tomto e-mailu</strong></label>
                        <span class="description">Obsazený tábor ji nedostane nikdy: náhradníci zatím neplatí.</span>
                    </p>
                    <?php Payment::fields($template['payment'], $camp, 'tj-confirmation-payment'); ?>
                    <p><strong>Když je platba vypnutá</strong> <span class="description">(vloží se místo <code><?php echo esc_html(Payment::PLACEHOLDER); ?></code>, když ho v textu necháte; odškrtnutí platby ho z textu odebere)</span></p>
                    <?php wp_editor($template['payment']['off'], 'tj_confirmation_payment_off', Payment::editorSettings('payment_off', 4)); ?>
                    <p class="description">Rodičům přihlášeným dřív pošlete platbu v <a href="<?php echo esc_url(admin_url('admin.php?page=' . \TaborovaJizda\Theme\Mailbox::PAGE . '&napsat=rodice')); ?>">Pošta → Napsat e-mail → Všem rodičům</a>; má vlastní nastavení platby se stejnými výchozími hodnotami.</p>
                </details>
                <script>
                    // Links to #platba (the state above, old links to Přihlášky → Platba) open the accordion.
                    (() => {
                        const open = () => { if (location.hash === '#platba') document.getElementById('platba').open = true; };
                        open();
                        window.addEventListener('hashchange', open);
                    })();
                    // Posílat platbu puts {platba} into the text (after {obsazeno}, as in the default) and takes it out when unchecked.
                    (() => {
                        const toggle = document.querySelector('#tj-email-form input[name="payment_enabled"]');
                        const placeholder = <?php echo wp_json_encode(Payment::PLACEHOLDER); ?>;
                        toggle?.addEventListener('change', () => {
                            const editor = window.tinymce?.get('tj_email_body');
                            const visual = editor && !editor.isHidden();
                            const field = document.getElementById('tj_email_body');
                            let html = visual ? editor.getContent() : field.value;
                            if (toggle.checked && !html.includes(placeholder)) {
                                const paragraph = `<p>${placeholder}</p>`;
                                const full = html.search(/<p>\s*\{obsazeno\}\s*<\/p>/);
                                const firstEnd = html.indexOf('</p>');
                                if (full >= 0) {
                                    const end = html.indexOf('</p>', full) + 4;
                                    html = `${html.slice(0, end)}\n${paragraph}${html.slice(end)}`;
                                } else if (firstEnd >= 0) {
                                    html = `${html.slice(0, firstEnd + 4)}\n${paragraph}${html.slice(firstEnd + 4)}`;
                                } else {
                                    html = `${html}\n${paragraph}`;
                                }
                            } else if (!toggle.checked && html.includes(placeholder)) {
                                html = html.replace(/<p>\s*\{platba\}\s*<\/p>\n?/g, '').replaceAll(placeholder, '');
                            } else {
                                return;
                            }
                            if (visual) {
                                editor.setContent(html);
                                editor.save();
                            } else {
                                field.value = html;
                            }
                        });
                    })();
                </script>
                <div class="tj-pm-send">
                    <button class="button button-primary" name="step" value="save">Uložit</button>
                    <?php // Náhled keeps the text as an unsaved draft and the page opens the preview of exactly that. ?>
                    <button class="button" name="step" value="preview"><span class="dashicons dashicons-visibility" aria-hidden="true"></span> Náhled</button>
                    <details class="tj-pm-test">
                        <summary class="button-link">Poslat zkoušku</summary>
                        <div class="tj-test">
                            <label class="screen-reader-text" for="tj-email-test-to">Zkušební e-mail na</label>
                            <input type="email" id="tj-email-test-to" name="test_to" value="<?php echo esc_attr($to); ?>">
                            <button class="button" name="step" value="test">Poslat</button>
                            <?php echo Registrations::tip('S ukázkovou přihláškou a s tím, co je právě napsané. Text se tím neuloží.'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                        </div>
                    </details>
                    <button class="button-link button-link-delete tj-push" name="step" value="reset" formnovalidate data-confirm="Vrátit výchozí text e-mailu i texty platby? Upravené texty se smažou, účet a ceny zůstanou.">Obnovit výchozí text</button>
                </div>
                <?php if (is_array($draft)) : ?>
                    <p class="description tj-draft-note"><span class="dashicons dashicons-edit" aria-hidden="true"></span> Text je neuložený návrh: uložte ho, nebo zavřete stránku bez uložení.</p>
                <?php endif; ?>
            </form>

            <dialog class="tj-preview-dialog" data-confirmation-preview<?php echo is_array($draft) ? ' data-open' : ''; ?> aria-label="Náhled e-mailu po přihlášce">
                <div class="tj-preview-dialog-head">
                    <nav class="tj-segmented" aria-label="Ukázková přihláška">
                        <?php foreach ($previews as $key => [$label]) : ?>
                            <a href="#" data-preview-tab="<?php echo esc_attr($key); ?>"<?php echo $key === 'one' ? ' aria-current="true"' : ''; ?>><?php echo esc_html($label); ?></a>
                        <?php endforeach; ?>
                    </nav>
                    <button type="button" class="tj-preview-close" data-preview-close aria-label="Zavřít náhled"><span class="dashicons dashicons-no-alt"></span></button>
                </div>
                <iframe title="Náhled e-mailu" sandbox="allow-same-origin"></iframe>
                <p class="description tj-preview-foot">Předmět: <strong data-preview-subject></strong><?php echo is_array($draft) ? ' · neuložený návrh' : ''; ?></p>
                <script type="application/json" data-previews><?php echo wp_json_encode(array_map(static fn (array $item): array => ['html' => $item[1]['html'], 'subject' => $item[1]['subject']], $previews), JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
            </dialog>
            <script>
                (() => {
                    const dialog = document.querySelector('[data-confirmation-preview]');
                    const frame = dialog.querySelector('iframe');
                    const previews = JSON.parse(dialog.querySelector('[data-previews]').textContent);
                    const show = (key) => {
                        frame.srcdoc = previews[key].html;
                        dialog.querySelector('[data-preview-subject]').textContent = previews[key].subject;
                        dialog.querySelectorAll('[data-preview-tab]').forEach((tab) => tab.toggleAttribute('aria-current', tab.dataset.previewTab === key));
                    };
                    dialog.querySelectorAll('[data-preview-tab]').forEach((tab) => tab.addEventListener('click', (event) => {
                        event.preventDefault();
                        show(tab.dataset.previewTab);
                    }));
                    dialog.querySelector('[data-preview-close]').addEventListener('click', () => dialog.close());
                    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
                    show('one');
                    if (dialog.hasAttribute('data-open')) dialog.showModal();
                })();
            </script>
        </div>
        <?php
        MailLayout::adminStyles();
        \TaborovaJizda\Theme\Mailbox::busyScript();
    }

    /**
     * Values of several children for one e-mail: the family's from the first
     * child, the names joined ("Anna, Petr a Ema"), and every other per-child
     * value once when the children share it, else one line per child.
     *
     * @param non-empty-list<array<string, string>> $sets values() of each child.
     * @return array<string, string>
     */
    public static function mergeValues(array $sets): array
    {
        $merged = $sets[0];
        if (count($sets) === 1) {
            return $merged;
        }
        $names = array_column($sets, '{jmeno_ditete}');
        $merged['{jmeno_ditete}'] = implode(', ', array_slice($names, 0, -1)) . ' a ' . end($names);
        $merged['{pocet_deti}'] = (string) count($sets);
        foreach (self::PER_CHILD as $placeholder) {
            $values = array_column($sets, $placeholder);
            if ($placeholder === '{jmeno_ditete}' || count(array_unique($values)) === 1) {
                continue;
            }
            $merged[$placeholder] = implode("\n", array_map(
                static fn (array $set): string => $set['{jmeno_ditete}'] . ': ' . ($set[$placeholder] === '' ? '-' : $set[$placeholder]),
                $sets
            ));
        }

        return $merged;
    }

    /**
     * {souhrn_deti}: one paragraph per child, HTML-escaped. Without the health notes:
     * they are special-category data (GDPR art. 9) and e-mail is not encrypted.
     *
     * @param list<array<string, string>> $sets values() of each child.
     */
    public static function summary(array $sets): string
    {
        $show = static fn (string $value): string => $value === '' ? '-' : nl2br(esc_html($value), false);
        $html = '';
        foreach ($sets as $set) {
            $html .= '<p><strong>' . $show($set['{jmeno_ditete}']) . '</strong>, datum narození ' . $show($set['{datum_narozeni}'])
                . '<br>Ve stanu s: ' . $show($set['{spolubydlici}'])
                . '<br>Připojí se: ' . $show($set['{nastup}'])
                . '<br>Z tábora pojede: ' . $show($set['{vystup}']) . '</p>';
        }

        return $html;
    }

    /** The e-mail for made-up children (one, or a pair of siblings) for the previews and the test e-mail. */
    private static function sample(array $template, int $children, bool $full): array
    {
        $sets = array_slice(self::sampleSets(), 0, $children);
        $payment = [];
        foreach ($sets as $index => $set) {
            $payment[] = ['reference' => PaymentQr::SAMPLE, 'name' => $set['{jmeno_ditete}'], 'sibling' => $index > 0];
        }

        $camp = Payment::camp();
        $values = self::mergeValues($sets);
        if (is_array($template['payment'] ?? null)) {
            // The draft's account and prices also fill {ucet}, {cena}… in the text.
            $values = self::campValues(Season::current(), $camp, $template['payment']) + $values;
        }

        $template += self::defaults();

        return self::compose($template, $values, $full, [
            Payment::PLACEHOLDER => Payment::forRegistration($camp, $payment, $full, $template['payment'] ?? null),
            self::SUMMARY => self::summary($sets),
        ], (bool) ($template['reservation'] ?? self::reservation()));
    }

    /**
     * Two made-up siblings with the active season's data.
     *
     * @return list<array<string, string>>
     */
    private static function sampleSets(): array
    {
        static $sets = null;
        if ($sets !== null) {
            return $sets;
        }
        $season = Season::current();
        $camp = null;
        if (($season->jsonSerialize()['price']['amount'] ?? null) === null || $season->startDate() === null) {
            try {
                $database = new ExternalDatabase();
                $camp = self::camp($database->connection(), $season);
            } catch (\Throwable) {
                // Without the registration database the preview only misses the price.
            }
        }

        $family = [
            'address' => 'Táborová 12, 110 00 Praha 1', 'contactName' => 'Jana Ukázková', 'contactPhone' => '777 111 222',
            'email' => 'jana@example.com',
        ];
        $sets = [];
        foreach ([
            ['firstName' => 'Anna', 'lastName' => 'Ukázková', 'birthDate' => '2016-05-12', 'personalId' => '165512/1234', 'roommate' => 'Eliška',
                'arrival' => 'HK', 'departure' => 'TÁBOR', 'note' => "Alergie na ořechy (otok rtů).\nBere lék na alergii 1× denně ráno."],
            ['firstName' => 'Petr', 'lastName' => 'Ukázkový', 'birthDate' => '2018-09-03', 'personalId' => '180903/1235', 'roommate' => 'Anna',
                'arrival' => 'HK', 'departure' => 'TÁBOR', 'note' => 'žádné'],
        ] as $child) {
            $values = self::values($season, $camp, $child + $family);
            foreach (['{cena}', '{cena_sourozenec}', '{termin}'] as $placeholder) {
                if ($values[$placeholder] === '') {
                    $values[$placeholder] = '[' . self::PLACEHOLDERS[$placeholder] . ' z databáze přihlášek]';
                }
            }
            $sets[] = $values;
        }

        return $sets;
    }

    /** Whether a saved text still has the place for the payment section. */
    public static function hasPaymentPlace(): bool
    {
        return str_contains(self::template()['body'], Payment::PLACEHOLDER);
    }

    private static function draftKey(): string
    {
        return 'tj_registration_email_draft_' . get_current_user_id();
    }
}
