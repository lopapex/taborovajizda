<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

/**
 * The Czech "QR Platba" (SPD 1.0) code in the payment section (Payment): account,
 * amount, the child's personal ID as the variable symbol and the child's name.
 * The code has no date: without one the bank pays at once, and the deadline
 * (end of June) stays in the e-mail text.
 * The e-mail links to an image this site draws on request. The link holds the
 * registration number, the account and the amount with a signature, never
 * personal data, so an e-mail keeps its code even when the payment settings
 * change later. No outside service sees the payment. The image is served on the
 * front end (`/?tj_payment_qr=1&…`): production sends logged-out visitors of
 * wp-admin, admin-post.php included, to the home page.
 */
final class PaymentQr
{
    /** The made-up registration of the previews and the test e-mails. */
    public const SAMPLE = 'ukazka';
    /** The made-up personal ID of the SAMPLE child. */
    public const SAMPLE_PERSONAL_ID = '165512/1234';
    private const ACTION = 'tj_payment_qr';

    public function register(): void
    {
        add_action('init', function (): void {
            if (isset($_GET[self::ACTION])) {
                $this->serve();
            }
        }, 0);
    }

    /** Czech account "prefix-number/bank" as an IBAN; null when the account is not in that format. */
    public static function iban(string $account): ?string
    {
        if (! preg_match('~^(?:(\d{1,6})-)?(\d{2,10})/(\d{4})$~', trim($account), $parts)) {
            return null;
        }
        $bban = $parts[3] . str_pad($parts[1], 6, '0', STR_PAD_LEFT) . str_pad($parts[2], 10, '0', STR_PAD_LEFT);
        $remainder = 0;
        foreach (str_split($bban . '123500') as $digit) {
            $remainder = ($remainder * 10 + (int) $digit) % 97;
        }

        return 'CZ' . str_pad((string) (98 - $remainder), 2, '0', STR_PAD_LEFT) . $bban;
    }

    /** The SPD string; banks read it from the QR code. */
    public static function spd(string $account, ?int $amount, string $personalId, string $message): string
    {
        $parts = ['SPD', '1.0', 'ACC:' . (self::iban($account) ?? throw new \InvalidArgumentException('Unknown account format.'))];
        if ($amount !== null && $amount > 0) {
            $parts[] = 'AM:' . number_format($amount, 2, '.', '');
            $parts[] = 'CC:CZK';
        }
        $symbol = self::symbol($personalId);
        if ($symbol !== '') {
            $parts[] = 'X-VS:' . $symbol;
        }
        $message = strtoupper(self::ascii($message));
        $message = trim(preg_replace('/[^A-Z0-9 .,\-\/]+/', ' ', $message) ?? '');
        if ($message !== '') {
            $parts[] = 'MSG:' . substr(preg_replace('/\s+/', ' ', $message) ?? '', 0, 60);
        }

        return implode('*', $parts);
    }

    /** The variable symbol: the personal ID without the slash; '' when it does not fit the 10 digits. */
    public static function symbol(string $personalId): string
    {
        $digits = preg_replace('/\D/', '', $personalId) ?? '';

        return strlen($digits) <= 10 ? $digits : '';
    }

    /**
     * Variable symbols of registrations, read when the e-mail is sent so the
     * personal IDs are never stored with the bulk e-mail.
     *
     * @param list<int> $ids
     * @return array<int, string> Registration ID => variable symbol.
     */
    public static function symbols(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        try {
            $database = new ExternalDatabase();
            $result = $database->connection()->query('SELECT id, rc FROM prihlasky WHERE id IN (' . implode(',', $ids) . ')');
        } catch (\Throwable $error) {
            // The e-mail still goes out, only without the symbols; the QR codes carry them.
            error_log('[taborovajizda] Variable symbols unavailable: ' . $error->getMessage());

            return [];
        }
        $symbols = [];
        foreach ($result ? $result->fetch_all(MYSQLI_ASSOC) : [] as $row) {
            $symbols[(int) $row['id']] = self::symbol((string) $row['rc']);
        }

        return $symbols;
    }

    /** The image link for one registration (or SAMPLE). */
    public static function url(string $reference, string $account, ?int $amount): string
    {
        $query = ['r' => $reference, 'u' => trim($account), 'a' => (string) ($amount ?? '')];

        return add_query_arg([self::ACTION => '1'] + $query + ['s' => self::signature($query)], home_url('/'));
    }

    public function serve(): never
    {
        $query = [];
        foreach (['r', 'u', 'a'] as $key) {
            $query[$key] = sanitize_text_field(wp_unslash((string) ($_GET[$key] ?? '')));
        }
        $payload = null;
        if ($query['r'] !== '' && hash_equals(self::signature($query), (string) ($_GET['s'] ?? ''))) {
            try {
                $child = $query['r'] === self::SAMPLE ? ['rc' => self::SAMPLE_PERSONAL_ID, 'name' => 'Anna Ukazkova'] : self::child((int) $query['r']);
                if ($child !== null) {
                    $amount = ctype_digit($query['a']) ? (int) $query['a'] : null;
                    $payload = self::spd($query['u'], $amount, $child['rc'], 'Tabor ' . $child['name']);
                }
            } catch (\Throwable $error) {
                error_log('[taborovajizda] Payment QR unavailable: ' . $error->getMessage());
            }
        }
        if ($payload === null) {
            status_header(404);
            exit;
        }

        header('Content-Type: image/png');
        // The date in the code moves every day, so the image must not be kept long.
        header('Cache-Control: private, max-age=21600');
        header('X-Robots-Tag: noindex');
        echo QrCode::png($payload);
        exit;
    }

    /** @param array<string, string> $query */
    private static function signature(array $query): string
    {
        return substr(hash_hmac('sha256', 'tj-payment-qr|' . implode('|', $query), wp_salt('auth')), 0, 32);
    }

    /** @return array{rc: string, name: string}|null */
    private static function child(int $id): ?array
    {
        // Kept in a variable: a temporary ExternalDatabase closes the connection as soon as it is freed.
        $database = new ExternalDatabase();
        $statement = $database->connection()->prepare('SELECT jmeno, prijmeni, rc FROM prihlasky WHERE id = ? LIMIT 1');
        $statement->bind_param('i', $id);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();

        return is_array($row) ? ['rc' => (string) $row['rc'], 'name' => trim($row['jmeno'] . ' ' . $row['prijmeni'])] : null;
    }

    private static function ascii(string $text): string
    {
        if (function_exists('remove_accents')) {
            return remove_accents($text);
        }
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

        // Some iconv builds write accents as separate marks ('a, ^o).
        return $ascii === false ? $text : str_replace(["'", '"', '^', '`', '~'], '', $ascii);
    }
}
