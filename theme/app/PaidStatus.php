<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use DateTimeImmutable;

/**
 * Zaplaceno: whether each child of a camp has paid, for Seznam dětí and Napsat rodičům.
 *
 * Two sources, both only read here:
 * - the table `platby` of the registration database, which the bank import fills
 *   (one row per incoming payment: castka in Kč, vs, optional id_prihlasky). A payment
 *   counts for a registration by id_prihlasky, or without it by the variable symbol,
 *   which is the child's personal ID without the slash (PaymentQr::symbol);
 * - payments marked by hand in WordPress (cash, a payment the import cannot match),
 *   the option tj_paid: registration ID => when and who.
 *
 * Only camps that have not ended are tracked; older seasons were paid outside this system.
 */
final class PaidStatus
{
    /** The `?zaplaceno=` filter of both pages. */
    public const FILTER = 'zaplaceno';
    public const ALL = 'vse';
    public const PAID = 'ano';
    public const UNPAID = 'ne';
    public const FILTERS = [self::ALL => 'Všichni', self::PAID => 'Zaplaceno', self::UNPAID => 'Nezaplaceno'];

    private const MANUAL = 'tj_paid';

    /** A camp is tracked until its last day; without dates, from its year on. */
    public static function tracked(array $season, ?DateTimeImmutable $today = null): bool
    {
        $today ??= new DateTimeImmutable('today');
        $last = $season['end'] ?? $season['start'] ?? null;
        if ($last instanceof DateTimeImmutable) {
            return $last >= $today;
        }

        return ($season['year'] ?? null) === null || (int) $season['year'] >= (int) $today->format('Y');
    }

    /** The requested filter, `vse` when missing or unknown. */
    public static function requested(): string
    {
        $filter = isset($_REQUEST[self::FILTER]) ? sanitize_key(wp_unslash((string) $_REQUEST[self::FILTER])) : '';

        return isset(self::FILTERS[$filter]) ? $filter : self::ALL;
    }

    /** @return array<int, array{time: int, user: string}> */
    public static function manual(): array
    {
        $list = function_exists('get_option') ? get_option(self::MANUAL, []) : [];

        return is_array($list) ? $list : [];
    }

    public static function setManual(int $id, bool $paid): void
    {
        $list = self::manual();
        if ($paid) {
            $list[$id] = ['time' => time(), 'user' => (string) wp_get_current_user()->display_name];
        } else {
            unset($list[$id]);
        }
        update_option(self::MANUAL, $list, false);
    }

    /**
     * paid: marked by hand, or the payments reach the price (any payment when the price is unknown);
     * partial: something came, not enough; unpaid: nothing.
     */
    public static function state(?int $expected, int $received, bool $manual): string
    {
        return match (true) {
            $manual, $received > 0 && ($expected === null || $received >= $expected) => 'paid',
            $received > 0 => 'partial',
            default => 'unpaid',
        };
    }

    /** Whether a state passes the filter; a partial payment still counts as unpaid. */
    public static function matches(string $state, string $filter): bool
    {
        return match ($filter) {
            self::PAID => $state === 'paid',
            self::UNPAID => $state !== 'paid',
            default => true,
        };
    }

    /**
     * Statuses of the given registrations of one camp.
     *
     * @param list<int> $ids
     * @return array<int, array{state: string, expected: ?int, received: int, sibling: bool, manual: ?array{time: int, user: string}}>
     */
    public static function forCamp(int $campId, array $season, array $ids): array
    {
        // Kept in a variable: a temporary ExternalDatabase closes the connection as soon as it is freed.
        $database = new ExternalDatabase();
        $connection = $database->connection();
        $camp = Payment::campById($campId);
        [$price, $siblingPrice] = Payment::amounts(Payment::settings(), $camp, Forms\RegistrationEmail::seasonOf($camp));
        $siblings = Payment::siblingIds($connection, $campId);
        $received = self::received($connection, $campId, $season['start'] ?? null, $season['end'] ?? null);
        $manual = self::manual();

        $statuses = [];
        foreach ($ids as $id) {
            $sibling = isset($siblings[$id]);
            $expected = $sibling ? $siblingPrice : $price;
            $statuses[$id] = [
                'state' => self::state($expected, $received[$id] ?? 0, isset($manual[$id])),
                'expected' => $expected,
                'received' => $received[$id] ?? 0,
                'sibling' => $sibling,
                'manual' => $manual[$id] ?? null,
            ];
        }

        return $statuses;
    }

    /**
     * Kč received per registration from the table `platby`; empty while the table is missing.
     * A payment by variable symbol counts only from a year before the camp to three months after it,
     * so the same child's payment for another year does not count twice.
     *
     * @return array<int, int>
     */
    public static function received(\mysqli $connection, int $campId, ?DateTimeImmutable $start, ?DateTimeImmutable $end): array
    {
        $from = $start ? $start->modify('-1 year')->getTimestamp() : 0;
        $to = ($end ?? $start) ? ($end ?? $start)->modify('+3 months')->getTimestamp() : 0;
        try {
            $statement = $connection->prepare(
                "SELECT p.id, SUM(pl.castka) AS amount
                FROM prihlasky p
                JOIN platby pl ON pl.id_prihlasky = p.id
                    OR (pl.id_prihlasky IS NULL AND ? > 0 AND pl.datum BETWEEN ? AND ?
                        AND pl.vs = CAST(NULLIF(REPLACE(REPLACE(p.rc, '/', ''), ' ', ''), '') AS UNSIGNED))
                WHERE p.id_tabora = ?
                GROUP BY p.id"
            );
            if (! $statement) {
                return [];
            }
            $statement->bind_param('iiii', $from, $from, $to, $campId);
            $statement->execute();
            $amounts = [];
            foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $amounts[(int) $row['id']] = (int) $row['amount'];
            }

            return $amounts;
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Payments unavailable: ' . $error->getMessage());

            return [];
        }
    }

    /**
     * Keeps the children whose state passes the filter, and the families left with any.
     *
     * @param list<array{children: string, registrations: list<array{id: int, name: string}>}> $contacts
     * @param array<int, array{state: string}> $statuses
     */
    public static function filterContacts(array $contacts, array $statuses, string $filter): array
    {
        if ($filter === self::ALL) {
            return $contacts;
        }
        $left = [];
        foreach ($contacts as $contact) {
            $contact['registrations'] = array_values(array_filter(
                $contact['registrations'],
                static fn (array $child): bool => self::matches($statuses[$child['id']]['state'] ?? 'unpaid', $filter)
            ));
            if ($contact['registrations'] !== []) {
                $contact['children'] = implode(', ', array_column($contact['registrations'], 'name'));
                $left[] = $contact;
            }
        }

        return $left;
    }

    /**
     * Napsat rodičům: the families of one camp narrowed by the filter, and the statuses of their children.
     * A camp that has ended is never narrowed and has no statuses.
     *
     * @return array{0: list<array>, 1: ?array<int, array{state: string, expected: ?int, received: int}>}
     */
    public static function contactsFor(array $contacts, ?int $campId, ?array $season, string $filter): array
    {
        if ($campId === null || $season === null || ! self::tracked($season)) {
            return [$contacts, null];
        }
        $ids = array_merge(...array_map(static fn (array $contact): array => array_column($contact['registrations'], 'id'), $contacts ?: [['registrations' => []]]));
        $statuses = self::forCamp($campId, $season, $ids);

        return [self::filterContacts($contacts, $statuses, $filter), $statuses];
    }

    /** The filter links with counts, like the WordPress post list (Vše | Publikováno …). */
    public static function renderFilter(string $page, ?int $campId, string $current, array $counts): void
    {
        echo '<ul class="subsubsub tj-paid-filter">';
        $last = array_key_last(self::FILTERS);
        foreach (self::FILTERS as $filter => $label) {
            $url = add_query_arg(array_filter(['page' => $page, 'tabor' => $campId, self::FILTER => $filter === self::ALL ? null : $filter], static fn ($value): bool => $value !== null), admin_url('admin.php'));
            printf(
                '<li><a href="%s"%s>%s <span class="count">(%d)</span></a>%s</li>',
                esc_url($url),
                $filter === $current ? ' class="current" aria-current="page"' : '',
                esc_html($label),
                (int) ($counts[$filter] ?? 0),
                $filter === $last ? '' : ' |'
            );
        }
        echo '</ul>';
    }
}
