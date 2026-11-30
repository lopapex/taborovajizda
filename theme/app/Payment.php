<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use DateTimeImmutable;
use TaborovaJizda\Theme\Forms\RegistrationEmail;
use TaborovaJizda\Theme\Season\Season;

/**
 * Přihlášky → Platba: one payment section for both e-mails. The confirmation
 * after the registration shows it in place of {platba} once it is switched on
 * (until then a short sentence that the instructions will follow), and
 * Napsat rodičům can add it with a QR code for every child of the family, for
 * the parents who registered before. The settings live in the WordPress option
 * `tj_payment` of each environment.
 */
final class Payment
{
    public const PLACEHOLDER = '{platba}';
    public const PAGE = 'tj-platba';
    private const OPTION = 'tj_payment';
    /** IDs of the registrations whose confirmation already had the payment. */
    private const SENT = 'tj_payment_sent';
    private const ACTION = 'tj_payment';

    /** Placeholder => what it shows in the payment text. */
    public const PLACEHOLDERS = [
        '{cena}' => 'cena tábora',
        '{cena_sourozenec}' => 'cena za dalšího sourozence',
        '{ucet}' => 'číslo účtu',
        '{splatnost}' => 'datum splatnosti',
        '{qr}' => 'QR kód (u více dětí jeden pro každé, se jménem a částkou)',
    ];

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    public function addPage(): void
    {
        add_submenu_page(Registrations::MENU, 'Platba', 'Platba', 'manage_options', self::PAGE, [$this, 'render']);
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
<li>Variabilní symbol: <strong>rodné číslo dítěte</strong> bez lomítka.</li>
<li>Zaplaťte nejpozději do <strong>{splatnost}</strong>.</li>
</ul>
<p>{qr}</p>
<p>Fakturu pro zaměstnavatele (příspěvek z FKSP) nebo potvrzení pro pojišťovnu rádi vystavíme, stačí odpovědět na tento e-mail. Storno podmínky najdete v <a href="https://taborovajizda.cz/informace-pro-rodice/">informacích pro rodiče</a>.</p>
HTML,
            'off' => '<h3>Platba</h3><p>Pokyny k platbě s QR kódem vám pošleme e-mailem, až budou připravené. Zatím prosím nic neplaťte.</p>',
        ];
    }

    /** @return array{enabled: bool, account: string, price: ?int, sibling: ?int, due: string, text: string, off: string} */
    /** Saves the text sent instead of the payment while it is off; the e-mail editor edits it too. */
    public static function saveOff(string $html): void
    {
        $saved = get_option(self::OPTION);
        update_option(self::OPTION, ['off' => $html] + (is_array($saved) ? $saved : []), false);
    }

    public static function settings(): array
    {
        $saved = get_option(self::OPTION);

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

    /** The set due date, else the end of June of the season. */
    public static function due(array $settings): DateTimeImmutable
    {
        return date_create_immutable_from_format('!Y-m-d', $settings['due']) ?: new DateTimeImmutable(Season::current()->year() . '-06-30');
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
     * @param list<array{reference: string, name: string, sibling?: bool}> $children
     */
    public static function section(array $settings, ?array $camp, array $children): string
    {
        [$price, $sibling] = self::amounts($settings, $camp);
        $due = self::due($settings);
        $codes = '';
        foreach ($children as $index => $child) {
            $isSibling = $child['sibling'] ?? $index > 0;
            $amount = $isSibling ? $sibling : $price;
            $url = PaymentQr::url($child['reference'], $settings['account'], $amount);
            $symbol = $child['symbol'] ?? ($child['reference'] === PaymentQr::SAMPLE ? PaymentQr::symbol(PaymentQr::SAMPLE_PERSONAL_ID) : '');
            $codes .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:14px 0"><tr>'
                . '<td style="padding:0 16px 0 0;vertical-align:middle"><img src="' . esc_url($url) . '" width="150" height="150" alt="QR kód pro platbu: ' . esc_attr($child['name']) . '" style="display:block;width:150px;height:150px;border:0"></td>'
                . '<td style="vertical-align:middle;font-size:15px;line-height:1.5;color:#14263a"><strong>' . esc_html($child['name']) . '</strong><br>' . esc_html(self::money($amount) . ($isSibling ? ' (sourozenec)' : ''))
                . ($symbol === '' ? '' : '<br>Variabilní symbol: <strong>' . esc_html($symbol) . '</strong>') . '</td>'
                . '</tr></table>';
        }
        $hint = count($children) > 1
            ? 'Každý kód načtěte v mobilním bankovnictví zvlášť: vyplní účet, částku i variabilní symbol.'
            : 'Načtěte kód v mobilním bankovnictví: vyplní účet, částku i variabilní symbol.';
        $hint .= $children !== [] && ($children[0]['sibling'] ?? false)
            ? ' Cenu pro sourozence jsme použili, protože už máme přihlášku se stejným e-mailem nebo telefonem. Kdyby to nesedělo, odpovězte nám.'
            : (count($children) === 1 ? ' Další sourozenec platí ' . self::money($sibling) . '.' : '');
        $codes .= '<p style="margin:0 0 16px;font-size:13px;line-height:1.5;color:#4a5c6e">' . esc_html($hint) . '</p>';

        $html = str_replace(['<p>{qr}</p>', '{qr}'], $codes, $settings['text'], $count);
        if ($count === 0) {
            $html .= $codes;
        }

        return strtr($html, [
            '{cena}' => esc_html(self::number($price)),
            '{cena_sourozenec}' => esc_html(self::number($sibling)),
            '{ucet}' => esc_html($settings['account']),
            '{splatnost}' => esc_html($due->format('j. n. Y')),
        ]);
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
     */
    /** @param ?string $off A draft of the switched-off text (the e-mail editor's preview), else the saved one. */
    public static function forRegistration(?array $camp, array $children, bool $full, ?string $off = null): string
    {
        if ($full) {
            return '';
        }
        $settings = self::settings();
        if (! $settings['enabled'] || self::problem($settings, $camp) !== null) {
            return $off ?? $settings['off'];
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

    public function handle(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění upravit platbu.', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);

        $step = sanitize_key(wp_unslash((string) ($_POST['step'] ?? '')));
        $back = admin_url('admin.php?page=' . self::PAGE);
        if ($step === 'reset') {
            $settings = self::settings();
            update_option(self::OPTION, ['text' => self::defaults()['text'], 'off' => self::defaults()['off']] + $settings, false);
            wp_safe_redirect(add_query_arg('tj_done', 'reset', $back));
            exit;
        }

        $number = static function (string $key): ?int {
            $value = preg_replace('/\D/', '', wp_unslash((string) ($_POST[$key] ?? ''))) ?? '';

            return $value === '' || (int) $value === 0 ? null : (int) $value;
        };
        $due = sanitize_text_field(wp_unslash((string) ($_POST['due'] ?? '')));
        $settings = [
            'enabled' => ! empty($_POST['enabled']),
            'account' => preg_replace('/\s+/', '', sanitize_text_field(wp_unslash((string) ($_POST['account'] ?? '')))) ?? '',
            'price' => $number('price'),
            'sibling' => $number('sibling'),
            'due' => date_create_immutable_from_format('!Y-m-d', $due) ? $due : '',
            'text' => wp_kses_post(wp_unslash((string) ($_POST['text'] ?? ''))),
            'off' => wp_kses_post(wp_unslash((string) ($_POST['off'] ?? ''))),
        ];
        set_transient(self::draftKey(), $settings, DAY_IN_SECONDS);

        $problem = self::problem($settings, self::camp());
        if ($step === 'save' && ($problem === null || ! $settings['enabled'])) {
            update_option(self::OPTION, $settings + ['updated' => time(), 'user' => (string) wp_get_current_user()->display_name], false);
            delete_transient(self::draftKey());
            wp_safe_redirect(add_query_arg('tj_done', $settings['enabled'] ? 'saved-on' : 'saved-off', $back));
            exit;
        }
        wp_safe_redirect(add_query_arg(['tj_done' => $step === 'save' ? 'invalid' : 'preview', 'tj_draft' => 1], $back));
        exit;
    }

    public function render(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění upravit platbu.');
        }

        $draft = isset($_GET['tj_draft']) ? get_transient(self::draftKey()) : false;
        $settings = is_array($draft) ? $draft + self::defaults() : self::settings();
        $saved = get_option(self::OPTION);
        $camp = self::camp();
        [$price, $sibling] = self::amounts(['price' => null, 'sibling' => null] + $settings, $camp);
        $problem = self::problem($settings, $camp);
        $done = sanitize_key(wp_unslash((string) ($_GET['tj_done'] ?? '')));
        $notices = [
            'saved-on' => ['success', 'Uloženo. Každá nová přihláška teď dostane platbu s QR kódem.'],
            'saved-off' => ['success', 'Uloženo. Platba je v potvrzení přihlášky vypnutá.'],
            'reset' => ['success', 'Texty platby jsou zase výchozí.'],
            'invalid' => ['error', 'Neuloženo: ' . ($problem ?? '') . ' Platbu bez toho nejde zapnout.'],
            'preview' => ['warning', 'Náhled ukazuje neuložené nastavení.'],
        ];
        $mail = static fn (string $section): string => MailLayout::wrap($section, 'Ukázka sekce Platba.');
        $one = $problem === null ? self::section($settings, $camp, [['reference' => PaymentQr::SAMPLE, 'name' => 'Anna Ukázková']]) : '';
        $two = $problem === null ? self::section($settings, $camp, [['reference' => PaymentQr::SAMPLE, 'name' => 'Anna Ukázková'], ['reference' => PaymentQr::SAMPLE, 'name' => 'Petr Ukázkový']]) : '';
        $frame = 'width:100%;border:1px solid #c3c4c7;border-radius:4px;background:#fff';
        ?>
        <div class="wrap tj-mail-tool">
            <h1>Platba</h1>
            <p class="tj-lead">Jedno nastavení platby pro oba e-maily: <a href="<?php echo esc_url(admin_url('admin.php?page=' . RegistrationEmail::PAGE)); ?>">potvrzení přihlášky</a> a <a href="<?php echo esc_url(admin_url('admin.php?page=tj-kontakty-rodicu')); ?>">Napsat rodičům</a>.</p>
            <?php if (isset($notices[$done])) : ?>
                <div class="notice notice-<?php echo esc_attr($notices[$done][0]); ?> inline"><p><?php echo esc_html($notices[$done][1]); ?></p></div>
            <?php endif; ?>
            <?php if (wp_get_environment_type() !== 'production') : ?>
                <div class="notice notice-warning inline"><p>Nastavení platí jen pro toto prostředí (<?php echo esc_html(wp_get_environment_type()); ?>). Na produkci ho nastavte v její administraci.</p></div>
            <?php endif; ?>

            <div class="tj-state <?php echo ! empty($saved['enabled']) ? 'is-on' : ''; ?>">
                <?php if (! empty($saved['enabled'])) : ?>
                    <strong>Platba se teď posílá v potvrzení každé přihlášky.</strong>
                <?php else : ?>
                    <strong>Platba je v potvrzení přihlášky vypnutá.</strong> Rodiče místo ní dostanou text „Když je platba vypnutá“ níže.
                <?php endif; ?>
            </div>

            <ol class="tj-steps">
                <li>Vyplňte účet a cenu a dejte <em>Náhled</em>.</li>
                <li>QR kód z náhledu načtěte svou bankovní aplikací a zkontrolujte účet a částku. <strong>Nic neplaťte.</strong></li>
                <li>Zaškrtněte <em>Posílat platbu v potvrzení přihlášky</em> a uložte. Od té chvíle ji dostane každá nová přihláška.</li>
                <li>Sourozence web pozná sám: dítě, před kterým už je na stejný tábor přihláška se stejným e-mailem nebo telefonem, dostane cenu pro sourozence.</li>
                <li>Rodičům přihlášeným dřív ji pošlete v <a href="<?php echo esc_url(admin_url('admin.php?page=tj-kontakty-rodicu')); ?>">Napsat rodičům</a> se zaškrtnutou platbou. Kdo ji už dostal v potvrzení, se vynechá.</li>
            </ol>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="tj-card">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <?php wp_nonce_field(self::ACTION); ?>
                <div class="tj-grid">
                    <p>
                        <label for="tj-pay-account">Číslo účtu</label>
                        <input type="text" id="tj-pay-account" name="account" value="<?php echo esc_attr($settings['account']); ?>" placeholder="123456-1234567890/0100" required>
                    </p>
                    <p>
                        <label for="tj-pay-due">Zaplatit nejpozději do</label>
                        <input type="date" id="tj-pay-due" name="due" value="<?php echo esc_attr($settings['due'] !== '' ? $settings['due'] : self::due($settings)->format('Y-m-d')); ?>">
                        <span class="description">Termín jen v textu e-mailu. QR kód datum nemá, takže banka platbu pošle hned.</span>
                    </p>
                    <p>
                        <label for="tj-pay-price">Cena tábora (Kč)</label>
                        <input type="number" id="tj-pay-price" name="price" min="1" step="1" value="<?php echo esc_attr((string) ($settings['price'] ?? '')); ?>" placeholder="<?php echo esc_attr($price === null ? 'nevyplněno' : (string) $price); ?>">
                        <span class="description"><?php echo esc_html($price === null ? 'Ročník ani databáze cenu nemají, vyplňte ji.' : 'Prázdné = ' . self::money($price) . ' z ročníku.'); ?></span>
                    </p>
                    <p>
                        <label for="tj-pay-sibling">Cena za sourozence (Kč)</label>
                        <input type="number" id="tj-pay-sibling" name="sibling" min="1" step="1" value="<?php echo esc_attr((string) ($settings['sibling'] ?? '')); ?>" placeholder="<?php echo esc_attr($sibling === null ? 'nevyplněno' : (string) $sibling); ?>">
                        <span class="description">Prázdné = o <?php echo esc_html(self::money(Season::current()->siblingDiscount())); ?> méně (sleva z ročníku).</span>
                    </p>
                </div>

                <p class="tj-switch">
                    <label><input type="checkbox" name="enabled" value="1" <?php checked($settings['enabled']); ?>> <strong>Posílat platbu v potvrzení přihlášky</strong></label>
                    <span class="description">Obsazený tábor ji nedostane nikdy: náhradníci zatím neplatí.</span>
                </p>

                <details class="tj-more">
                    <summary>Upravit texty platby</summary>
                    <p><strong>Sekce Platba</strong> <span class="description">(vloží se místo <code>{platba}</code>)</span></p>
                    <?php wp_editor($settings['text'], 'tj_payment_text', self::editorSettings('text', 12)); ?>
                    <p class="description">
                        <?php foreach (self::PLACEHOLDERS as $placeholder => $label) : ?>
                            <code><?php echo esc_html($placeholder); ?></code> <?php echo esc_html($label); ?><br>
                        <?php endforeach; ?>
                    </p>
                    <p><strong>Když je platba vypnutá</strong> <span class="description">(jen v potvrzení přihlášky)</span></p>
                    <?php wp_editor($settings['off'], 'tj_payment_off', self::editorSettings('off', 4)); ?>
                    <p><button class="button-link button-link-delete" name="step" value="reset" formnovalidate onclick="return confirm('Vrátit výchozí texty platby?')">Obnovit výchozí texty</button></p>
                </details>

                <p class="tj-actions">
                    <button class="button button-primary" name="step" value="save">Uložit</button>
                    <button class="button" name="step" value="preview">Náhled</button>
                </p>
            </form>

            <h2>Náhled</h2>
            <?php if ($problem !== null) : ?>
                <p class="tj-empty"><?php echo esc_html($problem); ?> Pak se tu ukáže sekce Platba s QR kódem.</p>
            <?php else : ?>
                <p class="description">V potvrzení přihlášky (jedno dítě):</p>
                <iframe title="Náhled platby" srcdoc="<?php echo esc_attr($mail($one)); ?>" style="<?php echo esc_attr($frame); ?>;height:44rem" sandbox="allow-same-origin"></iframe>
                <details class="tj-more">
                    <summary>V Napsat rodičům pro dva sourozence</summary>
                    <iframe title="Náhled platby pro sourozence" srcdoc="<?php echo esc_attr($mail($two)); ?>" style="<?php echo esc_attr($frame); ?>;height:52rem" sandbox="allow-same-origin"></iframe>
                </details>
            <?php endif; ?>
            <p class="description">Ukázkové dítě má vymyšlené rodné číslo. U každého kódu je variabilní symbol, tedy rodné číslo dítěte bez lomítka, aby šlo zaplatit i bez QR kódu.</p>
        </div>
        <?php
        MailLayout::adminStyles();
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
            ],
            'quicktags' => true,
        ];
    }

    private static function draftKey(): string
    {
        return 'tj_payment_draft_' . get_current_user_id();
    }
}
