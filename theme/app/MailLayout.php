<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use TaborovaJizda\Theme\Season\Season;

/**
 * The look of every e-mail the site sends parents, in the active season's
 * look (2027: an old printed comic, like resources/css/season.css): the logo
 * on yellowed paper, the season's name on a yellow inked strip, the text in a
 * panel outlined in ink and a night footer with the contacts. Tables and
 * inline styles, because mail clients ignore most of CSS. Without a season
 * name (tests) an ink line stands in for the strip.
 */
final class MailLayout
{
    private const PAPER = '#f6ebcf';
    private const SURFACE = '#fffbee';
    /** Text colours, also for the parts other classes put into the message (payment QR codes, quoted mail). */
    public const INK = '#1f1b17';
    public const MUTED = '#5b5147';
    /** The left rule of a quoted message. */
    public const RULE = '#d9bb85';
    private const LINK = '#b11f24';
    private const NIGHT = '#1b1816';
    private const ON_NIGHT = '#f6ebcf';
    private const ON_NIGHT_MUTED = '#c7bba7';
    private const ACCENT = '#ffe01a';
    private const FONT = "Arial,'Helvetica Neue',Helvetica,sans-serif";
    /** Heavy capitals for the strip and headings; Arial Black is on nearly every system, bold Arial elsewhere. */
    private const DISPLAY = "'Arial Black',Arial,'Helvetica Neue',Helvetica,sans-serif";
    /** Depth of the panel's hard ink shadow in px (shadowed()). */
    private const SHADOW = 6;
    private const TEST_ADDRESS = 'tj_test_email';
    /**
     * The footer's social links as the site footer's stickers (.tj-social in season.css): paper square, light
     * border, yellow hard shadow, ink icon. All of it is in the PNG (129 px, shown at 43: a 40 px square and its
     * 3 px shadow), because mail clients drop SVG and box-shadow. Redraw them when the season's look changes.
     */
    private const SOCIAL_ICONS = ['YouTube' => 'mail-youtube.png', 'Instagram' => 'mail-instagram.png', 'Facebook' => 'mail-facebook.png'];

    /**
     * @param string $body HTML of the message.
     * @param string $note Plain text under the contacts, e.g. why the e-mail came.
     */
    public static function wrap(string $body, string $note = '', string $logoUrl = ''): string
    {
        $logoUrl = $logoUrl !== '' ? $logoUrl : self::logoUrl();
        $name = self::seasonName();
        $strip = $name === ''
            ? '<td style="height:4px;line-height:4px;font-size:0;background:' . self::NIGHT . '">&nbsp;</td>'
            : '<td align="center" style="background:' . self::ACCENT . ';border:3px solid ' . self::NIGHT . ';padding:10px 16px;font-family:' . self::DISPLAY . ';font-size:15px;line-height:1.3;font-weight:900;letter-spacing:1px;text-transform:uppercase;color:' . self::NIGHT . '">' . self::esc($name) . '</td>';

        return '<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"><style>'
            . '.tj-mail h2{margin:0 0 16px;font-family:' . self::DISPLAY . ';font-size:23px;line-height:1.2;font-weight:900;text-transform:uppercase;color:' . self::INK . '}'
            . '.tj-mail h3{margin:28px 0 10px;font-size:18px;line-height:1.3;color:' . self::INK . '}'
            . '.tj-mail p{margin:0 0 14px}.tj-mail ul,.tj-mail ol{margin:0 0 14px;padding-left:22px}.tj-mail li{margin:0 0 6px}'
            . '.tj-mail a{color:' . self::LINK . ';font-weight:bold}.tj-mail strong{color:' . self::INK . '}'
            . '@media (max-width:620px){.tj-card{padding:24px 18px!important}}'
            . '</style></head>'
            . '<body style="margin:0;padding:0;background:' . self::PAPER . '">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . self::PAPER . '"><tr><td align="center" style="padding:24px 12px">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px">'
            . '<tr><td align="center" style="padding:0 0 18px"><a href="' . self::esc(self::homeUrl()) . '"><img src="' . self::esc($logoUrl) . '" width="160" alt="Táborová jízda" style="display:block;width:160px;max-width:60%;height:auto;border:0"></a></td></tr>'
            . '<tr><td>' . self::shadowed(
                '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'
                . '<tr><td><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>' . $strip . '</tr></table></td></tr>'
                . '<tr><td class="tj-card tj-mail" style="background:' . self::SURFACE . ';border:3px solid ' . self::NIGHT . ';border-top:0;border-bottom:0;padding:32px 36px;font-family:' . self::FONT . ';font-size:16px;line-height:1.6;color:' . self::INK . '">' . $body . '</td></tr>'
                . '<tr><td style="background:' . self::NIGHT . ';border:3px solid ' . self::NIGHT . ';padding:24px 36px;font-family:' . self::FONT . ';font-size:14px;line-height:1.6;color:' . self::ON_NIGHT_MUTED . '">'
                . self::footer($note)
                . '</td></tr></table>'
            ) . '</td></tr></table></td></tr></table></body></html>';
    }

    /**
     * The panel's hard ink shadow, like the site's comic panels, built from table cells: mail clients
     * drop box-shadow. An ink column on the right and an ink row below, each starting SHADOW px in,
     * where a paper patch covers the ink.
     */
    private static function shadowed(string $panel): string
    {
        $px = self::SHADOW . 'px';
        $gap = 'font-size:0;line-height:0;mso-line-height-rule:exactly';

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'
            . '<tr><td style="vertical-align:top">' . $panel . '</td>'
            . '<td width="' . self::SHADOW . '" style="width:' . $px . ';background:' . self::NIGHT . ';vertical-align:top;' . $gap . '">'
            . '<div style="height:' . $px . ';background:' . self::PAPER . ';' . $gap . '">&nbsp;</div></td></tr>'
            . '<tr><td style="height:' . $px . ';' . $gap . '"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
            . '<td width="' . self::SHADOW . '" style="width:' . $px . ';height:' . $px . ';background:' . self::PAPER . ';' . $gap . '">&nbsp;</td>'
            . '<td style="height:' . $px . ';background:' . self::NIGHT . ';' . $gap . '">&nbsp;</td></tr></table></td>'
            . '<td width="' . self::SHADOW . '" style="width:' . $px . ';height:' . $px . ';background:' . self::NIGHT . ';' . $gap . '">&nbsp;</td></tr>'
            . '</table>';
    }

    /** Plain text typed by an administrator as HTML: paragraphs, line breaks and clickable links. */
    /** A plain e-mail without the site template: just the text in a readable font. */
    public static function plain(string $body): string
    {
        return '<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>p{margin:0 0 14px}</style></head>'
            . '<body style="margin:0;padding:16px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#1d2327;background:#fff">' . $body . '</body></html>';
    }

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
        $html = '<p style="margin:0 0 6px">' . implode('<br>', $lines) . '</p>';
        $social = function_exists('taborovajizda_social_links') ? taborovajizda_social_links() : [];
        $icons = '';
        foreach ($social as $label => $url) {
            $icon = self::SOCIAL_ICONS[$label] ?? '';
            $icons .= $icon === ''
                ? '<td style="padding:0 14px 0 0"><a href="' . self::esc($url) . '" style="color:' . self::ON_NIGHT . '">' . self::esc($label) . '</a></td>'
                : '<td style="padding:0 9px 0 0"><a href="' . self::esc($url) . '" title="' . self::esc($label) . '"><img src="' . self::esc(self::iconUrl($icon)) . '" width="43" height="43" alt="' . self::esc($label) . '" style="display:block;width:43px;height:43px;border:0"></a></td>';
        }
        if ($icons !== '') {
            $html .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:14px 0 2px"><tr>' . $icons . '</tr></table>';
        }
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
            .tj-mail-tool .tj-card { background: #fff; border: 1px solid #e3e5e8; border-radius: 12px; box-shadow: 0 1px 2px rgba(16, 24, 40, .04); padding: 6px 22px 14px; margin: 1rem 0 1.5rem; }
            .tj-mail-tool input[type=text], .tj-mail-tool input[type=email], .tj-mail-tool input[type=number], .tj-mail-tool select, .tj-mail-tool textarea { border-color: #c8ccd1; border-radius: 8px; }
            .tj-mail-tool input[type=text], .tj-mail-tool input[type=email], .tj-mail-tool input[type=number], .tj-mail-tool select { min-height: 36px; }
            .tj-mail-tool .button { border-radius: 8px; }
            .tj-mail-tool .tj-state, .tj-mail-tool .tj-unknown { border-radius: 0 8px 8px 0; }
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
            .tj-mail-tool .tj-recipients { margin: 0 0 1rem; }
            .tj-mail-tool .tj-recipients legend { font-weight: 600; margin-bottom: 4px; }
            .tj-mail-tool .tj-recipients label { display: block; margin: 4px 0; }
            .tj-mail-tool .tj-recipient-count { color: #50575e; }
            .tj-mail-tool .tj-addresses { margin: 0 0 1rem; }
            .tj-mail-tool .tj-addresses-title { margin: 0 0 4px; font-weight: 600; }
            .tj-mail-tool .tj-addresses textarea[readonly] { background: #f6f7f7; }
            .tj-mail-tool .tj-addresses .tj-contacts { margin-top: .5rem; }
            .tj-mail-tool .tj-unknown { border-left: 4px solid #dba617; background: #fcf9e8; padding: 8px 12px; margin: .5rem 0; font-weight: 600; }
            .tj-mail-tool .tj-contacts tr.tj-outside td { background: #fcf9e8; }
            .tj-contacts .tj-copy { cursor: copy; }
            .tj-contacts .tj-copy:hover { background: #f0f6fc; }
            .tj-contacts .tj-copy:focus-visible { outline: 2px solid #2271b1; outline-offset: -2px; }
            .tj-copied { display: inline-block; padding: 0 6px; border-radius: 9px; background: #edfaef; color: #00450c; font-size: 12px; font-weight: 600; opacity: 0; transition: opacity .15s ease-out; }
            .tj-copied.is-on { opacity: 1; }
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
            .tj-mail-tool .button[hidden] { display: none; }
            .tj-mail-tool [data-status]:empty { display: none; }
        </style>
        <?php
    }

    private static function logoUrl(): string
    {
        return Home::logoUrl(self::imageUrl(''));
    }

    /** PNG, because mail clients do not show SVG. */
    private static function imageUrl(string $file): string
    {
        return function_exists('get_theme_file_uri') ? get_theme_file_uri('/web_images/' . $file) : 'https://taborovajizda.cz/wp-content/themes/taborovajizda/web_images/' . $file;
    }

    /**
     * A footer icon's address with a fingerprint of its content: Gmail's image proxy keeps a picture by its
     * address, so a redrawn icon under the same name would stay old in every new e-mail.
     */
    private static function iconUrl(string $file): string
    {
        $hash = @md5_file(dirname(__DIR__) . '/web_images/' . $file);

        return self::imageUrl($file) . ($hash ? '?v=' . substr($hash, 0, 8) : '');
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

    /** "Za tajemstvím Rychlých šípů 2027"; '' when the season cannot be read. */
    private static function seasonName(): string
    {
        try {
            $season = Season::current();

            return trim(str_replace(' - ', ' – ', $season->title()) . ' ' . $season->year());
        } catch (\Throwable) {
            return '';
        }
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
