<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

/**
 * Testers on stage: the role "Tester" may view the staging site, nothing more.
 *
 * WP Staging (free) shows its login wall to everyone without `manage_options`;
 * choosing other roles is a Pro setting. Its own filter
 * `wpstg.frontend.showLoginForm` (true = skip the wall) lets this role through
 * instead, so testers can click through the site without being administrators.
 * The role only has `read`, so in the dashboard they see just their profile.
 *
 * Staging only: the role is not created on production and the filter does
 * nothing there. Stage users live in the clone's own tables, so a tester
 * account never exists on production either.
 */
final class StageTesters
{
    public const ROLE = 'tj_tester';
    public const CAPABILITY = 'tj_view_stage';

    public function register(): void
    {
        if (wp_get_environment_type() !== 'staging') {
            return;
        }

        add_action('init', [self::class, 'ensureRole'], 0);
        add_filter('wpstg.frontend.showLoginForm', [self::class, 'skipLoginWall']);
        add_filter('login_redirect', [self::class, 'redirectAfterLogin'], 10, 3);
    }

    public static function ensureRole(): void
    {
        if (get_role(self::ROLE) === null) {
            add_role(self::ROLE, 'Tester', ['read' => true, self::CAPABILITY => true]);
        }
    }

    /** @param mixed $skip */
    public static function skipLoginWall($skip): bool
    {
        return (bool) $skip || current_user_can(self::CAPABILITY);
    }

    /**
     * A tester signing in at wp-login.php goes to the site, not to the dashboard.
     *
     * @param \WP_User|\WP_Error $user
     */
    public static function redirectAfterLogin(string $redirect, string $requested, $user): string
    {
        if ($user instanceof \WP_User && $user->has_cap(self::CAPABILITY) && ! $user->has_cap('edit_posts')) {
            return home_url('/');
        }

        return $redirect;
    }
}
