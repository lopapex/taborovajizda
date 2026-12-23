<?php
declare(strict_types=1);

use TaborovaJizda\Theme\Home;

get_header();

$season = taborovajizda_season();
$year = $season->year();
$ended = $season->hasEnded();
$registers = $season->acceptsRegistrations();
$debugCta = ! $registers && taborovajizda_debug_registration_cta();
$map = Home::map($season);
$trailer = taborovajizda_season_archive($year)[0] ?? null;
$pinned = Home::pinnedIds();
$about = Home::about(get_post());
$documents = Home::documents();
$part = static fn (string $name, array $args) => get_template_part('template-parts/' . $name, null, $args);
$plain = static fn (string $html): string => html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
// A copy in web_images/youtube/<id>.jpg keeps the page from calling Google before the visitor clicks play.
$youtubeThumbnail = static fn (array $video): string => is_readable(get_theme_file_path('web_images/youtube/' . $video['youtubeId'] . '.jpg'))
	? get_theme_file_uri('web_images/youtube/' . rawurlencode($video['youtubeId']) . '.jpg')
	: sprintf('https://i.ytimg.com/vi/%s/%s.jpg', rawurlencode($video['youtubeId']), rawurlencode($video['thumbnail']));
$youtubeUrl = static fn (array $video): string => 'https://www.youtube.com/watch?v=' . rawurlencode($video['youtubeId']);
$player = static function (array $video, string $title) use ($youtubeThumbnail, $youtubeUrl): void { ?>
	<div class="youtube-player youtube-player--box" data-id="<?php echo esc_attr($video['youtubeId']); ?>" data-title="<?php echo esc_attr($title); ?>" data-thumbnail="<?php echo esc_url($youtubeThumbnail($video)); ?>">
		<a href="<?php echo esc_url($youtubeUrl($video)); ?>" target="_blank" rel="noopener noreferrer">Přehrát trailer na YouTube</a>
	</div>
<?php };

/** News, always right under the hero: the lead story and every other item of the season's year (older years live in "Minulé ročníky"). */
$newsSection = static function () use ($part, $year, $pinned, $plain): void {
	$news = Home::news($year);
	$lead = $news[0] ?? null;
	$rest = array_slice($news, 1);
	?>
	<section class="tj-section tj-vivid tj:[--tj-band:var(--tj-color-band-sun)]" aria-labelledby="news-heading">
		<?php $part('section-heading', ['anchor' => 'aktuality', 'id' => 'news-heading', 'title' => 'Aktuality ' . $year]); ?>
		<?php if ($lead) : ?>
			<?php // A lone story takes the whole band (its title beside its text on a wide screen) instead of leaving half of it empty. ?>
			<div class="tj-flow tj:mt-9 tj:grid tj:items-start tj:gap-x-12 tj:gap-y-8 <?php echo $rest ? 'tj:lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)] tj:lg:items-stretch' : ''; ?>" data-dialog-sequence>
				<?php
				$image = Home::newsCardImage($lead, apply_filters('the_content', $lead->post_content));
				$solo = ! $rest && ! $image;
				// The newest story is marked as new until this visitor opens it (remembered in the browser, initialiseNewsBadge), and for six weeks at most: a new visitor does not get an old story as new.
				$fresh = (time() - (int) get_post_time('U', true, $lead)) < 42 * DAY_IN_SECONDS;
				// The lead story and the list beside it start and end level: the card fills the row (its photo takes the extra
				// height). Only beside a long list would the photo grow out of shape, so there the card follows the scroll.
				$leadSticky = $image && count($rest) > 8;
				$leadCard = $leadSticky ? 'tj-news-sticky tj:lg:sticky tj:lg:top-26 tj:lg:self-start' : 'tj:lg:h-full';
				// One to three stories fill the height of the lead card with their opening words; up to eight are rows that share it.
				$openWords = [1 => 120, 2 => 40, 3 => 20][count($rest)] ?? 0;
				?>
				<?php // The lead story is a night card: on the yellow band it reads as part of the hero above, not as a white box. ?>
				<?php // Hover: the card lifts and tips a little like a picked-up note, the title lights up in sun and "Číst dál" slides its arrow. ?>
				<article class="tj-card tj:relative tj:border-0 tj:bg-night tj:text-on-night tj:[&_:focus-visible]:outline-sun tj:[--tj-color-muted:var(--tj-color-on-night-muted)] tj:[--wp--preset--color--muted:var(--tj-color-on-night-muted)] tj:transition-[transform,box-shadow] tj:duration-300 tj:ease-(--tj-ease-out) tj:hover:shadow-[0_1.25rem_2.5rem_rgb(15_33_51/.35)] tj:motion-safe:hover:[transform:translateY(-6px)_rotate(-.6deg)] tj:active:[transform:translateY(-2px)_scale(.99)] <?php echo $leadCard; ?>">
					<a class="tj:group/lead tj:flex tj:h-full tj:flex-col tj:text-inherit tj:no-underline" data-news-id="<?php echo esc_attr((string) $lead->ID); ?>" href="<?php echo esc_url(get_permalink($lead)); ?>" data-sequence-title="<?php echo esc_attr($plain(get_the_title($lead))); ?>">
						<?php if ($image) : ?><span class="tj-frame tj:aspect-16/9 tj:rounded-none <?php echo $leadSticky ? '' : 'tj:lg:relative tj:lg:grow tj:lg:[&_img]:absolute tj:lg:[&_img]:inset-0'; ?>"><?php echo $image; // phpcs:ignore WordPress.Security.EscapeOutput -- core image markup ?></span><?php endif; ?>
						<?php if ($fresh) : ?><span hidden data-news-new="<?php echo esc_attr((string) $lead->ID); ?>" class="tj-burst tj:absolute tj:top-3 tj:right-3 tj:z-2 tj:rounded-full tj:bg-ember tj:px-3 tj:py-1 tj:text-[.85rem] tj:font-bold tj:text-white"><span>Novinka!</span></span><?php endif; ?>
						<span class="tj:flex tj:flex-col tj:justify-center tj:p-[clamp(1.25rem,3vw,2.25rem)] <?php echo $image ? '' : 'tj:flex-1'; ?> <?php echo $solo ? 'tj:lg:grid tj:lg:grid-cols-[minmax(0,.85fr)_minmax(0,1.15fr)] tj:lg:items-start tj:lg:gap-x-12 tj:lg:px-[clamp(2rem,4vw,3.5rem)]' : ''; ?>">
							<span class="tj:block">
							<span class="tj-meta tj:block"><span class="tj:whitespace-nowrap"><?php echo esc_html(get_the_date('', $lead)); ?></span><?php echo in_array($lead->ID, $pinned, true) ? ' · důležité' : ''; ?></span>
							<span class="tj-h3 tj:block tj:transition-colors tj:duration-200 tj:group-hover/lead:text-sun <?php echo $image ? 'tj:text-[1.5rem]' : 'tj:text-[clamp(1.6rem,2.8vw,2.4rem)] tj:leading-[1.1]'; ?>"><?php echo esc_html($plain(get_the_title($lead))); ?></span>
							</span>
							<span class="tj:flex tj:flex-col">
							<span class="tj:mt-3 tj:block tj:leading-[1.55] tj:text-muted <?php echo $solo ? 'tj:lg:mt-0' : ''; ?>"><?php echo esc_html(Home::excerpt($lead, $image ? 30 : 50)); ?></span>
							<span class="tj-cue tj:mt-5 tj:inline-flex tj:items-center tj:gap-2 tj:self-start tj:font-bold tj:text-sun" aria-hidden="true">Číst dál<svg class="tj:size-5 tj:transition-transform tj:duration-200 tj:ease-(--tj-ease-out) tj:motion-safe:group-hover/lead:translate-x-1.5" viewBox="0 0 20 20" fill="none"><path d="M4 10h11m-4.5-4.5L15 10l-4.5 4.5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
							</span>
						</span>
					</a>
				</article>
				<?php if ($rest) : ?>
				<div>
						<ul class="tj-news-list tj:m-0 tj:list-none tj:p-0 <?php echo $leadSticky ? '' : 'tj:lg:flex tj:lg:h-full tj:lg:flex-col'; ?>">
							<?php foreach ($rest as $post) : ?>
								<li class="tj:border-b tj:border-ink/12 tj:first:border-t <?php echo $leadSticky ? '' : 'tj:lg:flex-1'; ?>">
									<?php // On hover a light pill rises behind the row, the title nudges right and the arrow slides in; on touch the faint arrow alone says "open". ?>
									<a class="tj:group tj:relative tj:isolate tj:grid tj:min-h-[56px] tj:gap-x-5 tj:py-4 tj:pr-10 tj:text-inherit tj:no-underline tj:sm:grid-cols-[6.5rem_minmax(0,1fr)] tj:sm:items-baseline tj:before:absolute tj:before:inset-x-[-.75rem] tj:before:inset-y-1.5 tj:before:-z-1 tj:before:rounded-xl tj:before:bg-surface/0 tj:before:scale-[.97] tj:before:transition-[background-color,scale] tj:before:duration-200 tj:before:ease-(--tj-ease-out) tj:hover:before:bg-surface/70 tj:hover:before:scale-100 tj:focus-visible:before:bg-surface/70 tj:active:before:scale-[.98] <?php echo $openWords ? 'tj-news-open tj:lg:flex tj:lg:h-full tj:lg:flex-col tj:lg:items-start' : ($leadSticky ? '' : 'tj:lg:h-full tj:lg:content-center'); ?>" href="<?php echo esc_url(get_permalink($post)); ?>" data-sequence-title="<?php echo esc_attr($plain(get_the_title($post))); ?>">
										<span class="tj:text-[.9rem] tj:font-semibold tj:whitespace-nowrap tj:text-muted tj:tabular-nums"><?php echo esc_html(get_the_date('j. n. Y', $post)); ?></span>
										<span class="tj-news-title tj:text-[1.1rem] tj:leading-snug tj:font-bold tj:transition-[color,translate] tj:duration-200 tj:ease-(--tj-ease-out) tj:group-hover:text-link tj:motion-safe:group-hover:translate-x-1"><?php echo esc_html($plain(get_the_title($post))); ?></span>
										<?php if ($openWords) : ?>
											<span class="tj:mt-3 tj:hidden tj:leading-[1.6] tj:text-muted tj:lg:block"><?php echo esc_html(Home::excerpt($post, $openWords)); ?></span>
											<span class="tj-cue tj:mt-auto tj:hidden tj:items-center tj:gap-2 tj:pt-5 tj:font-bold tj:lg:inline-flex" aria-hidden="true">Číst dál<svg class="tj:size-5 tj:transition-transform tj:duration-200 tj:ease-(--tj-ease-out) tj:motion-safe:group-hover:translate-x-1.5" viewBox="0 0 20 20" fill="none"><path d="M4 10h11m-4.5-4.5L15 10l-4.5 4.5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
										<?php endif; ?>
										<svg class="<?php echo $openWords ? 'tj:lg:hidden' : ''; ?> tj:absolute tj:top-1/2 tj:right-1 tj:size-5 tj:-translate-y-1/2 tj:text-link tj:opacity-35 tj:transition-[opacity,translate] tj:duration-200 tj:ease-(--tj-ease-out) tj:group-hover:opacity-100 tj:motion-safe:group-hover:translate-x-1 tj:group-focus-visible:opacity-100" viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M4 10h11m-4.5-4.5L15 10l-4.5 4.5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
									</a>
								</li>
							<?php endforeach; ?>
						</ul>
				</div>
				<?php endif; ?>
			</div>
		<?php else : ?>
			<p class="tj-lead">Nové zprávy z tábora brzy přidáme.</p>
		<?php endif; ?>
	</section>
	<?php
};
// The countdown to the departure, from the opening of registrations (Season::countdownTarget). Wide screens: a
// narration box on the picture's plain red. Phones: a row of the facts under the button (template-parts/facts.php),
// where the date is, because the picture is too small for a box there. The page may come from a cache, so
// initialiseCountdown counts again from the visitor's clock every second and removes both at zero.
$countdown = null;
if ($countdownTarget = $season->countdownTarget()) {
	$left = max(0, $countdownTarget->getTimestamp() - time());
	$countdown = [
		'target' => $countdownTarget->format(DATE_ATOM),
		'days' => intdiv($left, 86400),
		'clock' => ['h' => intdiv($left % 86400, 3600), 'm' => intdiv($left % 3600, 60), 's' => $left % 60],
	];
}
$countdownClock = static fn (array $clock): string => implode(':', array_map(
	static fn (string $unit, int $value): string => '<span data-countdown-unit="' . esc_attr($unit) . '">' . esc_html(str_pad((string) $value, 2, '0', STR_PAD_LEFT)) . '</span>',
	array_keys($clock),
	$clock,
));
?>
<main id="main-content">
	<?php // Fills the first screen (viewport minus the header, plus the part the next band's curve covers); the illustration takes whatever height the text leaves. ?>
	<section class="tj:flex tj:min-h-[calc(100svh-4.5rem+clamp(1.5rem,4vw,3.25rem))] tj:flex-col tj:bg-night tj:text-on-night" aria-labelledby="hero-title">
		<?php // The whole illustration always stays visible: the stage around it takes the colours of its edges, and once it is as tall as the picture the text below takes the rest of the screen. ?>
		<div class="tj-hero-stage tj:relative tj:grid tj:min-h-[clamp(8rem,26vw,22rem)] tj:flex-1 tj:place-items-center tj:overflow-hidden">
			<div class="tj-hero-art" role="img" aria-label="<?php echo esc_attr(sprintf('Ilustrace ročníku %d: %s', $year, Home::dashes($season->title()))); ?>"></div>
			<?php if ($countdown) : ?>
				<div class="tj-countdown tj-countdown-stage" data-countdown="<?php echo esc_attr($countdown['target']); ?>">
					<p class="tj-countdown-label">Do odjezdu zbývá</p>
					<p class="tj-countdown-time" aria-hidden="true">
						<b class="tj-countdown-days" data-countdown-unit="d"><?php echo esc_html((string) $countdown['days']); ?></b>
						<span class="tj-countdown-rest">
							<span class="tj-countdown-word" data-countdown-word><?php echo esc_html(Home::dayWord($countdown['days'])); ?></span>
							<span class="tj-countdown-clock"><?php echo $countdownClock($countdown['clock']); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside ?></span>
						</span>
					</p>
					<p class="tj:sr-only"><?php echo esc_html(sprintf('Do odjezdu na tábor zbývá %s.', Home::days($countdown['days']))); ?></p>
				</div>
			<?php endif; ?>
		</div>
		<div class="tj-container tj:relative tj:grid tj:grow-[.001] tj:content-start tj:gap-x-16 tj:gap-y-7 tj:pt-[clamp(2.75rem,5vw,3.75rem)] tj:pb-[clamp(5rem,10vw,8rem)] tj:min-[60rem]:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)] tj:min-[60rem]:grid-rows-[auto_1fr]">
			<p class="tj-season-name tj:absolute tj:top-0 tj:left-0 tj:-translate-y-[62%]"><span><?php echo esc_html(Home::dashes($season->title()) . ' ' . $year); ?></span></p>
			<div class="tj-enter tj:min-w-0 tj:min-[60rem]:col-start-1 tj:min-[60rem]:row-start-1">
				<h1 id="hero-title" class="tj-h1"><?php echo esc_html(Home::heroTitle($season)); ?></h1>
				<p class="tj:mt-5 tj:mb-0 tj:max-w-136 tj:text-[clamp(1.05rem,1.5vw,1.25rem)] tj:leading-[1.55] tj:text-on-night-muted">
					<?php echo $ended
						? esc_html(sprintf('Léto %d je za námi. Termín dalšího tábora a otevření přihlášek oznámíme tady a na sociálních sítích.', $year))
						: 'Dva týdny her, výprav a kamarádství v Plátěné osadě v Českém ráji.'; ?>
				</p>
			</div>
			<?php // Phones: the buttons come before the facts, so the main action stays on the first screen. ?>
			<div class="tj-enter tj:flex tj:min-w-0 tj:flex-col tj:min-[60rem]:col-start-2 tj:min-[60rem]:row-span-2 tj:min-[60rem]:row-start-1 tj:min-[60rem]:pt-2">
				<?php $part('facts', ['facts' => Home::facts($season, true), 'map' => $map['google'], 'sibling' => $season->siblingDiscount() > 0 ? $season->formattedSiblingPrice() : null, 'countdown' => $countdown, 'clock' => $countdownClock]); ?>
				<div class="tj:mt-7 tj:flex tj:flex-wrap tj:gap-3 tj:max-[60rem]:order-first tj:max-[60rem]:mt-0 tj:max-[60rem]:mb-8">
					<?php if ($registers || $debugCta) : ?>
						<a class="tj-btn <?php echo $debugCta ? 'tj-debug' : ''; ?>" href="<?php echo esc_url(Home::registrationUrl()); ?>"><?php echo esc_html(Home::registrationCta($season)); ?></a>
					<?php endif; ?>
					<?php if ($trailer) : ?>
						<a class="tj-btn <?php echo $registers || $debugCta ? 'tj-btn-quiet' : ''; ?>" href="<?php echo esc_url($youtubeUrl($trailer)); ?>" data-dialog-open="trailer">
							<svg class="tj:size-[.85rem] tj:flex-none" viewBox="0 0 12 12" aria-hidden="true"><path d="M2 1.2v9.6a.6.6 0 0 0 .92.5l7.5-4.8a.6.6 0 0 0 0-1L2.92.7A.6.6 0 0 0 2 1.2Z" fill="currentColor"/></svg>
							<?php echo esc_html(sprintf('Přehrát trailer %d', $trailer['year'])); ?>
						</a>
					<?php endif; ?>
					<?php if (! $registers && ! $debugCta) : ?><a class="tj-btn <?php echo $trailer ? 'tj-btn-quiet' : ''; ?>" href="#o-tabore">Poznat tábor</a><?php endif; ?>
				</div>
			</div>
			<?php // The social links on the first screen, at every width: under the intro on a wide screen, last on a phone (after the main action and the facts). The rail at the left edge (footer.php) shows only once this screen is left. ?>
			<div class="tj-enter tj:flex tj:min-w-0 tj:flex-wrap tj:items-center tj:gap-x-4 tj:gap-y-3 tj:min-[60rem]:col-start-1 tj:min-[60rem]:row-start-2 tj:min-[60rem]:self-start">
				<span class="tj:text-[.95rem] tj:font-semibold tj:text-on-night-muted">Sledujte nás</span>
				<?php get_template_part('template-parts/social-links', null, ['attributes' => ' aria-label="Sociální sítě"']); ?>
			</div>
		</div>
		<?php if ($trailer) : ?>
			<?php $part('dialog', [
				'id' => 'trailer',
				'meta' => 'Trailer ' . $trailer['year'],
				'title' => Home::dashes($trailer['title']),
				'close' => 'Zavřít trailer',
				'content' => static fn () => $player($trailer, sprintf('Trailer %d: %s', $trailer['year'], $trailer['title'])),
			]); ?>
		<?php endif; ?>
	</section>

	<?php $newsSection(); ?>

	<section class="tj-section tj:grid tj:items-center tj:gap-[clamp(2rem,6vw,5rem)] <?php echo $about['image'] ? 'tj:md:grid-cols-[minmax(0,1.1fr)_minmax(0,.9fr)]' : ''; ?>" aria-labelledby="about-heading">
		<div>
			<?php $part('section-heading', ['anchor' => 'o-tabore', 'id' => 'about-heading', 'title' => 'Tábor, který tvoříme společně']); ?>
			<div class="tj-prose tj:mt-6 tj:max-w-152"><?php echo $about['intro']; // phpcs:ignore WordPress.Security.EscapeOutput -- the_content output ?></div>
			<?php if ($about['rest']) : ?>
				<a class="tj-btn tj-btn-quiet tj:mt-6" href="#pribeh" data-dialog-open="pribeh">Přečíst celý příběh</a>
				<?php $part('dialog', [
					'id' => 'pribeh',
					'meta' => 'O táboře',
					'title' => 'Tábor, který tvoříme společně',
					'close' => 'Zavřít příběh',
					'content' => static function () use ($about): void {
						echo '<div class="tj-prose">' . $about['rest'] . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- the_content output
					},
				]); ?>
			<?php endif; ?>
		</div>
		<?php if ($about['image']) : ?>
			<div class="tj-about-photo tj-flow tj:[&_figure]:m-0 tj:[&_figcaption]:hidden tj:[&_img]:block tj:[&_img]:h-auto tj:[&_img]:w-full tj:[&_img]:rotate-2 tj:[&_img]:rounded-2xl tj:[&_img]:border-8 tj:[&_img]:border-surface tj:[&_img]:shadow-lift" data-zoom><?php echo $about['image']; // phpcs:ignore WordPress.Security.EscapeOutput -- core image markup ?></div>
		<?php endif; ?>
	</section>

	<section class="tj-section tj-vivid tj:[--tj-band:var(--tj-color-band-ember)]" aria-labelledby="program-heading">
		<?php $part('section-heading', ['anchor' => 'program', 'id' => 'program-heading', 'title' => 'Co na táboře zažijeme', 'lead' => 'Dva týdny, kdy se pořád něco děje: od celotáborové hry po večerní táborák.']); ?>
		<?php if ($groups = Home::activityGroups()) : ?>
			<?php // Two by two, as before; each group is one panel of a comic strip: its picture on the left edge, its title in a caption box, the activities under it. ?>
			<ul class="tj-flow tj:m-0 tj:mt-10 tj:grid tj:list-none tj:gap-x-8 tj:gap-y-7 tj:p-0 tj:md:grid-cols-2" data-dialog-sequence>
				<?php foreach ($groups as $group) : ?>
					<li class="tj-panel tj-program tj:grid tj:min-w-0 tj:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] tj:overflow-hidden tj:rounded-2xl tj:bg-surface tj:text-ink tj:max-sm:grid-cols-[6.5rem_minmax(0,1fr)]">
						<a class="tj-frame tj:h-full tj:min-h-40 tj:rounded-none" href="<?php echo esc_url(get_permalink($group['posts'][0])); ?>" tabindex="-1" aria-hidden="true"><?php echo $group['cover']; // phpcs:ignore WordPress.Security.EscapeOutput -- core image markup ?></a>
						<div class="tj:min-w-0 tj:px-5 tj:pt-4 tj:pb-2 tj:max-sm:px-4">
							<h3 class="tj-h3 tj-program-title tj:m-0 tj:w-fit"><?php echo esc_html($group['label']); ?></h3>
							<ul class="tj:m-0 tj:mt-2 tj:list-none tj:p-0">
								<?php foreach ($group['posts'] as $post) : ?>
									<li><a class="tj-link tj:inline-flex tj:min-h-[44px] tj:items-center tj:font-semibold" href="<?php echo esc_url(get_permalink($post)); ?>"><?php echo esc_html($plain(get_the_title($post))); ?></a></li>
								<?php endforeach; ?>
							</ul>
						</div>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<p class="tj-lead">Program tábora brzy doplníme.</p>
		<?php endif; ?>
	</section>

	<section class="tj-section" aria-labelledby="people-heading">
		<?php $part('section-heading', ['anchor' => 'lide', 'id' => 'people-heading', 'title' => 'Lidé, kteří tábor tvoří', 'lead' => 'Mnozí z nás sem kdysi jezdili jako děti. Dnes tábor vedeme, fotíme a vaříme na něm. Klikněte na kohokoli a přečtěte si o něm víc.']); ?>
		<?php // The cooks share one page, so they are one ordinary tile in the kitchen's place in the team order: their portraits fill its frame two by two (an odd count gives the first one a whole row) and zoom as one picture. The line below the title names the chef; everyone is in the dialog.
		$kitchenTile = static function (): void {
			if (! ($kitchen = Home::kitchen()) || ! $kitchen['cooks']) {
				return;
			} ?>
					<li class="tj:min-w-0">
						<a class="tj:group tj:block tj:text-inherit tj:no-underline" href="<?php echo esc_url($kitchen['url']); ?>" data-sequence-title="<?php echo esc_attr($kitchen['title']); ?>">
							<span class="tj-frame tj:relative tj:aspect-4/5">
								<span class="tj:absolute tj:inset-0 tj:grid tj:auto-rows-[minmax(0,1fr)] tj:grid-cols-2 tj:transition-transform tj:duration-450 tj:ease-(--tj-ease-out) tj:group-hover:scale-[1.04] tj:[&_img]:transform-none! <?php echo count($kitchen['cooks']) % 2 ? 'tj:[&_img:first-child]:col-span-2' : ''; ?>">
									<?php foreach ($kitchen['cooks'] as [$photo]) {
										echo wp_get_attachment_image($photo, 'medium', false, ['loading' => 'lazy', 'alt' => '']);
									} ?>
								</span>
							</span>
							<span class="tj-person-name tj:mt-[.6rem] tj:block tj:leading-[1.25] tj:font-bold tj:transition-colors tj:duration-150 tj:group-hover:text-link"><?php echo esc_html($kitchen['title']); ?></span>
							<span class="tj:block tj:text-[.9rem] tj:leading-[1.35] tj:text-muted">Áda a spol.</span>
						</a>
					</li>
		<?php }; ?>
		<?php if ($people = Home::people()) : ?>
			<ul class="tj-flow tj-tilt tj:m-0 tj:mt-10 tj:grid tj:list-none tj:grid-cols-3 tj:gap-x-3 tj:gap-y-6 tj:p-0 tj:max-sm:text-[.85rem] tj:sm:gap-x-5 tj:sm:gap-y-8 tj:md:grid-cols-4 tj:lg:grid-cols-6" data-dialog-sequence>
				<?php $kitchenShown = false;
				foreach ($people as $post) :
					if (! $kitchenShown && Home::group($post) > Home::KITCHEN_GROUP) {
						$kitchenTile();
						$kitchenShown = true;
					}
					$person = Home::person($post);
					if ($person['initials'] === null) : ?>
						<li class="tj:grid tj:min-w-0 tj:place-items-center tj:rounded-2xl tj:border tj:border-dashed tj:border-ink/25 tj:p-3 tj:text-center tj:font-semibold tj:text-muted"><?php echo esc_html($person['name']); ?></li>
						<?php continue;
					endif; ?>
					<li class="tj:min-w-0">
						<a class="tj:group tj:block tj:text-inherit tj:no-underline" href="<?php echo esc_url(get_permalink($post)); ?>" data-sequence-title="<?php echo esc_attr($person['name']); ?>">
							<span class="tj-frame tj:grid tj:aspect-4/5 tj:place-items-center">
								<?php if (has_post_thumbnail($post)) : ?>
									<?php echo get_the_post_thumbnail($post, 'medium', ['loading' => 'lazy', 'alt' => '']); ?>
								<?php else : ?>
									<span class="tj:font-heading tj:text-[2rem] tj:font-extrabold tj:text-muted" aria-hidden="true"><?php echo esc_html($person['initials']); ?></span>
								<?php endif; ?>
							</span>
							<span class="tj-person-name tj:mt-[.6rem] tj:block tj:leading-[1.25] tj:font-bold tj:transition-colors tj:duration-150 tj:group-hover:text-link"><?php echo esc_html($person['name']); ?></span>
							<?php if ($person['role']) : ?><span class="tj:block tj:text-[.9rem] tj:leading-[1.35] tj:text-muted"><?php echo esc_html($person['role']); ?></span><?php endif; ?>
						</a>
					</li>
				<?php endforeach;
				if (! $kitchenShown) {
					$kitchenTile();
				} ?>
			</ul>
		<?php else : ?>
			<p class="tj-lead">Představení týmu brzy doplníme.</p>
		<?php endif; ?>
	</section>

	<section class="tj-section tj-vivid tj:[--tj-band:var(--tj-color-band-sky)]" aria-labelledby="parents-heading">
		<?php $part('section-heading', ['anchor' => 'pro-rodice', 'id' => 'parents-heading', 'title' => 'Pro rodiče', 'lead' => 'Odpovědi na to, na co se ptáte nejčastěji, a dokumenty, které budete před odjezdem potřebovat.']); ?>
		<div class="tj-flow tj:mt-10 tj:grid tj:items-start tj:gap-x-16 tj:gap-y-12 tj:lg:grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)]">
			<div data-exclusive-details>
				<h3 class="tj-h3 tj:mb-3 tj:text-[1.5rem]">Časté otázky</h3>
				<div class="tj-prose tj-faq tj:border-t tj:border-ink/14"><?php echo Home::faq(); // phpcs:ignore WordPress.Security.EscapeOutput -- the_content output ?></div>
			</div>
			<?php if ($documents['html'] !== '') : ?>
				<section class="tj:min-w-0 tj:scroll-mt-26 tj:lg:sticky tj:lg:top-26" id="dokumenty" aria-labelledby="documents-heading">
					<h3 id="documents-heading" class="tj-h3 tj:mb-3 tj:text-[1.5rem]">Dokumenty ke stažení</h3>
					<?php if ($documents['links'] !== []) : ?>
						<ul class="tj:m-0 tj:list-none tj:border-t tj:border-ink/14 tj:p-0">
							<?php foreach ($documents['links'] as $link) : ?>
								<li class="tj:border-b tj:border-ink/14 tj:[&>a]:flex tj:[&>a]:min-h-[56px] tj:[&>a]:items-center tj:[&>a]:gap-3 tj:[&>a]:py-3 tj:[&>a]:leading-[1.3] tj:[&>a]:font-bold tj:[&>a]:text-ink tj:[&>a]:no-underline tj:[&>a]:transition-colors tj:[&>a]:duration-150 tj:[&>a:hover]:text-link tj:[&>a]:before:flex-none tj:[&>a]:before:rounded-[.35rem] tj:[&>a]:before:bg-ink tj:[&>a]:before:px-[.45rem] tj:[&>a]:before:py-[.2rem] tj:[&>a]:before:text-[.7rem] tj:[&>a]:before:font-bold tj:[&>a]:before:tracking-[.04em] tj:[&>a]:before:text-paper tj:[&>a]:before:content-['PDF']"><?php echo $link; // phpcs:ignore WordPress.Security.EscapeOutput -- the_content output ?></li>
							<?php endforeach; ?>
						</ul>
						<?php if ($documents['notes'] !== '') : ?>
							<div class="tj-prose tj:mt-5 tj:text-[.95rem] tj:[&>p]:mt-0 tj:[&>p]:mb-3 tj:[&>p]:leading-[1.5] tj:[&>p:last-child]:mb-0"><?php echo $documents['notes']; // phpcs:ignore WordPress.Security.EscapeOutput -- the_content output ?></div>
						<?php endif; ?>
					<?php else : ?>
						<?php // No downloads on the page (for example while the forms are being reworked): its text as a note in the same tinted panel as the contact. ?>
						<div class="tj-panel tj-prose tj:rounded-2xl tj:bg-night/8 tj:px-5 tj:py-4 tj:text-[.95rem] tj:sm:px-6 tj:[&>p]:my-0 tj:[&>p]:leading-[1.5] tj:[&>p+p]:mt-3 tj:[&_.zvyraznit]:text-ink"><?php echo $documents['html']; // phpcs:ignore WordPress.Security.EscapeOutput -- the_content output ?></div>
					<?php endif; ?>
				</section>
			<?php endif; ?>
		</div>
	</section>

	<?php if ($pastSeasons = Home::pastSeasons($season)) : ?>
	<section class="tj-section tj:text-on-night tj:[--tj-band:var(--tj-color-night)] tj:[--tj-play:2.75rem]" aria-labelledby="archive-heading" data-post-content-url="<?php echo esc_url(Home::postContentUrl()); ?>">
		<?php $part('section-heading', ['anchor' => 'minule-rocniky', 'id' => 'archive-heading', 'title' => 'Minulé ročníky', 'lead' => 'Každý rok jiný příběh. Pusťte si trailer a přečtěte si, jak to tehdy dopadlo.']); ?>
		<div class="tj:relative tj:left-[calc(50%-50vw)] tj:mt-9 tj:w-screen">
		<div class="tj-ticker tj:font-film tj:text-[clamp(1.9rem,4vw,3rem)] tj:leading-none tj:tracking-[.03em] tj:text-sun tj:uppercase" aria-hidden="true">
			<?php foreach ([0, 1] as $copy) : ?>
				<ul>
					<?php foreach ($pastSeasons as $past) : ?>
						<li class="tj:flex tj:items-center tj:gap-6 tj:pr-6 tj:whitespace-nowrap"><?php echo esc_html(Home::dashes($past['title'])); ?><span class="tj:size-[.45em] tj:rounded-full tj:bg-ember"></span></li>
					<?php endforeach; ?>
				</ul>
			<?php endforeach; ?>
		</div>
		</div>
		<?php // The strip moves by itself, so it has to be stoppable: a small button under its right end, off the titles. ?>
		<div class="tj:mt-3 tj:flex tj:justify-end tj:nojs:hidden tj:motion-reduce:hidden">
			<button class="tj-ticker-toggle tj:inline-flex tj:min-h-11 tj:cursor-pointer tj:items-center tj:gap-2 tj:rounded-full tj:border tj:border-on-night-muted/50 tj:bg-transparent tj:px-4 tj:text-[.9rem] tj:font-semibold tj:text-on-night" type="button" data-ticker-toggle aria-pressed="false" aria-label="Zastavit běžící názvy ročníků">
				<span class="tj:flex tj:gap-[.2rem] tj:in-aria-pressed:hidden" aria-hidden="true"><span class="tj:h-[.75rem] tj:w-[.22rem] tj:rounded-[1px] tj:bg-current"></span><span class="tj:h-[.75rem] tj:w-[.22rem] tj:rounded-[1px] tj:bg-current"></span></span>
				<svg class="tj:hidden tj:size-[.75rem] tj:in-aria-pressed:block" viewBox="0 0 12 12" aria-hidden="true"><path d="M2 1.2v9.6a.6.6 0 0 0 .92.5l7.5-4.8a.6.6 0 0 0 0-1L2.92.7A.6.6 0 0 0 2 1.2Z" fill="currentColor"/></svg>
				<span class="tj:in-aria-pressed:hidden">Zastavit</span><span class="tj:hidden tj:in-aria-pressed:inline">Spustit</span>
			</button>
		</div>
		<?php // Every card spans two half columns, so the cards of a last row that is not full sit in the middle of it (centre: the classes in $lastRow), not at the left edge. ?>
		<?php // Phones show the six latest seasons; the button reveals the rest and hides it again (a shared "#rocnik-…" link reveals it too). ?>
		<?php $lastRow = 'tj:max-md:[&:nth-child(2n+1):last-child]:[grid-column:2/span_2] tj:md:max-lg:[&:nth-child(3n+1):last-child]:[grid-column:3/span_2] tj:md:max-lg:[&:nth-child(3n+1):nth-last-child(2)]:[grid-column:2/span_2] tj:lg:[&:nth-child(4n+1):last-child]:[grid-column:4/span_2] tj:lg:[&:nth-child(4n+1):nth-last-child(2)]:[grid-column:3/span_2] tj:lg:[&:nth-child(4n+1):nth-last-child(3)]:[grid-column:2/span_2]'; ?>
		<ul class="tj-flow tj-tilt tj:m-0 tj:mt-10 tj:grid tj:list-none tj:grid-cols-4 tj:gap-x-5 tj:gap-y-8 tj:p-0 tj:md:grid-cols-6 tj:lg:grid-cols-8" id="rocniky" data-seasons data-dialog-sequence>
			<?php foreach ($pastSeasons as $index => $past) :
				$dialogId = 'rocnik-' . $past['year'];
				$title = Home::dashes($past['title']);
				?>
				<li class="tj:col-span-2 tj:min-w-0 <?php echo $lastRow; ?> <?php echo $index >= 6 ? 'tj:max-md:[html.js_[data-seasons]:not(.is-all)_&]:hidden' : ''; ?>">
					<a class="tj:group tj:block tj:text-inherit tj:no-underline" href="#<?php echo esc_attr($dialogId); ?>" data-dialog-open="<?php echo esc_attr($dialogId); ?>" data-sequence-title="<?php echo esc_attr($past['year'] . ' – ' . $title); ?>">
						<span class="tj-frame tj:relative tj:aspect-video tj:bg-night tj:shadow-deep">
							<img src="<?php echo esc_url($youtubeThumbnail($past)); ?>" alt="" loading="lazy" width="480" height="270"<?php echo isset($past['thumbnailZoom']) ? ' style="scale:' . esc_attr((string) $past['thumbnailZoom']) . '"' : ''; ?>>
						</span>
						<span class="tj:mt-3 tj:block tj:text-[.9rem] tj:font-semibold tj:text-on-night-muted tj:tabular-nums"><?php echo esc_html((string) $past['year']); ?></span>
						<span class="tj-season-title tj:block tj:font-heading tj:text-[1.15rem] tj:leading-[1.2] tj:font-bold tj:underline tj:decoration-transparent tj:decoration-[1.5px] tj:underline-offset-[.22em] tj:transition-colors tj:duration-150 tj:group-hover:decoration-current"><?php echo esc_html($title); ?></span>
					</a>
					<?php $part('dialog', [
						'id' => $dialogId,
						'meta' => 'Ročník ' . $past['year'],
						'title' => $title,
						'close' => 'Zavřít ročník',
						'content' => static function () use ($past, $dialogId, $title, $player, $plain): void {
							$player($past, sprintf('Trailer tábora %d: %s', $past['year'], $title));
							if ($past['posts']) : ?>
								<h3 class="tj-h3 tj:mt-9 tj:mb-4">Články a fotografie</h3>
								<div class="tj-articles tj:border-t tj:border-ink/14" data-exclusive-accordion>
									<?php foreach ($past['posts'] as $post) : ?>
										<details class="tj:group tj:scroll-mt-4 tj:border-b tj:border-ink/14" name="<?php echo esc_attr($dialogId . '-articles'); ?>">
											<summary class="tj:flex tj:min-h-[56px] tj:cursor-pointer tj:list-none tj:items-center tj:gap-4 tj:py-3 tj:transition-colors tj:duration-150 tj:hover:text-link tj:[&::-webkit-details-marker]:hidden tj:after:mr-[.35rem] tj:after:size-[.55rem] tj:after:flex-none tj:after:rotate-45 tj:after:border-r-2 tj:after:border-b-2 tj:after:border-current tj:after:transition-[rotate] tj:after:duration-200 tj:group-open:after:rotate-[-135deg]"><span class="tj:flex-1 tj:leading-[1.3] tj:font-bold"><?php echo esc_html($plain(get_the_title($post))); ?></span><span class="tj-article-date tj:text-[.85rem] tj:whitespace-nowrap tj:text-muted tj:tabular-nums"><?php echo esc_html(get_the_date('j. n. Y', $post)); ?></span></summary>
											<div class="tj-prose tj:pt-1 tj:pb-6 tj:text-[1rem]" data-article-body data-post-id="<?php echo esc_attr((string) $post->ID); ?>">
												<p class="tj:js:in-[[data-article-body]:not([data-error])]:hidden"><a href="<?php echo esc_url(get_permalink($post)); ?>">Přečíst článek</a></p>
											</div>
										</details>
									<?php endforeach; ?>
								</div>
							<?php endif;
						},
					]); ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if (count($pastSeasons) > 6) : ?>
			<p class="tj:mt-8 tj:mb-0 tj:md:hidden tj:nojs:hidden"><button class="tj-btn tj-btn-quiet" type="button" data-seasons-all data-less="Zobrazit jen posledních 6" aria-controls="rocniky"><?php echo esc_html(sprintf('Zobrazit všech %d ročníků', count($pastSeasons))); ?></button></p>
		<?php endif; ?>
	</section>
	<?php endif; ?>

	<section class="tj-section tj-vivid tj:[--tj-band:var(--tj-color-band-grass)]" aria-labelledby="contact-heading">
		<?php $part('section-heading', ['anchor' => 'kontakt', 'id' => 'contact-heading', 'title' => 'Kontakt', 'lead' => 'Ptejte se na cokoli kolem tábora, rádi poradíme.']); ?>
		<?php
		// One panel, a shade darker than the band (a white one glared). On a wide screen the facts are one ruled strip above a full-width map; narrower they stack as rows. Phones get two wide buttons in place of the phone and e-mail links, easy to hit with a thumb. The head leader's portrait and name come from his people post and open it.
		// The organiser's address is in the footer's last line; the social links are in the footer just below.
		$label = 'tj:text-[.85rem] tj:font-semibold tj:text-muted';
		$value = 'tj:font-heading tj:text-[1.25rem] tj:leading-tight tj:font-bold tj:lg:text-[1.15rem] tj:xl:text-[1.25rem]';
		$leader = current(array_filter(Home::people(), static fn (WP_Post $post): bool => str_contains($post->post_title, 'hlavní vedoucí'))) ?: null;
		$leaderName = $leader ? trim(preg_replace('/\s*[„“"][^„“"]*[„“"]/u', '', Home::person($leader)['name'])) : 'Matěj Vašek';
		$staticMap = Home::staticMap($season);
		$email = $season->contactEmail();
		$icon = static fn (string $path): string => '<svg class="tj:size-5 tj:flex-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
		?>
		<div class="tj-panel tj-flow tj:mt-10 tj:overflow-hidden tj:rounded-2xl tj:bg-night/8">
			<dl class="tj:m-0 tj:grid tj:divide-y tj:divide-night/12 tj:px-5 tj:sm:grid-cols-2 tj:sm:gap-x-8 tj:sm:px-7 tj:lg:grid-cols-[auto_auto_auto_minmax(0,1fr)] tj:lg:gap-x-0 tj:lg:divide-x tj:lg:divide-y-0 tj:lg:px-0 tj:lg:py-5 tj:[&_dd]:m-0 tj:[&>div]:grid tj:[&>div]:content-center tj:[&>div]:gap-0.5 tj:[&>div]:py-4 tj:lg:[&>div]:px-5 tj:lg:[&>div]:py-1 tj:xl:[&>div]:px-7">
				<div class="tj:grid-cols-[auto_minmax(0,1fr)] tj:gap-x-3.5! tj:sm:col-span-full tj:lg:col-span-1">
					<dt class="<?php echo $label; ?> tj:col-start-2 tj:self-end">Hlavní vedoucí</dt>
					<dd class="tj:col-start-2 tj:self-start tj:font-heading tj:text-[1.3rem] tj:leading-tight tj:font-extrabold tj:whitespace-nowrap">
						<?php if ($leader) : ?><a class="tj-link" href="<?php echo esc_url(get_permalink($leader)); ?>"><?php echo esc_html($leaderName); ?></a><?php else : echo esc_html($leaderName); endif; ?>
					</dd>
					<?php if ($leader && has_post_thumbnail($leader)) : ?>
						<dd class="tj-portrait tj:col-start-1 tj:row-span-2 tj:row-start-1 tj:size-14 tj:overflow-hidden tj:rounded-full tj:bg-surface tj:ring-3 tj:ring-surface/70 tj:[&_img]:size-full tj:[&_img]:object-cover"><?php echo get_the_post_thumbnail($leader, 'thumbnail', ['loading' => 'lazy', 'alt' => '']); ?></dd>
					<?php endif; ?>
				</div>
				<div class="tj:max-sm:hidden!">
					<dt class="<?php echo $label; ?>">Telefon</dt>
					<dd class="<?php echo $value; ?>"><a class="tj-link tj:whitespace-nowrap" href="<?php echo esc_attr(Home::PHONE_URI); ?>"><?php echo esc_html(Home::PHONE); ?></a></dd>
				</div>
				<div class="tj:max-sm:hidden!">
					<dt class="<?php echo $label; ?>">E-mail</dt>
					<dd class="<?php echo $value; ?>"><a class="tj-link tj:whitespace-nowrap" href="mailto:<?php echo esc_attr($email); ?>"><?php echo esc_html($email); ?></a></dd>
				</div>
				<div class="tj:sm:hidden!">
					<dt class="tj:sr-only">Telefon a e-mail</dt>
					<dd class="tj:grid tj:gap-2.5">
						<a class="tj-contact-btn tj-btn tj:w-full" href="<?php echo esc_attr(Home::PHONE_URI); ?>"><?php echo $icon('<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/>'); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG ?>Zavolat <?php echo esc_html(str_replace(' ', "\u{00A0}", Home::PHONE)); ?></a>
						<a class="tj-contact-btn tj-btn tj-btn-quiet tj:w-full" href="mailto:<?php echo esc_attr($email); ?>"><?php echo $icon('<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/>'); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG ?><?php echo esc_html($email); ?></a>
					</dd>
				</div>
				<div class="tj:sm:col-span-full tj:lg:col-span-1">
					<dt class="<?php echo $label; ?>">Tábořiště</dt>
					<dd class="tj:font-semibold tj:leading-snug">Plátěná osada, Splzov u&nbsp;Železného Brodu</dd>
					<?php if ($map['google'] || $map['mapy']) : ?>
						<dd class="tj:mt-1 tj:flex tj:flex-wrap tj:gap-x-5 tj:gap-y-1 tj:text-[.95rem]">
							<?php if ($map['google']) : ?><a class="tj-link" href="<?php echo esc_url($map['google']); ?>" target="_blank" rel="noopener noreferrer">Google Mapy<span class="tj:sr-only"> (nové okno)</span></a><?php endif; ?>
							<?php if ($map['mapy']) : ?><a class="tj-link" href="<?php echo esc_url($map['mapy']); ?>" target="_blank" rel="noopener noreferrer">Mapy.cz<span class="tj:sr-only"> (nové okno)</span></a><?php endif; ?>
						</dd>
					<?php endif; ?>
				</div>
			</dl>
			<?php if ($staticMap) : ?>
				<?php // A still image instead of the live embed: it shows at once and never catches the page's scroll on a phone. It is shown at its own scale (object-fit: none), so the campsite in its centre stays under the pin at every width. The pin and the licence credit OpenStreetMap asks for are drawn here, not into the image. ?>
				<div class="tj:relative tj:h-64 tj:overflow-hidden tj:sm:h-72 tj:lg:h-88">
					<a class="tj:group tj:block tj:size-full" href="<?php echo esc_url($map['mapy'] ?? $map['google']); ?>" target="_blank" rel="noopener noreferrer">
						<img class="tj:size-full tj:object-none tj:transition-transform tj:duration-450 tj:ease-out tj:group-hover:scale-[1.03] tj:motion-reduce:transition-none" src="<?php echo esc_url($staticMap['url']); ?>" width="<?php echo (int) $staticMap['width']; ?>" height="<?php echo (int) $staticMap['height']; ?>" alt="" loading="lazy" decoding="async">
						<span class="tj:pointer-events-none tj:absolute tj:top-1/2 tj:left-1/2 tj:flex tj:-translate-x-1/2 tj:-translate-y-full tj:flex-col tj:items-center" aria-hidden="true">
							<span class="tj-map-label tj:rounded-full tj:bg-night tj:px-3.5 tj:py-1.5 tj:text-[.9rem] tj:font-bold tj:whitespace-nowrap tj:text-on-night tj:shadow-lift">Plátěná osada</span>
							<span class="tj-map-tail tj:-mt-px tj:size-0 tj:border-x-[7px] tj:border-t-8 tj:border-x-transparent tj:border-t-night"></span>
							<span class="tj-map-dot tj:mt-1 tj:size-4 tj:translate-y-1/2 tj:rounded-full tj:border-3 tj:border-white tj:bg-ember tj:shadow-lift"></span>
						</span>
						<span class="tj:sr-only">Tábořiště na mapě, Mapy.cz (nové okno)</span>
					</a>
					<a class="tj:absolute tj:right-0 tj:bottom-0 tj:rounded-tl-lg tj:bg-surface/85 tj:px-2 tj:py-0.5 tj:text-[.7rem] tj:text-muted tj:no-underline tj:hover:underline" href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">© OpenStreetMap<span class="tj:sr-only"> (nové okno)</span></a>
				</div>
			<?php elseif ($map['embed']) : ?>
				<?php // No still image for these coordinates yet (scripts/static-map.php): the live embed, its own link bar ("Report a problem | …") cropped off below the frame, the OpenStreetMap credit in the corner. ?>
				<div class="tj:relative tj:h-72 tj:overflow-hidden tj:lg:h-88">
					<iframe class="tj:absolute tj:inset-x-0 tj:top-0 tj:block tj:h-[calc(100%+1.6rem)] tj:w-full tj:border-0" src="<?php echo esc_url($map['embed']); ?>" title="<?php echo esc_attr('Mapa tábora: ' . ($season->location() ?? 'Táborová jízda')); ?>" loading="lazy" referrerpolicy="no-referrer"></iframe>
					<a class="tj:absolute tj:right-0 tj:bottom-0 tj:rounded-tl-lg tj:bg-surface/85 tj:px-2 tj:py-0.5 tj:text-[.7rem] tj:text-muted tj:no-underline tj:hover:underline" href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">© OpenStreetMap<span class="tj:sr-only"> (nové okno)</span></a>
				</div>
			<?php endif; ?>
		</div>
	</section>
	<?php // Links to other pages of the site open here instead of leaving the homepage (initialisePageDialog). ?>
	<?php $part('dialog', [
		'id' => 'page-dialog',
		'meta' => '',
		'title' => '',
		'attributes' => ' data-page-dialog data-post-content-url="' . esc_url(Home::postContentUrl()) . '"',
		'content' => static function (): void {
			echo '<div data-page-dialog-body aria-live="polite"></div>';
		},
	]); ?>
</main>
<?php get_footer(); ?>
