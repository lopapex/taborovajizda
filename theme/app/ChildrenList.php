<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

/**
 * Přihlášky → Seznam dětí (the menu's first page): the children registered for one season with their age
 * on the first camp day and gender derived from the personal ID; every column
 * sorts in the browser. Administrators can unregister a child and register it
 * again (Registrations::setUnregistered); the registration database itself is
 * only read. Administrators only.
 */
final class ChildrenList
{
    private const PAGE = 'tj-seznam-deti';
    private const CSV_ACTION = 'tj_children_csv';
    private const STATUS_ACTION = 'tj_child_status';
    private const COLUMNS = [
        'number' => '#', 'lastName' => 'Příjmení', 'firstName' => 'Jméno', 'age' => 'Věk', 'gender' => 'Holka / kluk',
        'arrival' => 'Nástup', 'departure' => 'Výstup', 'roommate' => 'Ve stanu s', 'contactName' => 'Kontakt',
        'contactPhone' => 'Telefon', 'email' => 'E-mail', 'note' => 'Poznámka',
    ];

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_post_' . self::CSV_ACTION, [$this, 'downloadCsv']);
        add_action('admin_post_' . self::STATUS_ACTION, [$this, 'changeStatus']);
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

    /** The same columns as the table, in registration order. */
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
            $children = $selected === null ? [] : $registrations->children($selected, $seasons[$selected]['start']);
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Children list unavailable: ' . $error->getMessage());
            wp_die('Databáze přihlášek není v tomto prostředí dostupná.');
        }
        $children = array_values(array_filter($children, static fn (array $child): bool => $child['unregistered'] === null));

        $header = self::COLUMNS;
        $header['number'] = 'Číslo';
        $rows = [];
        foreach ($children as $index => $child) {
            $rows[] = [
                $index + 1, $child['lastName'], $child['firstName'], $child['age'] ?? '', $child['gender'] ?? '',
                $child['arrival'], $child['departure'], $child['roommate'], $child['contactName'],
                $child['contactPhone'], $child['email'], $child['note'],
            ];
        }
        $year = $selected === null ? 'rocnik' : (string) ($seasons[$selected]['year'] ?? $selected);
        Registrations::sendCsv("seznam-deti-$year.csv", array_values($header), $rows);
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
        $back = wp_get_referer() ?: admin_url('admin.php?page=' . self::PAGE);
        wp_safe_redirect(add_query_arg(['tj_done' => $unregister ? 'unregistered' : 'restored', 'tj_child' => $id], remove_query_arg(['tj_done', 'tj_child'], $back)));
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
            $start = $selected === null ? null : $seasons[$selected]['start'];
            $children = $selected === null ? [] : $registrations->children($selected, $start);
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Children list unavailable: ' . $error->getMessage());
            Registrations::unavailableNotice();
            echo '</div>';
            return;
        }

        Registrations::renderSeasonPicker(self::PAGE, $seasons, $selected, false);
        $done = sanitize_key(wp_unslash((string) ($_GET['tj_done'] ?? '')));
        $changed = absint($_GET['tj_child'] ?? 0);
        foreach ($children as $child) {
            if ($child['id'] === $changed && in_array($done, ['unregistered', 'restored'], true)) {
                $name = $child['firstName'] . ' ' . $child['lastName'];
                printf(
                    '<div class="notice notice-success inline"><p>%s</p></div>',
                    esc_html($done === 'unregistered'
                        ? "$name je odhlášen(a): není v seznamu, v počtech ani v kontaktech a nedostane hromadné e-maily. V databázi přihlášek zůstává, vrátit jde níže."
                        : "$name je znovu přihlášen(a).")
                );
            }
        }
        $cancelled = array_values(array_filter($children, static fn (array $child): bool => $child['unregistered'] !== null));
        $children = array_values(array_filter($children, static fn (array $child): bool => $child['unregistered'] === null));
        $nonce = wp_create_nonce(self::STATUS_ACTION);
        $statusButton = static function (array $child, bool $unregister) use ($nonce): void {
            $name = $child['firstName'] . ' ' . $child['lastName'];
            $question = $unregister
                ? "Odhlásit $name? Zmizí ze seznamu, počtů a kontaktů a nedostane hromadné e-maily. Údaje zůstanou a jde to vrátit."
                : "Znovu přihlásit $name?";
            ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::STATUS_ACTION); ?>">
                <input type="hidden" name="_wpnonce" value="<?php echo esc_attr($nonce); ?>">
                <input type="hidden" name="id" value="<?php echo esc_attr((string) $child['id']); ?>">
                <input type="hidden" name="do" value="<?php echo $unregister ? 'odhlasit' : 'prihlasit'; ?>">
                <button class="<?php echo $unregister ? 'button-link button-link-delete' : 'button'; ?>" onclick="return confirm(<?php echo esc_attr(wp_json_encode($question)); ?>)"><?php echo $unregister ? 'Odhlásit' : 'Znovu přihlásit'; ?></button>
            </form>
            <?php
        };
        if ($children === [] && $cancelled === []) {
            echo '<p>Na tento ročník zatím nikdo není přihlášený.</p></div>';
            return;
        }

        $count = count($children);
        $girls = count(array_filter($children, static fn (array $child): bool => $child['gender'] === 'holka'));
        $boys = count(array_filter($children, static fn (array $child): bool => $child['gender'] === 'kluk'));
        $ages = array_filter(array_column($children, 'age'), 'is_int');
        $summary = [
            sprintf('%d %s', $count, Registrations::plural($count, 'dítě', 'děti', 'dětí')),
            sprintf('%d %s', $girls, Registrations::plural($girls, 'holka', 'holky', 'holek')),
            sprintf('%d %s', $boys, Registrations::plural($boys, 'kluk', 'kluci', 'kluků')),
        ];
        if ($ages !== []) {
            $summary[] = min($ages) === max($ages) ? sprintf('věk %d', min($ages)) : sprintf('věk %d–%d', min($ages), max($ages));
        }
        $columns = self::COLUMNS;
        $csvUrl = wp_nonce_url(add_query_arg(['action' => self::CSV_ACTION, 'tabor' => $selected], admin_url('admin-post.php')), self::CSV_ACTION);
        ?>
        <h2><?php echo esc_html(implode(' · ', $summary)); ?></h2>
        <p class="description">
            Věk je počítaný k prvnímu dni tábora<?php echo $start ? esc_html(' (' . $start->format('j. n. Y') . ')') : ''; ?>, pohlaví podle rodného čísla.
            Řadit jde kliknutím na název sloupce; výchozí pořadí je podle data přihlášení.
        </p>
        <p><a class="button" href="<?php echo esc_url($csvUrl); ?>">Stáhnout CSV</a> <span class="description">Stejné sloupce jako tabulka, v pořadí přihlášení; otevře se v Excelu.</span></p>
        <div style="overflow-x:auto">
            <table class="widefat striped" id="tj-children">
                <thead>
                    <tr>
                        <?php foreach ($columns as $key => $label) : ?>
                            <th scope="col"<?php echo $key === 'number' ? ' style="width:3rem"' : ''; ?>>
                                <?php if ($key === 'number') : ?>
                                    <?php echo esc_html($label); ?>
                                <?php else : ?>
                                    <button type="button" class="button-link tj-sort" data-type="<?php echo in_array($key, ['age'], true) ? 'number' : 'text'; ?>" style="font-weight:600;color:inherit;text-decoration:none"><?php echo esc_html($label); ?> <span aria-hidden="true"></span></button>
                                <?php endif; ?>
                            </th>
                        <?php endforeach; ?>
                        <th scope="col"><span class="screen-reader-text">Akce</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($children as $index => $child) : ?>
                        <tr>
                            <td data-sort="<?php echo esc_attr((string) $index); ?>"><?php echo esc_html((string) ($index + 1)); ?></td>
                            <td><strong><?php echo esc_html($child['lastName']); ?></strong></td>
                            <td><?php echo esc_html($child['firstName']); ?></td>
                            <?php // Sort by the birth date, so children of the same age keep their real order. ?>
                            <td data-sort="<?php echo esc_attr($child['birth'] ? (string) (-(int) $child['birth']->format('Ymd')) : ''); ?>" title="<?php echo esc_attr($child['birth'] ? 'Narozen(a) ' . $child['birth']->format('j. n. Y') : ''); ?>"><?php echo esc_html($child['age'] === null ? '–' : (string) $child['age']); ?></td>
                            <td data-sort="<?php echo esc_attr($child['gender'] ?? ''); ?>"><?php echo $child['gender'] === null ? '<span title="Nelze určit z rodného čísla">?</span>' : esc_html($child['gender']); ?></td>
                            <td><?php echo esc_html($child['arrival']); ?></td>
                            <td><?php echo esc_html($child['departure']); ?></td>
                            <td><?php echo esc_html($child['roommate']); ?></td>
                            <td><?php echo esc_html($child['contactName']); ?></td>
                            <td style="white-space:nowrap"><?php echo esc_html($child['contactPhone']); ?></td>
                            <td><?php echo esc_html($child['email']); ?></td>
                            <td><?php echo esc_html($child['note']); ?></td>
                            <td><?php $statusButton($child, true); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($cancelled !== []) : ?>
            <h2>Odhlášené děti (<?php echo esc_html((string) count($cancelled)); ?>)</h2>
            <p class="description">Nejsou v seznamu, počtech, kontaktech ani CSV a nedostávají hromadné e-maily. Jejich přihláška zůstává v databázi přihlášek, takže je jde vrátit.</p>
            <table class="widefat striped" style="max-width:60rem">
                <thead><tr><th>Dítě</th><th>Kontakt</th><th>Odhlášen(a)</th><th><span class="screen-reader-text">Akce</span></th></tr></thead>
                <tbody>
                    <?php foreach ($cancelled as $child) : ?>
                        <tr>
                            <td><strong><?php echo esc_html($child['lastName']); ?></strong> <?php echo esc_html($child['firstName']); ?></td>
                            <td><?php echo esc_html(trim($child['contactName'] . ' ' . $child['email'])); ?></td>
                            <td><?php echo esc_html(wp_date('j. n. Y H:i', (int) $child['unregistered']['time']) . ', ' . $child['unregistered']['user']); ?></td>
                            <td><?php $statusButton($child, false); ?></td>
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
                        const rows = Array.from(body.rows);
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
}
