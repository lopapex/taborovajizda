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
            'html' => self::message($draft, self::withSymbols($draft, $draft['contacts'][0])),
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
        if (! wp_mail($to, '[Zkouška] ' . $draft['subject'], self::message($draft, self::withSymbols($draft, $draft['contacts'][0])), self::headers(true))) {
            $this->fail('Zkušební e-mail se nepodařilo odeslat.');
        }
        wp_send_json_success(['message' => "Zkušební e-mail odešel na $to."]);
    }

    public function start(): never
    {
        $this->authorize();
        $draft = $this->draft();
        // The confirmation showed this count; a registration since then would add an address nobody checked.
        if ((int) ($_POST['count'] ?? 0) !== count($draft['contacts'])) {
            $this->fail('Počet adres se mezitím změnil. Obnovte stránku a zkontrolujte ho.');
        }
        if (! $this->lock()) {
            $this->fail('Právě probíhá jiné rozesílání.');
        }
        if (is_array(self::job())) {
            $this->unlock();
            $this->fail('Jiné rozesílání ještě není dokončené.');
        }
        $job = $draft + ['next' => 0, 'failed' => [], 'user' => (string) wp_get_current_user()->display_name, 'started' => time()];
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
        $end = min($job['next'] + self::BATCH, count($job['contacts']));
        while ($job['next'] < $end) {
            $contact = $job['contacts'][$job['next']];
            if (! wp_mail($contact['email'], $job['subject'], self::message($job, self::withSymbols($job, $contact)), $headers)) {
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

    /** The compose form for one season, or the unfinished run that must end first. */
    public static function render(array $seasons, ?int $selected, array $contacts): void
    {
        $job = self::job();
        if (! is_array($job) && ($selected === null || $contacts === [])) {
            if ($selected === null) {
                echo '<div class="notice notice-info inline"><p>Napsat rodičům jde vždy jen jednomu ročníku. Pozvánky rodičům ze všech ročníků posílejte přes rozesílací službu (CSV níže), protože musí mít odkaz na odhlášení.</p></div>';
            }
            return;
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
        $starts = static fn (int $n): string => sprintf('Rozeslat %d %s', $n, $n === 1 ? 'rodiči' : 'rodičům');
        ?>
        <div id="tj-parent-mail" class="tj-mail-tool" style="margin:1.5rem 0"
            data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
            data-nonce="<?php echo esc_attr(wp_create_nonce(self::NONCE)); ?>"
            data-tabor="<?php echo esc_attr((string) $selected); ?>"
            data-count="<?php echo esc_attr((string) $count); ?>"
            data-count-unpaid="<?php echo esc_attr((string) $unpaid); ?>"
            data-placeholder="<?php echo esc_attr(Payment::PLACEHOLDER); ?>">
            <?php if ($simulated) : ?>
                <div class="notice notice-warning inline"><p>V tomto prostředí (<?php echo esc_html(wp_get_environment_type()); ?>) se e-maily jen simulují: nic neodejde, i když stránka hlásí odeslání.</p></div>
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
                <div data-compose class="tj-card">
                    <h3 class="tj-step-title"><span>1</span>Napište zprávu</h3>
                    <p>
                        <label for="tj-mail-subject">Předmět</label>
                        <input type="text" id="tj-mail-subject" class="large-text" maxlength="200" required>
                    </p>
                    <p>
                        <label for="tj-mail-body">Zpráva</label>
                        <textarea id="tj-mail-body" class="large-text" rows="12" required><?php echo esc_textarea("Dobrý den,\n\n\n\nTěšíme se na viděnou\nTým Táborové jízdy"); ?></textarea>
                        <span class="description">
                            <code><?php echo esc_html(self::PLACEHOLDER); ?></code> se nahradí jmény dětí rodiny, třeba „<?php echo esc_html($contacts[0]['children'] ?? ''); ?>“.
                            Odkazy a e-mailové adresy budou klikací. Logo a patičku s kontakty přidá web sám.
                        </span>
                    </p>
                    <details class="tj-more">
                        <summary>Zástupné texty: v každém e-mailu se nahradí údaji rodiny a tábora</summary>
                        <table class="widefat striped" style="margin-top:.5rem">
                            <tbody>
                                <?php foreach (self::FAMILY_PLACEHOLDERS + Forms\RegistrationEmail::CAMP_PLACEHOLDERS + [Payment::PLACEHOLDER => 'sekce Platba s QR kódem pro každé dítě (jen se zaškrtnutou platbou níže)'] as $placeholder => $label) : ?>
                                    <tr><td style="width:12rem"><code><?php echo esc_html($placeholder); ?></code></td><td><?php echo esc_html($label); ?></td></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <p class="description">Prázdný údaj se ukáže jako „-“. Rodné číslo a zdravotní poznámky do hromadného e-mailu nejdou. Náhled ukáže hodnoty první rodiny.</p>
                    </details>
                    <p class="tj-check">
                        <label><input type="checkbox" id="tj-mail-payment"> <strong>Přidat platbu s QR kódem pro každé dítě</strong></label><br>
                        <span class="description">Sekce přijde místo <code><?php echo esc_html(Payment::PLACEHOLDER); ?></code>. Nastavení platby je jen pro tento e-mail, nezávislé na <a href="<?php echo esc_url(admin_url('admin.php?page=' . Forms\RegistrationEmail::PAGE . '#platba')); ?>">e-mailu po přihlášce</a>.</span>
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

                    <h3 class="tj-step-title"><span>2</span>Zkontrolujte</h3>
                    <p class="tj-actions"><button type="button" class="button" data-preview>Náhled</button> <span class="description">E-mail pro první rodinu v seznamu.</span></p>
                    <p data-preview-note role="status" hidden></p>
                    <iframe title="Náhled e-mailu" data-frame hidden sandbox="allow-same-origin" style="width:100%;height:40rem;margin:0 0 1rem;border:1px solid #c3c4c7;border-radius:4px;background:#fff"></iframe>
                    <div class="tj-test">
                        <label for="tj-mail-test-to">Zkušební e-mail na</label>
                        <input type="email" id="tj-mail-test-to" value="<?php echo esc_attr($to); ?>">
                        <button type="button" class="button" data-test>Poslat zkušební e-mail</button>
                    </div>
                    <p data-test-note role="status" hidden></p>

                    <h3 class="tj-step-title"><span>3</span>Rozešlete</h3>
                    <p class="description">Každá rodina dostane vlastní e-mail od <?php echo esc_html(Season::current()->contactEmail()); ?> a odpověď přijde tam. Pod zprávou bude: „<?php echo esc_html(self::footer($year)); ?>“</p>
                    <p class="tj-actions">
                        <button type="button" class="button button-primary" data-start><?php echo esc_html($starts($count)); ?></button>
                    </p>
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
                const $ = (selector) => root.querySelector(selector);
                const status = $('[data-status]');
                const progress = $('progress');
                const subject = $('#tj-mail-subject');
                const body = $('#tj-mail-body');
                const payment = $('#tj-mail-payment');
                const skip = $('#tj-mail-skip');
                const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
                let running = false;
                let stopping = false;

                const total = () => Number(payment?.checked && skip?.checked ? root.dataset.countUnpaid : root.dataset.count);
                const label = () => {
                    const start = $('[data-start]');
                    if (start) start.textContent = `Rozeslat ${total()} ${total() === 1 ? 'rodiči' : 'rodičům'}`;
                };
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
                payment?.addEventListener('change', () => {
                    $('[data-skip-row]').hidden = !payment.checked;
                    $('[data-payment]').hidden = !payment.checked;
                    // The section goes where {platba} is; put it before the sign-off when it is missing.
                    if (payment.checked && !body.value.includes(placeholder)) {
                        const signOff = body.value.lastIndexOf('Těšíme se');
                        const at = signOff >= 0 ? signOff : body.value.length;
                        body.value = `${body.value.slice(0, at).trimEnd()}\n\n${placeholder}\n\n${body.value.slice(at)}`.trim();
                    }
                    label();
                });
                skip?.addEventListener('change', label);

                // Messages appear next to the button that caused them.
                const say = (text, error = false, where = status) => {
                    where.hidden = false;
                    where.textContent = text;
                    where.style.color = error ? '#b32d2e' : '';
                    where.style.fontWeight = '600';
                };
                const call = async (step, fields = {}) => {
                    const data = new FormData();
                    data.append('action', `tj_parent_mail_${step}`);
                    data.append('_ajax_nonce', nonce);
                    Object.entries(fields).forEach(([key, value]) => data.append(key, value));
                    const response = await fetch(ajax, { method: 'POST', body: data, credentials: 'same-origin' });
                    const json = await response.json().catch(() => null);
                    if (!json?.success) throw new Error(json?.data?.message ?? 'Server neodpověděl.');
                    return json.data;
                };
                const draft = () => ({
                    tabor, subject: subject.value.trim(), body: body.value.trim(), count: total(),
                    payment: payment?.checked ? '1' : '', skip_paid: payment?.checked && skip?.checked ? '1' : '',
                    ...(payment?.checked ? paymentFields() : {}),
                });
                const show = (state) => {
                    progress.max = state.total;
                    progress.value = state.done;
                    const failed = state.failed.length ? `, nepodařilo se ${state.failed.length}: ${state.failed.join(', ')}` : '';
                    say(`Odesláno ${state.sent} z ${state.total}${failed}.`, state.failed.length > 0);
                };
                const busy = (on) => root.querySelectorAll('button').forEach((button) => {
                    if (!button.matches('[data-cancel]')) button.disabled = on;
                });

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

                $('[data-preview]')?.addEventListener('click', async () => {
                    const note = $('[data-preview-note]');
                    busy(true);
                    say('Připravuji náhled…', false, note);
                    try {
                        const preview = await call('preview', draft());
                        const frame = $('[data-frame]');
                        frame.srcdoc = preview.html;
                        frame.hidden = false;
                        say(`Předmět: ${preview.subject || '(zatím bez předmětu)'}`, false, note);
                    } catch (error) {
                        say(error.message, true, note);
                    }
                    busy(false);
                });
                $('[data-test]')?.addEventListener('click', async () => {
                    const note = $('[data-test-note]');
                    if (!subject.value.trim() || !body.value.trim()) {
                        say('Před zkušebním e-mailem vyplňte předmět i text zprávy.', true, note);
                        subject.focus();
                        return;
                    }
                    busy(true);
                    say('Odesílám zkušební e-mail…', false, note);
                    try {
                        say((await call('test', { ...draft(), test_to: $('#tj-mail-test-to').value.trim() })).message, false, note);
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
                    const withPayment = values.payment ? '\nS platbou a QR kódem.' : '';
                    if (!confirm(`Rozeslat „${values.subject}“?\nPočet adres: ${values.count}${withPayment}\nOdeslané e-maily nejde vzít zpět.`)) return;
                    busy(true);
                    try {
                        show(await call('start', values));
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

        $campId = (int) ($_POST['tabor'] ?? 0);
        try {
            $registrations = new Registrations();
            $seasons = $registrations->seasons();
            $contacts = isset($seasons[$campId]) ? $registrations->contacts($campId) : [];
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Parent mail unavailable: ' . $error->getMessage());
            $this->fail('Databáze přihlášek není v tomto prostředí dostupná.');
        }
        if (! isset($seasons[$campId])) {
            $this->fail('Vyberte jeden ročník.');
        }
        if ($contacts === []) {
            $this->fail('Na tento ročník zatím nikdo není přihlášený.');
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
            $payment = ['settings' => $settings, 'camp' => $camp, 'siblings' => array_keys($siblings)];
            if (! empty($_POST['skip_paid'])) {
                $contacts = Payment::withoutSent($contacts);
                if ($contacts === []) {
                    $this->fail('Všem dětem už platba přišla v potvrzení přihlášky.');
                }
            }
        }

        return [
            'campId' => $campId,
            'label' => $seasons[$campId]['label'],
            'year' => $seasons[$campId]['year'],
            'subject' => $subject,
            'body' => $body,
            'contacts' => $contacts,
            'payment' => $payment,
            'values' => Forms\RegistrationEmail::campValues(Forms\RegistrationEmail::seasonOf($camp), $camp, $payment['settings'] ?? Payment::settings(Payment::BULK)),
        ];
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
            $values = array_map(static fn (array $child): string => trim($labels[$child[$key] ?? ''] ?? (string) ($child[$key] ?? '')), $children);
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

    /** With the payment on, every registration of the contact gets its variable symbol from the database. */
    private static function withSymbols(array $job, array $contact): array
    {
        if (! is_array($job['payment'] ?? null) || empty($contact['registrations'])) {
            return $contact;
        }
        $symbols = PaymentQr::symbols(array_column($contact['registrations'], 'id'));
        foreach ($contact['registrations'] as &$registration) {
            $registration['symbol'] = $symbols[(int) $registration['id']] ?? '';
        }
        unset($registration);

        return $contact;
    }

    /** @param array{body: string, year: ?int, payment?: ?array} $job */
    public static function message(array $job, array $contact): string
    {
        $html = MailLayout::textToHtml(strtr($job['body'], self::values($job, $contact)));
        $section = '';
        if (is_array($job['payment'] ?? null)) {
            $children = array_map(
                static fn (array $child): array => ['reference' => (string) $child['id'], 'name' => $child['name'], 'sibling' => in_array($child['id'], $job['payment']['siblings'] ?? [], true)] + (isset($child['symbol']) ? ['symbol' => $child['symbol']] : []),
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
