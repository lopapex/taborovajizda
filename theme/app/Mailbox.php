<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use TaborovaJizda\Theme\Mail\ImapClient;
use TaborovaJizda\Theme\Mail\ImapException;
use TaborovaJizda\Theme\Mail\MimeBuilder;
use TaborovaJizda\Theme\Mail\MimeMessage;
use TaborovaJizda\Theme\Season\Season;

/**
 * Přihlášky → Pošta: the camp mailbox (info@ on Seznam Email Profi) read over
 * IMAP, with replies and new e-mails in the site's mail layout. Next to each
 * message it shows the parent from the current season's registrations with
 * their phone, so the contact is in one place. Nothing from the mailbox is
 * stored on the web; every page reads the server again.
 *
 * Login in wp-config.php (never in the database or Git):
 *   define('TJ_MAIL_USER', 'info@taborovajizda.cz');
 *   define('TJ_MAIL_PASSWORD', '…');
 *   define('TJ_MAIL_IMAP', 'ssl://imap.seznam.cz:993'); // optional
 */
final class Mailbox
{
    public const PAGE = 'tj-posta';
    public const DEFAULT_IMAP = 'ssl://imap.seznam.cz:993';
    private const SEND = 'tj_mail_send';
    private const FILE = 'tj_mail_file';
    private const PREVIEW = 'tj_mail_preview';
    private const PER_PAGE = 30;
    private const MAX_FILES = 20 * 1024 * 1024;
    private const SIGNATURE = "Dobrý den,\n\n\n\nS pozdravem\nTáborová jízda";

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_post_' . self::SEND, [$this, 'send']);
        add_action('admin_post_' . self::FILE, [$this, 'download']);
        add_action('wp_ajax_' . self::PREVIEW, [$this, 'preview']);
    }

    /** The mail pages behind the Pošta tabs; only the inbox stays in the menu. */
    public const TABS = [
        'schranka' => ['Schránka', self::PAGE],
        'novy' => ['Nový e-mail', self::PAGE],
        'rodice' => ['Všem rodičům', 'tj-kontakty-rodicu'],
        'potvrzeni' => ['Po přihlášce', 'tj-email-po-prihlasce'],
    ];

    public function addPage(): void
    {
        add_submenu_page(Registrations::MENU, 'Pošta', 'Pošta', 'manage_options', self::PAGE, [$this, 'render']);
        // Napsat rodičům and E-mail po přihlášce are tabs of Pošta. They stay in the Přihlášky submenu, so
        // WordPress keeps their access, title and open menu, but their entries are hidden and Pošta is highlighted.
        add_filter('submenu_file', static fn ($file) => self::isTab() ? self::PAGE : $file);
        add_action('admin_head', [self::class, 'hideTabEntries']);
    }

    public static function hideTabEntries(): void
    {
        $selectors = [];
        foreach (self::TABS as [, $page]) {
            if ($page !== self::PAGE) {
                $selectors[] = '#adminmenu .wp-submenu li:has(> a[href$="page=' . $page . '"])';
            }
        }
        echo '<style>' . implode(',', array_unique($selectors)) . '{display:none}</style>';
    }

    private static function isTab(): bool
    {
        return in_array(sanitize_key(wp_unslash((string) ($_GET['page'] ?? ''))), array_column(self::TABS, 1), true);
    }

    /** The heading Pošta with its four tabs, on every mail page. */
    public static function renderTabs(string $current): void
    {
        echo '<h1 class="wp-heading-inline">Pošta</h1><hr class="wp-header-end"><nav class="nav-tab-wrapper tj-mail-tabs" aria-label="Pošta">';
        foreach (self::TABS as $key => [$label, $page]) {
            $url = admin_url('admin.php?page=' . $page . ($key === 'novy' ? '&napsat=1' : ''));
            printf('<a class="nav-tab%s" href="%s"%s>%s</a>', $key === $current ? ' nav-tab-active' : '', esc_url($url), $key === $current ? ' aria-current="page"' : '', esc_html($label));
        }
        echo '</nav>';
    }

    public static function configured(): bool
    {
        return defined('TJ_MAIL_USER') && defined('TJ_MAIL_PASSWORD') && (string) TJ_MAIL_USER !== '' && (string) TJ_MAIL_PASSWORD !== '';
    }

    /** Sending really happens only on production; elsewhere wp_mail is simulated and the mailbox is only read. */
    private static function live(): bool
    {
        return wp_get_environment_type() === 'production';
    }

    private static function connect(): ImapClient
    {
        $client = new ImapClient(defined('TJ_MAIL_IMAP') ? (string) TJ_MAIL_IMAP : self::DEFAULT_IMAP);
        $client->login((string) TJ_MAIL_USER, (string) TJ_MAIL_PASSWORD);

        return $client;
    }

    public function render(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění číst poštu.');
        }
        MailLayout::adminStyles();
        self::styles();
        echo '<div class="wrap tj-mailbox">';
        $reply = absint($_GET['odpovedet'] ?? 0);
        self::renderTabs(isset($_GET['napsat']) ? 'novy' : 'schranka');
        self::notices();
        if (! self::configured()) {
            self::renderSetup();
            echo '</div>';
            return;
        }

        try {
            $client = self::connect();
            $folders = $client->folders();
            $folder = self::folder($folders);
            $uid = absint($_GET['zprava'] ?? 0);
            echo '<div class="tj-mailbox-layout">';
            self::renderFolders($folders, $folder);
            echo '<div class="tj-mailbox-main">';
            if (isset($_GET['napsat']) || $reply > 0) {
                self::renderCompose($client, $folders, $folder, $reply);
            } elseif ($uid > 0) {
                self::renderMessage($client, $folders, $folder, $uid);
            } else {
                self::renderList($client, $folders, $folder);
            }
            echo '</div></div>';
        } catch (ImapException $error) {
            printf('<div class="notice notice-error inline"><p>%s</p></div>', esc_html($error->getMessage()));
        }
        echo '</div>';
    }

    /** The folder from ?slozka= when the server has it, else the inbox. */
    private static function folder(array $folders): array
    {
        $requested = wp_unslash((string) ($_GET['slozka'] ?? $_POST['slozka'] ?? ''));
        foreach ($folders as $folder) {
            if ($requested !== '' && $folder['name'] === $requested) {
                return $folder;
            }
        }
        foreach ($folders as $folder) {
            if ($folder['special'] === 'inbox') {
                return $folder;
            }
        }

        return $folders[0] ?? ['name' => 'INBOX', 'label' => 'Doručené', 'special' => 'inbox'];
    }

    private static function sentFolder(array $folders): ?string
    {
        foreach ($folders as $folder) {
            if ($folder['special'] === 'sent') {
                return $folder['name'];
            }
        }

        return null;
    }

    private static function renderFolders(array $folders, array $current): void
    {
        $order = ['inbox' => 0, 'sent' => 1, 'drafts' => 2, '' => 3, 'junk' => 4, 'trash' => 5];
        usort($folders, static fn (array $a, array $b): int => [$order[$a['special']] ?? 3, $a['label']] <=> [$order[$b['special']] ?? 3, $b['label']]);
        $labels = ['inbox' => 'Doručené', 'sent' => 'Odeslané', 'drafts' => 'Koncepty', 'junk' => 'Spam', 'trash' => 'Koš'];
        echo '<nav class="tj-folders" aria-label="Složky"><ul>';
        foreach ($folders as $folder) {
            printf(
                '<li><a href="%s"%s>%s</a></li>',
                esc_url(self::url(['slozka' => $folder['name']])),
                $folder['name'] === $current['name'] ? ' aria-current="page"' : '',
                esc_html($labels[$folder['special']] ?? $folder['label'])
            );
        }
        echo '</ul></nav>';
    }

    private static function renderList(ImapClient $client, array $folders, array $folder): void
    {
        $client->select($folder['name'], true);
        // The search text comes by POST, so names never end up in URLs and server logs.
        $query = isset($_POST['hledat']) && check_admin_referer('tj_mail_search') ? trim(sanitize_text_field(wp_unslash((string) $_POST['hledat']))) : '';
        $uids = $client->search($query);
        $total = count($uids);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = $query === '' ? min(max(1, absint($_GET['strana'] ?? 1)), $pages) : 1;
        $shown = array_slice($uids, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $summaries = $client->summaries($shown);
        $parents = self::parents();
        $sent = $folder['special'] === 'sent' || $folder['special'] === 'drafts';
        ?>
        <form method="post" class="tj-mail-search" action="<?php echo esc_url(self::url(['slozka' => $folder['name']])); ?>">
            <?php wp_nonce_field('tj_mail_search'); ?>
            <label class="screen-reader-text" for="tj-mail-find">Hledat v poště</label>
            <input type="search" id="tj-mail-find" name="hledat" value="<?php echo esc_attr($query); ?>" placeholder="Hledat jméno, adresu nebo text">
            <button class="button">Hledat</button>
            <?php if ($query !== '') : ?>
                <a class="button-link" href="<?php echo esc_url(self::url(['slozka' => $folder['name']])); ?>">Zrušit hledání</a>
            <?php endif; ?>
            <span class="tj-mail-count"><?php echo esc_html($query === '' ? sprintf('%d %s', $total, Registrations::plural($total, 'zpráva', 'zprávy', 'zpráv')) : sprintf('nalezeno %d', $total)); ?></span>
        </form>
        <?php if ($shown === []) : ?>
            <p class="tj-empty"><?php echo esc_html($query === '' ? 'Složka je prázdná.' : 'Nic nenalezeno.'); ?></p>
            <?php
            return;
        endif;
        ?>
        <table class="widefat tj-mail-list">
            <thead><tr>
                <th scope="col"><?php echo $sent ? 'Komu' : 'Od'; ?></th>
                <th scope="col">Předmět</th>
                <th scope="col">Rodič z ročníku <?php echo esc_html((string) Season::current()->year()); ?></th>
                <th scope="col" class="tj-mail-date">Datum</th>
            </tr></thead>
            <tbody>
                <?php foreach ($shown as $uid) : ?>
                    <?php
                    if (! isset($summaries[$uid])) {
                        continue;
                    }
                    $item = $summaries[$uid];
                    $message = MimeMessage::parseHeaders($item['header']);
                    $people = $sent ? array_merge($message->addresses('to'), $message->addresses('cc')) : $message->addresses('from');
                    $parent = self::parentFor(array_merge($message->addresses('from'), $message->addresses('to'), $message->addresses('cc')), $parents, self::ownAddress());
                    $flags = array_map('strtolower', $item['flags']);
                    $unread = ! in_array('\\seen', $flags, true);
                    $link = self::url(['slozka' => $folder['name'], 'zprava' => $uid]);
                    $date = $message->date() ?? (($time = strtotime($item['date'])) ? (new \DateTimeImmutable('@' . $time))->setTimezone(wp_timezone()) : null);
                    ?>
                    <tr class="<?php echo $unread ? 'is-unread' : ''; ?>">
                        <td class="tj-mail-who"><a href="<?php echo esc_url($link); ?>"><?php echo esc_html(self::people($people)); ?></a></td>
                        <td class="tj-mail-subject">
                            <a href="<?php echo esc_url($link); ?>"><?php echo esc_html($message->subject()); ?></a>
                            <?php if (in_array('\\answered', $flags, true)) : ?><span class="tj-mail-flag dashicons dashicons-undo" title="Zodpovězeno"></span><?php endif; ?>
                            <?php if ($message->looksLikeAttachments()) : ?><span class="tj-mail-flag dashicons dashicons-paperclip" title="Přílohy"></span><?php endif; ?>
                        </td>
                        <td><?php self::renderParent($parent, true); ?></td>
                        <td class="tj-mail-date"><?php echo esc_html(self::date($date)); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($pages > 1) : ?>
            <div class="tablenav"><div class="tablenav-pages">
                <span class="displaying-num"><?php echo esc_html("Strana $page z $pages"); ?></span>
                <?php if ($page > 1) : ?><a class="button" href="<?php echo esc_url(self::url(['slozka' => $folder['name'], 'strana' => $page - 1])); ?>">‹ Novější</a><?php endif; ?>
                <?php if ($page < $pages) : ?><a class="button" href="<?php echo esc_url(self::url(['slozka' => $folder['name'], 'strana' => $page + 1])); ?>">Starší ›</a><?php endif; ?>
            </div></div>
        <?php endif; ?>
        <?php
    }

    private static function renderMessage(ImapClient $client, array $folders, array $folder, int $uid): void
    {
        // Off production the mailbox is only looked at: nothing gets marked as read.
        $client->select($folder['name'], ! self::live());
        $fetched = $client->message($uid, ! self::live());
        if ($fetched === null) {
            echo '<div class="notice notice-warning inline"><p>Zpráva už ve složce není.</p></div>';
            return;
        }
        $message = MimeMessage::parse($fetched['raw']);
        $parent = self::parentFor(array_merge($message->addresses('from'), $message->addresses('to'), $message->addresses('cc'), $message->addresses('reply-to')), self::parents(), self::ownAddress());
        $back = self::url(['slozka' => $folder['name']]);
        $images = isset($_GET['obrazky']);
        ?>
        <p><a href="<?php echo esc_url($back); ?>">← <?php echo esc_html('Zpět: ' . self::folderLabel($folder)); ?></a></p>
        <div class="tj-card tj-mail-head">
            <h2><?php echo esc_html($message->subject()); ?></h2>
            <dl>
                <dt>Od</dt><dd><?php echo esc_html(self::people($message->addresses('from'), true)); ?></dd>
                <dt>Komu</dt><dd><?php echo esc_html(self::people($message->addresses('to'), true)); ?></dd>
                <?php if ($message->addresses('cc') !== []) : ?>
                    <dt>Kopie</dt><dd><?php echo esc_html(self::people($message->addresses('cc'), true)); ?></dd>
                <?php endif; ?>
                <dt>Datum</dt><dd><?php echo esc_html($message->date()?->format('j. n. Y H:i') ?? ''); ?></dd>
            </dl>
            <?php self::renderParent($parent, false); ?>
            <p class="tj-mail-actions">
                <a class="button button-primary" href="<?php echo esc_url(self::url(['slozka' => $folder['name'], 'odpovedet' => $uid])); ?>">Odpovědět</a>
            </p>
        </div>
        <?php
        $attachments = self::visibleAttachments($message);
        if ($attachments !== []) {
            echo '<ul class="tj-mail-files">';
            foreach ($attachments as $file) {
                $url = wp_nonce_url(add_query_arg(['action' => self::FILE, 'slozka' => $folder['name'], 'zprava' => $uid, 'cast' => $file['index']], admin_url('admin-post.php')), self::FILE);
                printf('<li><a class="button" href="%s"><span class="dashicons dashicons-paperclip"></span> %s</a> <span>%s</span></li>', esc_url($url), esc_html($file['name']), esc_html(size_format($file['size'])));
            }
            echo '</ul>';
        }
        if (trim($message->html) !== '') {
            $remote = (bool) preg_match('~<img\b[^>]*\bsrc\s*=\s*["\']?\s*(https?:)?//~i', $message->html) || (bool) preg_match('~url\(\s*["\']?(https?:)?//~i', $message->html);
            if ($remote && ! $images) {
                printf('<p class="tj-mail-images">Obrázky z internetu jsou skryté, aby odesílatel nepoznal, že jste zprávu otevřeli. <a href="%s">Zobrazit obrázky</a></p>', esc_url(self::url(['slozka' => $folder['name'], 'zprava' => $uid, 'obrazky' => 1])));
            }
            printf(
                '<iframe class="tj-mail-body" title="Text zprávy" sandbox="allow-popups allow-popups-to-escape-sandbox" srcdoc="%s"></iframe>',
                htmlspecialchars(self::document($message, $images), ENT_QUOTES, 'UTF-8', true)
            );
        } else {
            printf('<div class="tj-card tj-mail-text">%s</div>', make_clickable(nl2br(esc_html($message->text), false)));
        }
    }

    /**
     * The HTML of a received e-mail for the sandboxed frame: no scripts, no forms, links in a new tab,
     * embedded pictures (cid:) inline, pictures from the internet only on request.
     */
    public static function document(MimeMessage $message, bool $images): string
    {
        $html = $message->html;
        foreach ($message->attachments as $file) {
            if ($file['cid'] !== '' && str_starts_with($file['type'], 'image/') && $file['size'] < 3 * 1024 * 1024) {
                $html = str_ireplace('cid:' . $file['cid'], 'data:' . $file['type'] . ';base64,' . base64_encode($file['data']), $html);
            }
        }
        $policy = "default-src 'none'; style-src 'unsafe-inline'; font-src data:; img-src data:" . ($images ? ' https: http:' : '');

        return '<meta http-equiv="Content-Security-Policy" content="' . $policy . '"><base target="_blank"><style>body{font-family:Arial,sans-serif;font-size:14px;line-height:1.5;color:#1d2327;margin:12px}</style>' . $html;
    }

    /** Attachments to list: real files, and embedded pictures the text does not show. @return list<array> */
    private static function visibleAttachments(MimeMessage $message): array
    {
        return array_values(array_filter($message->attachments, static fn (array $file): bool => ! $file['inline']
            || $file['cid'] === '' || stripos($message->html, 'cid:' . $file['cid']) === false));
    }

    private static function renderCompose(ImapClient $client, array $folders, array $folder, int $reply): void
    {
        $original = null;
        $to = '';
        $subject = '';
        if ($reply > 0) {
            $client->select($folder['name'], true);
            $fetched = $client->message($reply, true);
            if ($fetched === null) {
                echo '<div class="notice notice-warning inline"><p>Zpráva, na kterou chcete odpovědět, už ve složce není.</p></div>';
                return;
            }
            $original = MimeMessage::parse($fetched['raw']);
            $to = implode(', ', array_column(self::replyTo($original, self::ownAddress()), 'email'));
            $subject = preg_match('/^\s*(re|odp|aw)\s*:/i', $original->subject()) ? $original->subject() : 'Re: ' . $original->subject();
        }
        $parents = self::parents();
        $parent = $original === null ? null : self::parentFor(self::replyTo($original, self::ownAddress()), $parents, self::ownAddress());
        $limit = min(self::MAX_FILES, wp_max_upload_size());
        ?>
        <h2><?php echo $original === null ? 'Nový e-mail' : 'Odpověď'; ?></h2>
        <?php if (! self::live()) : ?>
            <div class="notice notice-info inline"><p>Mimo produkci se e-mail neodešle, jen se vyzkouší formulář.</p></div>
        <?php endif; ?>
        <div class="tj-mail-tool">
            <form method="post" class="tj-card" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="tj-mail-compose">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::SEND); ?>">
                <input type="hidden" name="slozka" value="<?php echo esc_attr($folder['name']); ?>">
                <input type="hidden" name="odpoved" value="<?php echo esc_attr((string) $reply); ?>">
                <?php wp_nonce_field(self::SEND); ?>
                <p>
                    <label for="tj-mail-to">Komu</label>
                    <input type="email" multiple required class="large-text" id="tj-mail-to" name="komu" value="<?php echo esc_attr($to); ?>" list="tj-mail-parents" autocomplete="off">
                    <span class="description">Víc adres oddělte čárkou. Nabízí se rodiče z ročníku <?php echo esc_html((string) Season::current()->year()); ?>.</span>
                </p>
                <?php self::renderParent($parent, false); ?>
                <p>
                    <label for="tj-mail-cc">Kopie</label>
                    <input type="email" multiple class="large-text" id="tj-mail-cc" name="kopie" list="tj-mail-parents" autocomplete="off">
                </p>
                <datalist id="tj-mail-parents">
                    <?php foreach ($parents as $email => $info) : ?>
                        <option value="<?php echo esc_attr($email); ?>"><?php echo esc_html(trim($info['name'] . ' – ' . $info['children'], ' –')); ?></option>
                    <?php endforeach; ?>
                </datalist>
                <p>
                    <label for="tj-mail-subject">Předmět</label>
                    <input type="text" required class="large-text" id="tj-mail-subject" name="predmet" value="<?php echo esc_attr($subject); ?>">
                </p>
                <p>
                    <label for="tj-mail-text">Text</label>
                    <textarea class="large-text" rows="12" id="tj-mail-text" name="text" required><?php echo esc_textarea(self::SIGNATURE); ?></textarea>
                    <span class="description">Odstavce oddělte prázdným řádkem, odkazy a e-maily se samy udělají klikací. Zpráva odejde v šabloně webu s logem a patičkou.</span>
                </p>
                <?php if ($original !== null) : ?>
                    <p class="tj-check"><input type="checkbox" id="tj-mail-quote" name="citovat" value="1" checked> <label for="tj-mail-quote">Připojit pod odpověď původní zprávu</label></p>
                <?php endif; ?>
                <p>
                    <label for="tj-mail-files">Přílohy</label>
                    <input type="file" multiple id="tj-mail-files" name="prilohy[]" data-limit="<?php echo esc_attr((string) $limit); ?>">
                    <span class="description">Dohromady nejvýš <?php echo esc_html(size_format($limit)); ?>.</span>
                    <span class="tj-unknown" data-files-warning hidden></span>
                </p>
                <div class="tj-actions">
                    <button type="submit" class="button button-primary"><?php echo $original === null ? 'Odeslat' : 'Odeslat odpověď'; ?></button>
                    <button type="button" class="button" data-preview>Náhled</button>
                    <a class="button-link tj-push" href="<?php echo esc_url($original === null ? self::url(['slozka' => $folder['name']]) : self::url(['slozka' => $folder['name'], 'zprava' => $reply])); ?>">Zrušit</a>
                </div>
            </form>
            <iframe class="tj-mail-preview" title="Náhled e-mailu" sandbox="allow-same-origin" hidden></iframe>
        </div>
        <script>
            (() => {
                const form = document.getElementById('tj-mail-compose');
                const frame = document.querySelector('.tj-mail-preview');
                const files = document.getElementById('tj-mail-files');
                const warning = form.querySelector('[data-files-warning]');
                const tooBig = () => Array.from(files.files).reduce((sum, file) => sum + file.size, 0) > Number(files.dataset.limit);
                files.addEventListener('change', () => {
                    warning.hidden = !tooBig();
                    warning.textContent = 'Přílohy jsou dohromady moc velké, e-mail by neodešel. Pošlete velké soubory jako odkaz (např. Google Disk).';
                });
                form.addEventListener('submit', (event) => {
                    if (tooBig()) {
                        event.preventDefault();
                        warning.hidden = false;
                        return;
                    }
                    form.querySelector('[type=submit]').disabled = true;
                });
                form.querySelector('[data-preview]').addEventListener('click', async () => {
                    const data = new FormData(form);
                    data.delete('prilohy[]');
                    data.set('action', <?php echo wp_json_encode(self::PREVIEW); ?>);
                    data.set('_ajax_nonce', <?php echo wp_json_encode(wp_create_nonce(self::PREVIEW)); ?>);
                    const response = await fetch(ajaxurl, { method: 'POST', body: data, credentials: 'same-origin' });
                    const json = await response.json().catch(() => null);
                    if (!json?.success) return;
                    frame.hidden = false;
                    frame.srcdoc = json.data.html;
                    frame.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            })();
        </script>
        <?php
    }

    /** The e-mail as the recipient sees it, for the preview frame. */
    public function preview(): never
    {
        if (! current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Nemáte oprávnění.'], 403);
        }
        check_ajax_referer(self::PREVIEW);
        $quote = '';
        $reply = absint($_POST['odpoved'] ?? 0);
        if ($reply > 0 && ! empty($_POST['citovat']) && self::configured()) {
            try {
                $client = self::connect();
                $client->select(wp_unslash((string) ($_POST['slozka'] ?? 'INBOX')), true);
                $fetched = $client->message($reply, true);
                $quote = $fetched === null ? '' : self::quote(MimeMessage::parse($fetched['raw']));
            } catch (ImapException) {
                $quote = '';
            }
        }
        wp_send_json_success(['html' => MailLayout::wrap(MailLayout::textToHtml(wp_unslash((string) ($_POST['text'] ?? ''))) . $quote)]);
    }

    public function send(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění posílat poštu.', '', ['response' => 403]);
        }
        check_admin_referer(self::SEND);
        if (! self::configured()) {
            wp_die('Pošta není nastavená.');
        }
        $to = self::emails((string) ($_POST['komu'] ?? ''));
        $cc = self::emails((string) ($_POST['kopie'] ?? ''));
        $subject = trim(sanitize_text_field(wp_unslash((string) ($_POST['predmet'] ?? ''))));
        $text = trim(wp_unslash((string) ($_POST['text'] ?? '')));
        $folderName = wp_unslash((string) ($_POST['slozka'] ?? 'INBOX'));
        $reply = absint($_POST['odpoved'] ?? 0);
        if ($to === null || $cc === null || $to === [] || $subject === '' || $text === '') {
            self::fail('Zkontrolujte adresy, předmět a text e-mailu.');
        }

        $files = self::uploads();
        try {
            $client = self::connect();
            $folders = $client->folders();
            $original = null;
            if ($reply > 0) {
                $client->select($folderName, true);
                $fetched = $client->message($reply, true);
                $original = $fetched === null ? null : MimeMessage::parse($fetched['raw']);
            }
            $html = MailLayout::textToHtml($text) . ($original !== null && ! empty($_POST['citovat']) ? self::quote($original) : '');
            $wrapped = MailLayout::wrap($html);
            $from = Season::current()->contactEmail();
            $messageId = '<' . gmdate('YmdHis') . '.' . bin2hex(random_bytes(6)) . '@' . (wp_parse_url(home_url(), PHP_URL_HOST) ?: 'taborovajizda.cz') . '>';
            $headers = ["From: Táborová jízda <$from>", 'Content-Type: text/html; charset=UTF-8'];
            foreach ($cc as $address) {
                $headers[] = "Cc: $address";
            }
            $inReplyTo = $original === null ? '' : trim($original->headers['message-id'][0] ?? '');
            $references = $original === null ? '' : trim(trim($original->headers['references'][0] ?? '') . ' ' . $inReplyTo);
            if ($inReplyTo !== '') {
                $headers[] = "In-Reply-To: $inReplyTo";
                $headers[] = "References: $references";
            }
            $setId = static function ($mailer) use ($messageId): void {
                $mailer->MessageID = $messageId;
            };
            add_action('phpmailer_init', $setId);
            $sent = wp_mail($to, $subject, $wrapped, $headers, array_column($files, 'path'));
            remove_action('phpmailer_init', $setId);
            if (! $sent) {
                self::fail('E-mail se nepodařilo odeslat. Zkuste to znovu, případně zkontrolujte nastavení Post SMTP.', $files);
            }

            $done = 'sent';
            if (! self::live()) {
                $done = 'simulated';
            } else {
                try {
                    $sentFolder = self::sentFolder($folders);
                    if ($sentFolder !== null) {
                        $copy = MimeBuilder::build(
                            ['from' => MimeBuilder::address($from, 'Táborová jízda'), 'to' => $to, 'cc' => $cc, 'subject' => $subject, 'messageId' => $messageId, 'inReplyTo' => $inReplyTo, 'references' => $references],
                            $wrapped,
                            $text,
                            $files
                        );
                        $client->append($sentFolder, $copy);
                    }
                    if ($original !== null) {
                        $client->select($folderName);
                        $client->flag($reply, '\\Answered');
                    }
                } catch (ImapException $error) {
                    error_log('[taborovajizda] Sent copy failed: ' . $error->getMessage());
                    $done = 'nocopy';
                }
            }
        } catch (ImapException $error) {
            self::fail($error->getMessage(), $files);
        }
        self::cleanup($files);
        wp_safe_redirect(self::url(['slozka' => $folderName, 'tj_done' => $done]));
        exit;
    }

    /** One attachment of a message, always as a download (never shown in the admin's origin). */
    public function download(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění.', '', ['response' => 403]);
        }
        check_admin_referer(self::FILE);
        try {
            $client = self::connect();
            $client->select(wp_unslash((string) ($_GET['slozka'] ?? 'INBOX')), true);
            $fetched = $client->message(absint($_GET['zprava'] ?? 0), true);
        } catch (ImapException $error) {
            wp_die(esc_html($error->getMessage()));
        }
        $message = $fetched === null ? null : MimeMessage::parse($fetched['raw']);
        $file = $message?->attachments[absint($_GET['cast'] ?? 0)] ?? null;
        if ($file === null) {
            wp_die('Příloha už ve zprávě není.');
        }
        nocache_headers();
        header('Content-Type: application/octet-stream');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . strlen($file['data']));
        $ascii = (string) preg_replace('/[^A-Za-z0-9._-]+/', '_', remove_accents($file['name']));
        header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($file['name']));
        echo $file['data']; // phpcs:ignore WordPress.Security.EscapeOutput -- file download
        exit;
    }

    /** The original under a reply: who wrote it when, then its text quoted. */
    public static function quote(MimeMessage $original): string
    {
        $from = $original->addresses('from')[0] ?? ['name' => '', 'email' => ''];
        $who = trim($from['name'] . ' <' . $from['email'] . '>');
        $date = $original->date();
        $intro = ($date === null ? '' : 'Dne ' . $date->format('j. n. Y') . ' v ' . $date->format('H:i') . ' ') . $who . ' napsal(a):';
        $text = $original->plainText();
        if (strlen($text) > 40000) {
            // Cut a very long original; //IGNORE drops a character split in half.
            $text = (string) @iconv('UTF-8', 'UTF-8//IGNORE', substr($text, 0, 40000)) . ' …';
        }

        return '<p style="margin:28px 0 8px;font-size:14px;color:#4a5c6e">' . htmlspecialchars($intro, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<blockquote style="margin:0;padding:0 0 0 14px;border-left:3px solid #d9cdb8;color:#4a5c6e;font-size:14px">' . MailLayout::textToHtml($text) . '</blockquote>';
    }

    /**
     * Who a reply goes to: Reply-To, else the sender; for our own sent e-mail its recipients.
     *
     * @return list<array{name: string, email: string}>
     */
    public static function replyTo(MimeMessage $message, string $own): array
    {
        $from = $message->addresses('from');
        if ($from !== [] && $from[0]['email'] === $own) {
            return $message->addresses('to');
        }
        $replyTo = $message->addresses('reply-to');

        return $replyTo !== [] ? $replyTo : $from;
    }

    /**
     * The first parent of the current season among the addresses of a message (not our own).
     *
     * @param list<array{name: string, email: string}> $addresses
     * @param array<string, array{name: string, phone: string, children: string}> $parents E-mail => parent.
     * @return array{email: string, name: string, phone: string, children: string}|null
     */
    public static function parentFor(array $addresses, array $parents, string $own): ?array
    {
        foreach ($addresses as $address) {
            $email = strtolower(trim($address['email']));
            if ($email !== $own && isset($parents[$email])) {
                return ['email' => $email] + $parents[$email];
            }
        }

        return null;
    }

    /** @return array<string, array{name: string, phone: string, children: string}> Parents of the current season by e-mail; empty without the registration database. */
    private static function parents(): array
    {
        static $parents = null;
        if (is_array($parents)) {
            return $parents;
        }
        $parents = [];
        try {
            $registrations = new Registrations();
            $seasons = $registrations->seasons();
            $camp = Season::current()->externalSeasonKey();
            $camp = $camp !== null && isset($seasons[(int) $camp]) ? (int) $camp : array_key_first($seasons);
            if ($camp === null) {
                return $parents;
            }
            foreach ($registrations->contacts($camp) as $contact) {
                $parents[$contact['email']] = ['name' => $contact['name'], 'phone' => Registrations::phone($contact['phone']), 'children' => $contact['children']];
            }
        } catch (\Throwable $error) {
            error_log('[taborovajizda] Mailbox parents unavailable: ' . $error->getMessage());
        }

        return $parents;
    }

    private static function renderParent(?array $parent, bool $compact): void
    {
        if ($parent === null) {
            return;
        }
        $phone = $parent['phone'] === '' ? '' : sprintf('<a class="tj-phone" href="%s">%s</a>', esc_url('tel:' . preg_replace('/[^\d+]/', '', $parent['phone'])), esc_html($parent['phone']));
        if ($compact) {
            printf('<span class="tj-mail-parent">%s%s</span>', esc_html($parent['children']), $phone === '' ? '' : '<br>' . $phone);
            return;
        }
        printf(
            '<div class="tj-mail-parent-box"><strong>Rodič z ročníku %s:</strong> %s%s · děti: %s · <a href="%s">Seznam dětí</a></div>',
            esc_html((string) Season::current()->year()),
            esc_html(trim($parent['name']) !== '' ? $parent['name'] : $parent['email']),
            $phone === '' ? '' : ' · tel. ' . $phone,
            esc_html($parent['children']),
            esc_url(admin_url('admin.php?page=' . Registrations::MENU))
        );
    }

    /** @param list<array{name: string, email: string}> $people */
    private static function people(array $people, bool $full = false): string
    {
        if ($people === []) {
            return '(nikdo)';
        }

        return implode(', ', array_map(static fn (array $person): string => $person['name'] === '' ? $person['email'] : ($full ? $person['name'] . ' <' . $person['email'] . '>' : $person['name']), $people));
    }

    private static function date(?\DateTimeImmutable $date): string
    {
        if ($date === null) {
            return '';
        }
        $today = new \DateTimeImmutable('today', wp_timezone());

        return $date >= $today ? $date->format('H:i') : ($date->format('Y') === $today->format('Y') ? $date->format('j. n.') : $date->format('j. n. Y'));
    }

    private static function folderLabel(array $folder): string
    {
        return ['inbox' => 'Doručené', 'sent' => 'Odeslané', 'drafts' => 'Koncepty', 'junk' => 'Spam', 'trash' => 'Koš'][$folder['special']] ?? $folder['label'];
    }

    private static function ownAddress(): string
    {
        return strtolower(defined('TJ_MAIL_USER') ? (string) TJ_MAIL_USER : Season::current()->contactEmail());
    }

    /** @return list<string>|null Valid addresses, or null when one is invalid. */
    private static function emails(string $raw): ?array
    {
        $list = [];
        foreach (preg_split('/[\s,;]+/', wp_unslash($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $email) {
            $email = sanitize_email($email);
            if (! is_email($email)) {
                return null;
            }
            $list[] = strtolower($email);
        }

        return array_values(array_unique($list));
    }

    /**
     * Uploaded files moved into a private temporary folder under their own names (the recipient sees the name).
     *
     * @return list<array{name: string, path: string}>
     */
    private static function uploads(): array
    {
        $upload = $_FILES['prilohy'] ?? null;
        if (! is_array($upload) || ! is_array($upload['name'] ?? null)) {
            return [];
        }
        $files = [];
        $total = 0;
        $folder = '';
        foreach ($upload['name'] as $index => $name) {
            $error = (int) ($upload['error'][$index] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($error !== UPLOAD_ERR_OK || ! is_uploaded_file((string) $upload['tmp_name'][$index])) {
                self::fail('Přílohu ' . $name . ' se nepodařilo nahrát (možná je moc velká).', $files);
            }
            $total += (int) $upload['size'][$index];
            if ($total > self::MAX_FILES) {
                self::fail('Přílohy jsou dohromady větší než ' . size_format(self::MAX_FILES) . '.', $files);
            }
            if ($folder === '') {
                $folder = trailingslashit(get_temp_dir()) . 'tj-mail-' . wp_generate_password(16, false);
                wp_mkdir_p($folder);
            }
            $safe = sanitize_file_name(wp_unslash((string) $name)) ?: 'priloha';
            $path = $folder . '/' . $safe;
            if (! move_uploaded_file((string) $upload['tmp_name'][$index], $path)) {
                self::fail('Přílohu ' . $safe . ' se nepodařilo připravit k odeslání.', $files);
            }
            $files[] = ['name' => $safe, 'path' => $path];
        }

        return $files;
    }

    /** @param list<array{name: string, path: string}> $files */
    private static function cleanup(array $files): void
    {
        foreach ($files as $file) {
            @unlink($file['path']);
        }
        if ($files !== []) {
            @rmdir(dirname($files[0]['path']));
        }
    }

    private static function fail(string $message, array $files = []): never
    {
        self::cleanup($files);
        wp_die(
            '<p>' . esc_html($message) . '</p><p><a href="javascript:history.back()">Zpět k e-mailu</a> (text zůstane vyplněný, přílohy vyberte znovu).</p>',
            'E-mail neodešel',
            ['response' => 400]
        );
    }

    private static function notices(): void
    {
        $messages = [
            'sent' => ['success', 'E-mail je odeslaný a jeho kopie je ve složce Odeslané.'],
            'simulated' => ['info', 'Mimo produkci se e-mail neodeslal, formulář prošel v pořádku.'],
            'nocopy' => ['warning', 'E-mail je odeslaný, ale kopii do složky Odeslané se nepodařilo uložit.'],
        ];
        $done = sanitize_key(wp_unslash((string) ($_GET['tj_done'] ?? '')));
        if (isset($messages[$done])) {
            printf('<div class="notice notice-%s inline is-dismissible"><p>%s</p></div>', esc_attr($messages[$done][0]), esc_html($messages[$done][1]));
        }
    }

    private static function renderSetup(): void
    {
        ?>
        <div class="tj-mail-tool">
            <div class="tj-state is-warn">
                <p><strong>Pošta zatím není připojená.</strong> Nástroj čte schránku <?php echo esc_html(Season::current()->contactEmail()); ?> na Seznamu přes IMAP a odpovídá v šabloně webu.</p>
            </div>
            <ol class="tj-steps">
                <li>Ve webmailu Seznamu si v nastavení zabezpečení vytvořte <strong>heslo pro aplikace</strong> (lepší než hlavní heslo schránky; jde kdykoli zrušit).</li>
                <li>Do <code>wp-config.php</code> na serveru vložte nad řádek <code>/* That's all, stop editing! */</code>:
                    <pre>define('TJ_MAIL_USER', '<?php echo esc_html(Season::current()->contactEmail()); ?>');
define('TJ_MAIL_PASSWORD', 'sem heslo pro aplikace');</pre>
                </li>
                <li>Obnovte tuto stránku.</li>
            </ol>
            <p class="description">Heslo zůstane jen v souboru na serveru, ne v databázi ani v Gitu. Na webu se z pošty nic neukládá.</p>
        </div>
        <?php
    }

    private static function url(array $args): string
    {
        return add_query_arg($args, admin_url('admin.php?page=' . self::PAGE));
    }

    private static function styles(): void
    {
        ?>
        <style>
            .tj-mail-tabs { margin-bottom: .5rem; }
            .tj-mailbox-layout { display: grid; grid-template-columns: 11rem minmax(0, 1fr); gap: 1.5rem; margin-top: 1rem; }
            @media (max-width: 782px) { .tj-mailbox-layout { grid-template-columns: 1fr; } }
            .tj-folders ul { margin: 0; }
            .tj-folders a { display: block; padding: 6px 10px; border-radius: 4px; text-decoration: none; color: #1d2327; }
            .tj-folders a:hover { background: #f0f0f1; }
            .tj-folders a[aria-current] { background: #2271b1; color: #fff; font-weight: 600; }
            .tj-mail-search { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0 0 .75rem; }
            .tj-mail-search input[type=search] { width: 22rem; max-width: 100%; }
            .tj-mail-count { color: #50575e; margin-left: auto; }
            .tj-mail-list td { vertical-align: top; }
            .tj-mail-list a { text-decoration: none; color: #1d2327; }
            .tj-mail-list tr.is-unread td { font-weight: 600; background: #f6fbff; }
            .tj-mail-list tr.is-unread .tj-mail-who a::before { content: ''; display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: #2271b1; margin-right: 6px; vertical-align: middle; }
            .tj-mail-list .tj-mail-who { width: 22%; }
            .tj-mail-list .tj-mail-date { width: 6.5rem; white-space: nowrap; text-align: right; }
            .tj-mail-flag { margin-left: 4px; color: #50575e; font-size: 16px; width: 16px; height: 16px; vertical-align: text-bottom; }
            .tj-mail-files .dashicons { font-size: 16px; width: 16px; height: 16px; vertical-align: text-bottom; }
            .tj-mail-parent { font-size: 12px; font-weight: 400; color: #50575e; }
            .tj-phone { white-space: nowrap; }
            .tj-mail-parent-box { border-left: 4px solid #00a32a; background: #edfaef; padding: 8px 12px; margin: .75rem 0; }
            .tj-mail-head { background: #fff; border: 1px solid #c3c4c7; border-radius: 6px; padding: 4px 20px 8px; }
            .tj-mail-head h2 { margin: 14px 0 8px; font-size: 1.4em; }
            .tj-mail-head dl { display: grid; grid-template-columns: 4.5rem 1fr; gap: 2px 12px; margin: 0; }
            .tj-mail-head dt { color: #50575e; }
            .tj-mail-head dd { margin: 0; word-break: break-word; }
            .tj-mail-actions { margin: 12px 0 8px; }
            .tj-mail-files { display: flex; flex-wrap: wrap; gap: 8px 16px; margin: 1rem 0; }
            .tj-mail-files span { color: #50575e; font-size: 12px; }
            .tj-mail-images { background: #fcf9e8; border-left: 4px solid #dba617; padding: 8px 12px; }
            .tj-mail-body { width: 100%; height: 70vh; min-height: 24rem; border: 1px solid #c3c4c7; border-radius: 6px; background: #fff; margin-top: 1rem; }
            .tj-mail-text { white-space: normal; word-break: break-word; background: #fff; border: 1px solid #c3c4c7; border-radius: 6px; padding: 16px 20px; margin-top: 1rem; }
            .tj-mail-preview { width: 100%; min-height: 900px; border: 1px solid #c3c4c7; border-radius: 6px; margin-top: 1rem; }
            .tj-mailbox .tj-empty { padding: 16px; border: 1px dashed #c3c4c7; border-radius: 6px; background: #fff; }
        </style>
        <?php
    }
}
