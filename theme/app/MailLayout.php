<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use TaborovaJizda\Theme\Season\Season;

/**
 * The look of every e-mail the site sends parents: the logo on paper, the
 * four-colour stripe of the logo, the text on a white card and a night footer
 * with the contacts. Tables and inline styles, because mail clients ignore
 * most of CSS; the colours are the site's palette.
 */
final class MailLayout
{
    private const PAPER = '#f6efe2';
    private const SURFACE = '#fffdf8';
    private const INK = '#14263a';
    private const MUTED = '#4a5c6e';
    private const LINK = '#a13a12';
    private const NIGHT = '#0f2133';
    private const ON_NIGHT = '#f6efe2';
    private const ON_NIGHT_MUTED = '#b5c3d1';
    private const STRIPE = ['#ffb703', '#ff6b2c', '#56ccf2', '#3ddc97'];
    private const FONT = "Arial,'Helvetica Neue',Helvetica,sans-serif";
    private const TEST_ADDRESS = 'tj_test_email';

    /**
     * @param string $body HTML of the message.
     * @param string $note Plain text under the contacts, e.g. why the e-mail came.
     */
    public static function wrap(string $body, string $note = '', string $logoUrl = ''): string
    {
        $logoUrl = $logoUrl !== '' ? $logoUrl : self::logoUrl();
        $stripe = implode('', array_map(
            static fn (string $color): string => '<td style="height:6px;line-height:6px;font-size:0;background:' . $color . '">&nbsp;</td>',
            self::STRIPE
        ));

        return '<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"><style>'
            . '.tj-mail h2{margin:0 0 16px;font-size:24px;line-height:1.25;color:' . self::INK . '}'
            . '.tj-mail h3{margin:28px 0 10px;font-size:18px;line-height:1.3;color:' . self::INK . '}'
            . '.tj-mail p{margin:0 0 14px}.tj-mail ul,.tj-mail ol{margin:0 0 14px;padding-left:22px}.tj-mail li{margin:0 0 6px}'
            . '.tj-mail a{color:' . self::LINK . ';font-weight:bold}.tj-mail strong{color:' . self::INK . '}'
            . '@media (max-width:620px){.tj-card{padding:24px 18px!important}}'
            . '</style></head>'
            . '<body style="margin:0;padding:0;background:' . self::PAPER . '">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . self::PAPER . '"><tr><td align="center" style="padding:24px 12px">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px">'
            . '<tr><td align="center" style="padding:0 0 18px"><a href="' . self::esc(self::homeUrl()) . '"><img src="' . self::esc($logoUrl) . '" width="160" alt="Táborová jízda" style="display:block;width:160px;max-width:60%;height:auto;border:0"></a></td></tr>'
            . '<tr><td><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>' . $stripe . '</tr></table></td></tr>'
            . '<tr><td class="tj-card tj-mail" style="background:' . self::SURFACE . ';padding:32px 36px;font-family:' . self::FONT . ';font-size:16px;line-height:1.6;color:' . self::INK . '">' . $body . '</td></tr>'
            . '<tr><td style="background:' . self::NIGHT . ';padding:24px 36px;font-family:' . self::FONT . ';font-size:14px;line-height:1.6;color:' . self::ON_NIGHT_MUTED . '">'
            . self::footer($note)
            . '</td></tr></table></td></tr></table></body></html>';
    }

    /** Plain text typed by an administrator as HTML: paragraphs, line breaks and clickable links. */
    public static function textToHtml(string $text): string
    {
        $paragraphs = preg_split('/\n\s*\n/', trim(str_replace(["\r\n", "\r"], "\n", $text))) ?: [];
        $html = '';
        foreach ($paragraphs as $paragraph) {
            $escaped = htmlspecialchars(trim($paragraph), ENT_QUOTES, 'UTF-8');
            $linked = preg_replace_callback(
                '~(https?://[^\s<]+[^\s<.,;:!?)\]"\'])|([A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,})~u',
                static fn (array $match): string => ($match[1] ?? '') !== ''
                    ? '<a href="' . $match[1] . '">' . $match[1] . '</a>'
                    : '<a href="mailto:' . $match[2] . '">' . $match[2] . '</a>',
                $escaped
            );
            $html .= '<p>' . nl2br($linked ?? $escaped, false) . '</p>';
        }

        return $html;
    }

    private static function footer(string $note): string
    {
        $email = class_exists(Season::class, false) ? self::contactEmail() : '';
        $lines = [
            '<strong style="color:' . self::ON_NIGHT . ';font-size:16px">Táborová jízda</strong>',
            '<a href="' . self::esc(self::homeUrl()) . '" style="color:' . self::ON_NIGHT . '">taborovajizda.cz</a>'
                . ($email !== '' ? ' · <a href="mailto:' . self::esc($email) . '" style="color:' . self::ON_NIGHT . '">' . self::esc($email) . '</a>' : '')
                . ' · <a href="' . self::esc(Home::PHONE_URI) . '" style="color:' . self::ON_NIGHT . ';white-space:nowrap">' . self::esc(Home::PHONE) . '</a>',
        ];
        $social = function_exists('taborovajizda_social_links') ? taborovajizda_social_links() : [];
        if ($social !== []) {
            $lines[] = implode(' · ', array_map(
                static fn (string $label, string $url): string => '<a href="' . self::esc($url) . '" style="color:' . self::ON_NIGHT . '">' . self::esc($label) . '</a>',
                array_keys($social),
                $social
            ));
        }
        $html = '<p style="margin:0 0 6px">' . implode('<br>', $lines) . '</p>';
        if ($note !== '') {
            $html .= '<p style="margin:12px 0 0;font-size:13px;color:' . self::ON_NIGHT_MUTED . '">' . self::esc($note) . '</p>';
        }

        return $html;
    }

    /** Where test e-mails go: the address the administrator used last, else their own. */
    public static function testAddress(): string
    {
        $saved = (string) get_user_meta(get_current_user_id(), self::TEST_ADDRESS, true);

        return is_email($saved) ? $saved : (string) wp_get_current_user()->user_email;
    }

    /** The test address from the request, remembered for next time; '' when it is not a valid e-mail. */
    public static function requestedTestAddress(): string
    {
        $to = sanitize_email(wp_unslash((string) ($_POST['test_to'] ?? '')));
        if (! is_email($to)) {
            return '';
        }
        update_user_meta(get_current_user_id(), self::TEST_ADDRESS, $to);

        return $to;
    }

    /** The shared look of the admin mail tools (E-mail po přihlášce, Platba, Napsat rodičům), in WordPress admin colours. */
    public static function adminStyles(): void
    {
        static $printed = false;
        if ($printed) {
            return;
        }
        $printed = true;
        ?>
        <style>
            .tj-mail-tool { max-width: 64rem; }
            .tj-mail-tool .tj-lead { font-size: 14px; max-width: 46rem; }
            .tj-mail-tool .tj-card { background: #fff; border: 1px solid #c3c4c7; border-radius: 6px; padding: 4px 20px 12px; margin: 1rem 0 1.5rem; }
            .tj-mail-tool .tj-card > h2:first-child { margin-top: 16px; }
            .tj-mail-tool label { display: block; font-weight: 600; margin-bottom: 4px; }
            .tj-mail-tool .tj-switch label, .tj-mail-tool .tj-check label { display: inline; font-weight: 400; }
            .tj-mail-tool .tj-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: 0 1.25rem; }
            .tj-mail-tool .tj-grid input { width: 100%; }
            .tj-mail-tool .tj-grid .description { display: block; margin-top: 4px; }
            .tj-mail-tool .tj-state { border-left: 4px solid #8c8f94; background: #fff; padding: 10px 14px; margin: 1rem 0; }
            .tj-mail-tool .tj-state.is-on { border-left-color: #00a32a; }
            .tj-mail-tool .tj-state.is-warn { border-left-color: #dba617; }
            .tj-mail-tool .tj-steps { margin: 1rem 0 1rem 1.4rem; max-width: 46rem; }
            .tj-mail-tool .tj-steps li { margin-bottom: 4px; }
            .tj-mail-tool .tj-more { margin: 1rem 0; }
            .tj-mail-tool .tj-more > summary { cursor: pointer; font-weight: 600; padding: 4px 0; }
            .tj-mail-tool .tj-actions { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin: 1.25rem 0 .75rem; }
            .tj-mail-tool .tj-actions .tj-push { margin-left: auto; }
            .tj-mail-tool .tj-test { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; padding: 12px 14px; background: #f6f7f7; border-radius: 4px; margin: .75rem 0; }
            .tj-mail-tool .tj-test label { display: inline; margin: 0; }
            .tj-mail-tool .tj-test input[type=email] { width: 18rem; max-width: 100%; }
            .tj-mail-tool .tj-step-title { display: flex; align-items: center; gap: .6rem; font-size: 1.15em; margin: 1.25rem 0 .5rem; }
            .tj-mail-tool .tj-step-title span { display: inline-grid; place-items: center; width: 1.6rem; height: 1.6rem; border-radius: 50%; background: #2271b1; color: #fff; font-size: 13px; }
            .tj-mail-tool .tj-empty { padding: 16px; border: 1px dashed #c3c4c7; border-radius: 6px; background: #fff; }
            .tj-mail-tool iframe { display: block; }
            .tj-mail-tool [data-status]:empty { display: none; }
        </style>
        <?php
    }

    private static function logoUrl(): string
    {
        return function_exists('get_theme_file_uri') ? get_theme_file_uri('/web_images/logo_color_320.png') : 'https://taborovajizda.cz/wp-content/themes/taborovajizda/web_images/logo_color_320.png';
    }

    private static function homeUrl(): string
    {
        return function_exists('home_url') ? home_url('/') : 'https://taborovajizda.cz/';
    }

    private static function contactEmail(): string
    {
        try {
            return Season::current()->contactEmail();
        } catch (\Throwable) {
            return '';
        }
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
