<?php
/**
 * Key facts about the camp (hero, registration page). Colours follow the
 * surrounding text, so the list works on paper and on the night hero.
 *
 * On the home page the hero adds the countdown to the departure as one more row (phones only: wide screens show it on
 * the picture, front-page.php), the days like the other values, the clock small like the sibling price.
 *
 * @var array{facts: array<string, string>, map?: ?string, sibling?: ?string, class?: string, countdown?: ?array{target: string, days: int, clock: array<string, int>}, clock?: callable} $args
 */
use TaborovaJizda\Theme\Home;
?>
<dl class="tj:m-0 tj:grid tj:grid-cols-2 tj:gap-x-8 tj:gap-y-4 <?php echo esc_attr($args['class'] ?? ''); ?>" aria-label="Základní informace o táboře">
	<?php foreach ($args['facts'] as $label => $value) : ?>
		<div class="tj:min-w-0 <?php echo $label === 'Přihlášky' ? 'tj:col-span-full' : ''; ?>">
			<dt class="tj:text-[.85rem] tj:font-semibold tj:opacity-70"><?php echo esc_html($label); ?></dt>
			<dd class="tj:m-0 tj:text-[1.1rem] tj:leading-snug tj:font-bold">
				<?php if ($label === 'Místo' && ! empty($args['map'])) : ?>
					<a class="tj:text-inherit tj:underline tj:decoration-current/40 tj:decoration-[1.5px] tj:underline-offset-[.22em] tj:transition-colors tj:hover:decoration-current" href="<?php echo esc_url($args['map']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($value); ?><span class="tj:sr-only"> (otevře Google Mapy v novém okně)</span></a>
				<?php else : ?>
					<?php echo esc_html(Home::dashes($value)); ?>
				<?php endif; ?>
				<?php if ($label === 'Cena' && ! empty($args['sibling'])) : ?>
					<span class="tj:block tj:text-[.85rem] tj:font-semibold tj:opacity-80">(sourozenec <?php echo esc_html($args['sibling']); ?>)</span>
				<?php endif; ?>
			</dd>
		</div>
	<?php endforeach; ?>
	<?php if (! empty($args['countdown']) && isset($args['clock'])) : ?>
		<div class="tj:col-span-full tj:min-[60rem]:hidden" data-countdown="<?php echo esc_attr($args['countdown']['target']); ?>">
			<dt class="tj:text-[.85rem] tj:font-semibold tj:opacity-70">Do odjezdu zbývá</dt>
			<dd class="tj:m-0 tj:text-[1.1rem] tj:leading-snug tj:font-bold">
				<span aria-hidden="true"><span data-countdown-unit="d"><?php echo esc_html((string) $args['countdown']['days']); ?></span>&nbsp;<span data-countdown-word><?php echo esc_html(Home::dayWord($args['countdown']['days'])); ?></span>
				<span class="tj:ml-1 tj:text-[.85rem] tj:font-semibold tj:tabular-nums tj:opacity-80"><?php echo ($args['clock'])($args['countdown']['clock']); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside ?></span></span>
				<span class="tj:sr-only"><?php echo esc_html(Home::days($args['countdown']['days'])); ?></span>
			</dd>
		</div>
	<?php endif; ?>
</dl>
