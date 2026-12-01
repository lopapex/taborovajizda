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

    /** Instead of "not available": the form, or with a login from wp-config.php the plain notice. */
    public static function render(): void
    {
        if (ExternalDatabase::fromConfig()) {
            echo '<div class="notice notice-warning inline"><p>Databáze přihlášek není dostupná: připojení z <code>wp-config.php</code> nefunguje. Zkontrolujte údaje <code>TJ_DB_*</code> u správce hostingu.</p></div>';
            return;
        }
        $saved = get_option(ExternalDatabase::LOGIN);
        $saved = is_array($saved) ? $saved : [];
        $tried = get_transient(self::ACTION . '_' . get_current_user_id());
        $values = is_array($tried) ? $tried : $saved;
        Mailbox::shellStyles();
        ?>
        <div class="tj-mailbox tj-mail-tool tj-mail-setup">
            <?php if ($saved !== [] && ($_GET['tj_db'] ?? '') === '') : ?>
                <div class="notice notice-warning inline"><p>Uložené připojení k databázi teď nefunguje (změnilo se heslo nebo klíče webu). Připojte ji znovu.</p></div>
            <?php endif; ?>
            <form method="post" class="tj-card" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <input type="hidden" name="do" value="connect">
                <?php wp_nonce_field(self::ACTION); ?>
                <h2>Připojit databázi přihlášek</h2>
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
            <details class="tj-more">
                <summary>Jde to i přes soubor wp-config.php</summary>
                <p>Kdo má přístup k souborům serveru, může místo formuláře vložit nad řádek <code>/* That's all, stop editing! */</code>:</p>
                <pre>define('TJ_DB_HOST', '<?php echo esc_html(ExternalDatabase::host()); ?>');
define('TJ_DB_NAME', '<?php echo esc_html(ExternalDatabase::name()); ?>');
define('TJ_DB_USER', 'jméno');
define('TJ_DB_PASSWORD', 'heslo');</pre>
                <p class="description">Údaje ze souboru mají přednost před formulářem.</p>
            </details>
        </div>
        <?php
        MailLayout::adminStyles();
        Mailbox::busyScript();
    }

    /** "Odpojit databázi" when the login comes from the form; a form of its own (a button elsewhere points to it). */
    public static function renderDisconnect(string $formId): bool
    {
        $saved = ExternalDatabase::fromConfig() ? null : get_option(ExternalDatabase::LOGIN);
        if (! is_array($saved)) {
            return false;
        }
        printf(
            '<form method="post" id="%s" action="%s" hidden><input type="hidden" name="action" value="%s"><input type="hidden" name="do" value="disconnect">%s</form>',
            esc_attr($formId),
            esc_url(admin_url('admin-post.php')),
            esc_attr(self::ACTION),
            wp_nonce_field(self::ACTION, '_wpnonce', true, false)
        );

        return true;
    }

    /** @return string The title of the Odpojit button: who connected it and when. */
    public static function connectedBy(): string
    {
        $saved = get_option(ExternalDatabase::LOGIN);

        return is_array($saved) ? 'Připojil(a) ' . ($saved['by'] ?? '') . ', ' . wp_date('j. n. Y', (int) ($saved['time'] ?? 0)) : '';
    }
}
