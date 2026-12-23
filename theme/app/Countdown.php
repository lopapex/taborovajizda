<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

/**
 * Temporary: until OPENS the public site is one page with a countdown and every other address leads to it.
 * At that moment the gate stops by itself (the time is compared on every request, nothing is scheduled or cached)
 * and the open countdown pages move on to the site.
 *
 * To remove afterwards: this file, odpocet.php, web_images/odpocet.webp and the line in Theme::boot().
 */
final class Countdown
{
    public const OPENS = '2026-12-24T17:00:00+01:00';
    /** Tells the countdown page that the site is still closed. */
    public const HEADER = 'X-TJ-Odpocet';

    public function register(): void
    {
        // Before the form route (0) and canonical redirects (10).
        add_action('template_redirect', [$this, 'handle'], -10);
    }

    public function handle(): void
    {
        $now = time();
        // A rehearsal for the signed-in team, also after the opening: ?odpocet=15 counts down from 15 seconds.
        if (isset($_GET['odpocet']) && current_user_can('edit_posts')) {
            $this->show(min(86400, max(3, (int) $_GET['odpocet'])));
        }

        $remaining = self::remaining($now);
        if ($remaining <= 0 || is_user_logged_in()) {
            return;
        }

        $path = IndexPermalinks::relativeRequestPath((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
        if (self::isRegistrationInProgress($path)) {
            return;
        }
        if ($path !== '') {
            $this->neverCache();
            wp_safe_redirect(home_url('/'), 302);
            exit;
        }
        $this->show($remaining);
    }

    public static function remaining(int $now): int
    {
        return (int) strtotime(self::OPENS) - $now;
    }

    /** A form opened before the gate closed may still be sent, and its sender sees the result. */
    private static function isRegistrationInProgress(string $path): bool
    {
        $path = trim($path, '/');

        return ($path === Forms\Forms::PATH && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST')
            || ($path === 'e-prihlaska' && (isset($_GET['success']) || isset($_GET['chyba'])));
    }

    private function show(int $remaining): never
    {
        $this->neverCache();
        status_header(200);
        header('Content-Type: text/html; charset=UTF-8');
        require dirname(__DIR__) . '/odpocet.php';
        exit;
    }

    /** Neither the cache plugins nor browsers may keep the countdown (or a redirect to it) past the opening. */
    private function neverCache(): void
    {
        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        header('X-LiteSpeed-Cache-Control: no-cache');
        header(self::HEADER . ': 1');
    }
}
