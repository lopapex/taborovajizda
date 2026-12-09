<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use TaborovaJizda\Theme\Season\Season;

/**
 * Přihlášky → Napsat rodičům: one e-mail (MailLayout) to every
 * parents' address of one season, from the same sender as the registration
 * confirmation, so nobody sees the other addresses. The browser sends it in
 * small batches; progress is saved after every message, so a closed tab or a
 * timeout continues where it stopped and never sends anyone the message twice.
 * The finished run leaves a summary with the text at `contactEmail`.
 */
final class ParentMail
{
    private const NONCE = 'tj_parent_mail';
    private const JOB = 'tj_parent_mail_job';
    private const LOCK = 'tj_parent_mail_lock';
    private const LOG = 'tj_parent_mail_log';
    private const BATCH = 10;
    private const LOG_SIZE = 20;
    /** Komu → Vlastní adresy (`zaplaceno=vlastni`). */
    private const CUSTOM = 'vlastni';
    private const CUSTOM_LIMIT = 200;
    /** Attachments go to every family, so they stay small. */
    private const MAX_FILES = 10 * 1024 * 1024;
    private const FILES_DIR = 'tj-parent-mail';
    public const PLACEHOLDER = '{deti}';

    /** Placeholders of one family; the camp's come from RegistrationEmail::CAMP_PLACEHOLDERS. */
    public const FAMILY_PLACEHOLDERS = [
        '{deti}' => 'jména dětí rodiny, např. Anna Nová a Petr Nový',
        '{pocet_deti}' => 'kolik dětí rodina přihlásila',
        '{kontakt_jmeno}' => 'jméno kontaktní osoby',
        '{kontakt_telefon}' => 'telefon',
        '{kontakt_email}' => 'e-mail, na který zpráva jde',
        '{adresa}' => 'adresa bydliště',
        '{nastup}' => 'kde se dítě připojí (u víc dětí s různým místem po dětech)',
        '{vystup}' => 'kam pojede z tábora',
        '{spolubydlici}' => 's kým chce být ve stanu',
    ];

    public function register(): void
    {
        foreach (['preview', 'test', 'start', 'batch', 'cancel'] as $step) {
            add_action('wp_ajax_tj_parent_mail_' . $step, [$this, $step]);
        }
    }

    /** The draft as the first family would get it, for the preview frame. */
    public function preview(): never
    {
        $this->authorize();
        // The preview works before the subject is written; sending needs it.
        $draft = $this->draft(true);
        wp_send_json_success([
            'html' => self::message($draft, $draft['contacts'][0]),
            'subject' => $draft['subject'],
        ]);
    }

    /** Sends the draft to one address the administrator chose, with the first family's children. */
    public function test(): never
    {
        $this->authorize();
        $draft = $this->draft();
        $to = MailLayout::requestedTestAddress();
        if ($to === '') {
            $this->fail('Zadejte platný e-mail pro zkušební zprávu.');
        }
        $files = $this->uploads(false);
        $sent = Theme::sendOnStage(static fn (): bool => wp_mail($to, '[Zkouška] ' . $draft['subject'], self::message($draft, $draft['contacts'][0]), self::headers(true), array_column($files, 'path')));
        self::removeFiles($files);
        if (! $sent) {
            $this->fail('Zkušební e-mail se nepodařilo odeslat.');
        }
        wp_send_json_success(['message' => Theme::testMailSimulated()
            ? "Zkušební e-mail na $to se v tomto prostředí (" . wp_get_environment_type() . ') jen simuloval, nic neodešlo.'
            : "Zkušební e-mail odešel na $to."]);
    }

    public function start(): never
    {
        $this->authorize();
        $draft = $this->draft();
        // The confirmation showed this count; a registration since then would add an address nobody checked.
        if ((int) ($_POST['count'] ?? 0) !== count($draft['contacts'])) {
            $this->fail('Počet adres se mezitím změnil. Obnovte stránku a zkontrolujte ho.');
        }
        $files = $this->uploads(true);
        if (! $this->lock()) {
            self::removeFiles($files);
            $this->fail('Právě probíhá jiné rozesílání.');
        }
        if (is_array(self::job())) {
            $this->unlock();
            self::removeFiles($files);
            $this->fail('Jiné rozesílání ještě není dokončené.');
        }
        $job = $draft + ['next' => 0, 'failed' => [], 'files' => $files, 'user' => (string) wp_get_current_user()->display_name, 'started' => time()];
        update_option(self::JOB, $job, false);
        if (is_array($draft['payment'])) {
            // The next e-mail with the payment starts from these values.
            Payment::save(Payment::BULK, $draft['payment']['settings']);
        }
        $this->unlock();
        wp_send_json_success(self::status($job));
    }

    public function batch(): never
    {
        $this->authorize();
        if (! $this->lock()) {
            wp_send_json_success(['busy' => true]);
        }
        $job = self::job();
        if (! is_array($job)) {
            $this->unlock();
            $this->fail('Žádné rozesílání neprobíhá.');
        }

        if (function_exists('set_time_limit')) {
            set_time_limit(120);
        }
        $headers = self::headers(true);
        $attachments = array_values(array_filter(array_column($job['files'] ?? [], 'path'), 'is_file'));
        $end = min($job['next'] + self::BATCH, count($job['contacts']));
        while ($job['next'] < $end) {
            $contact = $job['contacts'][$job['next']];
            if (! wp_mail($contact['email'], $job['subject'], self::message($job, $contact), $headers, $attachments)) {
                $job['failed'][] = $contact['email'];
            }
            ++$job['next'];
            update_option(self::JOB, $job, false);
        }

        if ($job['next'] >= count($job['contacts'])) {
            $this->finish($job, 'done');
        }
        $this->unlock();
        wp_send_json_success(self::status($job));
    }

    public function cancel(): never
    {
        $this->authorize();
        if (! $this->lock()) {
            $this->fail('Právě se odesílá dávka, zkuste to za chvíli znovu.');
        }
        $job = self::job();
        if (! is_array($job)) {
            $this->unlock();
            $this->fail('Žádné rozesílání neprobíhá.');
        }
        $this->finish($job, 'cancelled');
        $this->unlock();
        wp_send_json_success(['finished' => true, 'cancelled' => true] + self::status($job));
    }

    /**
     * The compose form for one season with its address list in step 3, or the unfinished run that must end first.
     *
     * @return bool Whether the address list is shown (otherwise ParentContacts shows its own).
     */
    /** Whether render() shows the compose form (one season with families, no unfinished run). */
    public static function composes(?int $selected, array $contacts): bool
    {
        return ! is_array(self::job()) && $selected !== null && $contacts !== [];
    }

    /** @param ?callable $seasonPicker Prints the season choice; it goes into Komu, next to the families. */
    public static function render(array $seasons, ?int $selected, array $contacts, ?callable $seasonPicker = null): bool
    {
        $job = self::job();
        if (! is_array($job) && ($selected === null || $contacts === [])) {
            if ($selected === null) {
                echo '<div class="notice notice-info inline"><p>Všem rodičům jde napsat vždy jen jednomu ročníku. Rodičům ze všech ročníků najednou můžete napsat z vlastní pošty (Kopírovat adresy do Skryté kopie) nebo přes rozesílací službu (CSV níže).</p></div>';
            }
            return false;
        }

        $to = MailLayout::testAddress();
        $count = count($contacts);
        $unpaid = count(Payment::withoutSent($contacts));
        $year = $selected === null ? null : ($seasons[$selected]['year'] ?? null);
        $simulated = wp_get_environment_type() !== 'production';
        $camp = null;
        if ($selected !== null) {
            try {
                $camp = Payment::campById($selected);
            } catch (\Throwable) {
                // Without the camp row the prices come from the season or the fields.
            }
        }
        $paymentSettings = Payment::settings(Payment::BULK);
        // Komu: which families (and which of their children) each choice reaches.
        $statuses = null;
        if ($selected !== null && PaidStatus::tracked($seasons[$selected])) {
            try {
                [, $statuses] = PaidStatus::contactsFor($contacts, $selected, $seasons[$selected], PaidStatus::ALL);
            } catch (\Throwable) {
                // Without the payments only Všem rodinám and Vlastní adresy remain.
            }
        }
        $recipients = [PaidStatus::ALL => 'Všem rodinám']
            + ($statuses !== null ? [PaidStatus::UNPAID => 'Nezaplaceným', PaidStatus::PAID => 'Zaplaceným'] : []);
        $families = self::families($contacts, $statuses, array_keys($recipients));
        $csvUrl = wp_nonce_url(add_query_arg(['action' => ParentContacts::CSV_ACTION, 'tabor' => $selected], admin_url('admin-post.php')), ParentContacts::CSV_ACTION);
        $starts = static fn (int $n): string => sprintf('Rozeslat %d %s', $n, $n === 1 ? 'rodiči' : 'rodičům');
        ?>
        <div id="tj-parent-mail" class="tj-mail-tool" style="margin:1.5rem 0"
            data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
            data-nonce="<?php echo esc_attr(wp_create_nonce(self::NONCE)); ?>"
            data-tabor="<?php echo esc_attr((string) $selected); ?>"
            data-placeholder="<?php echo esc_attr(Payment::PLACEHOLDER); ?>">
            <?php if ($simulated) : ?>
                <div class="notice notice-warning inline"><p>V tomto prostředí (<?php echo esc_html(wp_get_environment_type()); ?>) <?php echo wp_get_environment_type() === 'staging' ? 'se rozesílání rodičům jen simuluje: nic neodejde, i když stránka hlásí odeslání. Zkušební e-mail na zadanou adresu odchází naostro.' : 'se e-maily jen simulují: nic neodejde, i když stránka hlásí odeslání.'; ?></p></div>
            <?php endif; ?>

            <div data-job class="tj-card"<?php echo is_array($job) ? '' : ' hidden'; ?>>
                <?php if (is_array($job)) : ?>
                    <p><strong><?php echo esc_html('„' . $job['subject'] . '“'); ?></strong> · <?php echo esc_html($job['label']); ?> · začal(a) <?php echo esc_html($job['user'] . ', ' . wp_date('j. n. Y H:i', $job['started'])); ?></p>
                <?php endif; ?>
                <progress max="<?php echo esc_attr((string) (is_array($job) ? count($job['contacts']) : $count)); ?>" value="<?php echo esc_attr((string) (is_array($job) ? $job['next'] : 0)); ?>" style="width:100%;height:1rem"></progress>
                <p class="tj-actions">
                    <button type="button" class="button button-primary" data-continue<?php echo is_array($job) ? '' : ' hidden'; ?>>Pokračovat v rozesílání</button>
                    <button type="button" class="button" data-cancel>Zastavit rozesílání</button>
                </p>
            </div>

            <?php if (! is_array($job)) : ?>
                <div data-compose class="tj-pm">
                    <div class="tj-pm-edit tj-card">
                        <p>
                            <label for="tj-mail-subject">Předmět</label>
                            <input type="text" id="tj-mail-subject" class="large-text" maxlength="200" required>
                        </p>
                        <p>
                            <label for="tj-mail-body">Zpráva</label>
                            <textarea id="tj-mail-body" class="large-text" rows="11" required><?php echo esc_textarea("Dobrý den,\n\n\n\nTěšíme se na viděnou\nTým Táborové jízdy"); ?></textarea>
                            <span class="description"><code><?php echo esc_html(self::PLACEHOLDER); ?></code> = jména dětí rodiny <?php echo Registrations::tip('Třeba „' . ($contacts[0]['children'] ?? '') . '“. Logo a patičku s kontakty přidá web sám. Další zástupné texty jsou pod tímto polem.'); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
                        </p>
                        <details class="tj-more">
                            <summary>Další zástupné texty</summary>
                            <table class="widefat striped" style="margin-top:.5rem">
                                <tbody>
                                    <?php foreach (self::FAMILY_PLACEHOLDERS + Forms\RegistrationEmail::CAMP_PLACEHOLDERS + [Payment::PLACEHOLDER => 'sekce Platba s QR kódem pro každé dítě (napsáním se platba níže zaškrtne sama, smazáním odškrtne)'] as $placeholder => $label) : ?>
                                        <tr><td style="width:12rem"><code><?php echo esc_html($placeholder); ?></code></td><td><?php echo esc_html($label); ?></td></tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                            <p class="description">Prázdný údaj se ukáže jako „-“. Rodné číslo a zdravotní poznámky do hromadného e-mailu nejdou. Náhled ukáže hodnoty první rodiny.</p>
                        </details>
                        <p class="tj-pm-files">
                            <label for="tj-pm-files">Přílohy <?php echo Registrations::tip('Dostane je každá rodina; dohromady nejvýš ' . size_format(min(self::MAX_FILES, wp_max_upload_size())) . '. Velké soubory pošlete jako odkaz.'); // phpcs:ignore WordPress.Security.EscapeOutput ?></label>
                            <input type="file" multiple id="tj-pm-files" data-limit="<?php echo esc_attr((string) min(self::MAX_FILES, wp_max_upload_size())); ?>">
                            <span class="tj-unknown" data-files-warning hidden></span>
                        </p>
                        <p class="tj-check">
                            <label><input type="checkbox" id="tj-mail-payment"> <strong>Přidat platbu s QR kódem pro každé dítě</strong></label>
                            <?php echo Registrations::tip('Sekce přijde místo ' . Payment::PLACEHOLDER . '. Nastavení platby je jen pro tento e-mail, nezávislé na e-mailu po přihlášce.'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                        </p>
                        <details class="tj-more" data-payment hidden open>
                            <summary>Platba v tomto e-mailu</summary>
                            <?php Payment::fields($paymentSettings, $camp, 'tj-bulk-payment'); ?>
                            <p class="description"><?php
                                $savedAt = Payment::savedAt(Payment::BULK);
                                echo $savedAt !== null
                                    ? esc_html('Předvyplněno podle posledního rozesílání s platbou (' . wp_date('j. n. Y', $savedAt) . ').')
                                    : 'Předvyplněno výchozími hodnotami.';
                            ?> <button type="button" class="button-link" data-payment-defaults>Vrátit výchozí text platby</button></p>
                            <script type="application/json" data-payment-default-text><?php echo wp_json_encode(Payment::defaults()['text'], JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
                        </details>
                        <p class="tj-check" data-skip-row hidden>
                            <label><input type="checkbox" id="tj-mail-skip" checked<?php disabled($unpaid === $count); ?>> Vynechat děti, kterým platba už přišla v potvrzení přihlášky</label><br>
                            <span class="description"><?php echo esc_html($unpaid === $count ? 'Zatím ji v potvrzení nedostal nikdo.' : sprintf('Platbu ještě nemá %d z %d rodin.', $unpaid, $count)); ?></span>
                        </p>

                        <fieldset class="tj-recipients">
                            <legend>Komu<?php if ($statuses !== null) : ?> <?php echo Registrations::tip('Nezaplaceno počítá i částečnou platbu; e-mail pak má jména a QR kódy jen za děti z výběru.'); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php endif; ?></legend>
                            <?php if ($seasonPicker !== null) : ?>
                                <div class="tj-pm-season"><?php $seasonPicker(); ?></div>
                            <?php endif; ?>
                            <div class="tj-chips">
                                <?php foreach ($recipients as $filter => $label) : ?>
                                    <label><input type="radio" name="tj-mail-paid" autocomplete="off" value="<?php echo esc_attr($filter); ?>"<?php checked($filter, PaidStatus::ALL); ?>> <span><?php echo esc_html($label); ?> <b class="tj-recipient-count"><?php echo esc_html((string) count(array_filter($families, static fn (array $family): bool => isset($family['sets'][$filter])))); ?></b></span></label>
                                <?php endforeach; ?>
                                <?php if ($statuses === null) : ?>
                                    <?php foreach (['Nezaplaceným', 'Zaplaceným'] as $disabled) : ?>
                                        <label title="Platby se sledují jen u ročníku, který ještě neskončil."><input type="radio" disabled> <span class="is-disabled"><?php echo esc_html($disabled); ?></span></label>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                <label><input type="radio" name="tj-mail-paid" value="<?php echo esc_attr(self::CUSTOM); ?>"> <span>Vybraným adresám</span></label>
                            </div>
                        </fieldset>

                        <div class="tj-addresses">
                            <div data-address-field hidden>
                                <label for="tj-mail-addresses">Adresy</label>
                                <textarea id="tj-mail-addresses" class="large-text code" rows="3" autocomplete="off" readonly></textarea>
                                <p class="description" data-custom-help hidden>Oddělte čárkou, středníkem nebo novým řádkem. Adresa rodiny z ročníku dostane své děti a údaje, jiná adresa e-mail bez dětí a bez platby. <button type="button" class="button-link" data-custom-reset>Vrátit všechny rodiny</button></p>
                            </div>
                            <p class="tj-unknown" data-unknown role="status" hidden></p>
                            <details class="tj-more tj-address-list">
                                <summary data-address-title>Adresy</summary>
                                <p class="tj-actions">
                                    <button type="button" class="button button-small" data-copy-all>Kopírovat adresy</button>
                                    <a class="button button-small" href="<?php echo esc_url($csvUrl); ?>" data-csv>Stáhnout CSV</a>
                                    <?php echo Registrations::tip('Když posíláte z vlastní pošty, vkládejte adresy jen do Skryté kopie (Bcc), jinak rodiče uvidí adresy ostatních. CSV je pro rozesílací službu.'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                                </p>
                                <table class="widefat striped tj-contacts">
                                    <thead><tr><th>E-mail</th><th>Telefon</th><th>Kontaktní osoba</th><th>Děti</th></tr></thead>
                                    <tbody data-address-rows></tbody>
                                </table>
                            </details>
                            <script type="application/json" data-families><?php echo wp_json_encode(array_values($families), JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
                        </div>
                        <div class="tj-pm-send">
                            <button type="button" class="button button-primary" data-start><?php echo esc_html($starts($count)); ?></button>
                            <button type="button" class="button" data-preview><span class="dashicons dashicons-visibility" aria-hidden="true"></span> Náhled</button>
                            <?php echo Registrations::tip('Každá rodina dostane vlastní e-mail od ' . Season::current()->contactEmail() . ', ostatní adresy neuvidí. Odpovědi přijdou do Pošty.'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                            <details class="tj-pm-test">
                                <summary class="button-link">Poslat zkoušku</summary>
                                <div class="tj-test">
                                    <label class="screen-reader-text" for="tj-mail-test-to">Zkušební e-mail na</label>
                                    <input type="email" id="tj-mail-test-to" value="<?php echo esc_attr($to); ?>">
                                    <button type="button" class="button" data-test>Poslat</button>
                                </div>
                            </details>
                        </div>
                        <p data-test-note role="status" hidden></p>
                    </div>

                    <dialog class="tj-preview-dialog" data-preview-dialog aria-label="Náhled e-mailu">
                        <div class="tj-preview-dialog-head">
                            <div><strong>Náhled</strong> <span class="description" data-preview-note role="status"></span></div>
                            <button type="button" class="tj-preview-close" data-preview-close aria-label="Zavřít náhled"><span class="dashicons dashicons-no-alt"></span></button>
                        </div>
                        <iframe title="Náhled e-mailu" data-frame sandbox="allow-same-origin"></iframe>
                        <p class="description tj-preview-foot">Pro první adresu z výběru Komu. Pod zprávou bude: „<?php echo esc_html(self::footer($year)); ?>“</p>
                    </dialog>
                </div>
            <?php endif; ?>
            <p data-status role="status" style="font-weight:600"><?php
            if (is_array($job)) {
                echo esc_html(sprintf('Odesláno %d z %d. Rozesílání se přerušilo; pokračujte, nebo ho zastavte.', self::status($job)['sent'], count($job['contacts'])));
            }
            ?></p>
        </div>
        <?php MailLayout::adminStyles(); ?>
        <script>
            (() => {
                const root = document.getElementById('tj-parent-mail');
                const { ajax, nonce, tabor, placeholder } = root.dataset;
                const paid = () => root.querySelector('input[name="tj-mail-paid"]:checked')?.value ?? 'vse';
                const addresses = root.querySelector('#tj-mail-addresses');
                const familiesData = root.querySelector('[data-families]');
                const families = familiesData ? JSON.parse(familiesData.textContent) : [];
                const byEmail = new Map(families.map((family) => [family.email, family]));
                // The same split as ParentMail::customAddresses, so the count matches the server's.
                const typed = () => [...new Set(addresses.value.toLowerCase().split(/[\s,;]+/).filter(Boolean))];
                const allText = families.map((family) => family.email).join(', ');
                const $ = (selector) => root.querySelector(selector);
                const status = $('[data-status]');
                const progress = $('progress');
                const subject = $('#tj-mail-subject');
                const body = $('#tj-mail-body');
                const payment = $('#tj-mail-payment');
                const skip = $('#tj-mail-skip');
                const files = $('#tj-pm-files');
                const filesWarning = $('[data-files-warning]');
                const chosenFiles = () => Array.from(files?.files ?? []);
                const tooBig = () => chosenFiles().reduce((sum, file) => sum + file.size, 0) > Number(files?.dataset.limit ?? 0);
                files?.addEventListener('change', () => {
                    filesWarning.hidden = !tooBig();
                    filesWarning.textContent = 'Přílohy jsou dohromady moc velké. Velké soubory pošlete jako odkaz (např. Google Disk).';
                });
                const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
                let running = false;
                let stopping = false;

                // The recipients of the current choice: [email, phone, name, children] rows.
                const recipients = () => {
                    if (paid() === 'vlastni') {
                        return typed().map((email) => {
                            const family = byEmail.get(email);
                            return family ? { ...family, children: family.sets.vse[0] } : { email, phone: '', name: '', children: '' };
                        });
                    }
                    const withoutSent = Boolean(payment?.checked && skip?.checked);
                    return families
                        .filter((family) => family.sets[paid()] && family.sets[paid()][withoutSent ? 1 : 0] !== null)
                        .map((family) => ({ ...family, children: family.sets[paid()][withoutSent ? 1 : 0] }));
                };
                const total = () => recipients().length;
                // Typed addresses that belong to no family of the season.
                const unknownAddresses = () => (paid() === 'vlastni' ? typed().filter((email) => !byEmail.has(email)) : []);
                const plural = (n, one, few, many) => (n === 1 ? one : (n >= 2 && n <= 4 ? few : many));
                const cell = (text, copyTitle) => {
                    const td = document.createElement('td');
                    td.textContent = text;
                    if (copyTitle && text) {
                        td.className = 'tj-copy';
                        td.dataset.copy = text;
                        td.tabIndex = 0;
                        td.title = copyTitle;
                        const note = document.createElement('span');
                        note.className = 'tj-copied';
                        note.setAttribute('role', 'status');
                        td.append(' ', note);
                    }
                    return td;
                };
                const label = () => {
                    const list = recipients();
                    const own = paid() === 'vlastni';
                    const start = $('[data-start]');
                    if (start) start.textContent = `Rozeslat ${list.length} ${list.length === 1 ? 'rodiči' : 'rodičům'}`;
                    if (!own) addresses.value = list.map((family) => family.email).join(', ');
                    $('[data-address-title]').textContent = `Zobrazit adresy (${list.length})`;
                    $('[data-address-field]').hidden = !own;
                    const csv = $('[data-csv]');
                    csv.hidden = own;
                    const url = new URL(csv.href);
                    url.searchParams.set('zaplaceno', paid());
                    csv.href = url.toString();
                    const unknownList = $('[data-unknown]');
                    const unknown = unknownAddresses();
                    unknownList.hidden = unknown.length === 0;
                    unknownList.textContent = unknown.length
                        ? `Pozor: ${unknown.length} ${plural(unknown.length, 'adresa není', 'adresy nejsou', 'adres není')} v tabulce rodin tohoto ročníku: ${unknown.join(', ')}. ${unknown.length === 1 ? 'Dostane' : 'Dostanou'} e-mail bez dětí, bez údajů a bez platby.`
                        : '';
                    $('[data-address-rows]').replaceChildren(...list.map((family) => {
                        const row = document.createElement('tr');
                        const outside = own && !byEmail.has(family.email);
                        if (outside) row.className = 'tj-outside';
                        row.append(cell(family.email, 'Kliknutím zkopírujete e-mail'), cell(family.phone, 'Kliknutím zkopírujete telefon'), cell(family.name || (outside ? 'Není v tabulce' : '-')), cell(family.children || '-'));
                        return row;
                    }));
                };
                // Vlastní adresy start with every family of the season, also after switching back to them.
                const choose = () => {
                    const own = paid() === 'vlastni';
                    if (own) addresses.value = allText;
                    addresses.readOnly = !own;
                    $('[data-custom-help]').hidden = !own;
                    if (own) addresses.focus();
                    label();
                };
                addresses?.addEventListener('input', label);
                $('[data-custom-reset]')?.addEventListener('click', () => {
                    addresses.value = allText;
                    label();
                    refresh();
                });
                const copy = async (text) => {
                    try {
                        await navigator.clipboard.writeText(text);
                    } catch {
                        const field = document.createElement('textarea');
                        field.value = text;
                        document.body.append(field);
                        field.select();
                        document.execCommand('copy');
                        field.remove();
                    }
                };
                $('[data-copy-all]')?.addEventListener('click', async (event) => {
                    const button = event.currentTarget;
                    await copy(recipients().map((family) => family.email).join(', '));
                    button.textContent = 'Zkopírováno';
                    setTimeout(() => { button.textContent = 'Kopírovat adresy'; }, 2000);
                });
                // An e-mail or phone cell: its value, with a short "Zkopírováno" next to it. Selecting text still works.
                const copyCell = async (target) => {
                    await copy(target.dataset.copy);
                    const note = target.querySelector('.tj-copied');
                    note.textContent = 'Zkopírováno';
                    note.classList.add('is-on');
                    clearTimeout(note.timer);
                    note.timer = setTimeout(() => { note.classList.remove('is-on'); }, 1500);
                };
                $('[data-address-rows]')?.addEventListener('click', (event) => {
                    const target = event.target.closest('[data-copy]');
                    if (target && !String(window.getSelection())) copyCell(target);
                });
                $('[data-address-rows]')?.addEventListener('keydown', (event) => {
                    const target = event.target.closest('[data-copy]');
                    if (target && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault();
                        copyCell(target);
                    }
                });
                const paymentText = () => {
                    const editor = window.tinymce?.get('tj_bulk_payment_text');
                    if (editor && !editor.isHidden()) editor.save();
                    return $('#tj_bulk_payment_text')?.value ?? '';
                };
                const paymentFields = () => {
                    const fields = { payment_text: paymentText() };
                    $('[data-payment]').querySelectorAll('input[name^="payment_"]').forEach((input) => { fields[input.name] = input.value; });
                    return fields;
                };
                $('[data-payment-defaults]')?.addEventListener('click', () => {
                    if (!confirm('Vrátit výchozí text platby? Upravený text se smaže.')) return;
                    const text = JSON.parse($('[data-payment-default-text]').textContent);
                    const editor = window.tinymce?.get('tj_bulk_payment_text');
                    if (editor && !editor.isHidden()) editor.setContent(text);
                    $('#tj_bulk_payment_text').value = text;
                });
                let inserted = null;
                const showPayment = () => {
                    $('[data-skip-row]').hidden = !payment.checked;
                    $('[data-payment]').hidden = !payment.checked;
                };
                // {platba} typed into the text checks the payment, deleting it unchecks it; the text stays as written.
                const followText = () => {
                    if (!payment || payment.checked === body.value.includes(placeholder)) return;
                    payment.checked = !payment.checked;
                    inserted = null;
                    showPayment();
                    if (addresses) label();
                };
                body?.addEventListener('input', followText);
                payment?.addEventListener('change', () => {
                    showPayment();
                    // The section goes where {platba} is; put it before the sign-off when it is missing.
                    if (payment.checked && !body.value.includes(placeholder)) {
                        const before = body.value;
                        const signOff = body.value.lastIndexOf('Těšíme se');
                        const at = signOff >= 0 ? signOff : body.value.length;
                        body.value = `${body.value.slice(0, at).trimEnd()}\n\n${placeholder}\n\n${body.value.slice(at)}`.trim();
                        inserted = { before, after: body.value };
                    } else if (!payment.checked && inserted?.after === body.value) {
                        // Nothing written since checking: the text comes back exactly as it was.
                        body.value = inserted.before;
                        inserted = null;
                    } else if (!payment.checked && body.value.includes(placeholder)) {
                        // Unchecked, {platba} leaves together with its empty line.
                        body.value = body.value.split(placeholder).map((part) => part.replace(/\n+$/, '\n\n').replace(/^\n+/, '')).join('').replace(/\n{3,}/g, '\n\n').trim();
                        inserted = null;
                    }
                    label();
                });
                skip?.addEventListener('change', label);
                root.querySelectorAll('input[name="tj-mail-paid"]').forEach((input) => input.addEventListener('change', () => {
                    choose();
                    refresh();
                }));
                if (addresses) label();
                if (body) followText();

                // Messages appear next to the button that caused them.
                const say = (text, error = false, where = status) => {
                    where.hidden = false;
                    where.textContent = text;
                    where.style.color = error ? '#b32d2e' : '';
                    where.style.fontWeight = '600';
                };
                const call = async (step, fields = {}, withFiles = false) => {
                    const data = new FormData();
                    data.append('action', `tj_parent_mail_${step}`);
                    data.append('_ajax_nonce', nonce);
                    Object.entries(fields).forEach(([key, value]) => data.append(key, value));
                    if (withFiles) chosenFiles().forEach((file) => data.append('prilohy[]', file));
                    const response = await fetch(ajax, { method: 'POST', body: data, credentials: 'same-origin' });
                    const json = await response.json().catch(() => null);
                    if (!json?.success) throw new Error(json?.data?.message ?? 'Server neodpověděl.');
                    return json.data;
                };
                const draft = () => ({
                    tabor, zaplaceno: paid(), custom: paid() === 'vlastni' ? addresses.value : '', subject: subject.value.trim(), body: body.value.trim(), count: total(),
                    payment: payment?.checked ? '1' : '', skip_paid: payment?.checked && skip?.checked ? '1' : '',
                    ...(payment?.checked ? paymentFields() : {}),
                });
                const show = (state) => {
                    progress.max = state.total;
                    progress.value = state.done;
                    const failed = state.failed.length ? `, nepodařilo se ${state.failed.length}: ${state.failed.join(', ')}` : '';
                    say(`Odesláno ${state.sent} z ${state.total}${failed}.`, state.failed.length > 0);
                };
                const busy = (on, button = null) => {
                    root.querySelectorAll('button').forEach((other) => {
                        if (!other.matches('[data-cancel]')) other.disabled = on;
                    });
                    root.querySelectorAll('.is-busy').forEach((other) => other.classList.remove('is-busy'));
                    if (on && button) button.classList.add('is-busy');
                    root.setAttribute('aria-busy', String(on));
                };

                const run = async () => {
                    running = true;
                    stopping = false;
                    busy(true);
                    $('[data-continue]').hidden = true;
                    try {
                        for (;;) {
                            const state = await call(stopping ? 'cancel' : 'batch');
                            if (state.busy) {
                                await wait(3000);
                                continue;
                            }
                            show(state);
                            if (state.finished) {
                                status.textContent += state.cancelled
                                    ? ' Rozesílání je zastavené, ostatní rodiče nic nedostali.'
                                    : ' Hotovo. Shrnutí s textem zprávy odešlo na provozní adresu.';
                                $('[data-cancel]').hidden = true;
                                break;
                            }
                            await wait(1000);
                        }
                    } catch (error) {
                        say(`${error.message} Nikdo nedostane zprávu dvakrát: pokračujte tlačítkem níže.`, true);
                        $('[data-continue]').hidden = false;
                    }
                    running = false;
                    busy(false);
                };

                $('[data-continue]').addEventListener('click', run);
                $('[data-cancel]').addEventListener('click', async () => {
                    if (!confirm('Zastavit rozesílání? Rodiče, kterým zpráva ještě neodešla, ji nedostanou.')) return;
                    if (running) {
                        stopping = true;
                        say('Zastavuji po aktuální dávce…');
                        return;
                    }
                    try {
                        show(await call('cancel'));
                        status.textContent += ' Rozesílání je zastavené.';
                        $('[data-continue]').hidden = true;
                        $('[data-cancel]').hidden = true;
                    } catch (error) {
                        say(error.message, true);
                    }
                });
                window.addEventListener('beforeunload', (event) => {
                    if (running) event.preventDefault();
                });

                // The preview is there from the start and follows the text, Komu and the payment switch.
                let previewing = 0;
                const preview = async () => {
                    const note = $('[data-preview-note]');
                    const ticket = ++previewing;
                    $('[data-frame]').classList.add('is-loading');
                    say('Načítám…', false, note);
                    try {
                        const result = await call('preview', draft());
                        if (ticket !== previewing) return;
                        $('[data-frame]').srcdoc = result.html;
                        say(`Předmět: ${result.subject || '(zatím bez předmětu)'}`, false, note);
                    } catch (error) {
                        if (ticket === previewing) say(error.message, true, note);
                    }
                    if (ticket === previewing) $('[data-frame]').classList.remove('is-loading');
                };
                // The preview opens on request in a dialog and always shows what is filled in now.
                const dialog = $('[data-preview-dialog]');
                let timer;
                const refresh = (delay = 0) => {
                    if (!dialog?.open) return;
                    clearTimeout(timer);
                    timer = setTimeout(preview, delay);
                };
                $('[data-preview]')?.addEventListener('click', () => {
                    $('[data-frame]').srcdoc = '';
                    dialog.showModal();
                    refresh();
                });
                $('[data-preview-close]')?.addEventListener('click', () => dialog.close());
                dialog?.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
                $('[data-test]')?.addEventListener('click', async () => {
                    const note = $('[data-test-note]');
                    if (!subject.value.trim() || !body.value.trim()) {
                        say('Před zkušebním e-mailem vyplňte předmět i text zprávy.', true, note);
                        subject.focus();
                        return;
                    }
                    if (tooBig()) {
                        filesWarning.hidden = false;
                        return;
                    }
                    busy(true, $('[data-test]'));
                    say('Odesílám zkušební e-mail…', false, note);
                    try {
                        say((await call('test', { ...draft(), test_to: $('#tj-mail-test-to').value.trim() }, true)).message, false, note);
                    } catch (error) {
                        say(error.message, true, note);
                    }
                    busy(false);
                });
                $('[data-start]')?.addEventListener('click', async () => {
                    const values = draft();
                    if (!values.subject || !values.body) {
                        say('Vyplňte předmět i text zprávy.', true);
                        subject.focus();
                        return;
                    }
                    if (tooBig()) {
                        filesWarning.hidden = false;
                        files.focus();
                        return;
                    }
                    const withPayment = values.payment ? '\nS platbou a QR kódem.' : '';
                    const attached = chosenFiles().length ? `\nPřílohy: ${chosenFiles().map((file) => file.name).join(', ')}` : '';
                    const chosen = root.querySelector('input[name="tj-mail-paid"]:checked');
                    const who = chosen && chosen.value !== 'vse' ? `\nKomu: ${chosen.nextElementSibling.firstChild.textContent.trim()}` : '';
                    const unknown = unknownAddresses();
                    const outside = unknown.length ? `\n\nPozor, mimo tabulku rodin (bez dětí a bez platby): ${unknown.join(', ')}` : '';
                    if (!confirm(`Rozeslat „${values.subject}“?${who}\nPočet adres: ${values.count}${withPayment}${attached}${outside}\n\nOdeslané e-maily nejde vzít zpět.`)) return;
                    busy(true, $('[data-start]'));
                    say('Připravuji rozesílání…');
                    try {
                        show(await call('start', values, true));
                        $('[data-compose]').hidden = true;
                        $('[data-job]').hidden = false;
                        await run();
                    } catch (error) {
                        say(error.message, true);
                        busy(false);
                    }
                });
            })();
        </script>
        <?php

        return ! is_array($job);
    }

    /** Past runs without addresses: when, who, which season, what and how many. */
    public static function renderHistory(): void
    {
        $log = get_option(self::LOG, []);
        if (! is_array($log) || $log === []) {
            return;
        }
        ?>
        <h2>Poslední rozesílání</h2>
        <table class="widefat striped" style="max-width:60rem">
            <thead><tr><th>Kdy</th><th>Kdo</th><th>Ročník</th><th>Předmět</th><th>Odesláno</th></tr></thead>
            <tbody>
                <?php foreach ($log as $entry) : ?>
                    <tr>
                        <td style="white-space:nowrap"><?php echo esc_html(wp_date('j. n. Y H:i', (int) $entry['time'])); ?></td>
                        <td><?php echo esc_html((string) $entry['user']); ?></td>
                        <td><?php echo esc_html((string) $entry['label']); ?></td>
                        <td><?php echo esc_html((string) $entry['subject']); ?></td>
                        <td><?php
                            echo esc_html(sprintf('%d z %d', $entry['sent'], $entry['total']));
                            if ($entry['failed'] > 0) {
                                echo esc_html(sprintf(', nepodařilo se %d', $entry['failed']));
                            }
                            if ($entry['status'] === 'cancelled') {
                                echo ' · zastaveno';
                            }
                        ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /** The draft from the request with the season's addresses, read again from the database. */
    private function draft(bool $preview = false): array
    {
        $subject = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', wp_check_invalid_utf8(wp_unslash((string) ($_POST['subject'] ?? '')))) ?? '');
        $body = trim(self::plainText(wp_check_invalid_utf8(wp_unslash((string) ($_POST['body'] ?? '')))));
        if (! $preview && ($subject === '' || $body === '')) {
            $this->fail('Vyplňte předmět i text zprávy.');
        }
        if (mb_strlen($subject) > 200) {
            $this->fail('Předmět je delší než 200 znaků.');
        }

        $own = sanitize_key(wp_unslash((string) ($_POST[PaidStatus::FILTER] ?? ''))) === self::CUSTOM;
        $filter = $own ? PaidStatus::ALL : PaidStatus::requested();
        if ($own) {
            [$addresses, $invalid] = self::customAddresses(wp_unslash((string) ($_POST['custom'] ?? '')));
            if ($invalid !== []) {
                $this->fail('Neplatné adresy: ' . implode(', ', array_slice($invalid, 0, 5)) . (count($invalid) > 5 ? ' …' : ''));
            }
            if ($addresses === []) {
                $this->fail('Napište aspoň jednu adresu.');
            }
            if (count($addresses) > self::CUSTOM_LIMIT) {
                $this->fail(sprintf('Vlastních adres může být nejvýš %d.', self::CUSTOM_LIMIT));
            }
        }

        $campId = (int) ($_POST['tabor'] ?? 0);
        try {
            $registrations = new Registrations();
            $seasons = $registrations->seasons();
            $all = isset($seasons[$campId]) ? $registrations->contacts($campId) : [];
            [$contacts, $statuses] = PaidStatus::contactsFor($all, isset($seasons[$campId]) ? $campId : null, $seasons[$campId] ?? null, $filter);
            if ($own) {
                $contacts = self::customContacts($addresses, $all);
            }
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Parent mail unavailable: ' . $error->getMessage());
            $this->fail('Databáze přihlášek není v tomto prostředí dostupná.');
        }
        if (! isset($seasons[$campId])) {
            $this->fail('Vyberte jeden ročník.');
        }
        if ($contacts === []) {
            $this->fail($filter === PaidStatus::ALL ? 'Na tento ročník zatím nikdo není přihlášený.' : 'Ve vybraném filtru platby není žádná rodina.');
        }

        try {
            $camp = Payment::campById($campId);
        } catch (\Throwable) {
            $camp = null;
        }
        $payment = null;
        if (! empty($_POST['payment'])) {
            $settings = Payment::fromRequest(Payment::settings(Payment::BULK));
            $problem = Payment::problem($settings, $camp);
            if ($problem !== null) {
                $this->fail('Platba: ' . $problem);
            }
            try {
                $database = new ExternalDatabase();
                $siblings = Payment::siblingIds($database->connection(), $campId);
            } catch (\Throwable) {
                $this->fail('Databáze přihlášek není v tomto prostředí dostupná.');
            }
            // A partial payment gets a code for the rest.
            $remaining = [];
            foreach ($statuses ?? [] as $id => $status) {
                if ($status['state'] === 'partial' && $status['expected'] !== null) {
                    $remaining[$id] = max($status['expected'] - $status['received'], 0);
                }
            }
            $payment = ['settings' => $settings, 'camp' => $camp, 'siblings' => array_keys($siblings), 'remaining' => $remaining];
            // Typed addresses go out as typed, even without children.
            if (! $own && ! empty($_POST['skip_paid'])) {
                $contacts = Payment::withoutSent($contacts);
                if ($contacts === []) {
                    $this->fail('Všem dětem už platba přišla v potvrzení přihlášky.');
                }
            }
        }

        return [
            'campId' => $campId,
            'label' => $seasons[$campId]['label'] . ($own ? ' · vlastní adresy' : ($filter === PaidStatus::ALL ? '' : ($filter === PaidStatus::PAID ? ' · zaplaceno' : ' · nezaplaceno'))),
            'year' => $seasons[$campId]['year'],
            'subject' => $subject,
            'body' => $body,
            'contacts' => $contacts,
            'payment' => $payment,
            'values' => Forms\RegistrationEmail::campValues(Forms\RegistrationEmail::seasonOf($camp), $camp, $payment['settings'] ?? Payment::settings(Payment::BULK)),
        ];
    }

    /**
     * The address list of step 3: every family once, and for each Komu choice that reaches it the
     * children it covers, without and with "Vynechat děti, kterým platba už přišla" (null: none left).
     *
     * @param list<string> $filters
     * @return array<string, array{email: string, phone: string, name: string, sets: array<string, array{0: string, 1: ?string}>}>
     */
    public static function families(array $contacts, ?array $statuses, array $filters): array
    {
        $names = static fn (array $contact): string => implode(', ', array_column($contact['registrations'], 'name')) ?: (string) ($contact['children'] ?? '');
        $families = [];
        foreach ($contacts as $contact) {
            $families[$contact['email']] = ['email' => $contact['email'], 'phone' => Registrations::phone((string) ($contact['phone'] ?? '')), 'name' => (string) ($contact['name'] ?? ''), 'sets' => []];
        }
        foreach ($filters as $filter) {
            $reached = $filter === PaidStatus::ALL ? $contacts : PaidStatus::filterContacts($contacts, $statuses ?? [], $filter);
            $left = array_column(Payment::withoutSent($reached), null, 'email');
            foreach ($reached as $contact) {
                $families[$contact['email']]['sets'][$filter] = [$names($contact), isset($left[$contact['email']]) ? $names($left[$contact['email']]) : null];
            }
        }

        return $families;
    }

    /**
     * Komu → Vlastní adresy: split by commas, semicolons and white space, lower-case, without duplicates.
     *
     * @return array{0: list<string>, 1: list<string>} The valid addresses in the order typed, and the invalid ones.
     */
    public static function customAddresses(string $text): array
    {
        $valid = [];
        $invalid = [];
        foreach (preg_split('/[\s,;]+/u', strtolower(trim($text))) ?: [] as $address) {
            if ($address === '') {
                continue;
            }
            if (is_email($address)) {
                $valid[$address] = true;
            } elseif (! in_array($address, $invalid, true)) {
                $invalid[] = $address;
            }
        }

        return [array_keys($valid), $invalid];
    }

    /**
     * A typed address of a family of the season gets that family (children, details, payment);
     * any other address an empty family, so the e-mail goes without children and without payment.
     */
    public static function customContacts(array $addresses, array $contacts): array
    {
        $families = array_column($contacts, null, 'email');

        return array_map(
            static fn (string $address): array => $families[$address] ?? ['email' => $address, 'name' => '', 'children' => '', 'phone' => '', 'address' => '', 'registrations' => []],
            $addresses
        );
    }

    /** The message is plain text, so it keeps < > & and only loses control characters. */
    public static function plainText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $text) ?? '';
    }

    /**
     * The placeholders' values for one family: the camp's from the draft and the
     * family's from its registrations. Plain text; message() escapes it.
     *
     * @return array<string, string>
     */
    public static function values(array $job, array $contact): array
    {
        $children = $contact['registrations'] ?? [];
        $names = array_values(array_filter(array_map(static fn (array $child): string => (string) ($child['name'] ?? ''), $children)));
        $list = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' a ' . end($names) : (string) ($names[0] ?? '');
        $perChild = static function (string $key, array $labels = []) use ($children): string {
            $values = array_map(static fn (array $child): string => trim($labels === [] ? (string) ($child[$key] ?? '') : Forms\RegistrationHandler::mailPlace((string) ($child[$key] ?? ''), $labels)), $children);
            if ($values === [] || count(array_unique($values)) === 1) {
                return ($values[0] ?? '') === '' ? '-' : $values[0];
            }

            return implode("\n", array_map(
                static fn (array $child, string $value): string => ($child['name'] ?? '') . ': ' . ($value === '' ? '-' : $value),
                $children,
                $values
            ));
        };
        $dash = static fn (string $value): string => trim($value) === '' ? '-' : trim($value);

        return ($job['values'] ?? []) + [
            self::PLACEHOLDER => $list !== '' ? $list : (string) ($contact['children'] ?? ''),
            '{pocet_deti}' => (string) max(count($children), $list === '' && ($contact['children'] ?? '') !== '' ? 1 : 0),
            '{kontakt_jmeno}' => $dash((string) ($contact['name'] ?? '')),
            '{kontakt_telefon}' => $dash(Registrations::phone((string) ($contact['phone'] ?? ''))),
            '{kontakt_email}' => $dash((string) ($contact['email'] ?? '')),
            '{adresa}' => $dash((string) ($contact['address'] ?? '')),
            '{nastup}' => $perChild('arrival', Forms\RegistrationHandler::ARRIVALS),
            '{vystup}' => $perChild('departure', Forms\RegistrationHandler::DEPARTURES),
            '{spolubydlici}' => $perChild('roommate'),
        ];
    }

    /** @param array{body: string, year: ?int, payment?: ?array} $job */
    public static function message(array $job, array $contact): string
    {
        $html = MailLayout::textToHtml(strtr($job['body'], self::values($job, $contact)));
        $section = '';
        if (is_array($job['payment'] ?? null)) {
            $children = array_map(
                static fn (array $child): array => ['reference' => (string) $child['id'], 'name' => $child['name'], 'sibling' => in_array($child['id'], $job['payment']['siblings'] ?? [], true)]
                    + (isset($job['payment']['remaining'][$child['id']]) ? ['amount' => (int) $job['payment']['remaining'][$child['id']]] : []),
                $contact['registrations'] ?? []
            );
            $section = $children === [] ? '' : Payment::section($job['payment']['settings'], $job['payment']['camp'], $children);
        }
        // The payment section is HTML, so it takes the place of its own paragraph.
        $placed = str_replace(['<p>' . Payment::PLACEHOLDER . '</p>', Payment::PLACEHOLDER], $section, $html, $count);

        return MailLayout::wrap($count > 0 ? $placed : $html . $section, self::footer($job['year']));
    }

    public static function footer(?int $year): string
    {
        $camp = $year === null ? 'Táborová jízda' : "Táborová jízda $year";

        return "Tento e-mail jste dostali, protože jste adresu uvedli v přihlášce na tábor $camp. Odpovědět můžete přímo na něj.";
    }

    /** The parents' message is HTML in the layout; the summary for the camp address stays plain text. */
    private static function headers(bool $html): array
    {
        $from = Season::current()->contactEmail();

        return ["From: Táborová jízda <$from>", "Reply-To: Táborová jízda <$from>", 'Content-Type: text/' . ($html ? 'html' : 'plain') . '; charset=UTF-8'];
    }

    /** Ends the run: the summary with the text goes to the camp address, the history keeps no addresses. */
    private function finish(array $job, string $status): void
    {
        delete_option(self::JOB);
        self::removeFiles($job['files'] ?? []);
        $state = self::status($job);
        $log = get_option(self::LOG, []);
        array_unshift($log, [
            'time' => time(), 'user' => $job['user'], 'label' => $job['label'], 'subject' => $job['subject'],
            'sent' => $state['sent'], 'total' => $state['total'], 'failed' => count($job['failed']), 'status' => $status,
        ]);
        update_option(self::LOG, array_slice($log, 0, self::LOG_SIZE), false);

        $lines = [
            $status === 'done' ? 'Rozesílání je dokončené.' : 'Rozesílání bylo zastaveno, ostatní rodiče zprávu nedostali.',
            'Ročník: ' . $job['label'] . (is_array($job['payment'] ?? null) ? ', s platbou a QR kódem' : ''),
            sprintf('Odesláno: %d z %d adres', $state['sent'], $state['total']),
            'Rozeslal(a): ' . $job['user'] . ', ' . wp_date('j. n. Y H:i', $job['started']),
        ];
        if ($job['failed'] !== []) {
            $lines[] = 'Nepodařilo se odeslat na: ' . implode(', ', $job['failed']);
        }
        if (($job['files'] ?? []) !== []) {
            $lines[] = 'Přílohy: ' . implode(', ', array_column($job['files'], 'name'));
        }
        $lines[] = "\nPředmět: " . $job['subject'] . "\n\n" . $job['body'];
        $contactEmail = Season::current()->contactEmail();
        wp_mail($contactEmail, 'Rozesláno rodičům: ' . $job['subject'], implode("\n", $lines), self::headers(false));
    }

    private static function status(array $job): array
    {
        return [
            'done' => $job['next'],
            'sent' => $job['next'] - count($job['failed']),
            'total' => count($job['contacts']),
            'failed' => $job['failed'],
            'finished' => $job['next'] >= count($job['contacts']),
        ];
    }

    /** The saved run, read from the database (another request may have moved it on). */
    private static function job(): ?array
    {
        wp_cache_delete(self::JOB, 'options');
        $job = get_option(self::JOB);

        return is_array($job) ? $job : null;
    }

    /** One request at a time sends: INSERT IGNORE is atomic; a lock older than three minutes is from a killed request. */
    private function lock(): bool
    {
        global $wpdb;
        $insert = fn (): bool => (bool) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, (string) time()));
        if ($insert()) {
            return true;
        }
        $since = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK));
        if ($since < time() - 180) {
            $this->unlock();
            return $insert();
        }

        return false;
    }

    private function unlock(): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->options, ['option_name' => self::LOCK]);
    }

    /**
     * The attachments of the request. A test e-mail keeps them in the temp folder; a run keeps them
     * in uploads (closed to the web) until it ends, because every batch is a new request.
     *
     * @return list<array{name: string, path: string}>
     */
    private function uploads(bool $forRun): array
    {
        $upload = $_FILES['prilohy'] ?? null;
        if (! is_array($upload) || ! is_array($upload['name'] ?? null)) {
            return [];
        }
        $files = [];
        $total = 0;
        $folder = '';
        foreach ($upload['name'] as $index => $name) {
            $error = (int) ($upload['error'][$index] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $total += (int) ($upload['size'][$index] ?? 0);
            if ($error !== UPLOAD_ERR_OK || ! is_uploaded_file((string) $upload['tmp_name'][$index]) || $total > self::MAX_FILES) {
                self::removeFiles($files);
                $this->fail($total > self::MAX_FILES
                    ? 'Přílohy jsou dohromady větší než ' . size_format(self::MAX_FILES) . '. Velké soubory pošlete jako odkaz (např. Google Disk).'
                    : 'Přílohu ' . sanitize_file_name((string) $name) . ' se nepodařilo nahrát.');
            }
            if ($folder === '') {
                $folder = self::filesFolder($forRun);
            }
            $safe = sanitize_file_name(wp_unslash((string) $name)) ?: 'priloha';
            $path = $folder . '/' . $safe;
            for ($i = 2; file_exists($path); ++$i) {
                $path = $folder . '/' . $i . '-' . $safe;
            }
            if (! move_uploaded_file((string) $upload['tmp_name'][$index], $path)) {
                self::removeFiles($files);
                $this->fail('Přílohu ' . $safe . ' se nepodařilo připravit.');
            }
            $files[] = ['name' => basename($path), 'path' => $path];
        }

        return $files;
    }

    private static function filesFolder(bool $forRun): string
    {
        if (! $forRun) {
            $folder = trailingslashit(get_temp_dir()) . 'tj-parent-mail-' . wp_generate_password(16, false);
            wp_mkdir_p($folder);

            return $folder;
        }
        $base = trailingslashit(wp_upload_dir()['basedir']) . self::FILES_DIR;
        wp_mkdir_p($base);
        if (! file_exists($base . '/.htaccess')) {
            file_put_contents($base . '/.htaccess', "Require all denied
Deny from all
");
            file_put_contents($base . '/index.php', "<?php
// Silence.
");
        }
        $folder = $base . '/' . wp_generate_password(24, false);
        wp_mkdir_p($folder);

        return $folder;
    }

    /** @param list<array{name: string, path: string}> $files */
    private static function removeFiles(array $files): void
    {
        $folders = [];
        foreach ($files as $file) {
            @unlink($file['path']);
            $folders[dirname($file['path'])] = true;
        }
        foreach (array_keys($folders) as $folder) {
            @rmdir($folder);
        }
    }

    private function authorize(): void
    {
        if (! current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Nemáte oprávnění psát rodičům.'], 403);
        }
        check_ajax_referer(self::NONCE);
    }

    private function fail(string $message): never
    {
        wp_send_json_error(['message' => $message], 400);
    }
}
