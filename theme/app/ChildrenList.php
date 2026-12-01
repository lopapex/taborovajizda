<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use TaborovaJizda\Theme\Forms\RegistrationHandler;

/**
 * Přihlášky → Seznam dětí (the menu's first page): the children of one season
 * as the head leader needs them (age on the first camp day, gender from the
 * personal ID, travel, tent, health notes, a parent's phone and, while the
 * camp has not ended, whether they paid; see PaidStatus). Every column sorts
 * in the browser. The CSV has every column of the registration database.
 * Administrators can unregister a child and register it again
 * (Registrations::setUnregistered) and mark a payment by hand
 * (PaidStatus::setManual); the registration database itself is only read.
 * Administrators only.
 */
final class ChildrenList
{
    private const PAGE = 'tj-seznam-deti';
    private const CSV_ACTION = 'tj_children_csv';
    private const STATUS_ACTION = 'tj_child_status';
    private const PAID_ACTION = 'tj_child_paid';
    private const RETENTION_ACTION = 'tj_children_erase';
    /** Short travel labels for the table; the CSV has the form's full ones. */
    private const PLACES = ['ŽBK' => 'Žamberk', 'HK' => 'Hradec Králové', 'MS' => 'Malá Skála', 'TÁBOR' => 'Na táboře', 'JINÉ' => 'Dají vědět'];
    /** Registration database columns in the CSV; columns not listed here follow under their own names. */
    private const CSV_COLUMNS = [
        'prijmeni' => 'Příjmení', 'jmeno' => 'Jméno', 'datum_nar' => 'Datum narození', 'rc' => 'Rodné číslo', 'adresa' => 'Adresa',
        'nastup' => 'Nástup', 'vystup' => 'Výstup', 'spolubydlici' => 'Ve stanu s', 'poznamka' => 'Zdravotní potřeby a poznámky',
        'kontakt_jmeno' => 'Kontaktní osoba', 'kontakt_tel' => 'Telefon', 'kontakt_email' => 'E-mail',
        'is_sourozenec' => 'Sourozenec (databáze)', 'id' => 'ID přihlášky', 'id_tabora' => 'ID tábora',
    ];
    private const STATES = ['paid' => 'Zaplaceno', 'partial' => 'Částečně', 'unpaid' => 'Nezaplaceno'];

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_post_' . self::CSV_ACTION, [$this, 'downloadCsv']);
        add_action('admin_post_' . self::STATUS_ACTION, [$this, 'changeStatus']);
        add_action('admin_post_' . self::PAID_ACTION, [$this, 'changePaid']);
        add_action('admin_post_' . self::RETENTION_ACTION, [$this, 'erase']);
        // As early as admin_menu: right after it WordPress refuses a Tools page it no longer knows.
        add_action('admin_menu', [self::class, 'redirectFromTools'], 0);
    }

    /** The registration tools used to live under Tools; old bookmarks land on the same page in Přihlášky. */
    public static function redirectFromTools(): void
    {
        if (($GLOBALS['pagenow'] ?? '') !== 'tools.php') {
            return;
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';
        if (in_array($page, [self::PAGE, 'tj-kontakty-rodicu', 'tj-email-po-prihlasce'], true)) {
            $query = array_map(static fn ($value) => sanitize_text_field(wp_unslash((string) $value)), $_GET);
            wp_safe_redirect(add_query_arg($query, admin_url('admin.php')));
            exit;
        }
    }

    /** Everything the registration database has about the season's children, unregistered ones included, plus the derived values. */
    public function downloadCsv(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění stáhnout seznam dětí.', '', ['response' => 403]);
        }
        check_admin_referer(self::CSV_ACTION);

        try {
            $registrations = new Registrations();
            $seasons = $registrations->seasons();
            $selected = $registrations->selectedSeason($seasons, false);
            $rows = $selected === null ? [] : $registrations->rows($selected);
            $season = $selected === null ? null : $seasons[$selected];
            $statuses = $season === null ? [] : PaidStatus::forCamp($selected, $season, array_map(static fn (array $row): int => (int) $row['id'], $rows));
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Children list unavailable: ' . $error->getMessage());
            wp_die('Databáze přihlášek není v tomto prostředí dostupná.');
        }
        $tracked = $season !== null && PaidStatus::tracked($season);
        $unregistered = Registrations::unregistered();
        $sent = array_flip(Payment::sent());
        $extra = $rows === [] ? [] : array_values(array_diff(array_keys($rows[0]), array_keys(self::CSV_COLUMNS)));

        $header = ['Číslo', 'Příjmení', 'Jméno', 'Datum narození', 'Věk na táboře', 'Holka / kluk', 'Rodné číslo', 'Variabilní symbol', 'Adresa',
            'Nástup', 'Výstup', 'Ve stanu s', 'Zdravotní potřeby a poznámky', 'Kontaktní osoba', 'Telefon', 'E-mail', 'Sourozenec (stejný kontakt)', 'Sourozenec (databáze)'];
        if ($tracked) {
            array_push($header, 'Cena (Kč)', 'Přijato (Kč)', 'Zaplaceno', 'Označeno ručně');
        }
        array_push($header, 'Platba v potvrzení přihlášky', 'Stav', 'Odhlášen(a)', 'ID přihlášky', 'ID tábora', ...$extra);

        $out = [];
        $number = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $birth = date_create_immutable_from_format('!Y-m-d', (string) $row['datum_nar']) ?: null;
            $status = $statuses[$id] ?? null;
            $cancelled = $unregistered[$id] ?? null;
            $line = [
                $cancelled === null ? ++$number : '',
                $row['prijmeni'], $row['jmeno'], $birth ? $birth->format('j. n. Y') : (string) $row['datum_nar'],
                Registrations::ageAt($birth, $season['start'] ?? new \DateTimeImmutable('today')) ?? '',
                Registrations::gender((string) $row['rc']) ?? '', $row['rc'], PaymentQr::symbol((string) $id), $row['adresa'],
                RegistrationHandler::ARRIVALS[$row['nastup'] ?? ''] ?? (string) ($row['nastup'] ?? ''),
                RegistrationHandler::DEPARTURES[$row['vystup'] ?? ''] ?? (string) ($row['vystup'] ?? ''),
                $row['spolubydlici'] ?? '', $row['poznamka'] ?? '', $row['kontakt_jmeno'] ?? '',
                Registrations::phone((string) ($row['kontakt_tel'] ?? '')), $row['kontakt_email'] ?? '',
                ! empty($status['sibling']) ? 'ano' : 'ne',
                array_key_exists('is_sourozenec', $row) && $row['is_sourozenec'] !== null ? ((int) $row['is_sourozenec'] === 1 ? 'ano' : 'ne') : '',
            ];
            if ($tracked) {
                array_push(
                    $line,
                    $status['expected'] ?? '',
                    $status === null ? '' : $status['received'],
                    $status === null ? '' : ['paid' => 'zaplaceno', 'partial' => 'částečně', 'unpaid' => 'nezaplaceno'][$status['state']],
                    isset($status['manual']) ? wp_date('j. n. Y', (int) $status['manual']['time']) . ', ' . $status['manual']['user'] : ''
                );
            }
            array_push(
                $line,
                isset($sent[$id]) ? 'ano' : 'ne',
                $cancelled === null ? 'přihlášen(a)' : 'odhlášen(a)',
                $cancelled === null ? '' : wp_date('j. n. Y H:i', (int) $cancelled['time']) . ', ' . $cancelled['user'],
                $id,
                $row['id_tabora'] ?? '',
                ...array_map(static fn (string $column): string => (string) ($row[$column] ?? ''), $extra)
            );
            $out[] = $line;
        }
        $year = $selected === null ? 'rocnik' : (string) ($seasons[$selected]['year'] ?? $selected);
        Registrations::sendCsv("seznam-deti-$year.csv", $header, $out);
    }

    /** Odhlásit / Znovu přihlásit: only the list of unregistered IDs in WordPress changes. */
    public function changeStatus(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění měnit přihlášky.', '', ['response' => 403]);
        }
        check_admin_referer(self::STATUS_ACTION);
        $id = absint($_POST['id'] ?? 0);
        $unregister = ($_POST['do'] ?? '') === 'odhlasit';
        if ($id > 0) {
            Registrations::setUnregistered($id, $unregister);
        }
        self::back($unregister ? 'unregistered' : 'restored', $id);
    }

    /** Zaplaceno ručně / Zrušit: only the WordPress list of payments marked by hand changes. */
    public function changePaid(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění měnit platby.', '', ['response' => 403]);
        }
        check_admin_referer(self::PAID_ACTION);
        $id = absint($_POST['id'] ?? 0);
        $paid = ($_POST['do'] ?? '') === 'zaplaceno';
        if ($id > 0) {
            PaidStatus::setManual($id, $paid);
        }
        self::back($paid ? 'paid' : 'unpaid', $id);
    }

    /** Retention: the sensitive details, or the whole season, once the step is due (Retention). */
    public function erase(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění mazat přihlášky.', '', ['response' => 403]);
        }
        check_admin_referer(self::RETENTION_ACTION);
        $campId = absint($_POST['tabor'] ?? 0);
        $step = ($_POST['do'] ?? '') === Retention::ALL ? Retention::ALL : Retention::SENSITIVE;
        try {
            $registrations = new Registrations();
            $season = $registrations->seasons()[$campId] ?? null;
            if ($season === null || ! Retention::due($season, $step)) {
                wp_die('Mazání tohoto ročníku ještě není na řadě.');
            }
            $database = new ExternalDatabase();
            $count = $step === Retention::ALL
                ? Retention::eraseAll($database->connection(), $campId)
                : Retention::eraseSensitive($database->connection(), $campId);
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Retention failed: ' . $error->getMessage());
            wp_die('Smazat se nepodařilo: databáze přihlášek není dostupná nebo na to nemá oprávnění.');
        }
        self::back($step === Retention::ALL ? 'erased' : 'cleaned', $count);
    }

    private static function back(string $done, int $id): never
    {
        $back = wp_get_referer() ?: admin_url('admin.php?page=' . self::PAGE);
        wp_safe_redirect(add_query_arg(['tj_done' => $done, 'tj_child' => $id], remove_query_arg(['tj_done', 'tj_child'], $back)));
        exit;
    }

    public function addPage(): void
    {
        add_menu_page('Přihlášky', 'Přihlášky', 'manage_options', Registrations::MENU, [$this, 'render'], 'dashicons-groups', 26);
        add_submenu_page(Registrations::MENU, 'Seznam dětí', 'Seznam dětí', 'manage_options', self::PAGE, [$this, 'render']);
    }

    public function render(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění zobrazit seznam dětí.');
        }

        echo '<div class="wrap"><h1>Seznam dětí</h1>';
        try {
            $registrations = new Registrations();
            $seasons = $registrations->seasons();
            $selected = $registrations->selectedSeason($seasons, false);
            $season = $selected === null ? null : $seasons[$selected];
            $start = $season['start'] ?? null;
            $children = $selected === null ? [] : $registrations->children($selected, $start);
            $tracked = $season !== null && PaidStatus::tracked($season);
            $statuses = $tracked ? PaidStatus::forCamp($selected, $season, array_column($children, 'id')) : [];
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Children list unavailable: ' . $error->getMessage());
            Registrations::unavailableNotice();
            echo '</div>';
            return;
        }

        Registrations::renderSeasonPicker(self::PAGE, $seasons, $selected, false);
        $done = sanitize_key(wp_unslash((string) ($_GET['tj_done'] ?? '')));
        $changed = absint($_GET['tj_child'] ?? 0);
        $messages = [
            'unregistered' => '%s je odhlášen(a): není v seznamu, v počtech ani v kontaktech a nedostane hromadné e-maily. V databázi přihlášek zůstává, vrátit jde níže.',
            'restored' => '%s je znovu přihlášen(a).',
            'paid' => '%s má platbu označenou ručně jako zaplacenou.',
            'unpaid' => 'Ruční označení platby u %s je zrušené.',
        ];
        foreach ($children as $child) {
            if ($child['id'] === $changed && isset($messages[$done])) {
                printf('<div class="notice notice-success inline"><p>%s</p></div>', esc_html(sprintf($messages[$done], $child['firstName'] . ' ' . $child['lastName'])));
            }
        }
        if ($done === 'cleaned' || $done === 'erased') {
            printf('<div class="notice notice-success inline"><p>%s</p></div>', esc_html(sprintf(
                $done === 'cleaned' ? 'Citlivé údaje jsou smazané (přihlášek: %d).' : 'Ročník je smazaný (přihlášek: %d).',
                $changed
            )));
        }
        $retention = $season !== null ? self::renderRetention((int) $selected, $season) : null;
        $cancelled = array_values(array_filter($children, static fn (array $child): bool => $child['unregistered'] !== null));
        $children = array_values(array_filter($children, static fn (array $child): bool => $child['unregistered'] === null));
        $form = self::actionForm(...);
        if ($children === [] && $cancelled === []) {
            echo '<p>Na tento ročník zatím nikdo není přihlášený.</p></div>';
            return;
        }

        $count = count($children);
        $girls = count(array_filter($children, static fn (array $child): bool => $child['gender'] === 'holka'));
        $boys = count(array_filter($children, static fn (array $child): bool => $child['gender'] === 'kluk'));
        $ages = array_filter(array_column($children, 'age'), 'is_int');
        $details = [
            sprintf('%d %s', $girls, Registrations::plural($girls, 'holka', 'holky', 'holek')),
            sprintf('%d %s', $boys, Registrations::plural($boys, 'kluk', 'kluci', 'kluků')),
        ];
        if ($ages !== []) {
            $details[] = min($ages) === max($ages) ? sprintf('věk %d', min($ages)) : sprintf('věk %d–%d', min($ages), max($ages));
        }

        $filter = $tracked ? PaidStatus::requested() : PaidStatus::ALL;
        $state = static fn (array $child): string => $statuses[$child['id']]['state'] ?? 'unpaid';
        $counts = [];
        foreach (array_keys(PaidStatus::FILTERS) as $key) {
            $counts[$key] = count(array_filter($children, static fn (array $child): bool => PaidStatus::matches($state($child), $key)));
        }
        $shown = array_values(array_filter($children, static fn (array $child): bool => PaidStatus::matches($state($child), $filter)));

        // Money: a payment marked by hand counts as the full price; the rest is what the bank import found.
        $expected = 0;
        $collected = 0;
        $priced = true;
        foreach ($children as $child) {
            $status = $statuses[$child['id']] ?? null;
            if ($status === null || $status['expected'] === null) {
                $priced = false;
                continue;
            }
            $expected += $status['expected'];
            $collected += $status['manual'] !== null ? max($status['expected'], $status['received']) : $status['received'];
        }
        $paid = $counts[PaidStatus::PAID] ?? 0;
        $partial = count(array_filter($children, static fn (array $child): bool => $state($child) === 'partial'));
        $percent = $count === 0 ? 0 : (int) round($paid / $count * 100);
        $csvUrl = wp_nonce_url(add_query_arg(['action' => self::CSV_ACTION, 'tabor' => $selected], admin_url('admin-post.php')), self::CSV_ACTION);
        $writeNonce = wp_create_nonce(Mailbox::WRITE_TO);
        self::styles();
        $dbForm = DatabaseLogin::renderDisconnect('tj-db-disconnect');
        ?>
        <p class="tj-page-actions">
            <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=' . Mailbox::PAGE . '&napsat=rodice&tabor=' . (int) $selected)); ?>"><span class="dashicons dashicons-groups" aria-hidden="true"></span> Napsat rodičům ročníku</a>
            <a class="button" href="<?php echo esc_url($csvUrl); ?>" data-csv-warning title="Obsahuje rodná čísla a zdravotní údaje: ukládejte jen do zabezpečeného úložiště a po táboře smažte."><span class="dashicons dashicons-download" aria-hidden="true"></span> Stáhnout CSV</a>
            <?php if ($retention !== null) : ?>
                <?php echo Registrations::tip($retention, 'Uchování údajů'); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in tip() ?>
            <?php endif; ?>
            <?php if ($dbForm) : ?>
                <button type="submit" form="tj-db-disconnect" class="button-link tj-db-disconnect" title="<?php echo esc_attr(DatabaseLogin::connectedBy()); ?>" onclick="return confirm('Odpojit databázi přihlášek? Uložené heslo se z webu smaže a seznam dětí se zobrazí až po novém připojení.')"><span class="dashicons dashicons-database" aria-hidden="true"></span> Odpojit databázi</button>
            <?php endif; ?>
        </p>
        <div class="tj-overview">
            <div class="tj-stat">
                <span class="tj-stat-label">Přihlášené děti</span>
                <strong class="tj-stat-value"><?php echo esc_html((string) $count); ?></strong>
                <span class="tj-stat-note"><?php echo esc_html(implode(' · ', $details)); ?></span>
            </div>
            <?php if ($tracked) : ?>
                <div class="tj-stat">
                    <span class="tj-stat-label">Zaplaceno</span>
                    <strong class="tj-stat-value"><?php echo esc_html("$paid z $count"); ?></strong>
                    <span class="tj-bar" role="img" aria-label="<?php echo esc_attr("Zaplaceno $percent %"); ?>"><span style="width:<?php echo esc_attr((string) $percent); ?>%"></span></span>
                    <span class="tj-stat-note"><?php echo esc_html(sprintf('nezaplaceno %d', $count - $paid) . ($partial > 0 ? ", z toho částečně $partial" : '')); ?></span>
                </div>
                <?php if ($priced) : ?>
                    <div class="tj-stat">
                        <span class="tj-stat-label">Zbývá vybrat</span>
                        <strong class="tj-stat-value"><?php echo esc_html(Payment::money(max($expected - $collected, 0))); ?></strong>
                        <span class="tj-stat-note"><?php echo esc_html('vybráno ' . Payment::money($collected) . ' z ' . Payment::money($expected)); ?></span>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="tj-toolbar">
            <?php if ($tracked) : ?>
                <?php PaidStatus::renderFilter(self::PAGE, $selected, $filter, $counts); ?>
            <?php else : ?>
                <?php echo Registrations::tip('Platby se sledují jen u ročníku, který ještě neskončil.', 'Platby se nesledují'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
            <?php endif; ?>
            <span class="tj-find">
                <label class="screen-reader-text" for="tj-find">Hledat dítě nebo rodiče</label>
                <input type="search" id="tj-find" placeholder="Hledat jméno nebo e-mail" autocomplete="off">
                <span class="tj-find-count" aria-live="polite"></span>
            </span>
        </div>
        <p class="description">
            <?php // The explanations are tooltips of the column headers. ?>
            <?php if ($tracked) : ?>
            <?php endif; ?>
        </p>
        <script>
            document.querySelector('[data-csv-warning]')?.addEventListener('click', (event) => {
                if (!confirm('CSV obsahuje rodná čísla a zdravotní údaje dětí. Uložte ho jen do zabezpečeného úložiště a po táboře ho smažte. Stáhnout?')) event.preventDefault();
            });
        </script>
        <div class="tj-table-wrap">
            <table class="widefat striped" id="tj-children">
                <thead>
                    <tr>
                        <th scope="col" style="width:2.5rem">#</th>
                        <?php
                        $columns = ['name' => ['Dítě', 'text'], 'age' => ['Věk', 'number'], 'gender' => ['Holka / kluk', 'text'], 'arrival' => ['Nástup', 'text'], 'departure' => ['Výstup', 'text'],
                            'contact' => ['Rodič', 'text'], 'roommate' => ['Ve stanu s', 'text'], 'note' => ['Zdraví a poznámky', 'text']];
                        if ($tracked) {
                            $columns['paid'] = ['Zaplaceno', 'number'];
                        }
                        $hints = [
                            'age' => 'Věk k prvnímu dni tábora' . ($start ? ' (' . $start->format('j. n. Y') . ')' : '') . '.',
                            'gender' => 'Podle rodného čísla.',
                            'paid' => 'Načítá se z banky podle variabilního symbolu (číslo přihlášky); platbu v hotovosti označte ručně.',
                        ];
                        foreach ($columns as $key => [$label, $type]) :
                            ?>
                            <th scope="col"><button type="button" class="button-link tj-sort" data-type="<?php echo esc_attr($type); ?>" title="<?php echo esc_attr(trim(($hints[$key] ?? '') . ' Kliknutím seřadíte.')); ?>"><?php echo esc_html($label); ?><?php echo isset($hints[$key]) ? ' <span class="dashicons dashicons-info-outline tj-th-info" aria-hidden="true"></span>' : ''; ?> <span aria-hidden="true"></span></button></th>
                        <?php endforeach; ?>
                        <th scope="col"><span class="screen-reader-text">Akce</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($shown === []) : ?>
                        <tr><td colspan="<?php echo esc_attr((string) (count($columns) + 2)); ?>">Žádné dítě v tomto výběru.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($shown as $index => $child) : ?>
                        <?php $name = $child['firstName'] . ' ' . $child['lastName']; ?>
                        <tr data-search="<?php echo esc_attr(implode(' ', [$name, $child['contactName'], $child['email']])); ?>">
                            <td data-sort="<?php echo esc_attr((string) $index); ?>"><?php echo esc_html((string) ($index + 1)); ?></td>
                            <td data-sort="<?php echo esc_attr($child['lastName'] . ' ' . $child['firstName']); ?>"><strong><?php echo esc_html($child['lastName']); ?></strong> <?php echo esc_html($child['firstName']); ?></td>
                            <?php // Sort by the birth date, so children of the same age keep their real order. ?>
                            <td data-sort="<?php echo esc_attr($child['birth'] ? (string) (-(int) $child['birth']->format('Ymd')) : ''); ?>" title="<?php echo esc_attr($child['birth'] ? 'Narozen(a) ' . $child['birth']->format('j. n. Y') : ''); ?>"><?php echo esc_html($child['age'] === null ? '–' : (string) $child['age']); ?></td>
                            <td data-sort="<?php echo esc_attr($child['gender'] ?? ''); ?>"><?php echo $child['gender'] === null ? '<span title="Nelze určit z rodného čísla">?</span>' : esc_html($child['gender']); ?></td>
                            <td><?php echo esc_html(self::PLACES[$child['arrival']] ?? $child['arrival']); ?></td>
                            <td><?php echo esc_html(self::PLACES[$child['departure']] ?? $child['departure']); ?></td>
                            <td data-sort="<?php echo esc_attr($child['contactName']); ?>">
                                <?php echo esc_html($child['contactName']); ?>
                                <?php if ($child['contactPhone'] !== '') : ?>
                                    <br><a class="tj-phone" href="<?php echo esc_url('tel:' . preg_replace('/[^\d+]/', '', $child['contactPhone'])); ?>"><?php echo esc_html($child['contactPhone']); ?></a>
                                <?php endif; ?>
                                <?php if (is_email($child['email'])) : ?>
                                    <?php // Napsat opens Pošta with the address filled in; it goes by POST, so it never sits in a URL. ?>
                                    <form method="post" class="tj-write" action="<?php echo esc_url(admin_url('admin.php?page=' . Mailbox::PAGE . '&napsat=1')); ?>">
                                        <input type="hidden" name="komu" value="<?php echo esc_attr($child['email']); ?>">
                                        <input type="hidden" name="_tj_to" value="<?php echo esc_attr($writeNonce); ?>">
                                        <button class="button-link" title="Napsat e-mail z Pošty"><span class="dashicons dashicons-email" aria-hidden="true"></span><span class="tj-email"><?php echo esc_html($child['email']); ?></span></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                            <td><?php echo esc_html($child['roommate']); ?></td>
                            <td class="tj-note"><?php echo esc_html($child['note']); ?></td>
                            <?php if ($tracked) : ?>
                                <?php $status = $statuses[$child['id']] ?? ['state' => 'unpaid', 'expected' => null, 'received' => 0, 'sibling' => false, 'manual' => null]; ?>
                                <td data-sort="<?php echo esc_attr((string) ['unpaid' => 0, 'partial' => 1, 'paid' => 2][$status['state']]); ?>">
                                    <span class="tj-badge tj-badge-<?php echo esc_attr($status['state']); ?>"><?php echo esc_html(self::STATES[$status['state']]); ?></span>
                                    <span class="tj-paid-note"><?php echo esc_html(self::paidNote($status)); ?></span>
                                    <?php
                                    if ($status['manual'] !== null) {
                                        $form(self::PAID_ACTION, $child['id'], 'nezaplaceno', 'Zrušit ruční označení', 'button-link', "Zrušit ruční označení platby u $name?");
                                    } elseif ($status['state'] !== 'paid') {
                                        $form(self::PAID_ACTION, $child['id'], 'zaplaceno', 'Označit zaplaceno', 'button-link', "Označit platbu za $name jako zaplacenou (třeba v hotovosti)?");
                                    }
                                    ?>
                                </td>
                            <?php endif; ?>
                            <td><?php $form(self::STATUS_ACTION, $child['id'], 'odhlasit', 'Odhlásit', 'button-link button-link-delete', "Odhlásit $name? Zmizí ze seznamu, počtů a kontaktů a nedostane hromadné e-maily. Údaje zůstanou a jde to vrátit."); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($cancelled !== []) : ?>
            <h2>Odhlášené děti (<?php echo esc_html((string) count($cancelled)); ?>) <?php echo Registrations::tip('Nejsou v seznamu, počtech ani kontaktech a nedostávají hromadné e-maily. V CSV jsou se stavem „odhlášen(a)“. Přihláška zůstává v databázi, takže je jde vrátit.'); // phpcs:ignore WordPress.Security.EscapeOutput ?></h2>
            <table class="widefat striped" style="max-width:60rem">
                <thead><tr><th>Dítě</th><th>Kontakt</th><th>Odhlášen(a)</th><th><span class="screen-reader-text">Akce</span></th></tr></thead>
                <tbody>
                    <?php foreach ($cancelled as $child) : ?>
                        <tr>
                            <td><strong><?php echo esc_html($child['lastName']); ?></strong> <?php echo esc_html($child['firstName']); ?></td>
                            <td><?php echo esc_html(trim($child['contactName'] . ' ' . $child['email'])); ?></td>
                            <td><?php echo esc_html(wp_date('j. n. Y H:i', (int) $child['unregistered']['time']) . ', ' . $child['unregistered']['user']); ?></td>
                            <td><?php $form(self::STATUS_ACTION, $child['id'], 'prihlasit', 'Znovu přihlásit', 'button', 'Znovu přihlásit ' . $child['firstName'] . ' ' . $child['lastName'] . '?'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <script>
            (() => {
                const table = document.getElementById('tj-children');
                const body = table.tBodies[0];
                const headers = Array.from(table.tHead.rows[0].cells);
                const collator = new Intl.Collator('cs', { numeric: true, sensitivity: 'base' });
                // Filter by child, parent or e-mail, without diacritics: "novak" finds Novák.
                const plain = (text) => text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
                const find = document.getElementById('tj-find');
                const found = document.querySelector('.tj-find-count');
                find?.addEventListener('input', () => {
                    const words = plain(find.value).split(/\s+/).filter(Boolean);
                    let shown = 0;
                    const rows = Array.from(body.rows).filter((row) => row.dataset.search !== undefined);
                    rows.forEach((row) => {
                        const text = plain(row.dataset.search);
                        row.hidden = !words.every((word) => text.includes(word));
                        shown += row.hidden ? 0 : 1;
                    });
                    found.textContent = words.length ? `${shown} z ${rows.length}` : '';
                });
                const value = (row, column) => {
                    const cell = row.cells[column];
                    return cell.dataset.sort ?? cell.textContent.trim();
                };
                headers.forEach((header, column) => {
                    const button = header.querySelector('.tj-sort');
                    if (!button) return;
                    button.addEventListener('click', () => {
                        const ascending = header.getAttribute('aria-sort') !== 'ascending';
                        const numeric = button.dataset.type === 'number';
                        const rows = Array.from(body.rows).filter((row) => row.cells.length > 1);
                        rows.sort((a, b) => {
                            const x = value(a, column);
                            const y = value(b, column);
                            // Empty cells always go last.
                            if (x === '' || y === '') return x === y ? 0 : (x === '' ? 1 : -1);
                            const order = numeric ? Number(x) - Number(y) : collator.compare(x, y);
                            return (ascending ? order : -order) || Number(a.cells[0].dataset.sort) - Number(b.cells[0].dataset.sort);
                        });
                        rows.forEach((row, index) => {
                            row.cells[0].textContent = String(index + 1);
                            body.append(row);
                        });
                        headers.forEach((other) => {
                            other.removeAttribute('aria-sort');
                            const arrow = other.querySelector('.tj-sort span');
                            if (arrow) arrow.textContent = '';
                        });
                        header.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
                        button.querySelector('span').textContent = ascending ? '▲' : '▼';
                    });
                });
            })();
        </script>
        </div>
        <?php
    }

    /** The amount line under the badge: what came, what is due, and why a price is lower. */
    private static function paidNote(array $status): string
    {
        $price = $status['expected'] === null ? '' : Payment::money($status['expected']) . ($status['sibling'] ? ' (sourozenec)' : '');
        if ($status['manual'] !== null) {
            return 'ručně: ' . $status['manual']['user'] . ', ' . wp_date('j. n. Y', (int) $status['manual']['time']);
        }

        return match ($status['state']) {
            'partial' => Payment::money($status['received']) . ($price === '' ? '' : ' z ' . $price),
            'paid' => Payment::money($status['received']),
            default => $price,
        };
    }

    /** A one-button form posting to admin-post.php, with a confirmation. */
    /** The retention step that is due for an ended season, with its button; nothing for a running one. */
    private static function renderRetention(int $campId, array $season): ?string
    {
        $ended = Retention::ended($season);
        if ($ended === null || $ended >= new \DateTimeImmutable('today')) {
            return null;
        }
        try {
            $database = new ExternalDatabase();
            $left = Retention::sensitiveLeft($database->connection(), $campId);
        } catch (\Throwable) {
            return null;
        }
        $all = Retention::due($season, Retention::ALL);
        $sensitive = $left > 0 && Retention::due($season, Retention::SENSITIVE);
        $date = static fn (string $step): string => Retention::dueDate($season, $step)?->format('j. n. Y') ?? '';
        // Nothing to do yet: only an explanation behind ⓘ.
        if (! $all && ! $sensitive) {
            return $left > 0
                ? 'Citlivé údaje (rodná čísla, adresy, zdraví, telefony) půjde smazat od ' . $date(Retention::SENSITIVE) . ', celý ročník od ' . $date(Retention::ALL) . '.'
                : 'Citlivé údaje jsou smazané; celý ročník půjde smazat od ' . $date(Retention::ALL) . '.';
        }
        $button = static function (string $step, string $label, string $question) use ($campId): void {
            ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline" onsubmit="return confirm(<?php echo esc_attr(wp_json_encode($question)); ?>)">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::RETENTION_ACTION); ?>">
                <input type="hidden" name="tabor" value="<?php echo esc_attr((string) $campId); ?>">
                <input type="hidden" name="do" value="<?php echo esc_attr($step); ?>">
                <?php wp_nonce_field(self::RETENTION_ACTION); ?>
                <button type="submit" class="button button-secondary"><?php echo esc_html($label); ?></button>
            </form>
            <?php
        };
        ?>
        <div class="tj-retention<?php echo $all || $sensitive ? ' is-due' : ''; ?>">
            <strong>Uchování údajů.</strong>
            <?php if ($all) : ?>
                Od tábora uplynuly tři roky: přihlášky tohoto ročníku smažte celé (platby v tabulce platby zůstanou pro účetnictví).
                <?php $button(Retention::ALL, 'Smazat ročník', 'Smazat všechny přihlášky tohoto ročníku z databáze? Nejde to vrátit.'); ?>
            <?php elseif ($sensitive) : ?>
                Půl roku po táboře: smažte rodná čísla, adresy, zdravotní poznámky, spolubydlící a telefony (<?php echo esc_html((string) $left); ?> přihlášek je ještě má). Jména, narození a e-maily zůstanou do <?php echo esc_html($date(Retention::ALL)); ?>.
                <?php $button(Retention::SENSITIVE, 'Smazat citlivé údaje', 'Smazat rodná čísla, adresy, zdravotní poznámky, spolubydlící a telefony všech dětí tohoto ročníku? Nejde to vrátit.'); ?>
            <?php endif; ?>
        </div>
        <?php

        return null;
    }

    private static function actionForm(string $action, int $id, string $do, string $label, string $class, string $question): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="tj-inline-form">
            <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce($action)); ?>">
            <input type="hidden" name="id" value="<?php echo esc_attr((string) $id); ?>">
            <input type="hidden" name="do" value="<?php echo esc_attr($do); ?>">
            <?php $icon = ['odhlasit' => 'dismiss', 'prihlasit' => 'undo', 'zaplaceno' => 'yes', 'nezaplaceno' => 'no-alt'][$do] ?? 'admin-generic'; ?>
            <button class="tj-chip-btn<?php echo str_contains($class, 'delete') ? ' is-danger' : ''; ?>" onclick="return confirm(<?php echo esc_attr(wp_json_encode($question)); ?>)"><span class="dashicons dashicons-<?php echo esc_attr($icon); ?>" aria-hidden="true"></span><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }

    private static function styles(): void
    {
        ?>
        <style>
            .tj-overview { display: grid; grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr)); gap: 12px; max-width: 60rem; margin: 1rem 0 1.25rem; }
            .tj-stat { display: flex; flex-direction: column; gap: 4px; padding: 12px 16px; background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; }
            .tj-stat-label { color: #50575e; font-size: 13px; }
            .tj-stat-value { font-size: 22px; line-height: 1.2; font-weight: 600; font-variant-numeric: tabular-nums; }
            .tj-stat-note { color: #50575e; font-size: 12px; }
            .tj-bar { display: block; height: 6px; background: #dcdcde; border-radius: 3px; overflow: hidden; }
            .tj-bar > span { display: block; height: 100%; background: #00a32a; border-radius: 3px; }
            .tj-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; margin: 0 0 .5rem; }
            .tj-toolbar .subsubsub { float: none; margin: 0; }
            .tj-toolbar .description { margin: 0; }
            .tj-table-wrap { overflow-x: auto; }
            #tj-children .tj-sort { font-weight: 600; color: inherit; text-decoration: none; white-space: nowrap; }
            #tj-children td { vertical-align: top; }
            #tj-children .tj-note { min-width: 12rem; max-width: 22rem; }
            #tj-children .tj-phone { white-space: nowrap; text-decoration: none; }
            #tj-children .tj-email { word-break: break-all; text-decoration: none; font-size: 12px; }
            .tj-find { display: inline-flex; align-items: center; gap: 8px; margin-left: auto; }
            .tj-find input { width: 16rem; max-width: 100%; }
            .tj-find-count { color: #50575e; font-size: 12px; white-space: nowrap; }
            .tj-retention { border-left: 4px solid #8c8f94; background: #fff; padding: 8px 12px; margin: .75rem 0; max-width: 60rem; }
            .tj-retention.is-due { border-left-color: #d63638; }
            .tj-retention form { margin-left: .5rem; }
            .tj-page-actions { display: flex; flex-wrap: wrap; gap: 8px; margin: 0 0 1rem; }
            .tj-page-actions { align-items: center; }
            .tj-db-disconnect { margin-left: auto; display: inline-flex; align-items: center; gap: 4px; color: #646970; text-decoration: none; }
            .tj-db-disconnect:hover { color: #b32d2e; }
            .tj-page-actions .button { display: inline-flex; align-items: center; gap: 6px; border-radius: 8px; min-height: 34px; line-height: 1; padding: 0 12px; }
            .tj-page-actions .dashicons, .tj-write .dashicons { display: inline-flex; align-items: center; justify-content: center; line-height: 1; vertical-align: middle; }
            .tj-page-actions .dashicons { font-size: 16px; width: 16px; height: 16px; }
            .tj-page-actions .dashicons::before, .tj-write .dashicons::before { line-height: 1; }
            .tj-write { margin: 2px 0 0; }
            .tj-write .button-link { display: inline-flex; align-items: center; gap: 4px; text-align: left; text-decoration: none; }
            .tj-write .dashicons { flex: none; font-size: 14px; width: 14px; height: 14px; }
            #tj-children .tj-email { word-break: normal; white-space: nowrap; }
            #tj-children .tj-th-info { font-size: 14px; width: 14px; height: 14px; color: #8c8f94; vertical-align: -2px; }
            .tj-page-actions .tj-tip { margin-left: 4px; }
            .tj-stat { border-color: #e3e5e8 !important; border-radius: 12px !important; box-shadow: 0 1px 2px rgba(16, 24, 40, .04); }
            .tj-table-wrap { border: 1px solid #e3e5e8; border-radius: 12px; background: #fff; }
            .tj-table-wrap #tj-children { border: 0; }
            #tj-children thead th { position: sticky; top: 0; background: #f5f6f8; }
            #tj-children tbody tr:hover td { background: #f7f9fc; }
            .tj-retention { border-radius: 0 8px 8px 0; }
            .tj-find input { border-radius: 999px; }
            .tj-csv-warning { border-left: 4px solid #dba617; background: #fcf9e8; padding: 8px 12px; margin: .5rem 0; max-width: 60rem; }
            .tj-badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; font-weight: 600; white-space: nowrap; }
            .tj-badge-paid { background: #edfaef; color: #00450c; }
            .tj-badge-partial { background: #fcf9e8; color: #614200; }
            .tj-badge-unpaid { background: #fcf0f1; color: #8a2424; }
            .tj-paid-note { display: block; margin-top: 2px; color: #50575e; font-size: 12px; white-space: nowrap; }
            .tj-inline-form { margin: 0; }
            .tj-inline-form .button-link { font-size: 12px; }
            .tj-chip-btn { display: inline-flex; align-items: center; gap: 3px; padding: 2px 9px 2px 6px; border: 1px solid #dcdcde; border-radius: 999px; background: #fff; color: #3c434a; font-size: 12px; line-height: 18px; white-space: nowrap; cursor: pointer; transition: background-color .12s ease-out, border-color .12s ease-out, color .12s ease-out; }
            .tj-chip-btn .dashicons { width: 14px; height: 14px; font-size: 14px; line-height: 1; }
            .tj-chip-btn:hover, .tj-chip-btn:focus-visible { border-color: #2271b1; background: #f0f6fc; color: #2271b1; }
            .tj-chip-btn.is-danger:hover, .tj-chip-btn.is-danger:focus-visible { border-color: #d63638; background: #fcf0f1; color: #b32d2e; }
            .tj-chip-btn:active { transform: scale(.96); }
        </style>
        <?php
    }
}
