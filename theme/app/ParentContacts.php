<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

/**
 * Přihlášky → Napsat rodičům: the e-mail to every family of one season (ParentMail)
 * and below it the parents' addresses of one season (or all of them) from the
 * external registration database, to copy into Bcc or to download as CSV for a
 * mailing service. Administrators only. The page slug keeps its old name
 * (tj-kontakty-rodicu) so links and bookmarks still work.
 */
final class ParentContacts
{
    private const PAGE = 'tj-kontakty-rodicu';
    public const CSV_ACTION = 'tj_parent_contacts_csv';

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_post_' . self::CSV_ACTION, [$this, 'downloadCsv']);
        (new ParentMail())->register();
    }

    public function addPage(): void
    {
        // Všem rodičům is now part of Pošta → Napsat e-mail; the old page (and its bookmarks) lead there.
        $hook = add_submenu_page(Registrations::MENU, 'Pošta – všem rodičům', 'Všem rodičům', 'manage_options', self::PAGE, [$this, 'render']);
        if (is_string($hook)) {
            add_action('load-' . $hook, [self::class, 'redirectToMailbox']);
        }
    }

    public static function redirectToMailbox(): never
    {
        $args = ['page' => Mailbox::PAGE, 'napsat' => 'rodice'];
        if (isset($_GET['tabor'])) {
            $args['tabor'] = sanitize_key(wp_unslash((string) $_GET['tabor']));
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    public function render(): void
    {
        echo '<div class="wrap">';
        self::renderBody(self::PAGE);
        echo '</div>';
    }

    /**
     * The season, the e-mail to its families and their addresses; Pošta shows it as Napsat e-mail → Všem rodičům.
     *
     * @param array<string, string> $args Query arguments the season picker keeps (e.g. napsat=rodice).
     */
    public static function renderBody(string $page, array $args = []): void
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění zobrazit kontakty rodičů.');
        }

        try {
            $registrations = new Registrations();
            $seasons = $registrations->seasons();
            $selected = $registrations->selectedSeason($seasons, true);
            $contacts = $registrations->contacts($selected);
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Parent contacts unavailable: ' . $error->getMessage());
            Registrations::unavailableNotice();
            return;
        }

        $picker = static fn () => Registrations::renderSeasonPicker($page, $seasons, $selected, true, $args);
        // With the form the season is chosen in its Komu, next to the families; otherwise on top.
        $inForm = ParentMail::composes($selected, $contacts);
        if (! $inForm) {
            $picker();
        }
        $listed = ParentMail::render($seasons, $selected, $contacts, $inForm ? $picker : null);
        if ($contacts === []) {
            echo '<p class="tj-empty">Na tento ročník zatím nikdo není přihlášený.</p>';
            ParentMail::renderHistory();
            return;
        }
        // With the e-mail form the addresses are part of its Komu.
        if ($listed) {
            ParentMail::renderHistory();
            return;
        }

        $emails = implode(', ', array_column($contacts, 'email'));
        $count = count($contacts);
        $csvUrl = wp_nonce_url(add_query_arg(['action' => self::CSV_ACTION, 'tabor' => $selected ?? Registrations::ALL], admin_url('admin-post.php')), self::CSV_ACTION);
        ?>
        <h2><?php echo esc_html(sprintf('Adresy rodičů: %d %s', $count, Registrations::plural($count, 'adresa', 'adresy', 'adres'))); ?></h2>
        <p>Sourozenci se stejným e-mailem jsou sloučení do jedné adresy. Když posíláte z vlastní pošty, <strong>vložte adresy do pole Skrytá kopie (Bcc)</strong>, nikdy do Komu ani Kopie, jinak rodiče uvidí adresy ostatních.</p>
        <textarea id="tj-parent-emails" class="large-text code" rows="5" readonly><?php echo esc_textarea($emails); ?></textarea>
        <p>
            <button type="button" class="button button-primary" id="tj-copy-emails">Kopírovat adresy</button>
            <a class="button" href="<?php echo esc_url($csvUrl); ?>">Stáhnout CSV</a>
            <span class="description">CSV (e-mail, jméno kontaktu, děti) se hodí pro import do rozesílací služby.</span>
        </p>
        <p class="description">Kliknutím na e-mail nebo telefon ho zkopírujete.</p>
        <table class="widefat striped tj-contacts" id="tj-parent-table" style="max-width:70rem">
            <thead><tr><th>E-mail</th><th>Telefon</th><th>Kontaktní osoba</th><th>Děti</th></tr></thead>
            <tbody>
                <?php foreach ($contacts as $contact) : ?>
                    <?php $phone = Registrations::phone($contact['phone'] ?? ''); ?>
                    <tr>
                        <td class="tj-copy" data-copy="<?php echo esc_attr($contact['email']); ?>" tabindex="0" title="Kliknutím zkopírujete e-mail"><?php echo esc_html($contact['email']); ?> <span class="tj-copied" role="status" aria-live="polite"></span></td>
                        <?php if ($phone !== '') : ?>
                            <td class="tj-copy" data-copy="<?php echo esc_attr($phone); ?>" tabindex="0" title="Kliknutím zkopírujete telefon" style="white-space:nowrap"><?php echo esc_html($phone); ?> <span class="tj-copied" role="status" aria-live="polite"></span></td>
                        <?php else : ?>
                            <td></td>
                        <?php endif; ?>
                        <td><?php echo esc_html($contact['name']); ?></td>
                        <td><?php echo esc_html($contact['children']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <style>
            .tj-contacts .tj-copy { cursor: copy; }
            .tj-contacts .tj-copy:hover { background: #f0f6fc; }
            .tj-contacts .tj-copy:focus-visible { outline: 2px solid #2271b1; outline-offset: -2px; }
            .tj-copied { display: inline-block; padding: 0 6px; border-radius: 9px; background: #edfaef; color: #00450c; font-size: 12px; font-weight: 600; opacity: 0; transition: opacity .15s ease-out; }
            .tj-copied.is-on { opacity: 1; }
        </style>
        <script>
            (() => {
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
                document.getElementById('tj-copy-emails').addEventListener('click', async (event) => {
                    const button = event.currentTarget;
                    await copy(document.getElementById('tj-parent-emails').value);
                    button.textContent = 'Zkopírováno';
                    setTimeout(() => { button.textContent = 'Kopírovat adresy'; }, 2000);
                });
                // An e-mail or phone cell: its value, with a short "Zkopírováno" next to it. Selecting text still works.
                const rows = document.getElementById('tj-parent-table');
                const copyCell = async (cell) => {
                    await copy(cell.dataset.copy);
                    const note = cell.querySelector('.tj-copied');
                    note.textContent = 'Zkopírováno';
                    note.classList.add('is-on');
                    clearTimeout(note.timer);
                    note.timer = setTimeout(() => { note.classList.remove('is-on'); }, 1500);
                };
                rows.addEventListener('click', (event) => {
                    const cell = event.target.closest('[data-copy]');
                    if (cell && !String(window.getSelection())) copyCell(cell);
                });
                rows.addEventListener('keydown', (event) => {
                    const cell = event.target.closest('[data-copy]');
                    if (cell && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault();
                        copyCell(cell);
                    }
                });
            })();
        </script>
        <?php ParentMail::renderHistory(); ?>
        <?php
    }

    public function downloadCsv(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění stáhnout kontakty rodičů.', '', ['response' => 403]);
        }
        check_admin_referer(self::CSV_ACTION);

        try {
            $registrations = new Registrations();
            $seasons = $registrations->seasons();
            $selected = $registrations->selectedSeason($seasons, true);
            // Step 3 downloads the families of its Komu choice (zaplaceno=vse|ano|ne).
            [$contacts] = PaidStatus::contactsFor($registrations->contacts($selected), $selected, $selected === null ? null : $seasons[$selected], PaidStatus::requested());
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Parent contacts unavailable: ' . $error->getMessage());
            wp_die('Databáze přihlášek není v tomto prostředí dostupná.');
        }

        $year = $selected === null ? 'vsechny-rocniky' : (string) ($seasons[$selected]['year'] ?? $selected);
        $year .= PaidStatus::requested() === PaidStatus::ALL ? '' : (PaidStatus::requested() === PaidStatus::PAID ? '-zaplaceno' : '-nezaplaceno');
        Registrations::sendCsv("kontakty-rodicu-$year.csv", ['email', 'jmeno', 'deti'], array_map(
            static fn (array $contact): array => [$contact['email'], $contact['name'], $contact['children']],
            $contacts
        ));
    }
}
