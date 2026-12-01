<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

/**
 * The registration database. Login either in wp-config.php (wins when complete):
 *   define('TJ_DB_HOST', '…'); define('TJ_DB_USER', '…'); define('TJ_DB_PASSWORD', '…'); define('TJ_DB_NAME', '…');
 * or typed by an administrator in Přihlášky (DatabaseLogin), the password stored encrypted (Secret).
 */
final class ExternalDatabase
{
    /** Option with the login typed in the administration. */
    public const LOGIN = 'tj_db_login';
    private const CONSTANTS = ['TJ_DB_HOST', 'TJ_DB_USER', 'TJ_DB_PASSWORD', 'TJ_DB_NAME'];
    /** The server and database of the hosting; the form asks only for the user and password. */
    private const DEFAULT_HOST = 'localhost';
    private const DEFAULT_NAME = 'wp_taborovajizda_prihlasky';
    public const DEFAULT_USER = 'wp_taborovajizda_prihlasky';

    private \mysqli $connection;

    public function __construct()
    {
        $login = self::credentials();
        if ($login === null) {
            throw new \RuntimeException('Missing external database login.');
        }
        $this->connection = self::open($login['host'], $login['user'], $login['password'], $login['name']);
    }

    public static function fromConfig(): bool
    {
        foreach (self::CONSTANTS as $constant) {
            if (! defined($constant)) {
                return false;
            }
        }

        return true;
    }

    public static function host(): string
    {
        return defined('TJ_DB_HOST') ? (string) TJ_DB_HOST : self::DEFAULT_HOST;
    }

    public static function name(): string
    {
        return defined('TJ_DB_NAME') ? (string) TJ_DB_NAME : self::DEFAULT_NAME;
    }

    /** @return ?array{host: string, user: string, password: string, name: string, source: string} */
    public static function credentials(): ?array
    {
        if (self::fromConfig()) {
            return ['host' => (string) TJ_DB_HOST, 'user' => (string) TJ_DB_USER, 'password' => (string) TJ_DB_PASSWORD, 'name' => (string) TJ_DB_NAME, 'source' => 'config'];
        }
        $saved = function_exists('get_option') ? get_option(self::LOGIN) : null;
        if (! is_array($saved) || ($saved['secret'] ?? '') === '') {
            return null;
        }
        $password = Secret::decrypt((string) $saved['secret'], Secret::key(self::LOGIN));

        return $password === null ? null : ['host' => self::host(), 'user' => (string) $saved['user'], 'password' => $password, 'name' => self::name(), 'source' => 'admin'];
    }

    /** Connects or throws; a short timeout, so a wrong server does not hang the page. */
    public static function open(string $host, string $user, string $password, string $name): \mysqli
    {
        $connection = mysqli_init();
        if ($connection === false) {
            throw new \RuntimeException('Unable to connect to the external database.');
        }
        $connection->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        try {
            $connected = $connection->real_connect($host, $user, $password, $name);
        } catch (\mysqli_sql_exception) {
            $connected = false;
        }
        if (! $connected || $connection->connect_errno) {
            throw new \RuntimeException('Unable to connect to the external database.');
        }
        $connection->set_charset('utf8mb4');

        return $connection;
    }

    public function connection(): \mysqli
    {
        return $this->connection;
    }

    public function __destruct()
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
