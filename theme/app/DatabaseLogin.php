<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

/**
 * "Připojit databázi přihlášek": the same idea as Pošta → Připojit schránku, for sites whose
 * wp-config.php nobody can edit. Tried before it is saved; the password is stored encrypted.
 */
final class DatabaseLogin
{
    private const ACTION = 'tj_db_login';

    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, [$this, 'save']);
        add_action('admin_notices', [self::class, 'notice']);
    }

    public function save(): never
    {
        if (! current_user_can('manage_options')) {
            wp_die('Nemáte oprávnění.', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $back = remove_query_arg('tj_db', wp_get_referer() ?: admin_url('admin.php?page=' . Registrations::MENU));
        $go = static function (string $done) use ($back): never {
            wp_safe_redirect(add_query_arg('tj_db', $done, $back));
            exit;
        };
        if (sanitize_key(wp_unslash((string) ($_POST['do'] ?? ''))) === 'disconnect') {
            delete_option(ExternalDatabase::LOGIN);
            $go('disconnected');
        }
        $host = ExternalDatabase::host();
        $name = ExternalDatabase::name();
        $user = trim(sanitize_text_field(wp_unslash((string) ($_POST['uzivatel'] ?? ''))));
        // Used as typed (never printed); only outer spaces from copying go.
        $password = trim(wp_unslash((string) ($_POST['heslo'] ?? '')));
        if ($user === '' || $password === '') {
            $go('missing');
        }
        try {
            ExternalDatabase::open($host, $user, $password, $name)->close();
        } catch (\Throwable) {
            // The form comes back filled in (without the password) for a second try.
            set_transient(self::ACTION . '_' . get_current_user_id(), ['user' => $user], 10 * MINUTE_IN_SECONDS);
            $go('failed');
        }
        delete_transient(self::ACTION . '_' . get_current_user_id());
        update_option(ExternalDatabase::LOGIN, [
            'user' => $user,
            'secret' => Secret::encrypt($password, Secret::key(ExternalDatabase::LOGIN)),
            'by' => (string) wp_get_current_user()->display_name,
            'time' => time(),
        ], false);
        $go('connected');
    }

    public static function notice(): void
    {
        $messages = [
            'connected' => ['success', 'Databáze přihlášek je připojená. Heslo je na webu uložené zašifrované.'],
            'disconnected' => ['success', 'Databáze přihlášek je odpojená a heslo z webu smazané.'],
            'failed' => ['error', 'K databázi se nepodařilo připojit: zkontrolujte jméno a heslo. Nic se neuložilo.'],
            'missing' => ['error', 'Vyplňte jméno i heslo.'],
        ];
        $done = sanitize_key(wp_unslash((string) ($_GET['tj_db'] ?? '')));
        if (isset($messages[$done]) && current_user_can('manage_options')) {
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($messages[$done][0]), esc_html($messages[$done][1]));
        }
    }

    /** Instead of "not available": why, and the form to connect. */
    public static function render(): void
    {
        Mailbox::shellStyles();
        echo '<div class="tj-mailbox tj-mail-tool tj-mail-setup">';
        if (($_GET['tj_db'] ?? '') === '' && is_array(get_option(ExternalDatabase::LOGIN))) {
            echo '<div class="notice notice-warning inline"><p>Uložené připojení k databázi teď nefunguje (změnilo se heslo nebo klíče webu). Zadejte jméno a heslo znovu.</p></div>';
        }
        self::renderForm('Připojit databázi přihlášek', 'tj-card');
        echo '</div>';
        MailLayout::adminStyles();
        Mailbox::busyScript();
    }

    /** The login form: only the name and password (the server and database are fixed). */
    private static function renderForm(string $title, string $class): void
    {
        $saved = get_option(ExternalDatabase::LOGIN);
        $tried = get_transient(self::ACTION . '_' . get_current_user_id());
        $values = is_array($tried) ? $tried : (is_array($saved) ? $saved : []);
        ?>
        <form method="post" class="<?php echo esc_attr($class); ?>" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <input type="hidden" name="do" value="connect">
            <?php wp_nonce_field(self::ACTION); ?>
            <h2><?php echo esc_html($title); ?></h2>
            <p class="tj-lead">Seznam dětí, kontakty rodičů a platby čtou přihlášky z databáze na hostingu.
                <?php echo Registrations::tip('Stejné jméno a heslo jako pro phpMyAdmin. Web je nejdřív vyzkouší a uloží jen funkční. Heslo uloží zašifrované; klíč je v souboru wp-config.php, ne v databázi.'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
            </p>
            <p>
                <label for="tj-db-user">Jméno <?php echo Registrations::tip('Uživatel databáze ' . ExternalDatabase::name() . ' na serveru ' . ExternalDatabase::host() . '.'); // phpcs:ignore WordPress.Security.EscapeOutput ?></label>
                <input type="text" id="tj-db-user" name="uzivatel" class="regular-text" required autocomplete="username" spellcheck="false" value="<?php echo esc_attr((string) ($values['user'] ?? ExternalDatabase::DEFAULT_USER)); ?>">
            </p>
            <p>
                <label for="tj-db-password">Heslo</label>
                <input type="password" id="tj-db-password" name="heslo" class="regular-text" required autocomplete="new-password" spellcheck="false">
            </p>
            <p class="tj-actions"><button class="button button-primary">Připojit</button> <span class="description">Web nejdřív zkusí připojení; uloží jen funkční údaje.</span></p>
        </form>
        <?php
    }

    /** The "Databáze" button for the page actions; the dialog comes from renderDialog() outside the paragraph. */
    public static function renderButton(): void
    {
        printf('<button type="button" class="button tj-db-open" data-db-open title="%s"><span class="dashicons dashicons-database" aria-hidden="true"></span> Databáze</button>', esc_attr('Databáze přihlášek: ' . self::connectedBy()));
    }

    /** Who connected it, the form to change the login and Odpojit. */
    public static function renderDialog(): void
    {
        Mailbox::shellStyles();
        ?>
        <dialog class="tj-preview-dialog tj-db-dialog" aria-label="Databáze přihlášek">
            <div class="tj-preview-dialog-head">
                <strong>Databáze přihlášek</strong>
                <button type="button" class="tj-preview-close" data-db-close aria-label="Zavřít"><span class="dashicons dashicons-no-alt"></span></button>
            </div>
            <div class="tj-db-body">
                <p class="tj-db-status"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php echo esc_html('Připojeno, ' . self::connectedBy() . '.'); ?></p>
                <?php self::renderForm('Změnit přihlášení', 'tj-db-form'); ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="tj-db-disconnect-form" onsubmit="return confirm('Odpojit databázi přihlášek? Uložené heslo se z webu smaže a seznam dětí, kontakty a platby se ukážou až po novém připojení.')">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                    <input type="hidden" name="do" value="disconnect">
                    <?php wp_nonce_field(self::ACTION); ?>
                    <button class="button-link button-link-delete"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span> Odpojit databázi</button>
                </form>
            </div>
        </dialog>
        <style>
            .tj-preview-dialog.tj-db-dialog { width: min(30rem, calc(100vw - 32px)); height: fit-content; max-height: calc(100vh - 32px); overflow-y: auto; background: #fff; }
            .tj-db-body { padding: 4px 20px 20px; }
            .tj-db-status { display: flex; align-items: center; gap: 6px; margin: 10px 0 4px; color: #00703c; }
            .tj-db-form h2 { margin: 16px 0 4px; font-size: 15px; }
            .tj-db-form label { display: block; font-weight: 600; margin-bottom: 4px; }
            .tj-db-form .regular-text { width: 100%; }
            .tj-db-disconnect-form { margin-top: 12px; padding-top: 12px; border-top: 1px solid #e3e5e8; }
            .tj-db-disconnect-form .button-link, .tj-db-open { display: inline-flex; align-items: center; gap: 4px; text-decoration: none; }
        </style>
        <script>
            (() => {
                const dialog = document.querySelector('.tj-db-dialog');
                document.querySelectorAll('[data-db-open]').forEach((button) => button.addEventListener('click', () => dialog.showModal()));
                dialog.querySelector('[data-db-close]').addEventListener('click', () => dialog.close());
                dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
                <?php if (in_array($_GET['tj_db'] ?? '', ['failed', 'missing'], true)) : ?>dialog.showModal();<?php endif; ?>
            })();
        </script>
        <?php
    }

    /** @return string Who connected it and when. */
    public static function connectedBy(): string
    {
        $saved = get_option(ExternalDatabase::LOGIN);

        return is_array($saved) ? 'připojil(a) ' . ($saved['by'] ?? '') . ' ' . wp_date('j. n. Y', (int) ($saved['time'] ?? 0)) : '';
    }
}
