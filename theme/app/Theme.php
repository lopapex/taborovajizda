<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use TaborovaJizda\Theme\Forms\Forms;
use TaborovaJizda\Theme\Forms\RegistrationEmail;
use TaborovaJizda\Theme\Season\Season;
use TaborovaJizda\Theme\Season\SeasonArchive;

final class Theme
{
    private static bool $booted = false;
    private static string $root;

    public static function boot(string $root): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;
        self::$root = $root;
        Season::configure($root . '/config/season.json');
        SeasonArchive::configure($root . '/config/archive-seasons.json');

        add_action('after_setup_theme', [self::class, 'setup']);
        add_action('init', [self::class, 'registerSeasonTaxonomy']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueueAssets']);
        add_action('wp_head', [self::class, 'preloadHeroImage'], 1);
        add_action('wp_head', [self::class, 'preloadFonts'], 2);
        add_action('init', [self::class, 'trimFrontend']);
        // The theme's own tab icon replaces the WordPress Site Icon everywhere.
        foreach (['wp_head', 'admin_head', 'login_head'] as $hook) {
            remove_action($hook, 'wp_site_icon', 99);
            add_action($hook, [self::class, 'siteIcon'], 99);
        }
        // Homepage content iframes (maps etc.) live in closed dialogs and tabs;
        // never let WordPress treat them as above-the-fold and load them eagerly.
        add_filter('wp_iframe_tag_add_loading_attr', static fn ($value) => is_front_page() ? 'lazy' : $value);

        if (wp_get_environment_type() !== 'production') {
            add_filter('pre_wp_mail', [self::class, 'simulateMail']);
        }

        (new Countdown())->register(); // Temporary, see the class.
        (new Forms())->register();
        (new YouTubeEmbeds())->register();
        (new ContactLinks())->register();
        (new PostContentEndpoint())->register();
        (new IndexPermalinks())->register();
        (new GoogleGalleries())->register();
        (new PaymentQr())->register();
        (new StageTesters())->register();
        if (is_admin()) {
            (new AdminMenu())->register();
            (new ChildrenList())->register();
            (new DatabaseLogin())->register();
            (new Mailbox())->register();
            (new ParentContacts())->register();
            (new RegistrationEmail())->register();
            (new Payment())->register();
        }
    }

    /** Outside production wp_mail only pretends to send (stage's exceptions go through sendOnStage()). */
    public static function simulateMail(mixed $return): mixed
    {
        return $return ?? true;
    }

    /**
     * Runs $send with real sending on stage: the registration confirmation and the test e-mails to the
     * address an administrator typed, so a test on stage shows what production sends. Local sites keep
     * simulating; production sends anyway.
     */
    public static function sendOnStage(callable $send): mixed
    {
        if (wp_get_environment_type() !== 'staging') {
            return $send();
        }
        remove_filter('pre_wp_mail', [self::class, 'simulateMail']);
        try {
            return $send();
        } finally {
            add_filter('pre_wp_mail', [self::class, 'simulateMail']);
        }
    }

    /** Whether test e-mails here only pretend to be sent (local sites). */
    public static function testMailSimulated(): bool
    {
        return ! in_array(wp_get_environment_type(), ['production', 'staging'], true);
    }

    public static function setup(): void
    {
        add_theme_support('automatic-feed-links');
        add_theme_support('post-thumbnails');
        add_theme_support('align-wide');
        add_theme_support('editor-styles');
        add_theme_support('title-tag');
    }

    public static function registerSeasonTaxonomy(): void
    {
        register_taxonomy('rocnik', ['post'], [
            'labels' => [
                'name' => 'Ročníky',
                'singular_name' => 'Ročník',
            ],
            'public' => true,
            'hierarchical' => false,
            'show_admin_column' => true,
            'show_in_rest' => true,
            'rewrite' => ['slug' => 'rocnik'],
        ]);
    }

    /**
     * The hero artwork is a CSS background, so the browser would only discover it
     * after the stylesheet is parsed. Preloading it lets the LCP image start
     * downloading in parallel with the CSS.
     */
    /** Tab icon: the campfire from the logo, without the lettering that is unreadable at tab size; on white for the iOS home screen. */
    public static function siteIcon(): void
    {
        $uri = static fn (string $file): string => esc_url(get_theme_file_uri('/web_images/' . $file) . '?v=' . filemtime(self::$root . '/web_images/' . $file));
        printf(
            "<link rel=\"icon\" href=\"%s\" sizes=\"32x32\" type=\"image/png\">\n<link rel=\"icon\" href=\"%s\" sizes=\"192x192\" type=\"image/png\">\n<link rel=\"apple-touch-icon\" href=\"%s\">\n",
            $uri('favicon-32.png'),
            $uri('favicon-192.png'),
            $uri('apple-touch-icon.png')
        );
    }

    public static function preloadHeroImage(): void
    {
        if (! is_front_page()) {
            return;
        }

        $file = self::manifest()['resources/assets/season/hero.jpg']['file'] ?? null;
        if (! is_string($file) || $file === '') {
            return;
        }

        printf(
            '<link rel="preload" as="image" href="%s" fetchpriority="high">' . "\n",
            esc_url(get_theme_file_uri('/public/build/' . ltrim($file, '/')))
        );
    }

    /**
     * Fonts of the first screen, asked for with the page itself: found only through the stylesheet they came late,
     * and the header and hero flashed in a fallback face on every load. The season's faces belong here (season.css),
     * so change the list with the season; the arrow's face only on the homepage. Files missing from the build are skipped.
     */
    private const PRELOAD_FONTS = [
        'fonts/figtree-latin-wght-normal.woff2' => false,
        'fonts/figtree-latin-ext-wght-normal.woff2' => false,
        'fonts/bangers-latin-normal.woff2' => false,
        'fonts/bangers-latin-ext-normal.woff2' => false,
        'fonts/banana-super.woff2' => true,
    ];

    public static function preloadFonts(): void
    {
        foreach (self::PRELOAD_FONTS as $source => $homeOnly) {
            $file = self::manifest()[$source]['file'] ?? null;
            if (! is_string($file) || $file === '' || ($homeOnly && ! is_front_page())) {
                continue;
            }
            printf(
                '<link rel="preload" as="font" type="font/woff2" href="%s" crossorigin>' . "
",
                esc_url(get_theme_file_uri('/public/build/' . ltrim($file, '/')))
            );
        }
    }

    private static function manifest(): array
    {
        static $manifest = null;
        if (is_array($manifest)) {
            return $manifest;
        }

        $manifest = [];
        $manifestPath = self::$root . '/public/build/manifest.json';
        if (! is_readable($manifestPath)) {
            return $manifest;
        }

        try {
            $decoded = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
            $manifest = is_array($decoded) ? $decoded : [];
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Unable to load build manifest: ' . $error->getMessage());
        }

        return $manifest;
    }

    /**
     * Frontend weight: the WordPress emoji loader (and its s.w.org requests) is
     * not needed, modern systems render emoji natively.
     */
    public static function trimFrontend(): void
    {
        remove_action('wp_head', 'print_emoji_detection_script', 7);
        remove_action('wp_print_styles', 'print_emoji_styles');
        add_filter('emoji_svg_url', '__return_false');
    }

    public static function enqueueAssets(): void
    {
        $manifest = self::manifest();
        if ($manifest === []) {
            return;
        }

        try {
            $entry = $manifest['resources/ts/app.ts'] ?? null;
            if (! is_array($entry) || empty($entry['file'])) {
                return;
            }

            foreach (($entry['css'] ?? []) as $index => $stylesheet) {
                wp_enqueue_style('taborovajizda-' . $index, get_theme_file_uri('/public/build/' . ltrim($stylesheet, '/')), [], null);
            }

            wp_enqueue_script('taborovajizda-app', get_theme_file_uri('/public/build/' . ltrim($entry['file'], '/')), [], null, true);
            wp_script_add_data('taborovajizda-app', 'type', 'module');
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Unable to load build manifest: ' . $error->getMessage());
        }
    }
}
