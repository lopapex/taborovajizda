<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

/**
 * A short admin menu: Nástěnka, Příspěvky, Média, Stránky and Přihlášky stay;
 * everything else (appearance, plugins, settings, the plugins' own menus) is
 * folded under "Další" at the bottom. Nothing is removed or switched off: the
 * entries are only hidden, the one of the open page always shows, and the
 * choice to unfold is remembered in the browser.
 */
final class AdminMenu
{
    /** Menu slugs that always show. */
    private const KEEP = ['index.php', 'edit.php', 'upload.php', 'edit.php?post_type=page', Registrations::MENU];

    public function register(): void
    {
        add_action('admin_menu', [$this, 'mark'], 9999);
        add_action('admin_head', [$this, 'head']);
        add_action('admin_footer', [$this, 'toggle']);
    }

    /** Adds the class tj-extra to every other top-level entry and separator. */
    public function mark(): void
    {
        global $menu;
        if (! is_array($menu)) {
            return;
        }
        foreach ($menu as $position => $item) {
            if (! in_array($item[2] ?? '', self::KEEP, true)) {
                $menu[$position][4] = trim(($item[4] ?? '') . ' tj-extra');
            }
        }
    }

    public function head(): void
    {
        ?>
        <script>try { if (localStorage.getItem('tj-menu-all') === '1') document.documentElement.classList.add('tj-menu-all'); } catch (e) {}</script>
        <style>
            html:not(.tj-menu-all) #adminmenu > li.tj-extra:not(.wp-has-current-submenu):not(.current) { display: none; }
            #adminmenu > li.tj-menu-toggle button { display: flex; align-items: center; gap: 6px; width: 100%; padding: 8px 12px; border: 0; background: none; color: #a7aaad; font: inherit; font-size: 13px; text-align: left; cursor: pointer; }
            #adminmenu > li.tj-menu-toggle button:hover, #adminmenu > li.tj-menu-toggle button:focus-visible { color: #72aee6; }
            #adminmenu > li.tj-menu-toggle .dashicons { transition: transform .15s ease-out; }
            html.tj-menu-all #adminmenu > li.tj-menu-toggle .dashicons { transform: rotate(90deg); }
            .folded #adminmenu > li.tj-menu-toggle .tj-menu-label { display: none; }
        </style>
        <?php
    }

    /** The Další / Méně button before Sbalit menu. */
    public function toggle(): void
    {
        ?>
        <script>
            (() => {
                const menu = document.getElementById('adminmenu');
                if (!menu || !menu.querySelector('li.tj-extra')) return;
                const root = document.documentElement;
                const item = document.createElement('li');
                item.className = 'tj-menu-toggle';
                item.innerHTML = '<button type="button" aria-expanded="false"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span><span class="tj-menu-label"></span></button>';
                const button = item.querySelector('button');
                const label = item.querySelector('.tj-menu-label');
                const show = () => {
                    const all = root.classList.contains('tj-menu-all');
                    button.setAttribute('aria-expanded', String(all));
                    label.textContent = all ? 'Méně' : 'Další';
                    button.title = all ? 'Skrýt další položky menu' : 'Vzhled, pluginy, nastavení a další';
                };
                button.addEventListener('click', () => {
                    root.classList.toggle('tj-menu-all');
                    try { localStorage.setItem('tj-menu-all', root.classList.contains('tj-menu-all') ? '1' : '0'); } catch (e) {}
                    show();
                });
                show();
                menu.insertBefore(item, document.getElementById('collapse-menu'));
            })();
        </script>
        <?php
    }
}
