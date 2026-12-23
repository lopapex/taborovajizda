<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme\Forms;

final class FormResponse
{
    /**
     * Local sites only pretend to send. Stage runs the real path (external database
     * and confirmation e-mail), so a registration tested there proves production.
     */
    public function simulateLocally(string $type): void
    {
        if (in_array(wp_get_environment_type(), ['production', 'staging'], true)) {
            return;
        }
        // Siblings come as nested arrays; personal IDs and birth dates never reach the log.
        $redact = static function (array $fields) use (&$redact): array {
            $clean = [];
            foreach ($fields as $key => $value) {
                $clean[$key] = match (true) {
                    in_array($key, ['rodne_c', 'datum_nar'], true) => '[redacted]',
                    is_array($value) => $redact($value),
                    default => sanitize_text_field(wp_unslash((string) $value)),
                };
            }

            return $clean;
        };
        $payload = $redact($_POST);
        error_log('[taborovajizda] Local form simulation: ' . wp_json_encode(['type' => $type, 'payload' => $payload]));
        $this->redirect('success', 1);
    }

    /** Error codes travel as ?chyba=: WordPress drops its own query var "error" once the page is found. */
    public const ERROR_PARAM = 'chyba';

    public function redirect(string $kind, int $code, array $extra = []): never
    {
        // A resubmitted form must not keep the previous result in its address.
        $back = remove_query_arg(['success', self::ERROR_PARAM, 'error'], wp_get_referer() ?: home_url('/'));
        wp_safe_redirect(add_query_arg([($kind === 'error' ? self::ERROR_PARAM : $kind) => $code] + $extra, $back));
        exit;
    }

    public function plain(string $message): never
    {
        status_header(200);
        header('Content-Type: text/plain; charset=UTF-8');
        echo esc_html($message);
        exit;
    }
}
