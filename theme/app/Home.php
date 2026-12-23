<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use TaborovaJizda\Theme\Season\Season;
use TaborovaJizda\Theme\Season\SeasonArchive;
use WP_Post;
use WP_Query;

/**
 * Data for the redesigned homepage and registration page. Templates only print
 * what these methods return.
 */
final class Home
{
    public const PHONE = '776 173 997';
    public const PHONE_URI = 'tel:+420776173997';
    public const ADDRESS = 'Pionýrů 1332<br>564 01 Žamberk';

    /** Slug of the page that introduces the cooks. */
    private const KITCHEN = 'kuchyne';

    /** The season's own drawing of the logo; without it the permanent logo stays. */
    private const SEASON_LOGO = 'season-logo.png';

    /**
     * The logo for the header and the e-mails, as a file in web_images: the active season's drawing
     * when the theme ships one (web_images/season-logo.png), otherwise the permanent one. Its URL carries the file's
     * time (url()), so a redrawn logo is not kept from the browser's cache.
     *
     * @return array{file: string, width: int, height: int}
     */
    public static function logo(): array
    {
        $season = dirname(__DIR__) . '/web_images/' . self::SEASON_LOGO;
        $size = is_file($season) ? getimagesize($season) : false;

        return $size !== false
            ? ['file' => self::SEASON_LOGO, 'width' => $size[0], 'height' => $size[1]]
            : ['file' => 'logo_color_320.png', 'width' => 320, 'height' => 226];
    }

    /** The logo's address: its file in web_images with the file's time as a version. */
    public static function logoUrl(string $base): string
    {
        $file = self::logo()['file'];
        $time = @filemtime(dirname(__DIR__) . '/web_images/' . $file);

        return $base . $file . ($time !== false ? '?v=' . $time : '');
    }

    /** Activity posts grouped by slug; unknown slugs fall into "Další aktivity". */
    private const ACTIVITY_GROUPS = [
        'program-a-hra' => ['Program a hra', ['program', 'celotaborova-hra', 'taborova-klasika']],
        'vypravy-a-sport' => ['Výpravy a sport', ['celodenni-vylety', 'akcni-hry', 'horolezectvi', 'lode']],
        'tabornictvi' => ['Tábornictví', ['zalesactvi-a-tabornicke-dovednosti', 'zdravoveda', 'vareni', 'taborak']],
        'vecery-a-tvoreni' => ['Večery a tvoření', ['nocni-hry', 'diskoteka-a-dalsi-vecerni-sarady', 'vytvarka']],
    ];

    public static function registrationCta(Season $season): string
    {
        if ($season->isFull()) {
            return 'Přihlásit náhradníka';
        }

        return 'Přihlásit dítě';
    }

    /**
     * Typographic dashes for display: "7-17 let" and "Zombie Land - Splzov" are
     * stored with hyphens. A number range gets a word joiner, so it never wraps.
     */
    public static function dashes(string $text): string
    {
        return preg_replace(['/ - /u', '/(?<=\d)-(?=\d)/u'], [' – ', "–\u{2060}"], $text) ?? $text;
    }

    /** "248 dní", "3 dny", "1 den". */
    public static function days(int $days): string
    {
        return $days . "\u{00A0}" . self::dayWord($days);
    }

    /** The noun after a number of days: "den", "dny" or "dní" (the same rule as initialiseCountdown in app.ts). */
    public static function dayWord(int $days): string
    {
        return match (true) {
            $days === 1 => 'den',
            $days >= 2 && $days <= 4 => 'dny',
            default => 'dní',
        };
    }

    /** The homepage h1 says what the site is; the season name lives in the hero stamp. */
    public static function heroTitle(Season $season): string
    {
        $age = $season->formattedAgeRange();

        return $age ? sprintf('Letní tábor pro děti %s u Jizery', self::dashes($age)) : 'Letní tábor pro děti u Jizery';
    }

    public static function registrationUrl(): string
    {
        return home_url('/e-prihlaska/#menu');
    }

    /** Link to a homepage section that also works from other pages. */
    public static function anchor(string $id): string
    {
        return (is_front_page() ? '' : home_url('/')) . '#' . $id;
    }

    /** @return array<string, string> Label => value. */
    public static function facts(Season $season, bool $withStatus): array
    {
        $ended = $withStatus && $season->hasEnded();
        $status = $season->registrationStatus();

        return array_filter([
            'Termín' => $season->formattedDateRange(),
            'Místo' => $season->location(),
            'Věk' => $season->formattedAgeRange(),
            'Cena' => $ended ? null : ($season->formattedPrice() ?? 'Upřesníme'),
            'Přihlášky' => ! $withStatus ? null : ($ended
                ? sprintf('Ročník %d proběhl, chystáme další', $season->year())
                : match (true) {
                    $season->isFull() && $status !== 'closed' => 'Obsazeno, přijímáme náhradníky',
                    $status === 'open' && $season->remainingPlaces() === 1 => 'Poslední volné místo',
                    // Plainly open needs no line: the Přihlásit dítě button right below says it.
                    $status === 'coming-soon' => 'Přihlášky brzy otevřeme',
                    $status === 'closed' => 'Přihlášky jsou uzavřené',
                    default => null,
                }),
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * Where the camp is in Google Maps and Mapy.cz, the same links as on the home page and in the e-mails.
     *
     * @return array{google: ?string, mapy: ?string}
     */
    public static function mapLinks(Season $season): array
    {
        $coordinates = $season->mapCoordinates();
        $query = $coordinates ? $coordinates['lat'] . ',' . $coordinates['lon'] : $season->location();
        $google = $query ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($query) : null;
        if (! $coordinates) {
            return ['google' => $google, 'mapy' => null];
        }
        ['lat' => $lat, 'lon' => $lon] = $coordinates;

        return ['google' => $google, 'mapy' => 'https://mapy.cz/zakladni?x=' . $lon . '&y=' . $lat . '&z=16&source=coor&id=' . rawurlencode($lon . ',' . $lat)];
    }

    /**
     * The campsite's map as a still image centred on it (scripts/static-map.php), when one was made
     * for the season's coordinates. Without it the contact section falls back to the live embed.
     *
     * @return array{url: string, width: int, height: int}|null
     */
    public static function staticMap(Season $season): ?array
    {
        $coordinates = $season->mapCoordinates();
        $path = $coordinates ? sprintf('/web_images/mapa-%.4f-%.4f.webp', $coordinates['lat'], $coordinates['lon']) : null;
        $size = $path && is_file(get_theme_file_path($path)) ? getimagesize(get_theme_file_path($path)) : false;

        return $size ? ['url' => get_theme_file_uri($path), 'width' => $size[0], 'height' => $size[1]] : null;
    }

    /** @return array{google: ?string, mapy: ?string, embed: ?string} */
    public static function map(Season $season): array
    {
        $links = self::mapLinks($season);
        $coordinates = $season->mapCoordinates();
        if (! $coordinates) {
            return $links + ['embed' => null];
        }

        ['lat' => $lat, 'lon' => $lon] = $coordinates;

        return $links + [
            'embed' => add_query_arg([
                'bbox' => implode(',', [$lon - 0.025, $lat - 0.012, $lon + 0.025, $lat + 0.012]),
                'layer' => 'mapnik',
                'marker' => $lat . ',' . $lon,
            ], 'https://www.openstreetmap.org/export/embed.html'),
        ];
    }

    public static function postContentUrl(): string
    {
        return add_query_arg('action', PostContentEndpoint::ACTION, admin_url('admin-ajax.php'));
    }

    /** Only public posts, even for logged-in editors who can read private ones. */
    private static function posts(string $category, array $query = []): array
    {
        return (new WP_Query($query + ['posts_per_page' => -1, 'category_name' => $category, 'post_status' => 'publish', 'ignore_sticky_posts' => true]))->posts;
    }

    /** @return int[] Posts marked "Stick to the top of the blog". */
    public static function pinnedIds(): array
    {
        return array_map('intval', (array) get_option('sticky_posts', []));
    }

    /**
     * @return WP_Post[] This year's news, newest first, pinned posts on top: news written this year
     * and news filed under the season's rubric `tabor-<year>`. A season rubric wins over the date: a post
     * written in December 2026 under Tábor 2027 is 2027 news only (under both rubrics it is in both).
     */
    public static function news(int $year): array
    {
        $posts = self::posts('aktuality', ['date_query' => [['year' => $year]]]);
        $season = get_category_by_slug('tabor-' . $year);
        if ($season) {
            $known = array_column($posts, 'ID');
            foreach (self::posts('aktuality', ['cat' => $season->term_id]) as $post) {
                if (! in_array($post->ID, $known, true)) {
                    $posts[] = $post;
                }
            }
            usort($posts, static fn (WP_Post $a, WP_Post $b): int => strcmp($b->post_date, $a->post_date));
        }
        // A post filed under another season's rubric (and not this one's) belongs to that season only.
        $posts = array_values(array_filter($posts, static function (WP_Post $post) use ($year): bool {
            $years = [];
            foreach (get_the_category($post->ID) as $category) {
                if (preg_match('/^tabor-?(\d{4})$/', $category->slug, $match)) {
                    $years[] = (int) $match[1];
                }
            }

            return $years === [] || in_array($year, $years, true);
        }));
        $pinned = self::pinnedIds();
        usort($posts, static fn (WP_Post $a, WP_Post $b): int => (int) in_array($b->ID, $pinned, true) <=> (int) in_array($a->ID, $pinned, true));

        return $posts;
    }

    /**
     * A news card's teaser: the post's own excerpt when it has one, otherwise its opening words. WordPress's automatic
     * excerpt strips the tags and glues a subheading onto the next paragraph ("…pokroku. Nové webové stránky První
     * změnou…"); the headings and captions are dropped here first, so the teaser reads as running text.
     */
    public static function excerpt(WP_Post $post, int $words): string
    {
        if (has_excerpt($post)) {
            return wp_trim_words(get_the_excerpt($post), $words);
        }
        $html = excerpt_remove_blocks($post->post_content);
        $html = (string) preg_replace('~<(h[1-6]|figcaption|figure)\b[^>]*>.*?</\1>~is', ' ', strip_shortcodes($html));
        // Block ends become spaces, so two paragraphs never run into one word.
        $html = (string) preg_replace('~</(p|li|div|blockquote)>~i', '$0 ', $html);
        $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return wp_trim_words($text, $words);
    }

    /** Featured image, or else the first real photo of the post itself (never emoji or icons). */
    public static function newsCardImage(WP_Post $post, string $content): string
    {
        if (has_post_thumbnail($post)) {
            return get_the_post_thumbnail($post, 'medium_large', ['loading' => 'lazy']);
        }
        preg_match_all('/<img\b[^>]*\bwp-image-(\d+)\b/i', $content, $images);
        foreach ($images[1] as $imageId) {
            $image = wp_get_attachment_image((int) $imageId, 'medium_large', false, ['loading' => 'lazy', 'alt' => '']);
            if ($image !== '') {
                return $image;
            }
        }

        return '';
    }

    /**
     * Leading paragraphs form the intro, the first image becomes the section
     * visual and everything else stays available under "Celý příběh tábora".
     *
     * @return array{intro: string, image: string, rest: string}
     */
    public static function about(?WP_Post $post): array
    {
        if (! $post instanceof WP_Post) {
            return ['intro' => '', 'image' => '', 'rest' => ''];
        }
        if (! has_blocks($post->post_content)) {
            return ['intro' => apply_filters('the_content', $post->post_content), 'image' => '', 'rest' => ''];
        }

        $intro = $rest = [];
        $image = null;
        foreach (parse_blocks($post->post_content) as $block) {
            if ($block['blockName'] === null && trim($block['innerHTML']) === '') {
                continue;
            }
            if ($image === null && $block['blockName'] === 'core/image') {
                $image = $block;
            } elseif ($image === null && $rest === [] && $block['blockName'] === 'core/paragraph' && count($intro) < 3) {
                $intro[] = $block;
            } else {
                $rest[] = $block;
            }
        }

        $render = static fn (array $blocks): string => $blocks ? apply_filters('the_content', serialize_blocks($blocks)) : '';
        $imageId = (int) ($image['attrs']['id'] ?? 0);

        return [
            'intro' => $render($intro),
            // The intro visual is large and unfloated, whatever size the editor picked.
            'image' => $imageId
                ? '<figure>' . wp_get_attachment_image($imageId, 'large', false, ['loading' => 'lazy', 'sizes' => '(max-width: 48rem) 100vw, 40vw']) . '</figure>'
                : ($image ? $render([$image]) : ''),
            'rest' => $render($rest),
        ];
    }

    /**
     * Team groups in their fixed order, as patterns matched against the role.
     * The kitchen tile takes the place of its group.
     */
    private const GROUPS = [
        '/hlavní\s+vedoucí/u',
        '/kuch/u',
        '/zdravot/u',
        '/fotograf/u',
        '/vedoucí/u',
    ];

    /** Pages for the parents; their dialog is headed "Pro rodiče". */
    private const PARENTS_PAGES = ['informace-pro-rodice', 'obsah-taboroveho-kufru', 'podminky-prihlasky', 'dokumenty'];

    /** Group index of the kitchen tile, see GROUPS. */
    public const KITCHEN_GROUP = 1;

    /**
     * @return WP_Post[] Grouped by the first role in the order of GROUPS; within a group oldest date first, so a new one comes last (the old profiles' dates are set to keep their order).
     */
    public static function people(): array
    {
        $posts = self::posts('lide', ['orderby' => ['date' => 'ASC', 'ID' => 'ASC']]);
        $groups = array_map(self::group(...), $posts);
        array_multisort($groups, SORT_NUMERIC, array_keys($posts), $posts);

        return $posts;
    }

    /**
     * Index of the person's group in GROUPS by the role named first:
     * "vedoucí a fotografka" is a leader, "fotografka a vedoucí" a photographer.
     * Roles of no group follow, entries that are not a person close the list.
     */
    public static function group(WP_Post $post): int
    {
        $person = self::person($post);
        if ($person['initials'] === null) {
            return count(self::GROUPS) + 1;
        }

        $group = count(self::GROUPS);
        $first = PHP_INT_MAX;
        foreach (self::GROUPS as $index => $pattern) {
            // At the same place the earlier group wins: "hlavní vedoucí" before "vedoucí".
            if (preg_match($pattern, mb_strtolower($person['role']), $match, PREG_OFFSET_CAPTURE) && $match[0][1] < $first) {
                [$group, $first] = [$index, $match[0][1]];
            }
        }

        return $group;
    }

    /**
     * Titles follow "Name (role)". Entries that are not a person (for example
     * "…a další") have no initials and stay plain text.
     *
     * @return array{name: string, role: string, initials: ?string}
     */
    public static function person(WP_Post $post): array
    {
        [$name, $role] = self::nameAndRole(get_the_title($post));
        $words = array_slice(preg_split('/\s+/u', trim(preg_replace('/[„“"].*?[„“"]/u', '', $name))), 0, 2);

        return [
            'name' => $name,
            'role' => $role,
            'initials' => preg_match('/^\p{L}/u', $name) ? mb_strtoupper(implode('', array_map(static fn (string $word): string => mb_substr($word, 0, 1), $words))) : null,
        ];
    }

    /** @return array{string, string} "Name (role)" of a people post or a kitchen caption. */
    private static function nameAndRole(string $html): array
    {
        $name = trim(html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return preg_match('/^(.*?)\s*\(([^)]+)\)\s*$/u', $name, $parts) ? [$parts[1], $parts[2]] : [$name, ''];
    }

    /**
     * The kitchen crew lives on the page `kuchyne`: the photos of its gallery
     * are the cooks (caption "Name (role)"), as many as the gallery has.
     * Null without the page.
     *
     * @return array{title: string, url: string, cooks: array<int, array{int, string, string}>, text: string}|null Cooks: photo ID, name and role.
     */
    public static function kitchen(): ?array
    {
        $page = get_page_by_path(self::KITCHEN);
        if (! $page instanceof WP_Post || $page->post_status !== 'publish') {
            return null;
        }

        $cooks = [];
        $text = [];
        foreach (parse_blocks($page->post_content) as $block) {
            if ($block['blockName'] !== 'core/gallery') {
                $text[] = $block;
                continue;
            }
            foreach ($block['innerBlocks'] as $photo) {
                $cooks[] = [(int) ($photo['attrs']['id'] ?? 0), ...self::nameAndRole($photo['innerHTML'])];
            }
        }

        return [
            'title' => html_entity_decode(wp_strip_all_tags(get_the_title($page)), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'url' => (string) get_permalink($page),
            'cooks' => $cooks,
            'text' => apply_filters('the_content', serialize_blocks($text)),
        ];
    }

    /**
     * Portraits above the text of the kitchen page: one row, on phones two or three columns so that no cook stays alone.
     *
     * @param array<int, array{int, string, string}> $cooks Photo ID, name and role.
     */
    private static function cooks(array $cooks): string
    {
        $items = '';
        foreach ($cooks as [$photo, $name, $role]) {
            $items .= '<li class="tj:min-w-0"><span class="tj-frame tj:aspect-4/5">' . wp_get_attachment_image($photo, 'medium_large', false, ['loading' => 'lazy', 'alt' => $name, 'sizes' => '(max-width: 35rem) 45vw, 12rem']) . '</span>'
                . '<span class="tj:mt-[.6rem] tj:block tj:leading-[1.25] tj:font-bold">' . esc_html($name) . '</span>'
                . ($role !== '' ? '<span class="tj:block tj:text-[.9rem] tj:leading-[1.35] tj:text-muted">' . esc_html($role) . '</span>' : '') . '</li>';
        }

        return $items === '' ? '' : '<ul class="tj:m-0 tj:grid tj:list-none tj:gap-x-3 tj:gap-y-6 tj:p-0 tj:sm:auto-cols-[minmax(0,11.625rem)] tj:sm:grid-flow-col tj:sm:grid-cols-none tj:sm:gap-x-4 '
            . (count($cooks) % 3 === 1 ? 'tj:grid-cols-2' : 'tj:grid-cols-3') . '">' . $items . '</ul>';
    }

    /** Profile text without its embedded portrait: the dialog shows the featured image instead. */
    public static function personContent(WP_Post $post): string
    {
        $content = apply_filters('the_content', $post->post_content);
        if (! has_post_thumbnail($post)) {
            return $content;
        }

        return preg_replace([
            '#<figure\b[^>]*>\s*(?:<a\b[^>]*>\s*)?<img\b[^>]*>(?:\s*</a>)?.*?</figure>#is',
            '#<p>\s*(?:<a\b[^>]*>\s*)?<img\b[^>]*>(?:\s*</a>)?\s*</p>#is',
            '#(?:<a\b[^>]*>\s*)?<img\b[^>]*>(?:\s*</a>)?#is',
        ], '', $content) ?? $content;
    }

    /**
     * One post or page as it is shown on its own page and in the homepage
     * dialog: a person gets the portrait beside the profile, other posts their
     * featured image when the text has no photo of its own.
     *
     * @return array{title: string, meta: string, html: string}
     */
    public static function article(WP_Post $post): array
    {
        $previous = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = $post;
        setup_postdata($post);
        $content = apply_filters('the_content', $post->post_content);
        wp_reset_postdata();
        $GLOBALS['post'] = $previous;

        $title = html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($post->post_type === 'post' && has_category('lide', $post)) {
            $person = self::person($post);
            $portrait = has_post_thumbnail($post)
                ? '<figure class="tj-frame tj:m-0 tj:aspect-4/5 tj:overflow-hidden tj:rounded-2xl tj:bg-sand tj:max-sm:w-[min(70%,15rem)] tj:[&_img]:block tj:[&_img]:size-full tj:[&_img]:object-cover" data-zoom>' . get_the_post_thumbnail($post, 'medium_large', ['alt' => $person['name']]) . '</figure>'
                : '';

            return [
                'title' => $person['name'],
                'meta' => $person['role'] !== '' ? $person['role'] : 'Náš tým',
                'html' => '<div class="tj:grid tj:items-start tj:gap-6 tj:sm:grid-cols-[minmax(0,15rem)_minmax(0,1fr)] tj:[&>:only-child]:col-span-full">' . $portrait
                    . '<div class="tj-prose tj-person">' . self::personContent($post) . '</div></div>',
            ];
        }

        if ($post->post_type === 'page' && $post->post_name === self::KITCHEN && ($kitchen = self::kitchen())) {
            return ['title' => $title, 'meta' => 'Náš tým', 'html' => '<div data-zoom>' . self::cooks($kitchen['cooks']) . '</div><div class="tj-prose tj:mt-8">' . $kitchen['text'] . '</div>'];
        }

        $lead = has_post_thumbnail($post) && ! str_contains($content, '<img')
            ? '<figure class="tj:m-0 tj:mb-6 tj:[&_img]:block tj:[&_img]:h-auto tj:[&_img]:w-full tj:[&_img]:rounded-2xl" data-zoom>' . get_the_post_thumbnail($post, 'large') . '</figure>'
            : '';
        // Every dialog names where it belongs above its title, pages too, so the title starts at the same height everywhere.
        $meta = match (true) {
            $post->post_type === 'page' && in_array($post->post_name, self::PARENTS_PAGES, true) => 'Pro rodiče',
            $post->post_type !== 'post' => 'Táborová jízda',
            has_category('taborove_aktivity', $post) => 'Program tábora',
            // A date never wraps (non-breaking spaces), also in the dialog header next to its buttons.
            default => str_replace(' ', "\u{00A0}", get_the_date('', $post)),
        };

        return ['title' => $title, 'meta' => $meta, 'html' => $lead . '<div class="tj-prose">' . $content . '</div>'];
    }

    /** @return array<string, array{label: string, posts: WP_Post[], content: array<int, string>, cover: string}> */
    public static function activityGroups(): array
    {
        $grouped = [];
        foreach (self::posts('taborove_aktivity') as $post) {
            foreach (self::ACTIVITY_GROUPS as $key => [, $slugs]) {
                $position = array_search($post->post_name, $slugs, true);
                if ($position !== false) {
                    $grouped[$key][$position] = $post;
                    continue 2;
                }
            }
            $grouped['dalsi'][] = $post;
        }

        $groups = [];
        foreach (array_keys(self::ACTIVITY_GROUPS + ['dalsi' => null]) as $key) {
            if (empty($grouped[$key])) {
                continue;
            }
            ksort($grouped[$key]);
            $posts = array_values($grouped[$key]);
            $content = [];
            foreach ($posts as $post) {
                $content[$post->ID] = apply_filters('the_content', $post->post_content);
            }
            $groups[$key] = [
                'label' => self::ACTIVITY_GROUPS[$key][0] ?? 'Další aktivity',
                'posts' => $posts,
                'content' => $content,
                'cover' => self::activityCover($posts, $content),
            ];
        }

        return $groups;
    }

    /** First featured image of the group, or else the first photo of its (gallery) content. */
    private static function activityCover(array $posts, array $content): string
    {
        foreach ($posts as $post) {
            if (has_post_thumbnail($post)) {
                return get_the_post_thumbnail($post, 'medium_large', ['loading' => 'lazy', 'alt' => '']);
            }
        }
        foreach ($content as $html) {
            if (preg_match('/<img[^>]+src="([^"]+)"/i', $html, $match)) {
                $attachmentId = attachment_url_to_postid(preg_replace('/-\d+x\d+(?=\.[a-z]+$)/i', '', $match[1]));

                return ($attachmentId ? wp_get_attachment_image($attachmentId, 'medium_large', false, ['loading' => 'lazy', 'alt' => '']) : '')
                    ?: '<img src="' . esc_url($match[1]) . '" alt="" loading="lazy">';
            }
        }

        return '';
    }

    /** @return array<int, array{year: int, title: string, youtubeId: string, thumbnail: string, posts: WP_Post[]}> */
    public static function pastSeasons(Season $season): array
    {
        $seasons = array_filter(SeasonArchive::all(), static fn (array $archived): bool => $archived['year'] < $season->year());

        return array_values(array_map(static function (array $archived): array {
            $category = $archived['categorySlug'] ? get_category_by_slug($archived['categorySlug']) : null;
            $archived['posts'] = $category ? get_posts(['cat' => $category->term_id, 'numberposts' => -1, 'post_status' => 'publish']) : [];

            return $archived;
        }, $seasons));
    }

    /** FAQ questions end with an ellipsis ("Jak se přihlásit…"); the open/close marker already says there is more. */
    public static function faq(): string
    {
        $page = get_page_by_path('informace-pro-rodice');
        if (! $page instanceof WP_Post) {
            return '';
        }

        return preg_replace('/\s*(?:…|\.{3}|&hellip;|&#8230;)\s*(<\/summary>)/u', '$1', apply_filters('the_content', $page->post_content)) ?? '';
    }

    /**
     * The Dokumenty page split into download links (PDF by URL or by an "(pdf)"
     * label) and the rest of the page as notes.
     *
     * @return array{html: string, links: string[], notes: string}
     */
    public static function documents(): array
    {
        $page = get_page_by_path('dokumenty');
        if (! $page instanceof WP_Post) {
            return ['html' => '', 'links' => [], 'notes' => ''];
        }

        $links = [];
        $html = preg_replace_callback('/<a\b([^>]*)>(.*?)<\/a>/is', static function (array $link) use (&$links): string {
            $isDocument = preg_match('/href="[^"]+\.pdf(?:[?#][^"]*)?"/i', $link[1]) || stripos(wp_strip_all_tags($link[2]), '(pdf)') !== false;
            if (! $isDocument) {
                return $link[0];
            }
            // Shorter label: no "(pdf)" suffix; the instruction after a dash becomes a hint line.
            $label = preg_replace('/\s*\(pdf\)\s*$/i', '', $link[2]) ?? $link[2];
            $label = preg_replace_callback(
                '/(?:\s|&nbsp;)+(?:[–-]|&#821[12];|&ndash;)(?:\s|&nbsp;)+([^<]*)$/u',
                static fn (array $hint): string => '<span class="tj:text-[.8rem] tj:font-semibold tj:text-muted">' . trim($hint[1]) . '</span>',
                $label
            ) ?? $label;
            $links[] = '<a' . $link[1] . ' data-document><span class="tj:grid tj:gap-[.15rem]">' . $label . '</span></a>';

            return '<a' . $link[1] . ' data-document>' . $link[2] . '</a>';
        }, apply_filters('the_content', $page->post_content)) ?? '';

        // The rest of the page: list items without a download become paragraphs.
        $notes = preg_replace('/<li\b[^>]*>(?:(?!<\/li>).)*data-document(?:(?!<\/li>).)*<\/li>/is', '', $html) ?? '';
        $notes = preg_replace(['/<li\b[^>]*>/i', '/<\/li>/i', '/<\/?ul\b[^>]*>/i'], ['<p>', '</p>', ''], $notes) ?? '';

        return ['html' => $html, 'links' => $links, 'notes' => trim($notes)];
    }
}
