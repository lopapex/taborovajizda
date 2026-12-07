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
 * Login: typed in Pošta → Připojit schránku by an administrator (only the app password; the
 * address is the camp's contact e-mail). Stored encrypted (Secret); wp-config.php login constants
 * are not used. TJ_MAIL_IMAP may override the server (a test server).
 */
final class Mailbox
{
    public const PAGE = 'tj-posta';
    public const DEFAULT_IMAP = 'ssl://imap.seznam.cz:993';
    private const SEND = 'tj_mail_send';
    private const FILE = 'tj_mail_file';
    private const PREVIEW = 'tj_mail_preview';
    private const ACTION = 'tj_mail_action';
    private const FOLDER = 'tj_mail_folder';
    /** Nonce of Napsat from Seznam dětí: the address comes by POST, never in the URL. */
    public const WRITE_TO = 'tj_mail_to';
    /** Option and admin-post action of the login typed in the administration. */
    private const LOGIN = 'tj_mail_login';
    /** User meta: the last choice of "V šabloně webu" (on unless switched off). */
    private const TEMPLATE = 'tj_mail_template';
    private const UNREAD = 'tj_mail_unread';
    /** How long the unread count in the menu is trusted before it is asked again in the background. */
    private const UNREAD_AGE = 300;
    private const PER_PAGE = 30;
    private const MAX_FILES = 20 * 1024 * 1024;
    private const SIGNATURE = "Dobrý den,\n\n\n\nS pozdravem\nTáborová jízda";

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_post_' . self::SEND, [$this, 'send']);
        add_action('admin_post_' . self::FILE, [$this, 'download']);
        add_action('wp_ajax_' . self::PREVIEW, [$this, 'preview']);
        add_action('admin_post_' . self::ACTION, [$this, 'act']);
        add_action('admin_post_' . self::FOLDER, [$this, 'folderAction']);
        add_action('admin_post_' . self::LOGIN, [$this, 'saveLogin']);
        add_action('wp_ajax_' . self::UNREAD, [$this, 'refreshUnread']);
        add_action('admin_footer', [self::class, 'unreadScript']);
        add_action('admin_menu', [self::class, 'menuBubble'], 10000);
    }

    /** @return array{count: int, time: int} The last known number of unread messages in Doručené. */
    private static function unread(): array
    {
        $saved = get_option(self::UNREAD);

        return is_array($saved) ? ['count' => (int) ($saved['count'] ?? 0), 'time' => (int) ($saved['time'] ?? 0)] : ['count' => 0, 'time' => 0];
    }

    /** Remembers only the number (no content from the mailbox). */
    private static function rememberUnread(ImapClient $client): int
    {
        $count = $client->unseen('INBOX');
        update_option(self::UNREAD, ['count' => $count, 'time' => time()], true);

        return $count;
    }

    private static function bubble(int $count): string
    {
        return ' <span class="awaiting-mod tj-mail-unread count-' . $count . '"><span class="pending-count">' . $count . '</span></span>';
    }

    /** Pošta in the menu shows the unread count like Komentáře do (not Přihlášky above it). */
    public static function menuBubble(): void
    {
        global $submenu;
        if (! self::configured() || ! current_user_can('manage_options')) {
            return;
        }
        $bubble = self::bubble(self::unread()['count']);
        foreach ($submenu[Registrations::MENU] ?? [] as $position => $item) {
            if (($item[2] ?? '') === self::PAGE) {
                $submenu[Registrations::MENU][$position][0] .= $bubble;
            }
        }
    }

    /** When the count is older than five minutes, the browser asks for a new one after the page has loaded. */
    public static function unreadScript(): void
    {
        if (! self::configured() || ! current_user_can('manage_options') || self::unread()['time'] > time() - self::UNREAD_AGE) {
            return;
        }
        ?>
        <script>
            (() => {
                const data = new FormData();
                data.set('action', <?php echo wp_json_encode(self::UNREAD); ?>);
                data.set('_ajax_nonce', <?php echo wp_json_encode(wp_create_nonce(self::UNREAD)); ?>);
                fetch(ajaxurl, { method: 'POST', body: data, credentials: 'same-origin' })
                    .then((response) => response.json())
                    .then((json) => {
                        if (!json?.success) return;
                        const count = Number(json.data.count) || 0;
                        document.querySelectorAll('.tj-mail-unread').forEach((bubble) => {
                            bubble.className = bubble.className.replace(/count-\d+/, 'count-' + count);
                            bubble.querySelector('.pending-count').textContent = String(count);
                        });
                    })
                    .catch(() => {});
            })();
        </script>
        <?php
    }

    public function refreshUnread(): never
    {
        if (! current_user_can('manage_options')) {
            wp_send_json_error(null, 403);
        }
        check_ajax_referer(self::UNREAD);
        try {
            wp_send_json_success(['count' => self::rememberUnread(self::connect())]);
        } catch (ImapException) {
            // Try again in five minutes, not on every page.
            update_option(self::UNREAD, ['time' => time()] + self::unread(), true);
            wp_send_json_error(null, 502);
        }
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

    /**
     * The heading of a mail page. Pošta itself has no tabs (its side column leads everywhere);
     * Všem rodičům and Po přihlášce get a way back to the mailbox.
     */
    public static function renderTabs(string $current): void
    {
        $titles = ['rodice' => 'Napsat všem rodičům', 'potvrzeni' => 'E-mail po přihlášce'];
        if (isset($titles[$current])) {
            printf(
                '<p class="tj-mail-back"><a class="tj-back" href="%s"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>Pošta</a></p><h1 class="wp-heading-inline">%s</h1><hr class="wp-header-end">',
                esc_url(admin_url('admin.php?page=' . self::PAGE)),
                esc_html($titles[$current])
            );
            return;
        }
        echo '<h1 class="wp-heading-inline">Pošta</h1><hr class="wp-header-end">';
    }

    public static function configured(): bool
    {
        // An unreadable saved password (new salts in wp-config.php) shows the Připojit form again.
        return self::credentials() !== null;
    }

    /** @return ?array{user: string, password: string} The login saved in Pošta, null when there is none or it cannot be read. */
    private static function credentials(): ?array
    {
        $saved = get_option(self::LOGIN);
        if (! is_array($saved) || ($saved['secret'] ?? '') === '') {
            return null;
        }
        $password = Secret::decrypt((string) $saved['secret'], Secret::key(self::LOGIN));

        // The address always follows the contact e-mail in the settings.
        return $password === null ? null : ['user' => Season::current()->contactEmail(), 'password' => $password];
    }

    /** The last choice of this administrator; the site template unless it was switched off. */
    private static function useTemplate(): bool
    {
        return get_user_meta(get_current_user_id(), self::TEMPLATE, true) !== '0';
    }

    private static function templateChosen(): bool
    {
        return ! isset($_POST['sablona']) || (string) wp_unslash($_POST['sablona']) === '1';
    }

    /** Připojit schránku (checked against the server before it is saved) or Odpojit. */
    public function saveLogin(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění.', '', ['response' => 403]);
        }
        check_admin_referer(self::LOGIN);
        if (sanitize_key(wp_unslash((string) ($_POST['do'] ?? ''))) === 'disconnect') {
            delete_option(self::LOGIN);
            delete_option(self::UNREAD);
            wp_safe_redirect(self::url(['tj_done' => 'disconnected']));
            exit;
        }
        // The address is fixed: the camp's contact e-mail from the settings, never typed.
        $user = Season::current()->contactEmail();
        // The password is used as typed (no sanitizing, it is never printed); only outer spaces from copying go.
        $password = trim(wp_unslash((string) ($_POST['heslo'] ?? '')));
        if (! is_email($user) || $password === '') {
            wp_safe_redirect(self::url(['tj_done' => 'login_missing']));
            exit;
        }
        try {
            $client = new ImapClient(defined('TJ_MAIL_IMAP') ? (string) TJ_MAIL_IMAP : self::DEFAULT_IMAP);
            $client->login($user, $password);
            $count = $client->unseen('INBOX');
        } catch (ImapException) {
            wp_safe_redirect(self::url(['tj_done' => 'login_failed']));
            exit;
        }
        update_option(self::LOGIN, ['user' => $user, 'secret' => Secret::encrypt($password, Secret::key(self::LOGIN)), 'by' => (string) wp_get_current_user()->display_name, 'time' => time()], false);
        update_option(self::UNREAD, ['count' => $count, 'time' => time()], true);
        wp_safe_redirect(self::url(['tj_done' => 'connected']));
        exit;
    }

    /** Sending really happens only on production; elsewhere wp_mail is simulated and the mailbox is only read. */
    private static function live(): bool
    {
        return wp_get_environment_type() === 'production';
    }

    private static function connect(): ImapClient
    {
        $login = self::credentials();
        if ($login === null) {
            throw new ImapException('Schránka není připojená nebo její uložené heslo už nejde přečíst. Připojte ji znovu.');
        }
        $client = new ImapClient(defined('TJ_MAIL_IMAP') ? (string) TJ_MAIL_IMAP : self::DEFAULT_IMAP);
        $client->login($login['user'], $login['password']);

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
        $forward = absint($_GET['preposlat'] ?? 0);
        $reply = absint($_GET['odpovedet'] ?? 0);
        $mode = $forward > 0 ? 'forward' : ($reply > 0 ? (isset($_GET['vsem']) ? 'all' : 'reply') : 'new');
        $original = $forward ?: $reply;
        if (! self::configured()) {
            self::renderTabs('schranka');
            self::renderSetup();
            echo '</div>';
            return;
        }

        try {
            $client = self::connect();
            $folders = $client->folders();
            $folder = self::folder($folders);
            $counts = self::folderCounts($client, $folders);
            $uid = absint($_GET['zprava'] ?? 0);
            self::renderTabs(isset($_GET['napsat']) ? 'novy' : 'schranka');
            self::notices();
            echo '<div class="tj-mailbox-layout">';
            self::renderFolders($folders, $folder, $counts);
            echo '<div class="tj-mailbox-main">';
            if (($_GET['napsat'] ?? '') === 'rodice') {
                self::renderComposeSwitch('rodice');
                ParentContacts::renderBody(self::PAGE, ['napsat' => 'rodice']);
            } elseif (isset($_GET['napsat']) || $original > 0) {
                self::renderCompose($client, $folders, $folder, $original, $mode);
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
        self::busyScript();
    }

    /**
     * Each click on the mailbox waits for the mail server (about two seconds), so it shows that it works:
     * a bar at the top, the clicked button or folder spins, the content dims and a second click does nothing.
     * It also asks the data-confirm questions before deleting.
     */
    public static function busyScript(): void
    {
        ?>
        <div class="tj-busy-bar" aria-hidden="true"></div>
        <script>
            (() => {
                const root = document.querySelector('.tj-mailbox');
                if (!root || root.dataset.busyReady) return;
                root.dataset.busyReady = '1';
                const busy = (element) => {
                    root.classList.add('is-busy');
                    root.setAttribute('aria-busy', 'true');
                    element?.classList.add('is-busy');
                };
                root.addEventListener('submit', (event) => {
                    if (event.defaultPrevented) return;
                    const form = event.target;
                    const question = event.submitter?.dataset.confirm;
                    if (question && !confirm(question)) {
                        event.preventDefault();
                        return;
                    }
                    if (form.dataset.sending) {
                        event.preventDefault();
                        return;
                    }
                    form.dataset.sending = '1';
                    busy(event.submitter || form.querySelector('[type=submit], button:not([type])'));
                });
                root.addEventListener('click', (event) => {
                    const link = event.target.closest('a[href]');
                    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                    if (link.target || link.hasAttribute('download') || (link.getAttribute('href') || '').startsWith('#')) return;
                    const url = new URL(link.href, location.href);
                    if (url.protocol === 'javascript:' || url.origin !== location.origin || url.pathname.endsWith('admin-post.php')) return;
                    busy(link);
                });
                // Text fields grow with their text, so the whole message is visible without a scrollbar inside.
                const grow = (field) => {
                    if (!field.offsetParent) return;
                    field.style.height = 'auto';
                    field.style.height = `${field.scrollHeight + 2}px`;
                };
                const fields = () => root.querySelectorAll('textarea:not(.wp-editor-area[aria-hidden=true])');
                root.addEventListener('input', (event) => { if (event.target.matches('textarea')) grow(event.target); });
                fields().forEach((field) => { field.style.overflowY = 'hidden'; field.style.resize = 'vertical'; grow(field); });
                // Fields that were hidden (Vybraným adresám, the text tab of an editor) grow when they appear.
                new MutationObserver(() => fields().forEach(grow)).observe(root, { attributes: true, subtree: true, attributeFilter: ['hidden', 'open', 'class'] });
                // Back to the page from the browser's cache: nothing is loading any more.
                addEventListener('pageshow', (event) => {
                    if (!event.persisted) return;
                    root.classList.remove('is-busy');
                    root.removeAttribute('aria-busy');
                    root.querySelectorAll('.is-busy').forEach((element) => element.classList.remove('is-busy'));
                    root.querySelectorAll('form[data-sending]').forEach((form) => { delete form.dataset.sending; });
                });
            })();
        </script>
        <style>
            .tj-mailbox { position: relative; }
            .tj-busy-bar { position: fixed; top: 32px; left: 0; right: 0; height: 3px; z-index: 99999; overflow: hidden; opacity: 0; pointer-events: none; transition: opacity .15s; }
            @media (max-width: 782px) { .tj-busy-bar { top: 46px; } }
            .tj-busy-bar::before { content: ''; position: absolute; top: 0; bottom: 0; left: 0; width: 40%; background: #2271b1; animation: tj-busy-bar 1.1s ease-in-out infinite; }
            .tj-mailbox.is-busy .tj-busy-bar { opacity: 1; transition-delay: .1s; }
            .tj-mailbox.is-busy .tj-mailbox-main, .tj-mailbox.is-busy .tj-mail-tool { opacity: .55; pointer-events: none; transition: opacity .2s .25s; }
            .tj-mailbox .is-busy { cursor: progress; }
            .tj-mailbox .button.is-busy, .tj-mailbox button.is-busy { position: relative; color: transparent !important; pointer-events: none; }
            .tj-mailbox .button.is-busy::after, .tj-mailbox button.is-busy::after, .tj-folders a.is-busy::after {
                content: ''; width: 12px; height: 12px; border-radius: 50%; border: 2px solid rgba(34, 113, 177, .25); border-top-color: #2271b1; animation: tj-spin .7s linear infinite;
            }
            .tj-mailbox .button.is-busy::after, .tj-mailbox button.is-busy::after { position: absolute; left: 50%; top: 50%; margin: -8px 0 0 -8px; }
            .tj-mailbox .button-primary.is-busy::after, .tj-folders a[aria-current].is-busy::after { border-color: rgba(255, 255, 255, .35); border-top-color: #fff; }
            .tj-folders a.is-busy { background: #f0f0f1; }
            .tj-folders a.is-busy .tj-folder-count { display: none; }
            .tj-folders a.is-busy::after { flex: none; }
            @keyframes tj-busy-bar { from { transform: translateX(-100%); } to { transform: translateX(260%); } }
            @keyframes tj-spin { to { transform: rotate(360deg); } }
            @media (prefers-reduced-motion: reduce) {
                .tj-busy-bar::before { animation: none; width: 100%; opacity: .7; }
                .tj-mailbox .is-busy::after { animation-duration: 2s; }
            }
        </style>
        <?php
    }

    /**
     * Unread messages per folder (not for Odeslané, Koncepty and Koš, where it says nothing);
     * the Doručené count also updates the menu.
     *
     * @return array<string, int> Folder name => unread.
     */
    private static function folderCounts(ImapClient $client, array $folders): array
    {
        $wanted = array_values(array_filter($folders, static fn (array $folder): bool => ! in_array($folder['special'], ['sent', 'drafts', 'trash'], true)));
        $counts = [];
        $missing = [];
        foreach ($wanted as $folder) {
            if ($folder['unseen'] ?? null) {
                $counts[$folder['name']] = (int) $folder['unseen'];
            } elseif (($folder['unseen'] ?? null) === null) {
                $missing[] = $folder['name'];
            }
        }
        $counts += $client->unseenMany($missing);
        foreach ($wanted as $folder) {
            if ($folder['special'] === 'inbox' && isset($counts[$folder['name']])) {
                update_option(self::UNREAD, ['count' => $counts[$folder['name']], 'time' => time()], true);
            }
        }

        return $counts;
    }

    private static function folderBySpecial(array $folders, string $special): ?string
    {
        foreach ($folders as $folder) {
            if ($folder['special'] === $special) {
                return $folder['name'];
            }
        }

        return null;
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

    /**
     * The side column: Napsat e-mail, the three folders people use (Doručené, Odeslané, Koš), the rest
     * folded under Další složky, and at the bottom the two other mail tools.
     *
     * @param array<string, int> $counts Unread per folder name.
     */
    private static function renderFolders(array $folders, array $current, array $counts = []): void
    {
        $order = ['inbox' => 0, 'sent' => 1, 'trash' => 2, 'junk' => 3, 'drafts' => 4, '' => 5];
        usort($folders, static fn (array $a, array $b): int => [$order[$a['special']] ?? 5, $a['label']] <=> [$order[$b['special']] ?? 5, $b['label']]);
        $main = array_values(array_filter($folders, static fn (array $folder): bool => in_array($folder['special'], ['inbox', 'sent', 'trash'], true)));
        $more = array_values(array_filter($folders, static fn (array $folder): bool => ! in_array($folder['special'], ['inbox', 'sent', 'trash'], true)));
        $icons = ['inbox' => 'email', 'sent' => 'external', 'trash' => 'trash', 'junk' => 'shield', 'drafts' => 'edit-page', '' => 'category'];
        $link = static function (array $folder, ?string $name = null) use ($current, $counts, $icons): string {
            $count = $counts[$folder['name']] ?? 0;

            return sprintf(
                '<a href="%s"%s><span class="dashicons dashicons-%s" aria-hidden="true"></span><span class="tj-folder-name">%s</span>%s</a>',
                esc_url(self::url(['slozka' => $folder['name']])),
                $folder['name'] === $current['name'] ? ' aria-current="page"' : '',
                esc_attr($icons[$folder['special']] ?? 'category'),
                esc_html($name ?? self::folderLabel($folder)),
                $count > 0 ? '<b class="tj-folder-count">' . $count . '</b>' : ''
            );
        };
        // The other folders as a tree by their levels (Staré ročníky › Přihlášky 2020 › Faktury), each branch folded.
        $tree = [];
        foreach ($more as $folder) {
            $path = $folder['special'] !== '' ? [self::folderLabel($folder)] : ($folder['path'] ?? [$folder['label']]);
            $node = &$tree;
            foreach ($path as $level => $part) {
                $node[$part] ??= ['folder' => null, 'children' => []];
                if ($level === count($path) - 1) {
                    $node[$part]['folder'] = $folder;
                }
                $node = &$node[$part]['children'];
            }
            unset($node);
        }
        $holds = static function (array $nodes) use (&$holds, $current): bool {
            foreach ($nodes as $node) {
                if (($node['folder']['name'] ?? null) === $current['name'] || $holds($node['children'])) {
                    return true;
                }
            }

            return false;
        };
        $branch = static function (array $nodes) use (&$branch, $holds, $link): string {
            $html = '';
            foreach ($nodes as $name => $node) {
                $item = $node['folder'] !== null ? $link($node['folder'], (string) $name) : '<span class="tj-folder-group">' . esc_html((string) $name) . '</span>';
                $html .= $node['children'] === []
                    ? '<li>' . $item . '</li>'
                    : '<li><details' . ($holds($node['children']) ? ' open' : '') . '><summary>' . $item . '</summary><ul>' . $branch($node['children']) . '</ul></details></li>';
            }

            return $html;
        };
        $moreOpen = in_array($current['name'], array_column($more, 'name'), true);
        echo '<nav class="tj-folders" aria-label="Pošta">';
        printf('<a class="tj-compose" href="%s"><span class="dashicons dashicons-edit" aria-hidden="true"></span>Napsat e-mail</a>', esc_url(self::url(['napsat' => 1])));
        echo '<ul>' . implode('', array_map(static fn (array $folder): string => '<li>' . $link($folder) . '</li>', $main)) . '</ul>';
        if ($more !== []) {
            printf('<details class="tj-folders-more"%s><summary>Další složky</summary><ul>%s</ul></details>', $moreOpen ? ' open' : '', $branch($tree));
        }
        self::renderNewFolder($folders, $current);
        printf(
            '<ul class="tj-folders-tools"><li><a href="%s"><span><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span> E-mail po přihlášce</span></a></li></ul>',
            esc_url(admin_url('admin.php?page=' . self::TABS['potvrzeni'][1]))
        );
        $saved = get_option(self::LOGIN);
        if (is_array($saved)) {
            printf(
                '<form method="post" class="tj-disconnect" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="do" value="disconnect">%s'
                . '<button class="button-link" data-confirm="%s" title="%s"><span class="dashicons dashicons-lock" aria-hidden="true"></span> Odpojit schránku</button></form>',
                esc_url(admin_url('admin-post.php')),
                esc_attr(self::LOGIN),
                wp_nonce_field(self::LOGIN, '_wpnonce', true, false),
                esc_attr('Odpojit schránku? Uložené heslo se z webu smaže a Pošta se bude muset připojit znovu.'),
                esc_attr('Připojil(a) ' . ($saved['by'] ?? '') . ', ' . wp_date('j. n. Y', (int) ($saved['time'] ?? 0)))
            );
        }
        echo '</nav>';
    }

    /** Napsat e-mail: to chosen addresses, or one e-mail to every family of a season (ParentMail). */
    private static function renderComposeSwitch(string $current): void
    {
        $items = [
            'one' => ['Komukoli', 'dashicons-email', self::url(['napsat' => 1])],
            'rodice' => ['Všem rodičům ročníku', 'dashicons-groups', self::url(['napsat' => 'rodice'])],
        ];
        echo '<div class="tj-compose-head"><h2 class="tj-compose-title">Nový e-mail</h2><nav class="tj-segmented" aria-label="Komu psát">';
        foreach ($items as $key => [$label, $icon, $url]) {
            printf(
                '<a href="%s"%s><span class="dashicons %s" aria-hidden="true"></span>%s</a>',
                esc_url($url),
                $key === $current ? ' aria-current="page"' : '',
                esc_attr($icon),
                esc_html($label)
            );
        }
        echo '</nav></div>';
    }

    /** Own folders can be renamed and deleted; Doručené, Odeslané, Koš, Spam and Koncepty belong to the server. */
    private static function editable(array $folder): bool
    {
        return $folder['special'] === '' && strtoupper($folder['name']) !== 'INBOX';
    }

    /** @return list<array> Subfolders (at any depth) of a folder. */
    private static function children(array $folders, array $folder): array
    {
        $delimiter = (string) ($folder['delimiter'] ?? '');
        if ($delimiter === '') {
            return [];
        }

        return array_values(array_filter($folders, static fn (array $other): bool => str_starts_with($other['name'], $folder['name'] . $delimiter)));
    }

    /** "+ Nová složka" under the folders: a name and, optionally, the folder it goes into. */
    private static function renderNewFolder(array $folders, array $current): void
    {
        $parents = array_values(array_filter($folders, [self::class, 'editable']));
        usort($parents, static fn (array $a, array $b): int => strcoll($a['label'], $b['label']));
        ?>
        <details class="tj-folder-new">
            <summary><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> Nová složka</summary>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::FOLDER); ?>">
                <input type="hidden" name="do" value="create">
                <?php wp_nonce_field(self::FOLDER); ?>
                <label class="screen-reader-text" for="tj-folder-name">Název složky</label>
                <input type="text" id="tj-folder-name" name="nazev" maxlength="60" required placeholder="Název složky" autocomplete="off">
                <?php if ($parents !== []) : ?>
                    <label class="screen-reader-text" for="tj-folder-parent">Umístění</label>
                    <select id="tj-folder-parent" name="rodic">
                        <option value="">Hlavní úroveň</option>
                        <?php foreach ($parents as $parent) : ?>
                            <option value="<?php echo esc_attr($parent['name']); ?>"<?php selected($parent['name'], $current['name']); ?>>v: <?php echo esc_html($parent['label']); ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <button class="button button-small">Vytvořit</button>
            </form>
        </details>
        <?php
    }

    /** The open folder's name; for own folders also Přejmenovat and Smazat složku. */
    private static function renderFolderBar(array $folders, array $folder, int $messages): void
    {
        echo '<div class="tj-folder-bar"><h2>' . esc_html(self::folderLabel($folder)) . '</h2>';
        if (self::editable($folder)) {
            $children = self::children($folders, $folder);
            $hasTrash = self::folderBySpecial($folders, 'trash') !== null;
            $question = $messages === 0
                ? 'Smazat prázdnou složku ' . self::folderLabel($folder) . '?'
                : sprintf('Smazat složku %s? %d %s %s.', self::folderLabel($folder), $messages, Registrations::plural($messages, 'zpráva', 'zprávy', 'zpráv'), $hasTrash ? 'se přesune do Koše' : 'se smaže natrvalo');
            $name = (string) (end($folder['path']) ?: $folder['label']);
            ?>
            <details class="tj-folder-edit">
                <summary class="button button-small">Upravit složku</summary>
                <div class="tj-folder-edit-panel">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="<?php echo esc_attr(self::FOLDER); ?>">
                        <input type="hidden" name="slozka" value="<?php echo esc_attr($folder['name']); ?>">
                        <?php wp_nonce_field(self::FOLDER); ?>
                        <label for="tj-folder-rename">Název</label>
                        <input type="text" id="tj-folder-rename" name="nazev" maxlength="60" required value="<?php echo esc_attr($name); ?>" autocomplete="off">
                        <button class="button" name="do" value="rename">Přejmenovat</button>
                        <?php if ($children === []) : ?>
                            <button class="button-link button-link-delete" name="do" value="delete" formnovalidate data-confirm="<?php echo esc_attr($question); ?>">Smazat složku</button>
                        <?php else : ?>
                            <?php echo Registrations::tip('Smazat jde, až v ní nebudou podsložky.', 'Má podsložky'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                        <?php endif; ?>
                    </form>
                </div>
            </details>
            <?php
        }
        echo '</div>';
    }

    /** Create, rename or delete an own folder. */
    public function folderAction(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění.', '', ['response' => 403]);
        }
        check_admin_referer(self::FOLDER);
        $do = sanitize_key(wp_unslash((string) ($_POST['do'] ?? '')));
        $title = trim(preg_replace('/\s+/u', ' ', sanitize_text_field(wp_unslash((string) ($_POST['nazev'] ?? '')))) ?? '');
        $back = static function (string $message): never {
            wp_die(esc_html($message) . '<p><a href="javascript:history.back()">Zpět</a></p>', 'Složka', ['response' => 400]);
        };
        try {
            $client = self::connect();
            $folders = $client->folders();
            $byName = array_column($folders, null, 'name');
            $delimiter = (string) ($folders[0]['delimiter'] ?? '');
            $checkTitle = static function () use ($title, $delimiter, $back): void {
                if ($title === '' || mb_strlen($title) > 60) {
                    $back('Napište název složky (nejvýš 60 znaků).');
                }
                if ($delimiter !== '' && str_contains($title, $delimiter)) {
                    $back('Název nesmí obsahovat znak ' . $delimiter . '.');
                }
            };
            $args = [];
            switch ($do) {
                case 'create':
                    $checkTitle();
                    $parent = wp_unslash((string) ($_POST['rodic'] ?? ''));
                    if ($parent !== '' && (! isset($byName[$parent]) || ! self::editable($byName[$parent]))) {
                        $back('Nadřazená složka už neexistuje.');
                    }
                    $name = ($parent !== '' ? $parent . ($byName[$parent]['delimiter'] ?: $delimiter) : '') . ImapClient::encodeFolder($title);
                    if (isset($byName[$name])) {
                        $back('Složka s tímto názvem už existuje.');
                    }
                    $client->createFolder($name);
                    $args = ['slozka' => $name, 'tj_done' => 'folder_created'];
                    break;
                case 'rename':
                case 'delete':
                    $folder = $byName[wp_unslash((string) ($_POST['slozka'] ?? ''))] ?? null;
                    if ($folder === null || ! self::editable($folder)) {
                        $back('Tuto složku upravit nejde.');
                    }
                    if ($do === 'rename') {
                        $checkTitle();
                        $own = (string) ($folder['delimiter'] ?? '');
                        $cut = $own !== '' ? strrpos($folder['name'], $own) : false;
                        $name = ($cut === false ? '' : substr($folder['name'], 0, $cut + strlen($own))) . ImapClient::encodeFolder($title);
                        if ($name !== $folder['name']) {
                            if (isset($byName[$name])) {
                                $back('Složka s tímto názvem už existuje.');
                            }
                            $client->renameFolder($folder['name'], $name);
                        }
                        $args = ['slozka' => $name, 'tj_done' => 'folder_renamed'];
                        break;
                    }
                    if (self::children($folders, $folder) !== []) {
                        $back('Nejdřív smažte nebo přesuňte podsložky.');
                    }
                    // Messages go to Koš first, so deleting a folder never loses mail by accident.
                    $client->select($folder['name']);
                    $uids = $client->search();
                    $trash = self::folderBySpecial($folders, 'trash');
                    if ($uids !== []) {
                        $trash !== null ? $client->move($uids, $trash) : $client->delete($uids);
                    }
                    $client->select('INBOX', true);
                    $client->deleteFolder($folder['name']);
                    self::rememberUnread($client);
                    $args = ['tj_done' => 'folder_deleted', 'tj_count' => count($uids)];
                    break;
                default:
                    $back('Neznámá akce.');
            }
        } catch (ImapException $error) {
            $back($error->getMessage());
        }
        wp_safe_redirect(self::url($args));
        exit;
    }

    private static function renderList(ImapClient $client, array $folders, array $folder): void
    {
        self::renderFolderBar($folders, $folder, $client->select($folder['name'], true));
        // The search text comes by POST, so names never end up in URLs and server logs.
        $query = isset($_POST['hledat']) && check_admin_referer('tj_mail_search') ? trim(sanitize_text_field(wp_unslash((string) $_POST['hledat']))) : '';
        $filters = ['' => ['Vše', ''], 'hvezdicka' => ['S hvězdičkou', 'FLAGGED'], 'neprectene' => ['Nepřečtené', 'UNSEEN']];
        $filter = sanitize_key(wp_unslash((string) ($_GET['filtr'] ?? '')));
        $filter = isset($filters[$filter]) ? $filter : '';
        $uids = $client->search($query, $filters[$filter][1]);
        $total = count($uids);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = $query === '' ? min(max(1, absint($_GET['strana'] ?? 1)), $pages) : 1;
        $base = array_filter(['slozka' => $folder['name'], 'filtr' => $filter]);
        $shown = array_slice($uids, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $summaries = $client->summaries($shown);
        $parents = self::parents();
        $sent = $folder['special'] === 'sent' || $folder['special'] === 'drafts';
        ?>
        <form method="post" class="tj-mail-search" action="<?php echo esc_url(self::url($base)); ?>">
            <?php wp_nonce_field('tj_mail_search'); ?>
            <label class="screen-reader-text" for="tj-mail-find">Hledat v poště</label>
            <span class="tj-suggest tj-search-field">
                <input type="search" id="tj-mail-find" name="hledat" value="<?php echo esc_attr($query); ?>" placeholder="Hledat jméno, adresu nebo text" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="tj-mail-find-list">
                <span class="tj-suggest-list" id="tj-mail-find-list" role="listbox" hidden></span>
            </span>
            <button class="button">Hledat</button>
            <?php if ($query !== '') : ?>
                <a class="button-link" href="<?php echo esc_url(self::url($base)); ?>">Zrušit hledání</a>
            <?php endif; ?>
            <nav class="tj-segmented tj-mail-filters" aria-label="Filtr zpráv">
                <?php foreach ($filters as $key => [$label]) : ?>
                    <a href="<?php echo esc_url(self::url(array_filter(['slozka' => $folder['name'], 'filtr' => $key]))); ?>"<?php echo $key === $filter ? ' aria-current="true"' : ''; ?>><?php if ($key === 'hvezdicka') : ?><span class="dashicons dashicons-star-filled" aria-hidden="true"></span><?php endif; ?><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>
            <span class="tj-mail-count"><?php echo esc_html($query === '' ? sprintf('%d %s', $total, Registrations::plural($total, 'zpráva', 'zprávy', 'zpráv')) : sprintf('nalezeno %d', $total)); ?></span>
        </form>
        <?php self::searchScript(); ?>
        <?php if ($shown === []) : ?>
            <p class="tj-empty"><?php echo esc_html($query !== '' ? 'Nic nenalezeno.' : ['' => 'Složka je prázdná.', 'hvezdicka' => 'Žádná zpráva s hvězdičkou.', 'neprectene' => 'Všechno je přečtené.'][$filter]); ?></p>
            <?php
            return;
        endif;
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="tj-mail-bulk">
        <?php self::actionFields($folder, 'list', $page); ?>
        <?php // Shown only while messages are ticked, so the list stays quiet. ?>
        <div class="tj-mail-bulk" data-bulk hidden>
            <strong class="tj-mail-picked" data-picked></strong>
            <?php self::renderActions($folders, $folder, true); ?>
        </div>
        <?php if (in_array($folder['special'], ['trash', 'junk'], true)) : ?>
            <p class="tj-mail-empty-row" data-unpicked>
                <button class="button-link button-link-delete" name="do" value="empty" data-confirm="<?php echo esc_attr('Smazat natrvalo všech ' . $total . ' zpráv ve složce ' . self::folderLabel($folder) . '? Nejde to vrátit.'); ?>"><?php echo $folder['special'] === 'trash' ? 'Vysypat koš' : 'Vysypat spam'; ?></button>
            </p>
        <?php endif; ?>
        <table class="widefat tj-mail-list">
            <thead><tr>
                <td class="check-column"><input type="checkbox" aria-label="Vybrat vše" data-all></td>
                <th scope="col" class="tj-mail-star-col"><span class="screen-reader-text">Hvězdička</span></th>
                <th scope="col"><?php echo $sent ? 'Komu' : 'Od'; ?></th>
                <th scope="col">Předmět</th>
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
                    <?php $starred = in_array('\\flagged', $flags, true); ?>
                    <tr class="<?php echo $unread ? 'is-unread' : ''; ?>">
                        <th scope="row" class="check-column"><input type="checkbox" name="zpravy[]" value="<?php echo esc_attr((string) $uid); ?>" aria-label="<?php echo esc_attr('Vybrat: ' . $message->subject()); ?>"></th>
                        <td class="tj-mail-star-col"><?php self::starButton($uid, $starred); ?></td>
                        <td class="tj-mail-who"><div class="tj-who"><?php echo self::avatar($people[0] ?? null); ?><div class="tj-who-text"><a href="<?php echo esc_url($link); ?>"><?php echo esc_html(self::people($people)); ?></a><?php self::renderParent($parent, true); ?></div></div></td>
                        <td class="tj-mail-subject"><span class="tj-mail-subject-line">
                            <a href="<?php echo esc_url($link); ?>" title="<?php echo esc_attr($message->subject()); ?>"><?php echo esc_html($message->subject()); ?></a>
                            <?php if (in_array('\\answered', $flags, true)) : ?><span class="tj-mail-flag dashicons dashicons-undo" title="Zodpovězeno"></span><?php endif; ?>
                            <?php if ($message->looksLikeAttachments()) : ?><span class="tj-mail-flag dashicons dashicons-paperclip" title="Přílohy"></span><?php endif; ?>
                        </span></td>
                        <td class="tj-mail-date"><?php echo esc_html(self::date($date)); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </form>
        <?php self::actionScript(); ?>
        <?php if ($pages > 1) : ?>
            <div class="tablenav"><div class="tablenav-pages">
                <span class="displaying-num"><?php echo esc_html("Strana $page z $pages"); ?></span>
                <?php if ($page > 1) : ?><a class="button" href="<?php echo esc_url(self::url($base + ['strana' => $page - 1])); ?>">‹ Novější</a><?php endif; ?>
                <?php if ($page < $pages) : ?><a class="button" href="<?php echo esc_url(self::url($base + ['strana' => $page + 1])); ?>">Starší ›</a><?php endif; ?>
            </div></div>
        <?php endif; ?>
        <?php
    }

    /** Hidden fields of a form that posts to act(). */
    private static function actionFields(array $folder, string $back, int $page = 1): void
    {
        printf('<input type="hidden" name="action" value="%s">', esc_attr(self::ACTION));
        printf('<input type="hidden" name="slozka" value="%s">', esc_attr($folder['name']));
        printf('<input type="hidden" name="zpet" value="%s">', esc_attr($back));
        printf('<input type="hidden" name="strana" value="%d">', $page);
        wp_nonce_field(self::ACTION);
    }

    /**
     * The buttons for the selected messages (list) or the open one (detail): delete, read state, spam and move.
     * In Koš delete is for good; in Spam the button says it is not spam.
     */
    private static function renderActions(array $folders, array $folder, bool $list): void
    {
        $trash = $folder['special'] === 'trash';
        $junk = self::folderBySpecial($folders, 'junk');
        // Icon buttons in one compact group; the name is in the tooltip and for screen readers.
        $button = static function (string $do, string $icon, string $label, string $extra = ''): void {
            printf(
                '<button class="tj-icon-btn%s" name="do" value="%s" title="%s" aria-label="%s" data-needs-selection%s><span class="dashicons dashicons-%s" aria-hidden="true"></span></button>',
                in_array($do, ['trash', 'purge'], true) ? ' is-danger' : '',
                esc_attr($do),
                esc_attr($label),
                esc_attr($label),
                $extra,
                esc_attr($icon)
            );
        };
        echo '<span class="tj-toolbar">';
        if ($trash || self::folderBySpecial($folders, 'trash') === null) {
            $button('purge', 'trash', 'Smazat natrvalo', ' data-confirm="Smazat vybrané zprávy natrvalo? Nejde to vrátit."');
        } else {
            $button('trash', 'trash', 'Smazat');
        }
        if ($folder['special'] === 'junk') {
            $button('inbox', 'yes-alt', 'Není spam');
        } elseif ($junk !== null && ! in_array($folder['special'], ['sent', 'drafts', 'trash'], true)) {
            $button('junk', 'shield', 'Spam');
        }
        echo '</span><span class="tj-toolbar">';
        if ($list) {
            $button('read', 'email-alt', 'Označit jako přečtené');
        }
        $button('unread', 'marker', 'Označit jako nepřečtené');
        echo '</span>';
        $targets = array_filter($folders, static fn (array $other): bool => $other['name'] !== $folder['name'] && $other['special'] !== 'drafts');
        if ($targets !== []) {
            // Choosing a folder moves at once.
            $id = 'tj-mail-target-' . ($list ? 'list' : 'one');
            echo '<span class="tj-mail-move"><span class="dashicons dashicons-portfolio" aria-hidden="true"></span><label class="screen-reader-text" for="' . $id . '">Přesunout do složky</label>';
            echo '<select name="cil" id="' . $id . '" data-move><option value="">Přesunout do…</option>';
            foreach ($targets as $target) {
                printf('<option value="%s">%s</option>', esc_attr($target['name']), esc_html(self::folderLabel($target)));
            }
            echo '</select><button class="screen-reader-text" name="do" value="move" data-needs-selection data-needs-target data-move-button>Přesunout</button></span>';
        }
    }

    private static function starButton(int $uid, bool $starred): void
    {
        printf(
            '<button class="tj-star%s" name="do" value="%s:%d" title="%s" aria-label="%s"><span class="dashicons dashicons-star-%s"></span></button>',
            $starred ? ' is-on' : '',
            $starred ? 'unstar' : 'star',
            $uid,
            $starred ? 'Odebrat hvězdičku' : 'Označit hvězdičkou',
            $starred ? 'Odebrat hvězdičku' : 'Označit hvězdičkou',
            $starred ? 'filled' : 'empty'
        );
    }

    /** Suggestions under the search box: this season's parents (name, e-mail, children); picking one searches for the address. */
    private static function searchScript(): void
    {
        $people = [];
        foreach (self::parents() as $email => $info) {
            $people[] = ['email' => strtolower((string) $email), 'name' => $info['name'], 'children' => $info['children']];
        }
        if ($people === []) {
            return;
        }
        ?>
        <script>
            (() => {
                const people = <?php echo wp_json_encode($people, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
                const input = document.getElementById('tj-mail-find');
                const box = input.closest('.tj-suggest');
                const list = box.querySelector('.tj-suggest-list');
                let items = [];
                let active = -1;
                const el = (tag, text) => { const node = document.createElement(tag); node.textContent = text; return node; };
                const close = () => { list.hidden = true; active = -1; input.setAttribute('aria-expanded', 'false'); };
                const mark = (index) => {
                    active = index;
                    Array.from(list.children).forEach((item, i) => item.setAttribute('aria-selected', String(i === index)));
                    list.children[index]?.scrollIntoView({ block: 'nearest' });
                };
                const pick = (person) => { input.value = person.email; close(); input.form.requestSubmit(); };
                const open = () => {
                    const query = input.value.trim().toLowerCase();
                    if (query.length < 2) return close();
                    items = people.filter((person) => (person.email + ' ' + person.name + ' ' + person.children).toLowerCase().includes(query)).slice(0, 40);
                    if (!items.length) return close();
                    list.replaceChildren(...items.map((person, i) => {
                        const item = el('span', '');
                        item.setAttribute('role', 'option');
                        item.dataset.i = String(i);
                        item.append(el('strong', person.name.trim() || person.email), el('span', person.email), el('small', person.children));
                        return item;
                    }));
                    list.hidden = false;
                    input.setAttribute('aria-expanded', 'true');
                };
                input.addEventListener('input', open);
                input.addEventListener('blur', () => setTimeout(close, 120));
                input.addEventListener('keydown', (event) => {
                    if (list.hidden) return;
                    if (event.key === 'ArrowDown') { mark(Math.min(active + 1, items.length - 1)); event.preventDefault(); }
                    else if (event.key === 'ArrowUp') { mark(Math.max(active - 1, 0)); event.preventDefault(); }
                    else if (event.key === 'Enter' && active >= 0) { pick(items[active]); event.preventDefault(); }
                    else if (event.key === 'Escape') { close(); event.preventDefault(); }
                });
                list.addEventListener('mousedown', (event) => {
                    const item = event.target.closest('[data-i]');
                    if (!item) return;
                    event.preventDefault();
                    pick(items[Number(item.dataset.i)]);
                });
            })();
        </script>
        <?php
    }

    /** Select all, buttons that need a selection or a target folder, and confirmations. */
    private static function actionScript(): void
    {
        ?>
        <script>
            (() => {
                document.querySelectorAll('form[action$="admin-post.php"]').forEach((form) => {
                    if (!form.querySelector('[name=action][value=<?php echo esc_js(self::ACTION); ?>]')) return;
                    const boxes = () => Array.from(form.querySelectorAll('input[name="zpravy[]"]'));
                    const all = form.querySelector('[data-all]');
                    const target = form.querySelector('[name=cil]');
                    const bulk = form.querySelector('[data-bulk]');
                    const update = () => {
                        const ticked = boxes().filter((box) => box.checked).length;
                        const picked = ticked > 0 || boxes().some((box) => box.type === 'hidden');
                        if (bulk) {
                            bulk.hidden = ticked === 0;
                            const label = bulk.querySelector('[data-picked]');
                            if (label) label.textContent = 'Vybráno ' + ticked;
                            form.querySelectorAll('[data-unpicked]').forEach((row) => { row.hidden = ticked > 0; });
                        }
                        form.querySelectorAll('[data-needs-selection]').forEach((button) => {
                            button.disabled = !picked || (button.hasAttribute('data-needs-target') && !target?.value);
                        });
                        if (all) all.checked = boxes().length > 0 && boxes().every((box) => box.checked);
                    };
                    all?.addEventListener('change', () => { boxes().forEach((box) => { box.checked = all.checked; }); update(); });
                    form.querySelector('[data-move]')?.addEventListener('change', () => {
                        update();
                        const button = form.querySelector('[data-move-button]');
                        if (target?.value && button && !button.disabled) form.requestSubmit(button);
                    });
                    form.addEventListener('change', update);
                    update();
                });
            })();
        </script>
        <?php
    }

    /** Delete, mark, star, spam, move or empty: what the buttons of the list and the detail do. */
    public function act(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění.', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $folderName = wp_unslash((string) ($_POST['slozka'] ?? 'INBOX'));
        $uids = array_values(array_filter(array_map('absint', (array) ($_POST['zpravy'] ?? []))));
        $do = sanitize_text_field(wp_unslash((string) ($_POST['do'] ?? '')));
        if (preg_match('/^(star|unstar):(\d+)$/', $do, $match)) {
            $do = $match[1];
            $uids = [(int) $match[2]];
        }
        $back = sanitize_key(wp_unslash((string) ($_POST['zpet'] ?? 'list')));
        $page = max(1, absint($_POST['strana'] ?? 1));
        try {
            $client = self::connect();
            $folders = $client->folders();
            if (! in_array($folderName, array_column($folders, 'name'), true)) {
                wp_die('Složka už na serveru není.');
            }
            $current = self::folder(array_values(array_filter($folders, static fn (array $folder): bool => $folder['name'] === $folderName)));
            $client->select($folderName);
            $count = count($uids);
            $target = null;
            switch ($do) {
                case 'read':
                case 'unread':
                    $client->flag($uids, '\\Seen', $do === 'read');
                    break;
                case 'star':
                case 'unstar':
                    $client->flag($uids, '\\Flagged', $do === 'star');
                    break;
                case 'trash':
                    $target = self::folderBySpecial($folders, 'trash');
                    $target === null || $current['special'] === 'trash' ? $client->delete($uids) : $client->move($uids, $target);
                    break;
                case 'purge':
                    $client->delete($uids);
                    break;
                case 'junk':
                    $target = self::folderBySpecial($folders, 'junk');
                    break;
                case 'inbox':
                    $target = 'INBOX';
                    break;
                case 'move':
                    $requested = wp_unslash((string) ($_POST['cil'] ?? ''));
                    $target = in_array($requested, array_column($folders, 'name'), true) && $requested !== $folderName ? $requested : null;
                    break;
                case 'empty':
                    if (! in_array($current['special'], ['trash', 'junk'], true)) {
                        wp_die('Vysypat jde jen Koš a Spam.');
                    }
                    $count = count($client->search());
                    $client->deleteAll();
                    break;
                default:
                    wp_die('Neznámá akce.');
            }
            if (in_array($do, ['junk', 'inbox', 'move'], true)) {
                if ($target === null) {
                    wp_die('Vyberte složku, kam zprávy přesunout.');
                }
                $client->move($uids, $target);
            }
            self::rememberUnread($client);
        } catch (ImapException $error) {
            wp_die(esc_html($error->getMessage()));
        }

        // Star keeps the open message; everything else returns to the list, where the change shows.
        $args = ['slozka' => $folderName, 'tj_done' => $do, 'tj_count' => $count];
        if ($back === 'message' && in_array($do, ['star', 'unstar'], true)) {
            $args['zprava'] = $uids[0];
            unset($args['tj_done']);
        } elseif ($page > 1) {
            $args['strana'] = $page;
        }
        if ($do === 'move' || $do === 'junk' || $do === 'inbox') {
            $args['tj_target'] = $target;
        }
        wp_safe_redirect(self::url($args));
        exit;
    }

    private static function renderMessage(ImapClient $client, array $folders, array $folder, int $uid): void
    {
        // Opening a message marks it as read (explicitly: not every server does it on fetch), everywhere.
        $client->select($folder['name']);
        $fetched = $client->message($uid, true);
        if ($fetched === null) {
            echo '<div class="notice notice-warning inline"><p>Zpráva už ve složce není.</p></div>';
            return;
        }
        if (! in_array('\\seen', array_map('strtolower', $fetched['flags']), true)) {
            $client->flag($uid, '\\Seen');
            self::rememberUnread($client);
        }
        $message = MimeMessage::parse($fetched['raw']);
        // Newer and older neighbours for the ‹ › buttons (UIDs grow with arrival).
        $all = $client->search();
        $position = array_search($uid, $all, true);
        $newer = $position !== false && $position > 0 ? $all[$position - 1] : null;
        $older = $position !== false && isset($all[$position + 1]) ? $all[$position + 1] : null;
        $parent = self::parentFor(array_merge($message->addresses('from'), $message->addresses('to'), $message->addresses('cc'), $message->addresses('reply-to')), self::parents(), self::ownAddress());
        $back = self::url(['slozka' => $folder['name']]);
        ?>
        <p class="tj-mail-back"><a class="tj-back" href="<?php echo esc_url($back); ?>"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span><?php echo esc_html(self::folderLabel($folder)); ?></a></p>
        <div class="tj-card tj-mail-head">
            <h2><?php echo esc_html($message->subject()); ?></h2>
            <div class="tj-mail-from"><?php echo self::avatar($message->addresses('from')[0] ?? null); ?><div>
            <dl>
                <dt>Od</dt><dd><?php echo esc_html(self::people($message->addresses('from'), true)); ?></dd>
                <dt>Komu</dt><dd><?php echo esc_html(self::people($message->addresses('to'), true)); ?></dd>
                <?php if ($message->addresses('cc') !== []) : ?>
                    <dt>Kopie</dt><dd><?php echo esc_html(self::people($message->addresses('cc'), true)); ?></dd>
                <?php endif; ?>
                <dt>Datum</dt><dd><?php echo esc_html($message->date()?->format('j. n. Y H:i') ?? ''); ?></dd>
            </dl>
            </div></div>
            <?php self::renderParent($parent, false); ?>
            <?php $others = array_filter(array_merge($message->addresses('to'), $message->addresses('cc')), static fn (array $person): bool => $person['email'] !== self::ownAddress()); ?>
            <p class="tj-mail-actions">
                <a class="button button-primary" href="<?php echo esc_url(self::url(['slozka' => $folder['name'], 'odpovedet' => $uid])); ?>"><span class="dashicons dashicons-undo" aria-hidden="true"></span> Odpovědět</a>
                <?php if (count($others) > 0 && count($others) + count($message->addresses('from')) > 1) : ?>
                    <a class="button" href="<?php echo esc_url(self::url(['slozka' => $folder['name'], 'odpovedet' => $uid, 'vsem' => 1])); ?>"><span class="dashicons dashicons-groups" aria-hidden="true"></span> Odpovědět všem</a>
                <?php endif; ?>
                <a class="button" href="<?php echo esc_url(self::url(['slozka' => $folder['name'], 'preposlat' => $uid])); ?>"><span class="dashicons dashicons-redo" aria-hidden="true"></span> Přeposlat</a>
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="tj-mail-bulk tj-mail-one">
                <?php self::actionFields($folder, 'message'); ?>
                <input type="hidden" name="zpravy[]" value="<?php echo esc_attr((string) $uid); ?>">
                <?php self::starButton($uid, in_array('\\flagged', array_map('strtolower', $fetched['flags']), true)); ?>
                <?php self::renderActions($folders, $folder, false); ?>
                <?php if ($newer !== null || $older !== null) : ?>
                    <span class="tj-push tj-mail-nav">
                        <?php if ($newer !== null) : ?><a class="tj-icon-btn" href="<?php echo esc_url(self::url(['slozka' => $folder['name'], 'zprava' => $newer])); ?>" title="Novější zpráva" aria-label="Novější zpráva"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span></a><?php endif; ?>
                        <?php if ($older !== null) : ?><a class="tj-icon-btn" href="<?php echo esc_url(self::url(['slozka' => $folder['name'], 'zprava' => $older])); ?>" title="Starší zpráva" aria-label="Starší zpráva"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></a><?php endif; ?>
                    </span>
                <?php endif; ?>
            </form>
            <?php self::actionScript(); ?>
        </div>
        <?php
        $attachments = self::visibleAttachments($message);
        if ($attachments !== []) {
            echo '<ul class="tj-mail-files">';
            foreach ($attachments as $file) {
                $url = wp_nonce_url(add_query_arg(['action' => self::FILE, 'slozka' => rawurlencode($folder['name']), 'zprava' => $uid, 'cast' => $file['index']], admin_url('admin-post.php')), self::FILE);
                $opens = self::viewable($file['type']) !== null;
                printf(
                    '<li><a class="button" href="%s"%s title="%s"><span class="dashicons dashicons-%s"></span> %s</a> <span>%s</span></li>',
                    esc_url($url),
                    $opens ? ' target="_blank" rel="noopener"' : '',
                    esc_attr($opens ? 'Otevřít v nové záložce' : 'Stáhnout'),
                    $opens ? 'visibility' : 'download',
                    esc_html($file['name']),
                    esc_html(size_format($file['size']))
                );
            }
            echo '</ul>';
        }
        if (trim($message->html) !== '') {
            // The whole e-mail at once, pictures included: the frame grows to its content (it may be read
            // from here because it is same-origin; without allow-scripts nothing inside can run).
            printf(
                '<iframe class="tj-mail-body" title="Text zprávy" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" srcdoc="%s" data-fit></iframe>',
                htmlspecialchars(self::document($message, true), ENT_QUOTES, 'UTF-8', true)
            );
            ?>
            <script>
                (() => {
                    const frame = document.querySelector('.tj-mail-body[data-fit]');
                    const fit = () => {
                        const page = frame.contentDocument?.documentElement;
                        if (page) {
                            // The height of the content itself (scrollHeight never drops below the frame's own height).
                            frame.style.height = Math.ceil(page.getBoundingClientRect().height) + 2 + 'px';
                        }
                    };
                    frame.addEventListener('load', () => {
                        fit();
                        frame.contentDocument?.querySelectorAll('img').forEach((image) => image.addEventListener('load', fit));
                        new ResizeObserver(fit).observe(frame.contentDocument.documentElement);
                    });
                    window.addEventListener('resize', fit);
                })();
            </script>
            <?php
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

    /**
     * Who gets a reply (to everyone) and what the subject says.
     *
     * @return array{to: list<string>, cc: list<string>, subject: string}
     */
    public static function answer(MimeMessage $original, string $mode, string $own): array
    {
        if ($mode === 'forward') {
            return ['to' => [], 'cc' => [], 'subject' => preg_match('/^\s*fwd?\s*:/i', $original->subject()) ? $original->subject() : 'Fwd: ' . $original->subject()];
        }
        $to = array_values(array_unique(array_column(self::replyTo($original, $own), 'email')));
        $cc = [];
        if ($mode === 'all') {
            foreach (array_merge($original->addresses('to'), $original->addresses('cc')) as $person) {
                if ($person['email'] !== $own && ! in_array($person['email'], $to, true) && ! in_array($person['email'], $cc, true)) {
                    $cc[] = $person['email'];
                }
            }
        }
        $subject = preg_match('/^\s*(re|odp|aw)\s*:/i', $original->subject()) ? $original->subject() : 'Re: ' . $original->subject();

        return ['to' => $to, 'cc' => $cc, 'subject' => $subject];
    }

    private static function renderCompose(ImapClient $client, array $folders, array $folder, int $reply, string $mode = 'new'): void
    {
        $original = null;
        $to = '';
        $cc = '';
        $subject = '';
        $originalFiles = [];
        if ($reply > 0) {
            $client->select($folder['name'], true);
            $fetched = $client->message($reply, true);
            if ($fetched === null) {
                echo '<div class="notice notice-warning inline"><p>Původní zpráva už ve složce není.</p></div>';
                return;
            }
            $original = MimeMessage::parse($fetched['raw']);
            $answer = self::answer($original, $mode, self::ownAddress());
            $to = implode(', ', $answer['to']);
            $cc = implode(', ', $answer['cc']);
            $subject = $answer['subject'];
            $originalFiles = $mode === 'forward' ? self::visibleAttachments($original) : [];
        }
        if ($original === null && isset($_POST['komu'], $_POST['_tj_to']) && wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_POST['_tj_to'])), self::WRITE_TO)) {
            $to = implode(', ', array_filter(array_map('sanitize_email', explode(',', wp_unslash((string) $_POST['komu']))), 'is_email'));
        }
        $parents = self::parents();
        $parent = match (true) {
            $mode === 'forward' => null,
            $original !== null => self::parentFor(self::replyTo($original, self::ownAddress()), $parents, self::ownAddress()),
            // Napsat from Seznam dětí: the parent's card with children and phone, as with a reply.
            $to !== '' => self::parentFor(array_map(static fn (string $email): array => ['name' => '', 'email' => trim($email)], explode(',', $to)), $parents, self::ownAddress()),
            default => null,
        };
        $limit = min(self::MAX_FILES, wp_max_upload_size());
        $titles = ['new' => 'Nový e-mail', 'reply' => 'Odpověď', 'all' => 'Odpověď všem', 'forward' => 'Přeposlat'];
        if ($mode === 'new') {
            self::renderComposeSwitch('one');
        } else {
            echo '<h2 class="tj-compose-title">' . esc_html($titles[$mode] ?? 'Nový e-mail') . '</h2>';
        }
        ?>
        <?php if (! self::live()) : ?>
            <div class="notice notice-info inline"><p>Mimo produkci se e-mail neodešle, jen se vyzkouší formulář.</p></div>
        <?php endif; ?>
        <div class="tj-mail-tool">
            <form method="post" class="tj-card" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="tj-mail-compose">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::SEND); ?>">
                <input type="hidden" name="slozka" value="<?php echo esc_attr($folder['name']); ?>">
                <input type="hidden" name="odpoved" value="<?php echo esc_attr((string) $reply); ?>">
                <input type="hidden" name="rezim" value="<?php echo esc_attr($mode); ?>">
                <?php wp_nonce_field(self::SEND); ?>
                <p>
                    <label for="tj-mail-to">Komu <?php echo Registrations::tip('Víc adres oddělte čárkou. Při psaní se nabízí rodiče z ročníku ' . Season::current()->year() . '.'); // phpcs:ignore WordPress.Security.EscapeOutput ?></label>
                    <span class="tj-suggest">
                        <input type="email" multiple required class="large-text" id="tj-mail-to" name="komu" value="<?php echo esc_attr($to); ?>" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="tj-mail-to-list">
                        <span class="tj-suggest-list" id="tj-mail-to-list" role="listbox" hidden></span>
                    </span>
                </p>
                <?php // Cards of every parent among Komu and Kopie; the script redraws them as the addresses change. ?>
                <div class="tj-mail-parent-cards" data-parent-cards data-year="<?php echo esc_attr((string) Season::current()->year()); ?>" data-list="<?php echo esc_url(admin_url('admin.php?page=' . Registrations::MENU)); ?>" aria-live="polite"><?php self::renderParent($parent, false); ?></div>
                <p>
                    <label for="tj-mail-cc">Kopie</label>
                    <span class="tj-suggest">
                        <input type="email" multiple class="large-text" id="tj-mail-cc" name="kopie" value="<?php echo esc_attr($cc); ?>" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="tj-mail-cc-list">
                        <span class="tj-suggest-list" id="tj-mail-cc-list" role="listbox" hidden></span>
                    </span>
                </p>
                <script type="application/json" id="tj-mail-parents-data"><?php echo wp_json_encode(array_map(static fn (string $email, array $info): array => ['email' => strtolower((string) $email), 'name' => $info['name'], 'phone' => $info['phone'], 'children' => $info['children']], array_keys($parents), array_values($parents)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?></script>
                <p>
                    <label for="tj-mail-subject">Předmět</label>
                    <input type="text" required class="large-text" id="tj-mail-subject" name="predmet" value="<?php echo esc_attr($subject); ?>">
                </p>
                <p>
                    <label for="tj-mail-text">Text <?php echo Registrations::tip('Odstavce oddělte prázdným řádkem, odkazy a e-maily se samy udělají klikací. Zpráva odejde v šabloně webu s logem a patičkou.'); // phpcs:ignore WordPress.Security.EscapeOutput ?></label>
                    <textarea class="large-text" rows="12" id="tj-mail-text" name="text" required><?php echo esc_textarea(self::SIGNATURE); ?></textarea>
                </p>
                <?php if ($original !== null) : ?>
                    <p class="tj-check"><input type="checkbox" id="tj-mail-quote" name="citovat" value="1" checked> <label for="tj-mail-quote"><?php echo $mode === 'forward' ? 'Připojit přeposílanou zprávu' : 'Připojit pod odpověď původní zprávu'; ?></label></p>
                <?php endif; ?>
                <?php if ($originalFiles !== []) : ?>
                    <p class="tj-check"><input type="checkbox" id="tj-mail-original-files" name="puvodni_prilohy" value="1" checked> <label for="tj-mail-original-files"><?php echo esc_html('Přeposlat i přílohy: ' . implode(', ', array_column($originalFiles, 'name'))); ?></label></p>
                <?php endif; ?>
                <p class="tj-check">
                    <input type="hidden" name="sablona" value="0">
                    <input type="checkbox" id="tj-mail-template" name="sablona" value="1"<?php checked(self::useTemplate()); ?>>
                    <label for="tj-mail-template">V šabloně webu</label>
                    <?php echo Registrations::tip('Logo, barevný proužek a patička webu. Bez šablony odejde obyčejný e-mail jen s textem. Volba se pamatuje pro příště.'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                </p>
                <p>
                    <label for="tj-mail-files">Přílohy <?php echo Registrations::tip('Dohromady nejvýš ' . size_format($limit) . '. Velké soubory pošlete jako odkaz.'); // phpcs:ignore WordPress.Security.EscapeOutput ?></label>
                    <input type="file" multiple id="tj-mail-files" name="prilohy[]" data-limit="<?php echo esc_attr((string) $limit); ?>">
                    <span class="tj-unknown" data-files-warning hidden></span>
                </p>
                <div class="tj-actions">
                    <button type="submit" class="button button-primary">Odeslat</button>
                    <button type="button" class="button" data-preview><span class="dashicons dashicons-visibility" aria-hidden="true"></span> Náhled</button>
                    <a class="button-link tj-push" href="<?php echo esc_url($original === null ? self::url(['slozka' => $folder['name']]) : self::url(['slozka' => $folder['name'], 'zprava' => $reply])); ?>">Zrušit</a>
                </div>
            </form>
            <dialog class="tj-preview-dialog" aria-label="Náhled e-mailu">
                <div class="tj-preview-dialog-head">
                    <div><strong>Náhled</strong> <span class="description" data-preview-note role="status"></span></div>
                    <button type="button" class="tj-preview-close" data-preview-close aria-label="Zavřít náhled"><span class="dashicons dashicons-no-alt"></span></button>
                </div>
                <iframe title="Náhled e-mailu" sandbox="allow-same-origin"></iframe>
            </dialog>
        </div>
        <script>
            (() => {
                const form = document.getElementById('tj-mail-compose');
                const dialog = document.querySelector('.tj-preview-dialog');
                const frame = dialog.querySelector('iframe');
                const note = dialog.querySelector('[data-preview-note]');
                dialog.querySelector('[data-preview-close]').addEventListener('click', () => dialog.close());
                dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
                const people = JSON.parse(document.getElementById('tj-mail-parents-data').textContent || '[]');
                const byEmail = new Map(people.map((person) => [person.email, person]));
                const addresses = (value) => value.split(',').map((part) => part.trim().toLowerCase()).filter(Boolean);
                const to = document.getElementById('tj-mail-to');
                const cc = document.getElementById('tj-mail-cc');
                const cards = form.querySelector('[data-parent-cards]');
                const el = (tag, text, attrs = {}) => {
                    const node = document.createElement(tag);
                    if (text !== undefined) node.textContent = text;
                    Object.entries(attrs).forEach(([key, value]) => node.setAttribute(key, value));
                    return node;
                };
                // One card per parent among the addresses, in their order; nothing for other addresses.
                const drawCards = () => {
                    const shown = new Set();
                    const boxes = [];
                    [...addresses(to.value), ...addresses(cc.value)].forEach((email) => {
                        const person = byEmail.get(email);
                        if (!person || shown.has(email)) return;
                        shown.add(email);
                        const box = el('div', undefined, { class: 'tj-mail-parent-box' });
                        box.append(el('strong', 'Rodič z ročníku ' + cards.dataset.year + ':'), ' ' + (person.name.trim() || person.email));
                        if (person.phone) box.append(' · tel. ', el('a', person.phone, { class: 'tj-phone', href: 'tel:' + person.phone.replace(/[^\d+]/g, '') }));
                        box.append(' · děti: ' + person.children + ' · ', el('a', 'Seznam dětí', { href: cards.dataset.list }));
                        boxes.push(box);
                    });
                    cards.replaceChildren(...boxes);
                };
                // Suggestions of this season's parents for the address being typed (after the last comma).
                const suggest = (input) => {
                    const box = input.closest('.tj-suggest');
                    const list = box.querySelector('.tj-suggest-list');
                    let items = [];
                    let active = -1;
                    const typed = () => input.value.split(',').pop().trim().toLowerCase();
                    const close = () => {
                        list.hidden = true;
                        active = -1;
                        input.setAttribute('aria-expanded', 'false');
                        input.removeAttribute('aria-activedescendant');
                    };
                    const mark = (index) => {
                        active = index;
                        list.querySelectorAll('[role="option"]').forEach((item, i) => item.setAttribute('aria-selected', String(i === index)));
                        const current = list.children[index];
                        if (current) {
                            current.scrollIntoView({ block: 'nearest' });
                            input.setAttribute('aria-activedescendant', current.id);
                        }
                    };
                    const pick = (person) => {
                        const parts = input.value.split(',').map((part) => part.trim()).filter(Boolean);
                        if (typed() !== '') parts.pop();
                        parts.push(person.email);
                        input.value = parts.join(', ') + ', ';
                        close();
                        input.focus();
                        drawCards();
                    };
                    const open = () => {
                        const query = typed();
                        const taken = new Set(addresses(input.value));
                        items = people.filter((person) => !taken.has(person.email) && (query === '' || (person.email + ' ' + person.name + ' ' + person.children).toLowerCase().includes(query))).slice(0, 60);
                        if (items.length === 0) return close();
                        list.replaceChildren(...items.map((person, i) => {
                            const item = el('span', undefined, { role: 'option', id: list.id + '-' + i, 'data-i': String(i), 'aria-selected': 'false' });
                            item.append(el('strong', person.name.trim() || person.email), el('span', person.email), el('small', person.children));
                            return item;
                        }));
                        list.hidden = false;
                        input.setAttribute('aria-expanded', 'true');
                        // Opens upwards when there is no room below the field.
                        const rect = input.getBoundingClientRect();
                        box.classList.toggle('is-up', window.innerHeight - rect.bottom < 280 && rect.top > window.innerHeight - rect.bottom);
                        list.scrollTop = 0;
                    };
                    input.addEventListener('input', open);
                    input.addEventListener('focus', open);
                    input.addEventListener('blur', () => setTimeout(close, 120));
                    input.addEventListener('keydown', (event) => {
                        if (list.hidden) {
                            if (event.key === 'ArrowDown') { open(); mark(0); event.preventDefault(); }
                            return;
                        }
                        if (event.key === 'ArrowDown') { mark(Math.min(active + 1, items.length - 1)); event.preventDefault(); }
                        else if (event.key === 'ArrowUp') { mark(Math.max(active - 1, 0)); event.preventDefault(); }
                        else if (event.key === 'Enter' && active >= 0) { pick(items[active]); event.preventDefault(); }
                        else if (event.key === 'Escape') { close(); event.preventDefault(); }
                    });
                    list.addEventListener('mousedown', (event) => {
                        const item = event.target.closest('[data-i]');
                        if (!item) return;
                        event.preventDefault();
                        pick(items[Number(item.dataset.i)]);
                    });
                };
                if (people.length) {
                    suggest(to);
                    suggest(cc);
                }
                to.addEventListener('input', drawCards);
                cc.addEventListener('input', drawCards);
                drawCards();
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
                    warning.hidden = true;
                });
                const previewButton = form.querySelector('[data-preview]');
                previewButton.addEventListener('click', async () => {
                    // Always what is written now: the dialog opens at once and fills when the server answers.
                    const data = new FormData(form);
                    data.delete('prilohy[]');
                    data.set('action', <?php echo wp_json_encode(self::PREVIEW); ?>);
                    data.set('_ajax_nonce', <?php echo wp_json_encode(wp_create_nonce(self::PREVIEW)); ?>);
                    frame.srcdoc = '';
                    frame.classList.add('is-loading');
                    note.textContent = 'Načítám…';
                    note.style.color = '';
                    dialog.showModal();
                    const json = await fetch(ajaxurl, { method: 'POST', body: data, credentials: 'same-origin' })
                        .then((response) => response.json())
                        .catch(() => null);
                    frame.classList.remove('is-loading');
                    if (!json?.success) {
                        note.textContent = 'Náhled se nepodařilo načíst. Zkuste to znovu.';
                        note.style.color = '#b32d2e';
                        return;
                    }
                    const names = Array.from(files.files).map((file) => file.name);
                    note.textContent = names.length ? 'Přílohy: ' + names.join(', ') : '';
                    frame.srcdoc = json.data.html;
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
                $original = $fetched === null ? null : MimeMessage::parse($fetched['raw']);
                $quote = $original === null ? '' : (($_POST['rezim'] ?? '') === 'forward' ? self::forwardQuote($original) : self::quote($original));
            } catch (ImapException) {
                $quote = '';
            }
        }
        $body = MailLayout::textToHtml(wp_unslash((string) ($_POST['text'] ?? ''))) . $quote;
        wp_send_json_success(['html' => self::templateChosen() ? MailLayout::wrap($body) : MailLayout::plain($body)]);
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
        $forward = ($_POST['rezim'] ?? '') === 'forward';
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
            if ($forward && $original !== null && ! empty($_POST['puvodni_prilohy'])) {
                $files = array_merge($files, self::originalFiles($original, $files));
            }
            $quote = $original === null || empty($_POST['citovat']) ? '' : ($forward ? self::forwardQuote($original) : self::quote($original));
            $html = MailLayout::textToHtml($text) . $quote;
            $template = self::templateChosen();
            update_user_meta(get_current_user_id(), self::TEMPLATE, $template ? '1' : '0');
            $wrapped = $template ? MailLayout::wrap($html) : MailLayout::plain($html);
            $from = Season::current()->contactEmail();
            $messageId = '<' . gmdate('YmdHis') . '.' . bin2hex(random_bytes(6)) . '@' . (wp_parse_url(home_url(), PHP_URL_HOST) ?: 'taborovajizda.cz') . '>';
            $headers = ["From: Táborová jízda <$from>", 'Content-Type: text/html; charset=UTF-8'];
            foreach ($cc as $address) {
                $headers[] = "Cc: $address";
            }
            $inReplyTo = $original === null || $forward ? '' : trim($original->headers['message-id'][0] ?? '');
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
                    if ($original !== null && ! $forward) {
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

    /**
     * The type to show an attachment with in the browser, or null to download it. Only PDFs and raster
     * pictures, judged by their first bytes too (a mislabelled HTML file never opens in the admin's origin).
     */
    private static function viewable(string $type, ?string $data = null): ?string
    {
        $type = strtolower($type);
        $signatures = ['application/pdf' => '%PDF', 'image/png' => "\x89PNG", 'image/jpeg' => "\xFF\xD8\xFF", 'image/gif' => 'GIF8', 'image/webp' => 'RIFF'];
        if ($type === 'image/jpg' || $type === 'image/pjpeg') {
            $type = 'image/jpeg';
        }
        if ($type === 'application/octet-stream' && $data !== null && str_starts_with($data, '%PDF')) {
            $type = 'application/pdf';
        }
        if (! isset($signatures[$type])) {
            return null;
        }

        return $data === null || str_starts_with($data, $signatures[$type]) ? $type : null;
    }

    /** One attachment of a message: PDFs and photos open in the browser, everything else downloads. */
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
        // PDFs and photos open in the browser; anything else (scripts, HTML, SVG…) only downloads.
        $viewable = self::viewable($file['type'], $file['data']);
        header('Content-Type: ' . ($viewable ?? 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . strlen($file['data']));
        $ascii = (string) preg_replace('/[^A-Za-z0-9._-]+/', '_', remove_accents($file['name']));
        header('Content-Disposition: ' . ($viewable !== null ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($file['name']));
        echo $file['data']; // phpcs:ignore WordPress.Security.EscapeOutput -- file download
        exit;
    }

    /** The forwarded message under the text: its headers, then its text. */
    public static function forwardQuote(MimeMessage $original): string
    {
        $date = $original->date();
        $lines = [
            'Od: ' . self::people($original->addresses('from'), true),
            'Datum: ' . ($date === null ? '' : $date->format('j. n. Y H:i')),
            'Předmět: ' . $original->subject(),
            'Komu: ' . self::people($original->addresses('to'), true),
        ];
        $text = $original->plainText();
        if (strlen($text) > 40000) {
            $text = (string) @iconv('UTF-8', 'UTF-8//IGNORE', substr($text, 0, 40000)) . ' …';
        }

        return '<p style="margin:28px 0 8px;font-size:14px;color:' . MailLayout::MUTED . '">---------- Přeposlaná zpráva ----------<br>'
            . implode('<br>', array_map(static fn (string $line): string => htmlspecialchars($line, ENT_QUOTES, 'UTF-8'), $lines)) . '</p>'
            . '<div style="font-size:14px;color:' . MailLayout::MUTED . '">' . MailLayout::textToHtml($text) . '</div>';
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

        return '<p style="margin:28px 0 8px;font-size:14px;color:' . MailLayout::MUTED . '">' . htmlspecialchars($intro, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<blockquote style="margin:0;padding:0 0 0 14px;border-left:3px solid ' . MailLayout::RULE . ';color:' . MailLayout::MUTED . ';font-size:14px">' . MailLayout::textToHtml($text) . '</blockquote>';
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
            printf('<span class="tj-mail-parent" title="Rodič z ročníku %s">%s%s</span>', esc_attr((string) Season::current()->year()), esc_html('rodič: ' . $parent['children']), $phone === '' ? '' : ' · ' . $phone);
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
    /** A round badge with the person's initials, its colour from the address (the same person, the same colour). */
    private static function avatar(?array $person): string
    {
        $name = trim((string) ($person['name'] ?? '')) ?: (string) strtok((string) ($person['email'] ?? '?'), '@');
        $words = preg_split('/[\s._-]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
        $first = static fn (string $word): string => (string) preg_replace('/^(.).*$/us', '$1', $word);
        $initials = $first($words[0]) . (count($words) > 1 ? $first((string) end($words)) : '');
        $hue = hexdec(substr(md5(strtolower((string) ($person['email'] ?? $name))), 0, 4)) % 360;

        return sprintf('<span class="tj-avatar" style="--tj-hue:%d" aria-hidden="true">%s</span>', $hue, esc_html(function_exists('mb_strtoupper') ? mb_strtoupper($initials) : strtoupper($initials)));
    }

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
        return strtolower(Season::current()->contactEmail());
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
                $folder = self::tempFolder();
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

    /**
     * The files of a forwarded message, written next to the uploads so they go along.
     *
     * @param list<array{name: string, path: string}> $uploaded
     * @return list<array{name: string, path: string}>
     */
    private static function originalFiles(MimeMessage $original, array $uploaded): array
    {
        $total = array_sum(array_map(static fn (array $file): int => (int) filesize($file['path']), $uploaded));
        $folder = $uploaded === [] ? self::tempFolder() : dirname($uploaded[0]['path']);
        $files = [];
        foreach (self::visibleAttachments($original) as $attachment) {
            $total += $attachment['size'];
            if ($total > self::MAX_FILES) {
                self::fail('Přílohy jsou dohromady větší než ' . size_format(self::MAX_FILES) . '. Přepošlete zprávu bez příloh.', array_merge($uploaded, $files));
            }
            $name = sanitize_file_name($attachment['name']) ?: 'priloha';
            $path = $folder . '/' . $name;
            for ($i = 2; file_exists($path); ++$i) {
                $path = $folder . '/' . $i . '-' . $name;
            }
            file_put_contents($path, $attachment['data']);
            $files[] = ['name' => basename($path), 'path' => $path];
        }

        return $files;
    }

    private static function tempFolder(): string
    {
        $folder = trailingslashit(get_temp_dir()) . 'tj-mail-' . wp_generate_password(16, false);
        wp_mkdir_p($folder);

        return $folder;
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
            'trash' => ['success', 'Přesunuto do koše: %s.'],
            'purge' => ['success', 'Smazáno natrvalo: %s.'],
            'empty' => ['success', 'Složka je vysypaná: %s smazáno natrvalo.'],
            'read' => ['success', 'Označeno jako přečtené: %s.'],
            'unread' => ['success', 'Označeno jako nepřečtené: %s.'],
            'junk' => ['success', 'Přesunuto do spamu: %s.'],
            'inbox' => ['success', 'Vráceno do Doručených: %s.'],
            'move' => ['success', 'Přesunuto: %s.'],
            'folder_created' => ['success', 'Složka je vytvořená.'],
            'connected' => ['success', 'Schránka je připojená. Heslo je na webu uložené zašifrované.'],
            'disconnected' => ['success', 'Schránka je odpojená a heslo z webu smazané.'],
            'login_failed' => ['error', 'Přihlášení se nepovedlo: zkontrolujte heslo pro aplikace. Nic se neuložilo.'],
            'login_missing' => ['error', 'Vyplňte heslo pro aplikace.'],
            'folder_renamed' => ['success', 'Složka je přejmenovaná.'],
            'folder_deleted' => ['success', 'Složka je smazaná, zprávy z ní jsou v Koši: %s.'],
        ];
        $done = sanitize_key(wp_unslash((string) ($_GET['tj_done'] ?? '')));
        if ($done === 'folder_deleted' && absint($_GET['tj_count'] ?? 0) === 0) {
            $messages[$done][1] = 'Složka je smazaná.';
        }
        if (isset($messages[$done])) {
            $count = absint($_GET['tj_count'] ?? 0);
            $text = sprintf($messages[$done][1], $count . ' ' . Registrations::plural($count, 'zpráva', 'zprávy', 'zpráv'));
            printf('<div class="notice notice-%s inline is-dismissible"><p>%s</p></div>', esc_attr($messages[$done][0]), esc_html($text));
        }
    }

    private static function renderSetup(): void
    {
        self::notices();
        ?>
        <div class="tj-mail-tool tj-mail-setup">
            <form method="post" class="tj-card" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::LOGIN); ?>">
                <input type="hidden" name="do" value="connect">
                <?php wp_nonce_field(self::LOGIN); ?>
                <h2>Připojit schránku</h2>
                <p class="tj-lead">Pošta čte schránku tábora na Seznamu a odpovídá v šabloně webu.
                    <?php echo Registrations::tip('Heslo pro aplikace vytvoříte ve webmailu Seznamu: Nastavení → Zabezpečení → Hesla pro aplikace. Jde kdykoli zrušit a do webmailu se s ním přihlásit nedá. Web ho uloží zašifrované; klíč je v souboru wp-config.php, ne v databázi.'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                </p>
                <p>
                    <label for="tj-mail-user">E-mail schránky <?php echo Registrations::tip('Kontaktní e-mail tábora z nastavení webu. Tady se nemění.'); // phpcs:ignore WordPress.Security.EscapeOutput ?></label>
                    <input type="email" id="tj-mail-user" class="regular-text" readonly autocomplete="username" value="<?php echo esc_attr(Season::current()->contactEmail()); ?>">
                </p>
                <p>
                    <label for="tj-mail-password">Heslo pro aplikace</label>
                    <input type="password" id="tj-mail-password" name="heslo" class="regular-text" required autocomplete="new-password" spellcheck="false">
                </p>
                <p class="tj-actions"><button class="button button-primary">Připojit</button> <span class="description">Web nejdřív zkusí přihlášení; uloží jen funkční heslo.</span></p>
            </form>
        </div>
        <?php
    }

    private static function url(array $args): string
    {
        // Folder names contain & and spaces (modified UTF-7: "Star&AOk- ročníky"), so every value is encoded.
        return add_query_arg(array_map(static fn ($value): string => rawurlencode((string) $value), $args), admin_url('admin.php?page=' . self::PAGE));
    }

    /** The Pošta look for the mail pages outside Pošta (E-mail po přihlášce). */
    public static function shellStyles(): void
    {
        self::styles();
    }

    private static function styles(): void
    {
        ?>
        <style>
            /* Pošta: one quiet surface, soft borders, the blue only where something is chosen or can be done. */
            .tj-mailbox { --tj-ink: #1d2327; --tj-muted: #646970; --tj-line: #e3e5e8; --tj-soft: #f5f6f8; --tj-accent: #2271b1; --tj-accent-soft: #e9f1fa; --tj-radius: 12px; }
            .tj-mailbox h1.wp-heading-inline { font-size: 22px; font-weight: 600; }
            .tj-mailbox-layout { display: grid; grid-template-columns: 14rem minmax(0, 1fr); gap: 1.75rem; margin-top: 1rem; align-items: start; }
            @media (max-width: 960px) { .tj-mailbox-layout { grid-template-columns: 1fr; gap: 1rem; } }
            .tj-mailbox-main { min-width: 0; }
            .tj-mailbox .notice.inline { border-radius: 8px; margin: 0 0 1rem; }
            .tj-mailbox input[type=text], .tj-mailbox input[type=email], .tj-mailbox input[type=search], .tj-mailbox select, .tj-mailbox textarea { border-color: #c8ccd1; border-radius: 8px; }
            .tj-mailbox input[type=text], .tj-mailbox input[type=email], .tj-mailbox input[type=search], .tj-mailbox select { min-height: 36px; }
            .tj-mailbox .button { border-radius: 8px; min-height: 34px; line-height: 32px; transition: background-color .15s ease-out, border-color .15s ease-out, transform .1s ease-out; }
            .tj-mailbox .button:active { transform: translateY(1px); }
            .tj-mailbox .button .dashicons { font-size: 16px; width: 16px; height: 16px; vertical-align: -3px; margin-right: 2px; }
            .tj-mailbox .button-small { min-height: 28px; line-height: 26px; }

            /* Icons sit on the text's centre line, not on its baseline. */
            .tj-mailbox .dashicons { display: inline-flex; align-items: center; justify-content: center; line-height: 1; vertical-align: middle; }
            .tj-mailbox .dashicons::before { line-height: 1; }
            .tj-mailbox .button { display: inline-flex; align-items: center; justify-content: center; gap: 4px; }
            .tj-mailbox .button .dashicons { vertical-align: 0; margin: 0; }
            /* Side column */
            .tj-folders { position: sticky; top: 48px; }
            @media (max-width: 960px) { .tj-folders { position: static; } }
            .tj-folders .tj-compose { display: flex; align-items: center; justify-content: center; gap: 8px; margin: 0 0 14px; padding: 11px 16px; border-radius: 14px; background: var(--tj-accent); color: #fff; font-weight: 600; font-size: 14px; text-decoration: none; box-shadow: 0 1px 2px rgba(16, 24, 40, .12), 0 4px 12px rgba(34, 113, 177, .18); transition: background-color .15s ease-out, transform .1s ease-out, box-shadow .15s ease-out; }
            .tj-folders .tj-compose:hover { background: #135e96; color: #fff; box-shadow: 0 2px 4px rgba(16, 24, 40, .14), 0 8px 18px rgba(34, 113, 177, .22); }
            .tj-folders .tj-compose:active { transform: translateY(1px); }
            .tj-folders .tj-compose .dashicons, .tj-folders .tj-compose:hover .dashicons { font-size: 18px; width: 18px; height: 18px; color: #fff; }
            .tj-folders ul { margin: 0; }
            .tj-folders li { margin: 0 0 1px; }
            .tj-folders a { display: flex; align-items: center; gap: 10px; padding: 7px 12px; border-radius: 999px; text-decoration: none; color: var(--tj-ink); transition: background-color .12s ease-out; }
            .tj-folders a:hover { background: #eceef1; }
            .tj-folders a:focus-visible { outline: 2px solid var(--tj-accent); outline-offset: 1px; box-shadow: none; }
            .tj-folders a .dashicons { flex: none; font-size: 18px; width: 18px; height: 18px; color: var(--tj-muted); }
            .tj-folders a[aria-current] { background: var(--tj-accent-soft); color: #0b4a7c; font-weight: 600; }
            .tj-folders a[aria-current] .dashicons { color: var(--tj-accent); }
            .tj-folder-name { flex: 1; min-width: 0; overflow-wrap: anywhere; }
            .tj-folder-count { flex: none; min-width: 20px; padding: 0 7px; border-radius: 999px; background: var(--tj-accent); color: #fff; font-size: 11px; font-weight: 600; line-height: 18px; text-align: center; }
            .tj-folders-more { margin-top: 4px; }
            .tj-folders-more > summary, .tj-folder-new > summary { cursor: pointer; padding: 7px 12px; color: var(--tj-muted); border-radius: 999px; list-style: none; display: flex; align-items: center; gap: 10px; }
            .tj-folders-more > summary::-webkit-details-marker, .tj-folder-new > summary::-webkit-details-marker { display: none; }
            .tj-folders-more > summary::before { content: ''; width: 18px; height: 18px; flex: none; background: currentColor; -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3E%3Cpath d='M7 5l6 5-6 5z'/%3E%3C/svg%3E") center / 14px no-repeat; mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3E%3Cpath d='M7 5l6 5-6 5z'/%3E%3C/svg%3E") center / 14px no-repeat; transition: transform .15s ease-out; }
            .tj-folders-more[open] > summary::before { transform: rotate(90deg); }
            .tj-folders-more > summary:hover, .tj-folder-new > summary:hover { background: #eceef1; color: var(--tj-ink); }
            .tj-folders-more ul ul { margin-left: 14px; }
            .tj-folders details details > summary { list-style: none; display: flex; align-items: center; }
            .tj-folders details details > summary::-webkit-details-marker { display: none; }
            .tj-folders details details > summary::before { content: '▸'; width: 14px; flex: none; color: #8c8f94; cursor: pointer; transition: transform .15s ease-out; }
            .tj-folders details details[open] > summary::before { transform: rotate(90deg); }
            .tj-folders details details > summary > a, .tj-folders details details > summary > .tj-folder-group { flex: 1; min-width: 0; }
            .tj-folder-group { display: block; padding: 7px 12px; color: var(--tj-muted); }
            .tj-folder-new { margin-top: 2px; }
            .tj-folder-new > summary { color: var(--tj-accent); }
            .tj-folder-new .dashicons { font-size: 18px; width: 18px; height: 18px; }
            .tj-folder-new form { display: grid; gap: 6px; padding: 8px 12px 4px; }
            .tj-folder-new input, .tj-folder-new select { width: 100%; max-width: none; }
            .tj-folder-new .button { justify-self: start; }
            .tj-folders-tools { border-top: 1px solid var(--tj-line); margin-top: 12px !important; padding-top: 10px; }
            .tj-folders-tools a { color: var(--tj-muted); font-size: 13px; }
            .tj-disconnect { margin: 2px 0 0; }
            .tj-disconnect .button-link { display: flex; align-items: center; gap: 10px; padding: 7px 12px; color: var(--tj-muted); font-size: 13px; text-decoration: none; }
            .tj-disconnect .button-link:hover { color: #b32d2e; }
            .tj-mail-setup { max-width: 34rem; }

            /* Main surface */
            .tj-folder-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; margin: 0 0 12px; }
            .tj-folder-bar h2 { margin: 0; font-size: 20px; font-weight: 600; }
            .tj-folder-edit { position: relative; }
            .tj-folder-edit > summary { list-style: none; }
            .tj-folder-edit > summary::-webkit-details-marker { display: none; }
            .tj-folder-edit-panel { position: absolute; z-index: 10; top: calc(100% + 6px); left: 0; width: max-content; max-width: min(30rem, 80vw); background: #fff; border: 1px solid var(--tj-line); border-radius: var(--tj-radius); box-shadow: 0 12px 32px rgba(16, 24, 40, .14); padding: 14px; }
            .tj-folder-edit-panel form { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
            .tj-folder-edit-panel label { font-weight: 600; }
            .tj-folder-edit-panel .button-link-delete { margin-left: auto; }
            .tj-mail-search { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0 0 12px; }
            .tj-mail-search input[type=search] { width: 24rem; max-width: 100%; padding-left: 34px; background: #fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20' fill='%23646970'%3E%3Cpath d='M12.9 14.3a7 7 0 1 1 1.4-1.4l4.4 4.4-1.4 1.4zM8 13A5 5 0 1 0 8 3a5 5 0 0 0 0 10z'/%3E%3C/svg%3E") 11px center / 16px no-repeat; border-radius: 999px; }
            .tj-mail-count { color: var(--tj-muted); margin-left: auto; }
            .tj-mail-bulk { position: sticky; top: 40px; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin: 0 0 8px; padding: 8px 10px; background: var(--tj-accent-soft); border: 1px solid #c9dcef; border-radius: 10px; box-shadow: 0 4px 12px rgba(16, 24, 40, .06); }
            .tj-mail-bulk[hidden] { display: none; }
            .tj-mail-one.tj-mail-bulk { position: static; background: none; border: 0; box-shadow: none; border-top: 1px solid var(--tj-line); border-radius: 0; padding: 12px 0 0; margin-top: 8px; }
            .tj-mail-picked { margin-right: 6px; }
            .tj-mail-move { position: relative; display: inline-flex; align-items: center; }
            .tj-mail-move > .dashicons { position: absolute; left: 9px; width: 16px; height: 16px; font-size: 16px; color: var(--tj-muted); pointer-events: none; }
            .tj-mail-move select { min-height: 32px; padding: 0 28px 0 32px; border: 1px solid var(--tj-line); border-radius: 8px; background-color: #fff; font-size: 13px; }
            .tj-mail-move select:hover { border-color: #c3c4c7; }
            .tj-toolbar { display: inline-flex; align-items: center; gap: 2px; padding: 2px; border: 1px solid var(--tj-line); border-radius: 10px; background: #fff; }
            .tj-icon-btn { display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 28px; padding: 0; border: 0; border-radius: 7px; background: none; color: #50575e; cursor: pointer; text-decoration: none; line-height: 1; transition: background-color .12s ease-out, color .12s ease-out; }
            .tj-icon-btn .dashicons { width: 18px; height: 18px; font-size: 18px; line-height: 1; }
            .tj-icon-btn:hover, .tj-icon-btn:focus-visible { background: var(--tj-soft); color: var(--tj-ink); }
            .tj-icon-btn:active { transform: scale(.94); }
            .tj-icon-btn.is-danger:hover, .tj-icon-btn.is-danger:focus-visible { background: #fcf0f1; color: #b32d2e; }
            .tj-icon-btn:disabled { opacity: .4; cursor: default; background: none; }
            .tj-mail-nav { display: inline-flex; gap: 2px; padding: 2px; border: 1px solid var(--tj-line); border-radius: 10px; background: #fff; }
            .tj-mail-actions .button .dashicons { width: 16px; height: 16px; font-size: 16px; line-height: 1; }
            .tj-mail-actions .button { display: inline-flex; align-items: center; gap: 6px; }
            .tj-mail-filters { margin-left: 4px; }
            .tj-mail-filters a { display: inline-flex; align-items: center; gap: 4px; }
            .tj-mail-filters .dashicons { width: 14px; height: 14px; font-size: 14px; color: #dba617; }
            .tj-search-field { display: inline-block; width: 24rem; max-width: 100%; }
            .tj-search-field input[type=search] { width: 100%; }
            .tj-mail-empty-row { margin: 0 0 8px; text-align: right; }
            .tj-mail-empty-row[hidden] { display: none; }

            /* The message list: rows, not a spreadsheet */
            .tj-mail-list.widefat { table-layout: fixed; border: 1px solid var(--tj-line); border-radius: var(--tj-radius); border-collapse: separate; border-spacing: 0; overflow: hidden; box-shadow: 0 1px 2px rgba(16, 24, 40, .04); }
            .tj-mail-list thead td, .tj-mail-list thead th { background: var(--tj-soft); border-bottom: 1px solid var(--tj-line); color: var(--tj-muted); font-size: 12px; font-weight: 500; padding-top: 8px; padding-bottom: 8px; }
            .tj-mail-list tbody tr { transition: background-color .1s ease-out; }
            .tj-mail-list tbody td, .tj-mail-list tbody th { border-bottom: 1px solid #eef0f2; padding-top: 10px; padding-bottom: 10px; vertical-align: middle; }
            .tj-mail-list tbody tr:last-child td, .tj-mail-list tbody tr:last-child th { border-bottom: 0; }
            .tj-mail-list tbody tr:hover td, .tj-mail-list tbody tr:hover th { background: #f7f9fc; }
            .tj-mail-list tbody tr:has(input:checked) td, .tj-mail-list tbody tr:has(input:checked) th { background: var(--tj-accent-soft); }
            .tj-mail-list a { text-decoration: none; color: var(--tj-ink); }
            .tj-mail-list a:focus { box-shadow: none; outline: 2px solid var(--tj-accent); outline-offset: 2px; border-radius: 4px; }
            .tj-mail-list .check-column { width: 2.4em; padding: 0 0 0 12px !important; vertical-align: middle !important; }
            .tj-mail-list .check-column input { margin: 0 !important; vertical-align: middle; }
            .tj-mail-star-col { width: 1.8rem; padding-left: 0 !important; padding-right: 0 !important; }
            .tj-mail-list .tj-mail-who { width: 30%; }
            .tj-who { display: flex; align-items: center; gap: 10px; min-width: 0; }
            .tj-who-text { min-width: 0; }
            .tj-mail-list .tj-mail-who a, .tj-mail-list .tj-mail-subject a { display: block; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
            .tj-mail-list .tj-mail-subject-line { display: flex; align-items: center; gap: 4px; min-width: 0; }
            .tj-mail-list .tj-mail-subject-line a { min-width: 0; flex: 1; color: #3c434a; }
            .tj-mail-list .tj-mail-date { width: 6.5rem; white-space: nowrap; text-align: right; color: var(--tj-muted); font-size: 12px; }
            .tj-mail-list tr.is-unread td { font-weight: 600; }
            .tj-mail-list tr.is-unread .tj-mail-subject-line a { color: var(--tj-ink); }
            .tj-mail-list tr.is-unread .tj-mail-date { color: var(--tj-accent); }
            .tj-mail-list tr.is-unread .tj-avatar { box-shadow: 0 0 0 2px #fff, 0 0 0 4px var(--tj-accent); }
            .tj-avatar { flex: none; display: inline-flex; align-items: center; justify-content: center; line-height: 1; text-transform: uppercase; width: 32px; height: 32px; border-radius: 50%; background: hsl(var(--tj-hue) 55% 90%); color: hsl(var(--tj-hue) 45% 30%); font-size: 12px; font-weight: 600; letter-spacing: .02em; }
            .tj-mail-flag { margin-left: 2px; color: var(--tj-muted); font-size: 16px; width: 16px; height: 16px; flex: none; }
            .tj-mail-parent { display: block; margin-top: 1px; font-size: 12px; font-weight: 400; color: #00702a; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
            .tj-phone { white-space: nowrap; }
            .tj-star { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 50%; border: 0; background: none; padding: 0; cursor: pointer; color: #c3c4c7; line-height: 1; transition: color .12s ease-out, transform .12s ease-out; }
            .tj-star:hover, .tj-star:focus-visible { color: #dba617; transform: scale(1.12); }
            .tj-star.is-on { color: #dba617; }
            .tj-mail-one .tj-star { margin-right: 6px; }
            .tj-mail-one .tj-star .dashicons { font-size: 22px; width: 22px; height: 22px; }
            .tj-mailbox .tablenav { height: auto; margin: 12px 0 0; }
            .tj-mailbox .tablenav-pages { display: flex; align-items: center; gap: 6px; float: none; justify-content: flex-end; }
            .tj-mailbox .tj-empty { padding: 40px 16px; border: 1px dashed #c8ccd1; border-radius: var(--tj-radius); background: #fff; text-align: center; color: var(--tj-muted); }

            /* One message */
            .tj-mailbox .tj-card { background: #fff; border: 1px solid var(--tj-line); border-radius: var(--tj-radius); box-shadow: 0 1px 2px rgba(16, 24, 40, .04); }
            .tj-mail-head { padding: 6px 22px 12px; }
            .tj-mail-head h2 { margin: 16px 0 12px; font-size: 20px; font-weight: 600; line-height: 1.3; }
            .tj-mail-from { display: flex; gap: 12px; align-items: flex-start; }
            .tj-mail-from .tj-avatar { width: 40px; height: 40px; font-size: 14px; }
            .tj-mail-head dl { display: grid; grid-template-columns: 4rem 1fr; gap: 2px 12px; margin: 0; }
            .tj-mail-head dt { color: var(--tj-muted); }
            .tj-mail-head dd { margin: 0; word-break: break-word; }
            .tj-mail-actions { display: flex; flex-wrap: wrap; gap: 6px; margin: 14px 0 8px; }
            .tj-mail-parent-box { border: 1px solid #b8e6c4; background: #f0fbf3; border-radius: 10px; padding: 8px 12px; margin: .75rem 0; }
            .tj-mail-parent-cards { display: grid; gap: 6px; margin: .75rem 0; }
            .tj-mail-parent-cards:empty { display: none; }
            .tj-mail-parent-cards .tj-mail-parent-box { margin: 0; }
            .tj-suggest { position: relative; display: block; }
            .tj-suggest-list { display: block; position: absolute; left: 0; right: 0; top: calc(100% + 4px); z-index: 60; max-height: 264px; overflow-y: auto; overscroll-behavior: contain; margin: 0; padding: 4px; background: #fff; border: 1px solid var(--tj-line); border-radius: 10px; box-shadow: 0 12px 32px rgba(29, 35, 39, .14); }
            .tj-suggest-list[hidden] { display: none; }
            .tj-suggest.is-up .tj-suggest-list { top: auto; bottom: calc(100% + 4px); }
            .tj-suggest-list [role="option"] { display: grid; grid-template-columns: minmax(0, auto) minmax(0, 1fr); align-items: baseline; gap: 0 10px; margin: 0; padding: 7px 10px; border-radius: 7px; cursor: pointer; }
            .tj-suggest-list [role="option"] span { color: var(--tj-muted); font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .tj-suggest-list [role="option"] small { grid-column: 1 / -1; color: var(--tj-muted); }
            .tj-suggest-list [role="option"]:hover, .tj-suggest-list [aria-selected="true"] { background: var(--tj-accent-soft); }
            .tj-mail-back { margin: 12px 0 8px; }
            .tj-back { display: inline-flex; align-items: center; gap: 4px; padding: 5px 14px 5px 8px; border: 1px solid var(--tj-line); border-radius: 999px; background: #fff; color: var(--tj-ink); font-weight: 500; line-height: 1.4; text-decoration: none; transition: border-color .15s, background-color .15s, transform .15s; }
            .tj-back .dashicons { width: 18px; height: 18px; font-size: 18px; line-height: 1; transition: transform .15s; }
            .tj-back:hover, .tj-back:focus { border-color: var(--tj-accent); background: var(--tj-accent-soft); color: var(--tj-accent); }
            .tj-back:hover .dashicons { transform: translateX(-2px); }
            .tj-back:active { transform: scale(.97); }
            .tj-mail-files { display: flex; flex-wrap: wrap; gap: 8px; margin: 1rem 0; }
            .tj-mail-files a { display: inline-flex; align-items: center; gap: 6px; padding: 6px 10px; border: 1px solid var(--tj-line); border-radius: 8px; background: #fff; text-decoration: none; }
            .tj-mail-files a:hover { border-color: var(--tj-accent); }
            .tj-mail-files span { color: var(--tj-muted); font-size: 12px; }
            .tj-mail-files .dashicons { font-size: 16px; width: 16px; height: 16px; }
            .tj-mail-images { background: #fcf9e8; border: 1px solid #f0e2a8; border-radius: 10px; padding: 8px 12px; }
            .tj-mail-body { display: block; width: 100%; height: 70vh; min-height: 12rem; border: 1px solid var(--tj-line); border-radius: var(--tj-radius); background: #fff; margin-top: 1rem; }
            .tj-mail-text { white-space: normal; word-break: break-word; background: #fff; border: 1px solid var(--tj-line); border-radius: var(--tj-radius); padding: 16px 20px; margin-top: 1rem; }

            /* Writing: one header with the Komu switch, compact form, preview on request */
            .tj-mailbox .tj-mail-tool { max-width: 56rem; }
            .tj-mailbox .tj-mail-tool .tj-card { padding: 6px 22px 14px; margin: 0 0 1rem; }
            .tj-compose-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px 16px; margin: 0 0 14px; max-width: 56rem; }
            .tj-compose-title { margin: 0 0 12px; font-size: 20px; font-weight: 600; }
            .tj-compose-head .tj-compose-title { margin: 0; }
            .tj-segmented { display: inline-flex; padding: 3px; gap: 2px; background: #eceef1; border-radius: 10px; }
            .tj-segmented a { display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px; border-radius: 8px; color: var(--tj-muted); text-decoration: none; font-weight: 500; transition: background-color .15s ease-out, color .15s ease-out; }
            .tj-segmented a:hover { color: var(--tj-ink); }
            .tj-segmented a[aria-current] { background: #fff; color: var(--tj-ink); box-shadow: 0 1px 3px rgba(16, 24, 40, .12); }
            .tj-segmented .dashicons { font-size: 16px; width: 16px; height: 16px; }
            .tj-mailbox .tj-season-picker { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0 0 14px !important; }
            .tj-mailbox .tj-season-picker label { font-weight: 600; }
            .tj-pm-send { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 18px 0 6px; padding-top: 14px; border-top: 1px solid var(--tj-line); }
            .tj-pm-test { position: relative; }
            .tj-pm-send .tj-push { margin-left: auto; }
            .tj-draft-note { display: flex; align-items: center; gap: 6px; }
            .tj-pm-test > summary { list-style: none; cursor: pointer; padding: 6px 4px; color: var(--tj-accent); }
            .tj-pm-test > summary::-webkit-details-marker { display: none; }
            .tj-pm-test .tj-test { position: absolute; z-index: 10; top: calc(100% + 4px); left: 0; width: max-content; margin: 0 !important; background: #fff !important; border: 1px solid var(--tj-line); border-radius: var(--tj-radius) !important; box-shadow: 0 12px 32px rgba(16, 24, 40, .14); }
            .tj-mailbox .tj-chips { display: flex; flex-wrap: wrap; gap: 6px; }
            .tj-mailbox .tj-mail-tool .tj-chips label { display: inline-flex; margin: 0; font-weight: 400; }
            .tj-chips input { position: absolute; opacity: 0 !important; pointer-events: none; width: 1px; height: 1px; margin: 0; }
            .tj-chips span { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border: 1px solid #c8ccd1; border-radius: 999px; cursor: pointer; background: #fff; transition: background-color .12s ease-out, border-color .12s ease-out; }
            .tj-chips span:hover { border-color: var(--tj-accent); }
            .tj-chips input:checked + span { background: var(--tj-accent-soft); border-color: var(--tj-accent); color: #0b4a7c; font-weight: 600; }
            .tj-chips input:focus-visible + span { outline: 2px solid var(--tj-accent); outline-offset: 2px; }
            .tj-chips b { font-weight: 600; color: var(--tj-muted); }
            .tj-pm-season .tj-season-picker { margin: 0 0 10px !important; }
            .tj-pm-season .tj-season-picker label { font-weight: 400 !important; display: inline !important; color: var(--tj-muted); }
            .tj-pm-season .tj-season-picker .button { display: none; }
            .tj-chips span.is-disabled { opacity: .5; cursor: not-allowed; border-style: dashed; }
            .tj-chips span.is-disabled:hover { border-color: #c8ccd1; }
            .tj-mailbox .tj-mail-tool .tj-recipients legend { margin-bottom: 8px; }
            .tj-mailbox .tj-address-list > summary { font-weight: 500; color: var(--tj-accent); }

            /* Preview dialog */
            .tj-preview-dialog { width: min(760px, calc(100vw - 32px)); height: min(88vh, 1000px); padding: 0; border: 0; border-radius: 16px; box-shadow: 0 24px 64px rgba(16, 24, 40, .3); overflow: hidden; flex-direction: column; }
            .tj-preview-dialog[open] { display: flex; animation: tj-dialog-in .18s ease-out; }
            .tj-preview-dialog::backdrop { background: rgba(16, 24, 40, .45); animation: tj-fade-in .18s ease-out; }
            .tj-preview-dialog-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 12px 12px 20px; border-bottom: 1px solid #e3e5e8; }
            .tj-preview-close { display: grid; place-items: center; width: 34px; height: 34px; border: 0; border-radius: 50%; background: none; cursor: pointer; color: #50575e; }
            .tj-preview-close:hover { background: #f0f0f1; color: #1d2327; }
            .tj-preview-dialog iframe { flex: 1; width: 100%; border: 0; background: #f5f6f8; transition: opacity .15s ease-out; }
            .tj-preview-dialog iframe.is-loading { opacity: .35; }
            .tj-preview-foot { margin: 0 !important; padding: 10px 20px; border-top: 1px solid #e3e5e8; }
            @keyframes tj-dialog-in { from { opacity: 0; transform: translateY(8px) scale(.98); } }
            @keyframes tj-fade-in { from { opacity: 0; } }
            @media (prefers-reduced-motion: reduce) { .tj-preview-dialog[open], .tj-preview-dialog::backdrop { animation: none; } }
        </style>
        <?php
    }
}
