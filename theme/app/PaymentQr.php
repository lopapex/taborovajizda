<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use DateTimeImmutable;

/**
 * The Czech "QR Platba" (SPD 1.0) code in the payment section (Payment): account,
 * amount, the child's personal ID as the variable symbol and the child's name.
 * Banks take the code's date as the day to send the money, so it is the day
 * after the code is drawn; the deadline (end of June) stays in the e-mail text.
 * The e-mail links to an image this site draws on request. The link holds the
 * registration number, the account and the amount with a signature, never
 * personal data, so an e-mail keeps its code even when the payment settings
 * change later. No outside service sees the payment.
 */
final class PaymentQr
{
    /** The made-up registration of the previews and the test e-mails. */
    public const SAMPLE = 'ukazka';
    private const ACTION = 'tj_payment_qr';

    public function register(): void
    {
        add_action('admin_post_nopriv_' . self::ACTION, [$this, 'serve']);
        add_action('admin_post_' . self::ACTION, [$this, 'serve']);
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
    public static function spd(string $account, ?int $amount, string $personalId, string $message, ?DateTimeImmutable $due): string
    {
        $parts = ['SPD', '1.0', 'ACC:' . (self::iban($account) ?? throw new \InvalidArgumentException('Unknown account format.'))];
        if ($amount !== null && $amount > 0) {
            $parts[] = 'AM:' . number_format($amount, 2, '.', '');
            $parts[] = 'CC:CZK';
        }
        if ($due !== null) {
            $parts[] = 'DT:' . $due->format('Ymd');
        }
        $symbol = preg_replace('/\D/', '', $personalId) ?? '';
        if ($symbol !== '' && strlen($symbol) <= 10) {
            $parts[] = 'X-VS:' . $symbol;
        }
        $message = strtoupper(self::ascii($message));
        $message = trim(preg_replace('/[^A-Z0-9 .,\-\/]+/', ' ', $message) ?? '');
        if ($message !== '') {
            $parts[] = 'MSG:' . substr(preg_replace('/\s+/', ' ', $message) ?? '', 0, 60);
        }

        return implode('*', $parts);
    }

    /** The image link for one registration (or SAMPLE). */
    public static function url(string $reference, string $account, ?int $amount): string
    {
        $query = ['r' => $reference, 'u' => trim($account), 'a' => (string) ($amount ?? '')];

        return add_query_arg(['action' => self::ACTION] + $query + ['s' => self::signature($query)], admin_url('admin-post.php'));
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
                // The bank sends the money the next day; a later date would let it wait until the deadline.
                $due = new DateTimeImmutable('tomorrow');
                $child = $query['r'] === self::SAMPLE ? ['rc' => '165512/1234', 'name' => 'Anna Ukazkova'] : self::child((int) $query['r']);
                if ($child !== null) {
                    $amount = ctype_digit($query['a']) ? (int) $query['a'] : null;
                    $payload = self::spd($query['u'], $amount, $child['rc'], 'Tabor ' . $child['name'], $due);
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
