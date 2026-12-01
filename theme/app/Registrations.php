<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use DateTimeImmutable;
use TaborovaJizda\Theme\Season\Season;

/**
 * Read-only access to the external registration database for the admin tools
 * (Přihlášky → Seznam dětí, Přihlášky → Napsat rodičům).
 */
final class Registrations
{
    public const ALL = 'vse';
    /**
     * Registrations an administrator unregistered: registration ID => when and who.
     * The row stays in the registration database, so it can be registered again.
     */
    private const UNREGISTERED = 'tj_unregistered';
    /** The admin menu Přihlášky; its first page is Seznam dětí. */
    public const MENU = 'tj-seznam-deti';

    private ExternalDatabase $database;

    public function __construct()
    {
        $this->database = new ExternalDatabase();
    }

    /** @return array<int, array{year: ?int, label: string, start: ?DateTimeImmutable, end: ?DateTimeImmutable}> Camp ID => season, newest first. */
    public function seasons(): array
    {
        $seasons = [];
        $result = $this->database->connection()->query('SELECT * FROM tabory ORDER BY id DESC');
        while ($result && ($row = $result->fetch_assoc())) {
            $start = date_create_immutable_from_format('!Y-m-d', (string) ($row['termin_od'] ?? '')) ?: null;
            $end = date_create_immutable_from_format('!Y-m-d', (string) ($row['termin_do'] ?? '')) ?: null;
            $year = isset($row['rok']) && (int) $row['rok'] > 0 ? (int) $row['rok'] : ($start ? (int) $start->format('Y') : null);
            $title = trim((string) ($row['nazev'] ?? ''));
            if ($title === '' && $year === Season::current()->year()) {
                $title = Season::current()->title();
            }
            $label = $year === null ? 'Ročník ' . $row['id'] : (string) $year;
            if ($title !== '') {
                $label .= ' – ' . Home::dashes($title);
            }
            $seasons[(int) $row['id']] = ['year' => $year, 'label' => $label, 'start' => $start, 'end' => $end];
        }

        return $seasons;
    }

    /** The requested camp ID from `?tabor=`, null for all seasons; defaults to the active season. */
    public function selectedSeason(array $seasons, bool $allowAll): ?int
    {
        $requested = isset($_GET['tabor']) ? sanitize_key(wp_unslash((string) $_GET['tabor'])) : '';
        if ($allowAll && $requested === self::ALL) {
            return null;
        }
        if ($requested !== '' && isset($seasons[(int) $requested])) {
            return (int) $requested;
        }
        $active = Season::current()->externalSeasonKey();
        if ($active !== null && isset($seasons[(int) $active])) {
            return (int) $active;
        }

        return array_key_first($seasons);
    }

    /**
     * One row per parents' address; siblings are merged. `registrations` lists
     * the children's registration IDs and names in registration order.
     *
     * @return list<array{email: string, name: string, children: string, phone: string, address: string, registrations: list<array{id: int, name: string, arrival: string, departure: string, roommate: string}>}>
     */
    public function contacts(?int $campId): array
    {
        $where = 'WHERE 1 = 1' . ($campId === null ? '' : ' AND id_tabora = ?') . self::withoutUnregistered();
        $statement = $this->database->connection()->prepare(
            "SELECT LOWER(TRIM(kontakt_email)) AS email, MAX(kontakt_jmeno) AS name,
                MAX(kontakt_tel) AS phone, MAX(adresa) AS address,
                GROUP_CONCAT(DISTINCT CONCAT(jmeno, ' ', prijmeni) ORDER BY jmeno SEPARATOR ', ') AS children,
                GROUP_CONCAT(CONCAT_WS(CHAR(9), id, CONCAT(jmeno, ' ', prijmeni), IFNULL(nastup, ''), IFNULL(vystup, ''), IFNULL(spolubydlici, '')) ORDER BY id SEPARATOR '
') AS registrations
            FROM prihlasky $where
            GROUP BY LOWER(TRIM(kontakt_email))
            ORDER BY email"
        );
        if ($campId !== null) {
            $statement->bind_param('i', $campId);
        }
        $statement->execute();

        $contacts = [];
        foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            if (is_email((string) $row['email'])) {
                $registrations = [];
                foreach (array_filter(explode("
", (string) ($row['registrations'] ?? ''))) as $line) {
                    [$id, $name, $arrival, $departure, $roommate] = explode("\t", $line) + ['', '', '', '', ''];
                    $registrations[] = ['id' => (int) $id, 'name' => trim($name), 'arrival' => $arrival, 'departure' => $departure, 'roommate' => trim($roommate)];
                }
                $contacts[] = [
                    'email' => (string) $row['email'], 'name' => (string) ($row['name'] ?? ''), 'children' => (string) ($row['children'] ?? ''),
                    'phone' => (string) ($row['phone'] ?? ''), 'address' => (string) ($row['address'] ?? ''), 'registrations' => $registrations,
                ];
            }
        }

        return $contacts;
    }

    /** @return array<int, array{time: int, user: string}> */
    public static function unregistered(): array
    {
        $list = function_exists('get_option') ? get_option(self::UNREGISTERED, []) : [];

        return is_array($list) ? $list : [];
    }

    /** Unregisters a registration, or with $unregister false registers it again. */
    public static function setUnregistered(int $id, bool $unregister): void
    {
        $list = self::unregistered();
        if ($unregister) {
            $list[$id] = ['time' => time(), 'user' => (string) wp_get_current_user()->display_name];
        } else {
            unset($list[$id]);
        }
        update_option(self::UNREGISTERED, $list, false);
    }

    /** SQL condition that leaves out the unregistered registrations (IDs are integers, so no escaping is needed). */
    public static function withoutUnregistered(string $column = 'id'): string
    {
        $ids = array_map('intval', array_keys(self::unregistered()));

        return $ids === [] ? '' : " AND $column NOT IN (" . implode(',', $ids) . ')';
    }

    /**
     * Children registered for one camp, in registration order, unregistered ones
     * included (with `unregistered` set). The personal ID and address stay in
     * the database; only the derived gender leaves it.
     *
     * @return list<array<string, mixed>>
     */
    public function children(int $campId, ?DateTimeImmutable $campStart): array
    {
        $statement = $this->database->connection()->prepare(
            'SELECT id, jmeno, prijmeni, datum_nar, rc, spolubydlici, nastup, vystup, kontakt_jmeno, kontakt_tel, kontakt_email, poznamka
            FROM prihlasky WHERE id_tabora = ? ORDER BY id'
        );
        $statement->bind_param('i', $campId);
        $statement->execute();

        $at = $campStart ?? new DateTimeImmutable('today');
        $unregistered = self::unregistered();
        $children = [];
        foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $birth = date_create_immutable_from_format('!Y-m-d', (string) $row['datum_nar']) ?: null;
            $children[] = [
                'id' => (int) $row['id'],
                'unregistered' => $unregistered[(int) $row['id']] ?? null,
                'firstName' => (string) $row['jmeno'],
                'lastName' => (string) $row['prijmeni'],
                'birth' => $birth,
                'age' => self::ageAt($birth, $at),
                'gender' => self::gender((string) $row['rc']),
                'roommate' => (string) ($row['spolubydlici'] ?? ''),
                'arrival' => (string) ($row['nastup'] ?? ''),
                'departure' => (string) ($row['vystup'] ?? ''),
                'contactName' => (string) ($row['kontakt_jmeno'] ?? ''),
                'contactPhone' => self::phone((string) ($row['kontakt_tel'] ?? '')),
                'email' => (string) ($row['kontakt_email'] ?? ''),
                'note' => (string) ($row['poznamka'] ?? ''),
            ];
        }

        return $children;
    }

    /**
     * Every column of every registration of one camp, in registration order, for the full CSV.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(int $campId): array
    {
        $statement = $this->database->connection()->prepare('SELECT * FROM prihlasky WHERE id_tabora = ? ORDER BY id');
        $statement->bind_param('i', $campId);
        $statement->execute();

        return $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    /** Czech personal ID: girls have 50 (or 70 since 2004) added to the birth month. */
    public static function gender(string $personalId): ?string
    {
        $digits = preg_replace('/\D/', '', $personalId) ?? '';
        if (strlen($digits) < 9) {
            return null;
        }
        $month = (int) substr($digits, 2, 2);

        return match (true) {
            $month >= 1 && $month <= 12, $month >= 21 && $month <= 32 => 'kluk',
            $month >= 51 && $month <= 62, $month >= 71 && $month <= 82 => 'holka',
            default => null,
        };
    }

    /** Czech numbers as "777 111 222" (the form stores them without spaces, often with +420), which Excel keeps as text. */
    public static function phone(string $phone): string
    {
        $digits = preg_replace('/[\s\/-]/', '', $phone) ?? '';
        if (preg_match('/^(?:\+420|00420)?(\d{3})(\d{3})(\d{3})$/', $digits, $parts)) {
            return "$parts[1] $parts[2] $parts[3]";
        }

        return trim($phone);
    }

    /** Full years on the given day. */
    public static function ageAt(?DateTimeImmutable $birth, DateTimeImmutable $day): ?int
    {
        return $birth === null || $birth > $day ? null : $birth->diff($day)->y;
    }

    /** @param array<string, string> $args Further query arguments to keep. */
    public static function renderSeasonPicker(string $page, array $seasons, ?int $selected, bool $allowAll, array $args = []): void
    {
        ?>
        <form method="get" class="tj-season-picker" style="margin:1rem 0">
            <input type="hidden" name="page" value="<?php echo esc_attr($page); ?>">
            <?php foreach ($args as $name => $value) : ?>
                <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>">
            <?php endforeach; ?>
            <label for="tj-season">Ročník</label>
            <select name="tabor" id="tj-season" onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()">
                <?php foreach ($seasons as $id => $season) : ?>
                    <option value="<?php echo esc_attr((string) $id); ?>" <?php selected($selected, $id); ?>><?php echo esc_html($season['label']); ?></option>
                <?php endforeach; ?>
                <?php if ($allowAll) : ?>
                    <option value="<?php echo esc_attr(self::ALL); ?>" <?php selected($selected, null); ?>>Všechny ročníky</option>
                <?php endif; ?>
            </select>
            <button class="button">Zobrazit</button>
        </form>
        <?php
    }

    /**
     * An explanation behind an ⓘ (hover or keyboard focus shows it), so help text does not take room on the page.
     * Optional $label is shown next to the icon.
     */
    public static function tip(string $text, string $label = ''): string
    {
        static $styled = false;
        $style = '';
        if (! $styled) {
            $styled = true;
            $style = '<style>'
                . '.tj-tip{position:relative;display:inline-flex;align-items:center;gap:4px;color:#646970;cursor:help;vertical-align:middle;font-weight:400}'
                . '.tj-tip:focus{outline:none}.tj-tip:focus-visible{outline:2px solid #2271b1;outline-offset:2px;border-radius:4px}'
                . '.tj-tip .dashicons{font-size:16px;width:16px;height:16px;line-height:1}'
                . '.tj-tip::after{content:attr(data-tip);position:absolute;left:50%;top:calc(100% + 8px);z-index:100000;width:max-content;max-width:min(22rem,80vw);'
                . 'padding:8px 10px;border-radius:8px;background:#1d2327;color:#fff;font-size:12px;line-height:1.45;white-space:normal;text-align:left;'
                . 'box-shadow:0 8px 24px rgba(16,24,40,.2);opacity:0;pointer-events:none;transform:translate(-50%,-4px);transition:opacity .12s ease-out,transform .12s ease-out}'
                . '.tj-tip:hover::after,.tj-tip:focus-visible::after{opacity:1;transform:translate(-50%,0)}'
                . '@media (prefers-reduced-motion:reduce){.tj-tip::after{transition:none}}'
                . '</style>';
        }

        return $style . sprintf(
            '<span class="tj-tip" tabindex="0" role="note" data-tip="%1$s" aria-label="%1$s"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span>%2$s</span>',
            esc_attr($text),
            $label === '' ? '' : '<span>' . esc_html($label) . '</span>'
        );
    }

    public static function unavailableNotice(): void
    {
        echo '<div class="notice notice-warning inline"><p>Databáze přihlášek není v tomto prostředí dostupná. Údaje jsou k dispozici v administraci webu, který má připojení k databázi (produkce, případně stage).</p></div>';
    }

    /** Sends a CSV download and ends the request: UTF-8 with BOM and semicolons, so Czech Excel opens it with the right encoding and columns. */
    public static function sendCsv(string $filename, array $header, array $rows): never
    {
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $output = fopen('php://output', 'wb');
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, $header, ';');
        foreach ($rows as $row) {
            // Spreadsheet apps run cells that start with = + - @ as formulas.
            fputcsv($output, array_map(static fn ($value): string => preg_match('/^[=+\-@]/', (string) $value) ? "'" . $value : (string) $value, $row), ';');
        }
        fclose($output);
        exit;
    }

    public static function plural(int $count, string $one, string $few, string $many): string
    {
        return $count === 1 ? $one : ($count >= 2 && $count <= 4 ? $few : $many);
    }
}
