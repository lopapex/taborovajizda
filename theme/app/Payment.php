<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use DateTimeImmutable;
use TaborovaJizda\Theme\Forms\RegistrationEmail;
use TaborovaJizda\Theme\Season\Season;

/**
 * The payment section with QR codes, set up separately in each e-mail tool
 * (an accordion "Platba" on its page), both starting from the same defaults:
 * - E-mail po přihlášce: shown in place of {platba} once switched on (until then
 *   a short sentence that the instructions will follow); WordPress option
 *   `tj_payment` of each environment.
 * - Napsat rodičům: added when ticked, for the parents who registered before;
 *   the last values used are kept in `tj_payment_bulk`.
 */
final class Payment
{
    public const PLACEHOLDER = '{platba}';
    /** Which e-mail the settings are for. */
    public const CONFIRMATION = 'confirmation';
    public const BULK = 'bulk';
    /** The former page Přihlášky → Platba; its links now open the registration e-mail. */
    private const OLD_PAGE = 'tj-platba';
    private const OPTION = 'tj_payment';
    private const BULK_OPTION = 'tj_payment_bulk';
    /** IDs of the registrations whose confirmation already had the payment. */
    private const SENT = 'tj_payment_sent';

    /** Placeholder => what it shows in the payment text. */
    public const PLACEHOLDERS = [
        '{cena}' => 'cena tábora',
        '{cena_sourozenec}' => 'cena za dalšího sourozence',
        '{ucet}' => 'číslo účtu',
        '{splatnost}' => 'datum splatnosti',
        '{variabilni_symbol}' => 'variabilní symbol (číslo přihlášky dítěte); u více dětí je u každého kódu',
        '{qr}' => 'QR kód (u více dětí jeden pro každé, se jménem a částkou)',
    ];

    public function register(): void
    {
        // WordPress refuses an unknown page before admin_init, so the redirect runs on its refusal.
        add_action('admin_page_access_denied', [self::class, 'redirectOldPage']);
    }

    /** @return array{enabled: bool, account: string, price: ?int, sibling: ?int, due: string, text: string, off: string} */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'account' => '27-3094190207/0100',
            'price' => null,
            'sibling' => null,
            'due' => '',
            'text' => <<<'HTML'
<h3>Platba</h3>
<ul>
<li>Cena tábora: <strong>{cena} Kč</strong>, za každého dalšího sourozence {cena_sourozenec} Kč.</li>
<li>Číslo účtu: <strong>{ucet}</strong></li>
<li>Variabilní symbol: <strong>{variabilni_symbol}</strong></li>
<li>Zaplaťte nejpozději do <strong>{splatnost}</strong>.</li>
</ul>
<p>{qr}</p>
<p>Fakturu pro zaměstnavatele (příspěvek z FKSP) nebo potvrzení pro pojišťovnu rádi vystavíme, stačí odpovědět na tento e-mail. Do kdy zaplatit a jak funguje storno, najdete v <a href="https://taborovajizda.cz/podminky-prihlasky/">podmínkách přihlášky</a>.</p>
HTML,
            // While the payment is off (the binding reservation until the association is registered): why, and what comes next.
            'off' => '<h3>Zapisujeme se jako spolek</h3>'
                . '<p>Táborová jízda se právě zapisuje do spolkového rejstříku. Dokud nebude zápis úředně hotový, slouží přihláška jako <strong>závazná rezervace místa</strong> a <strong>zatím prosím nic neplaťte</strong>.</p>'
                . '<p>Jakmile bude spolek zapsaný, ozveme se Vám e-mailem:</p>'
                . '<ul><li>pošleme <strong>pokyny k platbě</strong> s QR kódem,</li><li>dáme vědět, že jsou na webu připravené <strong>dokumenty potřebné k odjezdu</strong>.</li></ul>'
                . '<p>Do kdy zaplatit a jak funguje storno, najdete v <a href="https://taborovajizda.cz/podminky-prihlasky/">podmínkách přihlášky</a>.</p>',
        ];
    }

    /**
     * The saved settings of one e-mail, else the defaults.
     *
     * @return array{enabled: bool, account: string, price: ?int, sibling: ?int, due: string, text: string, off: string}
     */
    public static function settings(string $for = self::CONFIRMATION): array
    {
        $saved = get_option($for === self::BULK ? self::BULK_OPTION : self::OPTION);

        return is_array($saved) ? array_intersect_key($saved, self::defaults()) + self::defaults() : self::defaults();
    }

    /**
     * Price and sibling price: the one set here, else the season's, else the camp row's.
     *
     * @return array{0: ?int, 1: ?int}
     */
    public static function amounts(array $settings, ?array $camp, ?Season $season = null): array
    {
        $season ??= Season::current();
        $seasonPrice = $season->jsonSerialize()['price']['amount'] ?? null;
        $campId = (int) ($camp['id'] ?? 0);
        $price = $settings['price']
            ?? ($seasonPrice !== null && ($season->externalSeasonKey() === null || (int) $season->externalSeasonKey() === $campId) ? (int) $seasonPrice : null)
            ?? (isset($camp['cena']) && is_numeric($camp['cena']) && (int) $camp['cena'] > 0 ? (int) $camp['cena'] : null);
        $sibling = $settings['sibling'] ?? ($price === null ? null : $price - $season->siblingDiscount());

        return [$price, $sibling];
    }

    /** The set due date, else the end of May of the season (Podmínky přihlášky). */
    public static function due(array $settings): DateTimeImmutable
    {
        return date_create_immutable_from_format('!Y-m-d', $settings['due']) ?: new DateTimeImmutable(Season::current()->year() . '-05-31');
    }

    /** What is missing before the section can go out, or null. */
    public static function problem(array $settings, ?array $camp): ?string
    {
        if (PaymentQr::iban($settings['account']) === null) {
            return 'Vyplňte číslo účtu ve tvaru 123456-1234567890/0100.';
        }
        if (self::amounts($settings, $camp)[0] === null) {
            return 'Vyplňte cenu tábora.';
        }

        return null;
    }

    /**
     * The payment section with a QR code for every child. A sibling (see
     * siblingIds) pays the sibling price; without that information the first
     * child pays the full price and the others the sibling price.
     *
     * @param list<array{reference: string, name: string, sibling?: bool, amount?: int}> $children The reference (registration number) is also the variable symbol.
     */
    public static function section(array $settings, ?array $camp, array $children): string
    {
        [$price, $sibling] = self::amounts($settings, $camp);
        $due = self::due($settings);
        $codes = '';
        foreach ($children as $index => $child) {
            $isSibling = $child['sibling'] ?? $index > 0;
            // `amount`: what is left after a partial payment (PaidStatus).
            $amount = $child['amount'] ?? ($isSibling ? $sibling : $price);
            $url = PaymentQr::url($child['reference'], $settings['account'], $amount);
            $symbol = PaymentQr::symbol($child['reference']);
            // The code framed in ink like the site's photos; its own white quiet zone keeps it readable inside the frame.
            $codes .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:14px 0"><tr>'
                . '<td style="padding:0 16px 0 0;vertical-align:middle"><img src="' . esc_url($url) . '" width="150" height="150" alt="QR kód pro platbu: ' . esc_attr($child['name']) . '" style="display:block;width:150px;height:150px;border:3px solid ' . MailLayout::INK . '"></td>'
                . '<td style="vertical-align:middle;font-size:15px;line-height:1.5;color:' . MailLayout::INK . '"><strong>' . esc_html($child['name']) . '</strong><br>' . esc_html(self::money($amount) . (isset($child['amount']) ? ' (doplatek)' : ($isSibling ? ' (sourozenec)' : '')))
                . ($symbol === '' || count($children) === 1 ? '' : '<br>Variabilní symbol: <strong>' . esc_html($symbol) . '</strong>') . '</td>'
                . '</tr></table>';
        }
        $hint = count($children) > 1
            ? 'Každý kód načtěte v mobilním bankovnictví zvlášť: vyplní účet, částku i variabilní symbol.'
            : 'Načtěte kód v mobilním bankovnictví: vyplní účet, částku i variabilní symbol.';
        $hint .= $children !== [] && ($children[0]['sibling'] ?? false)
            ? ' Cenu pro sourozence jsme použili, protože už máme přihlášku se stejným e-mailem nebo telefonem. Kdyby to nesedělo, odpovězte nám.'
            : (count($children) === 1 ? ' Další sourozenec platí ' . self::money($sibling) . '.' : '');
        $codes .= '<p style="margin:0 0 16px;font-size:13px;line-height:1.5;color:' . MailLayout::MUTED . '">' . esc_html($hint) . '</p>';

        // Texts saved before {variabilni_symbol} existed get the value too.
        $text = str_replace('<strong>rodné číslo dítěte</strong> bez lomítka.', '<strong>{variabilni_symbol}</strong>', $settings['text']);
        $html = str_replace(['<p>{qr}</p>', '{qr}'], $codes, $text, $count);
        if ($count === 0) {
            $html .= $codes;
        }

        return strtr($html, [
            '{cena}' => esc_html(self::number($price)),
            '{cena_sourozenec}' => esc_html(self::number($sibling)),
            '{ucet}' => esc_html($settings['account']),
            '{splatnost}' => esc_html($due->format('j. n. Y')),
            '{variabilni_symbol}' => esc_html(self::symbolText($children)),
        ]);
    }

    /** {variabilni_symbol}: the one child's number; with more children it stands at every code. */
    private static function symbolText(array $children): string
    {
        if (count($children) > 1) {
            return 'u každého dítěte níže';
        }
        $symbol = PaymentQr::symbol((string) ($children[0]['reference'] ?? ''));

        return $symbol !== '' ? $symbol : 'číslo přihlášky z QR kódu';
    }

    /**
     * Registrations of one camp that have a sibling registered before them: an
     * earlier registration with the same contact e-mail or phone.
     *
     * @return array<int, true> Registration ID => true.
     */
    public static function siblingIds(\mysqli $connection, int $campId): array
    {
        // An unregistered child does not make the next one a sibling.
        $statement = $connection->prepare('SELECT id, kontakt_email, kontakt_tel FROM prihlasky WHERE id_tabora = ?' . Registrations::withoutUnregistered() . ' ORDER BY id');
        $statement->bind_param('i', $campId);
        $statement->execute();

        return self::siblingsOf($statement->get_result()->fetch_all(MYSQLI_ASSOC));
    }

    /**
     * @param list<array{id: int|string, kontakt_email: ?string, kontakt_tel: ?string}> $rows In registration order.
     * @return array<int, true>
     */
    public static function siblingsOf(array $rows): array
    {
        $seen = [];
        $siblings = [];
        foreach ($rows as $row) {
            $keys = array_filter([
                'e:' . strtolower(trim((string) ($row['kontakt_email'] ?? ''))),
                'p:' . substr(preg_replace('/\D/', '', (string) ($row['kontakt_tel'] ?? '')) ?? '', -9),
            ], static fn (string $key): bool => strlen($key) > 5);
            foreach ($keys as $key) {
                if (isset($seen[$key])) {
                    $siblings[(int) $row['id']] = true;
                }
                $seen[$key] = true;
            }
        }

        return $siblings;
    }

    /**
     * {platba} of the confirmation: the section when it is on, the sentence that
     * it will follow when it is off, nothing for a full camp.
     *
     * @param list<array{reference: string, name: string, sibling?: bool}> $children The registered children, siblings flagged.
     * @param ?array $settings A draft (the e-mail editor's preview), else the saved settings.
     */
    public static function forRegistration(?array $camp, array $children, bool $full, ?array $settings = null): string
    {
        if ($full) {
            return '';
        }
        $settings ??= self::settings();
        if (! $settings['enabled'] || self::problem($settings, $camp) !== null) {
            return $settings['off'];
        }

        return self::section($settings, $camp, $children);
    }

    public static function confirmationHasPayment(?array $camp): bool
    {
        $settings = self::settings();

        return $settings['enabled'] && self::problem($settings, $camp) === null;
    }

    /** Remembers that this registration's confirmation had the payment, so Napsat rodičům can skip it. */
    public static function rememberSent(int $id): void
    {
        $sent = self::sent();
        $sent[] = $id;
        update_option(self::SENT, array_slice(array_values(array_unique($sent)), -2000), false);
    }

    /** @return list<int> */
    public static function sent(): array
    {
        $sent = get_option(self::SENT, []);

        return is_array($sent) ? array_map('intval', $sent) : [];
    }

    /** "5 900 Kč", or a dash when unknown. */
    public static function money(?int $amount): string
    {
        return $amount === null ? '-' : self::number($amount) . "\u{00A0}Kč";
    }

    private static function number(?int $amount): string
    {
        return $amount === null ? '-' : number_format($amount, 0, ',', "\u{00A0}");
    }

    /**
     * The settings from a request: the fields of fields() (payment_*). The
     * switch and the switched-off text only on the registration e-mail.
     *
     * @return array{enabled: bool, account: string, price: ?int, sibling: ?int, due: string, text: string, off: string}
     */
    public static function fromRequest(array $base): array
    {
        $field = static fn (string $key): string => wp_unslash((string) ($_POST['payment_' . $key] ?? ''));
        $number = static function (string $key) use ($field): ?int {
            $value = preg_replace('/\D/', '', $field($key)) ?? '';

            return $value === '' || (int) $value === 0 ? null : (int) $value;
        };
        $due = sanitize_text_field($field('due'));
        $text = wp_kses_post($field('text'));
        $off = wp_kses_post($field('off'));

        return [
            'enabled' => ! empty($_POST['payment_enabled']),
            'account' => preg_replace('/\s+/', '', sanitize_text_field($field('account'))) ?? '',
            'price' => $number('price'),
            'sibling' => $number('sibling'),
            'due' => date_create_immutable_from_format('!Y-m-d', $due) ? $due : '',
            'text' => trim(wp_strip_all_tags($text)) === '' ? $base['text'] : $text,
            'off' => isset($_POST['payment_off']) && trim(wp_strip_all_tags($off)) !== '' ? $off : $base['off'],
        ] + $base;
    }

    /** When the settings of one e-mail were last saved, or null when they are the defaults. */
    public static function savedAt(string $for): ?int
    {
        $saved = get_option($for === self::BULK ? self::BULK_OPTION : self::OPTION);

        return is_array($saved) && isset($saved['updated']) ? (int) $saved['updated'] : null;
    }

    /** Saves the settings of one e-mail ($for: CONFIRMATION or BULK). */
    public static function save(string $for, array $settings): void
    {
        update_option($for === self::BULK ? self::BULK_OPTION : self::OPTION, array_intersect_key($settings, self::defaults()) + [
            'updated' => time(),
            'user' => (string) wp_get_current_user()->display_name,
        ], false);
    }

    /**
     * The payment fields of one e-mail, for its accordion: account, due date,
     * prices and the text with the QR codes. $id prefixes the element IDs.
     */
    public static function fields(array $settings, ?array $camp, string $id): void
    {
        [$price, $sibling] = self::amounts(['price' => null, 'sibling' => null] + $settings, $camp);
        ?>
        <div class="tj-grid">
            <p>
                <label for="<?php echo esc_attr($id); ?>-account">Číslo účtu</label>
                <input type="text" id="<?php echo esc_attr($id); ?>-account" name="payment_account" value="<?php echo esc_attr($settings['account']); ?>" placeholder="123456-1234567890/0100">
            </p>
            <p>
                <label for="<?php echo esc_attr($id); ?>-due">Zaplatit nejpozději do</label>
                <input type="date" id="<?php echo esc_attr($id); ?>-due" name="payment_due" value="<?php echo esc_attr($settings['due'] !== '' ? $settings['due'] : self::due($settings)->format('Y-m-d')); ?>">
                <span class="description">Jen v textu. QR kód datum nemá, banka pošle platbu hned.</span>
            </p>
            <p>
                <label for="<?php echo esc_attr($id); ?>-price">Cena tábora (Kč)</label>
                <input type="number" id="<?php echo esc_attr($id); ?>-price" name="payment_price" min="1" step="1" value="<?php echo esc_attr((string) ($settings['price'] ?? '')); ?>" placeholder="<?php echo esc_attr($price === null ? 'nevyplněno' : (string) $price); ?>">
                <span class="description"><?php echo esc_html($price === null ? 'Ročník ani databáze cenu nemají, vyplňte ji.' : 'Prázdné = ' . self::money($price) . ' z ročníku.'); ?></span>
            </p>
            <p>
                <label for="<?php echo esc_attr($id); ?>-sibling">Cena za sourozence (Kč)</label>
                <input type="number" id="<?php echo esc_attr($id); ?>-sibling" name="payment_sibling" min="1" step="1" value="<?php echo esc_attr((string) ($settings['sibling'] ?? '')); ?>" placeholder="<?php echo esc_attr($sibling === null ? 'nevyplněno' : (string) $sibling); ?>">
                <span class="description">Prázdné = o <?php echo esc_html(self::money(Season::current()->siblingDiscount())); ?> méně (sleva z ročníku).</span>
            </p>
        </div>
        <p><strong>Text sekce Platba</strong> <span class="description">(vloží se místo <code><?php echo esc_html(self::PLACEHOLDER); ?></code>)</span></p>
        <?php wp_editor($settings['text'], str_replace('-', '_', $id) . '_text', self::editorSettings('payment_text', 10)); ?>
        <p class="description">
            <?php foreach (self::PLACEHOLDERS as $placeholder => $label) : ?>
                <code><?php echo esc_html($placeholder); ?></code> <?php echo esc_html($label); ?><br>
            <?php endforeach; ?>
            Sourozence web pozná sám: dítě, před kterým už je na stejný tábor přihláška se stejným e-mailem nebo telefonem, dostane cenu pro sourozence. U každého kódu je i variabilní symbol: číslo přihlášky dítěte (rodné číslo ne, to do e-mailu ani do banky nepatří).
        </p>
        <?php
    }

    /** Old links to Přihlášky → Platba go to the payment of the registration e-mail. */
    public static function redirectOldPage(): void
    {
        if (($_GET['page'] ?? '') === self::OLD_PAGE && current_user_can('manage_options')) {
            wp_safe_redirect(admin_url('admin.php?page=' . RegistrationEmail::PAGE . '#platba'));
            exit;
        }
    }

    /** One camp row by its ID, for the price of an older season. */
    public static function campById(int $id): ?array
    {
        // Kept in a variable: a temporary ExternalDatabase closes the connection as soon as it is freed.
        $database = new ExternalDatabase();
        $statement = $database->connection()->prepare('SELECT * FROM tabory WHERE id = ? LIMIT 1');
        $statement->bind_param('i', $id);
        $statement->execute();
        $camp = $statement->get_result()->fetch_assoc();

        return is_array($camp) ? $camp : null;
    }

    /**
     * Drops the children whose confirmation already had the payment, and the families left with none.
     *
     * @param list<array{registrations: list<array{id: int, name: string}>}> $contacts
     */
    public static function withoutSent(array $contacts): array
    {
        $sent = array_flip(self::sent());
        $left = [];
        foreach ($contacts as $contact) {
            $contact['registrations'] = array_values(array_filter($contact['registrations'], static fn (array $child): bool => ! isset($sent[$child['id']])));
            if ($contact['registrations'] !== []) {
                $left[] = $contact;
            }
        }

        return $left;
    }

    /** The camp row of the active season, for the price; null without the registration database. */
    public static function camp(): ?array
    {
        try {
            $database = new ExternalDatabase();

            return RegistrationEmail::camp($database->connection(), Season::current());
        } catch (\Throwable) {
            return null;
        }
    }

    public static function editorSettings(string $name, int $rows): array
    {
        return [
            'textarea_name' => $name,
            'textarea_rows' => $rows,
            'media_buttons' => false,
            'wpautop' => false,
            'tinymce' => [
                'toolbar1' => 'formatselect,bold,italic,underline,forecolor,bullist,numlist,link,unlink,alignleft,aligncenter,removeformat,undo,redo',
                'toolbar2' => '',
                'block_formats' => 'Odstavec=p;Nadpis=h2;Menší nadpis=h3',
                // The editor grows with its text, so the whole e-mail is visible without scrolling inside it.
                'wp_autoresize_on' => true,
                'autoresize_min_height' => max(120, $rows * 22),
                'autoresize_bottom_margin' => 24,
            ],
            'quicktags' => true,
        ];
    }

}
