<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme\Forms;

use TaborovaJizda\Theme\ExternalDatabase;
use TaborovaJizda\Theme\Registrations;
use TaborovaJizda\Theme\Season\Season;

/**
 * The e-mail parents get after the registration, and Přihlášky → E-mail po
 * přihlášce to edit and format it. The text lives in the WordPress option
 * `tj_registration_email` of each environment; without it the default below
 * (the original text) is used. Placeholders such as {jmeno_ditete} are
 * replaced with HTML-escaped values from the registration.
 */
final class RegistrationEmail
{
    private const OPTION = 'tj_registration_email';
    private const PAGE = 'tj-email-po-prihlasce';
    private const ACTION = 'tj_registration_email';
    private const FULL_SUFFIX = ' (TÁBOR JIŽ OBSAZEN)';

    /** Placeholder => what it shows, in the order of the form. */
    public const PLACEHOLDERS = [
        '{tabor}' => 'název tábora',
        '{rok}' => 'rok',
        '{termin}' => 'termín, např. 15. 8. – 28. 8.',
        '{cena}' => 'cena tábora v Kč',
        '{cena_sourozenec}' => 'cena za dalšího sourozence (o 500 Kč méně)',
        '{jmeno_ditete}' => 'jméno a příjmení dítěte',
        '{datum_narozeni}' => 'datum narození',
        '{rodne_cislo}' => 'rodné číslo',
        '{adresa}' => 'adresa bydliště',
        '{kontakt_jmeno}' => 'jméno kontaktní osoby',
        '{kontakt_telefon}' => 'telefon',
        '{kontakt_email}' => 'e-mail',
        '{spolubydlici}' => 's kým chce být ve stanu',
        '{nastup}' => 'kde se připojí',
        '{vystup}' => 'kam pojede z tábora',
        '{poznamka}' => 'doplňující informace',
        '{obsazeno}' => 'text pro obsazený tábor (jinak nic)',
    ];

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    public function addPage(): void
    {
        add_submenu_page(Registrations::MENU, 'E-mail po přihlášce', 'E-mail po přihlášce', 'manage_options', self::PAGE, [$this, 'render']);
    }

    /** @return array{subject: string, body: string, full: string} */
    public static function defaults(): array
    {
        return [
            'subject' => 'Elektronická přihláška na tábor "{tabor}"',
            'body' => <<<'HTML'
<p>Dobrý den,<br>toto je automaticky vygenerovaný e-mail ze stránek https://taborovajizda.cz a byl Vám odeslán, protože Vaše adresa byla uvedena jako kontaktní e-mail v elektronické přihlášce na letní dětský tábor "{tabor}".</p>
<p>{obsazeno}</p>
<p>Jméno dítěte: {jmeno_ditete}<br>Datum narození: {datum_narozeni}<br>Rodné číslo: {rodne_cislo}<br>Adresa bydliště: {adresa}<br>Kontakt jméno: {kontakt_jmeno}<br>Kontakt telefon: {kontakt_telefon}<br>Kontakt e-mail: {kontakt_email}<br>S kým chci být ve stanu: {spolubydlici}<br>Kde se k vám připojím: {nastup}<br>Z tábora s Vámi pojedu: {vystup}</p>
<p>Doplňující informace:<br>{poznamka}</p>
<p>Tábor se koná v areálu Plátěná osada v termínu {termin} {rok}. Cena tábora je {cena} Kč. Za každého dalšího sourozence dítěte však zaplatíte pouze {cena_sourozenec} Kč. Platbu proveďte nejpozději do konce <strong>června</strong> na účet 27-3094190207/0100 a jako variabilní symbol uveďte rodné číslo svého dítěte. Pokud provádíte platbu pro více dětí najednou (sourozenci), použijte rodné číslo jednoho z nich.</p>
<p>Rádi Vám vystavíme fakturu pro zaměstnavatele, pokud chcete čerpat příspěvek z FKSP nebo potvrzení pro pojišťovnu o absolvování tábora.</p>
<p>V den odjezdu nezapomeňte potřebné dokumenty (potvrzení o zdravotní způsobilosti, potvrzení bezinfekčnosti, kartičku zdravotní pojišťovny, souhlas s využitím mediálních materiálů pro propagaci tábora, zmocnění pro zdravotníka)</p>
<p>Přejeme krásný den a těšíme se v srpnu na viděnou<br>Tým Táborové jízdy.</p>
HTML,
            'full' => '<p><strong>Omlouváme se. TÁBOR JE JIŽ PLNĚ OBSAZEN!</strong><br>Vaše přihláška bude zařazena do seznamu náhradníků, pokud se uvolní místo, ozveme se. <strong>TÁBOR ZATÍM NEPLAŤTE!</strong><br>Děkujeme za zájem i za pochopení.</p>',
        ];
    }

    /** @return array{subject: string, body: string, full: string} */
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
    public static function compose(array $template, array $values, bool $full): array
    {
        $html = [];
        foreach ($values as $placeholder => $value) {
            $html[$placeholder] = $value === '' ? '-' : nl2br(esc_html($value), false);
        }
        $notice = $full ? $template['full'] : '';
        $body = str_replace(['<p>{obsazeno}</p>', '{obsazeno}'], $notice, $template['body']);
        $body = strtr($body, $html);
        $subject = strtr($template['subject'], $values + ['{obsazeno}' => '']) . ($full ? self::FULL_SUFFIX : '');

        return ['subject' => trim(preg_replace('/\s+/u', ' ', $subject) ?? ''), 'html' => self::document($body)];
    }

    /** @return array<string, string> */
    public static function values(Season $season, ?array $camp, array $registration): array
    {
        $amount = $season->jsonSerialize()['price']['amount'] ?? null;
        $price = $amount ?? (isset($camp['cena']) && is_numeric($camp['cena']) ? (int) $camp['cena'] : null);
        $date = static fn (?\DateTimeInterface $seasonDate, string $column): string => $seasonDate?->format('j. n.')
            ?? (($campDate = date_create_immutable_from_format('!Y-m-d', (string) ($camp[$column] ?? ''))) ? $campDate->format('j. n.') : '');
        $start = $date($season->startDate(), 'termin_od');
        $end = $date($season->endDate(), 'termin_do');
        $birth = date_create_immutable_from_format('!Y-m-d', (string) ($registration['birthDate'] ?? ''));

        return [
            '{tabor}' => $season->title(),
            '{rok}' => (string) $season->year(),
            '{termin}' => $start !== '' && $end !== '' ? "$start – $end" : '',
            '{cena}' => $price === null ? '' : (string) $price,
            '{cena_sourozenec}' => $price === null ? '' : (string) ($price - 500),
            '{jmeno_ditete}' => trim(($registration['firstName'] ?? '') . ' ' . ($registration['lastName'] ?? '')),
            '{datum_narozeni}' => $birth ? $birth->format('j. n. Y') : (string) ($registration['birthDate'] ?? ''),
            '{rodne_cislo}' => (string) ($registration['personalId'] ?? ''),
            '{adresa}' => (string) ($registration['address'] ?? ''),
            '{kontakt_jmeno}' => (string) ($registration['contactName'] ?? ''),
            '{kontakt_telefon}' => (string) ($registration['contactPhone'] ?? ''),
            '{kontakt_email}' => (string) ($registration['email'] ?? ''),
            '{spolubydlici}' => (string) ($registration['roommate'] ?? ''),
            '{nastup}' => (string) ($registration['arrival'] ?? ''),
            '{vystup}' => (string) ($registration['departure'] ?? ''),
            '{poznamka}' => (string) ($registration['note'] ?? ''),
        ];
    }

    /** A plain e-mail layout with inline styles, which mail clients keep. */
    private static function document(string $body): string
    {
        return '<!doctype html><html lang="cs"><head><meta charset="utf-8"></head>'
            . '<body style="margin:0;padding:24px 16px;background:#ffffff;color:#1d2327;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55">'
            . '<div style="max-width:640px;margin:0 auto">' . $body . '</div></body></html>';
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
            delete_transient(self::draftKey());
            wp_safe_redirect(add_query_arg('tj_done', 'reset', $back));
            exit;
        }

        $draft = [
            'subject' => trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', wp_unslash((string) ($_POST['subject'] ?? ''))) ?? ''),
            'body' => wp_kses_post(wp_unslash((string) ($_POST['body'] ?? ''))),
            'full' => wp_kses_post(wp_unslash((string) ($_POST['full'] ?? ''))),
        ];
        if ($draft['subject'] === '' || trim(wp_strip_all_tags($draft['body'])) === '') {
            set_transient(self::draftKey(), $draft, DAY_IN_SECONDS);
            wp_safe_redirect(add_query_arg(['tj_done' => 'empty', 'tj_draft' => 1], $back));
            exit;
        }

        if ($step === 'save') {
            update_option(self::OPTION, $draft + ['updated' => time(), 'user' => (string) wp_get_current_user()->display_name], false);
            delete_transient(self::draftKey());
            wp_safe_redirect(add_query_arg('tj_done', 'saved', $back));
            exit;
        }

        set_transient(self::draftKey(), $draft, DAY_IN_SECONDS);
        $done = 'preview';
        if ($step === 'test') {
            $mail = self::compose($draft, self::sampleValues(), false);
            $to = (string) wp_get_current_user()->user_email;
            $from = Season::current()->contactEmail();
            $sent = is_email($to) && wp_mail($to, '[Zkouška] ' . $mail['subject'], $mail['html'], [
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
        $done = sanitize_key(wp_unslash((string) ($_GET['tj_done'] ?? '')));
        $to = (string) wp_get_current_user()->user_email;
        $notices = [
            'saved' => ['success', 'Uloženo. Další přihlášky dostanou tento e-mail.'],
            'reset' => ['success', 'Obnoven původní text e-mailu.'],
            'tested' => ['success', "Zkušební e-mail s ukázkovou přihláškou odešel na $to. Text zatím není uložený."],
            'test-failed' => ['error', 'Zkušební e-mail se nepodařilo odeslat. Text zatím není uložený.'],
            'preview' => ['warning', 'Náhled níže ukazuje neuložený návrh.'],
            'empty' => ['error', 'Předmět ani text e-mailu nesmí být prázdný. Nic se neuložilo.'],
        ];
        $preview = self::compose($template, self::sampleValues(), false);
        $previewFull = self::compose($template, self::sampleValues(), true);
        ?>
        <div class="wrap">
            <h1>E-mail po přihlášce</h1>
            <?php if (isset($notices[$done])) : ?>
                <div class="notice notice-<?php echo esc_attr($notices[$done][0]); ?> inline"><p><?php echo esc_html($notices[$done][1]); ?></p></div>
            <?php endif; ?>
            <?php if (wp_get_environment_type() !== 'production') : ?>
                <div class="notice notice-warning inline"><p>Text se ukládá jen do tohoto prostředí (<?php echo esc_html(wp_get_environment_type()); ?>) a e-maily se tu jen simulují. Na produkci ho upravte v její administraci.</p></div>
            <?php endif; ?>
            <p>
                Tento e-mail dostane kontaktní adresa z přihlášky hned po odeslání; kopie jde na <?php echo esc_html(Season::current()->contactEmail()); ?>.
                <?php if (is_array($saved) && isset($saved['updated'])) : ?>
                    Naposledy upravil(a) <?php echo esc_html($saved['user'] . ', ' . wp_date('j. n. Y H:i', (int) $saved['updated'])); ?>.
                <?php else : ?>
                    Zatím se posílá původní text.
                <?php endif; ?>
            </p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="max-width:60rem">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <?php wp_nonce_field(self::ACTION); ?>
                <p>
                    <label for="tj-email-subject"><strong>Předmět</strong></label><br>
                    <input type="text" id="tj-email-subject" name="subject" class="large-text" value="<?php echo esc_attr($template['subject']); ?>" required>
                    <span class="description">Když je tábor obsazený, přidá se na konec „<?php echo esc_html(trim(self::FULL_SUFFIX)); ?>“.</span>
                </p>
                <p><strong>Text e-mailu</strong></p>
                <?php
                wp_editor($template['body'], 'tj_email_body', self::editorSettings('body', 22));
                ?>
                <details style="margin:1rem 0">
                    <summary><strong>Zástupné texty</strong>: napište je do textu a v e-mailu se nahradí údaji z přihlášky</summary>
                    <table class="widefat striped" style="margin-top:.5rem">
                        <tbody>
                            <?php foreach (self::PLACEHOLDERS as $placeholder => $label) : ?>
                                <tr><td style="width:12rem"><code><?php echo esc_html($placeholder); ?></code></td><td><?php echo esc_html($label); ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="description">Prázdný údaj se ukáže jako „-“. Rodné číslo a adresa v e-mailu být nemusí: rodiče je znají a e-mail není šifrovaný.</p>
                </details>
                <p><strong>Text pro obsazený tábor</strong> <span class="description">(vloží se místo <code>{obsazeno}</code>, jen když je tábor plný)</span></p>
                <?php wp_editor($template['full'], 'tj_email_full', self::editorSettings('full', 5)); ?>
                <p style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:1rem">
                    <button class="button button-primary" name="step" value="save">Uložit</button>
                    <button class="button" name="step" value="preview">Náhled bez uložení</button>
                    <button class="button" name="step" value="test">Poslat zkušební e-mail na <?php echo esc_html($to); ?></button>
                    <button class="button-link button-link-delete" name="step" value="reset" style="margin-left:auto" formnovalidate onclick="return confirm('Vrátit původní text e-mailu? Upravený text se smaže.')">Obnovit původní text</button>
                </p>
            </form>

            <h2>Náhled<?php echo is_array($draft) ? ' neuloženého návrhu' : ''; ?></h2>
            <p class="description">S ukázkovou přihláškou. Předmět: <strong><?php echo esc_html($preview['subject']); ?></strong></p>
            <iframe title="Náhled e-mailu" srcdoc="<?php echo esc_attr($preview['html']); ?>" style="width:100%;max-width:60rem;height:36rem;border:1px solid #c3c4c7;background:#fff" sandbox></iframe>
            <details style="max-width:60rem">
                <summary>Náhled, když je tábor obsazený</summary>
                <p class="description">Předmět: <strong><?php echo esc_html($previewFull['subject']); ?></strong></p>
                <iframe title="Náhled e-mailu pro obsazený tábor" srcdoc="<?php echo esc_attr($previewFull['html']); ?>" style="width:100%;height:36rem;border:1px solid #c3c4c7;background:#fff" sandbox></iframe>
            </details>
        </div>
        <?php
    }

    /** A made-up registration for the preview and the test e-mail, with the active season's data. */
    private static function sampleValues(): array
    {
        static $values = null;
        if ($values !== null) {
            return $values;
        }
        $season = Season::current();
        $camp = null;
        if (($season->jsonSerialize()['price']['amount'] ?? null) === null || $season->startDate() === null) {
            try {
                $camp = self::camp((new ExternalDatabase())->connection(), $season);
            } catch (\Throwable) {
                // Without the registration database the preview only misses the price.
            }
        }

        $values = self::values($season, $camp, [
            'firstName' => 'Anna', 'lastName' => 'Ukázková', 'birthDate' => '2016-05-12', 'personalId' => '165512/1234',
            'address' => 'Táborová 12, 110 00 Praha 1', 'contactName' => 'Jana Ukázková', 'contactPhone' => '777 111 222',
            'email' => 'jana@example.com', 'roommate' => 'Eliška', 'arrival' => 'Praha', 'departure' => 'Praha',
            'note' => "Alergie na ořechy.\nBere léky na astma.",
        ]);
        foreach (['{cena}', '{cena_sourozenec}', '{termin}'] as $placeholder) {
            if ($values[$placeholder] === '') {
                $values[$placeholder] = '[' . self::PLACEHOLDERS[$placeholder] . ' z databáze přihlášek]';
            }
        }

        return $values;
    }

    private static function editorSettings(string $name, int $rows): array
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
        return 'tj_registration_email_draft_' . get_current_user_id();
    }
}
