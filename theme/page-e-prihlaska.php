<?php
declare(strict_types=1);

use TaborovaJizda\Theme\Forms\RegistrationEmail;
use TaborovaJizda\Theme\Forms\RegistrationHandler;
use TaborovaJizda\Theme\Home;

$season = taborovajizda_season();
$remainingPlaces = $season->remainingPlaces();
$acceptsRegistrations = $season->acceptsRegistrations();
$debugForm = ! $acceptsRegistrations && taborovajizda_debug_registration_cta();
$required = '<span class="tj:text-ember" aria-hidden="true">*</span>';
// Binding reservation (season.json registration.bindingReservation, while the payment is off), see RegistrationEmail::reservation(). The form stays a registration with a note.
$reservation = RegistrationEmail::reservation();

/** One labelled form field; $control is printf markup receiving the id (and the hint id as aria-describedby). */
$field = static function (string $id, string $label, string $control, array $options = []) use ($required): void {
    $hint = $options['hint'] ?? null;
    $describedBy = $hint ? sprintf(' aria-describedby="%s-hint"', $id) : '';
    ?>
	<div class="tj:grid tj:min-w-0 tj:content-start tj:gap-[.4rem] <?php echo empty($options['wide']) ? '' : 'tj:col-span-full'; ?>">
		<label class="tj:font-semibold tj:text-ink" for="<?php echo esc_attr($id); ?>"<?php echo empty($options['date']) ? '' : ' id="' . esc_attr($id) . '-label"'; ?>><?php echo esc_html($label); ?><?php echo empty($options['required']) ? '' : ' ' . $required; ?></label>
		<?php printf($control, esc_attr($id), $describedBy); ?>
		<?php if ($hint) : ?><p class="tj:m-0 tj:text-[.9rem] tj:leading-[1.4] tj:text-muted" id="<?php echo esc_attr($id); ?>-hint"><?php echo esc_html($hint); ?></p><?php endif; ?>
	</div>
	<?php
};
$input = static fn (string $type, string $name, string $attributes = ''): string => '<input class="tj-input" type="' . $type . '" id="%1$s" name="' . $name . '"' . $attributes . '%2$s>';
$select = static fn (string $name, array $options): string => '<select class="tj-input" id="%1$s" name="' . $name . '" required%2$s><option value="">Vyberte místo</option>'
    . implode('', array_map(static fn (string $value, string $label): string => '<option value="' . esc_attr($value) . '">' . esc_html($label) . '</option>', array_keys($options), $options)) . '</select>';
$stepNav = static function (bool $back, string $next = 'Pokračovat', string $type = 'button'): void {
    ?>
	<div class="tj:mt-7 tj:flex tj:flex-wrap tj:justify-between tj:gap-3 tj:[&>:only-child]:ml-auto">
		<?php if ($back) : ?><button class="tj-btn tj-btn-quiet tj:group-[:not(.is-stepped)]/form:hidden" type="button" data-step-prev>Zpět</button><?php endif; ?>
		<button class="tj-btn <?php echo $type === 'button' ? 'tj:group-[:not(.is-stepped)]/form:hidden' : ''; ?>" type="<?php echo $type; ?>"<?php echo $type === 'button' ? ' data-step-next' : ''; ?>><?php echo esc_html($next); ?></button>
	</div>
	<?php
};
$fieldset = 'tj-card tj:m-0 tj:min-w-0 tj:overflow-visible tj:p-[clamp(1.25rem,4vw,2.25rem)] tj:[&>legend+*]:clear-both';
$legend = 'tj-h3 tj:float-left tj:mb-5 tj:w-full tj:p-0 tj:text-[clamp(1.4rem,3vw,1.75rem)]';
$grid = 'tj:grid tj:grid-cols-2 tj:gap-x-5 tj:gap-y-[1.1rem] tj:max-md:grid-cols-1';
get_header();
?>
<main id="main-content">
	<header class="tj:bg-night tj:text-on-night">
		<div class="tj:mx-auto tj:grid tj:w-[min(100%-2rem,60rem)] tj:gap-x-12 tj:gap-y-7 tj:py-[clamp(2.5rem,6vw,4rem)] tj:md:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)] tj:md:items-end">
			<div>
				<p class="tj:m-0 tj:mb-3 tj:font-semibold tj:text-on-night-muted"><?php echo esc_html(Home::dashes($season->title()) . ' ' . $season->year()); ?></p>
				<h1 class="tj-h1 tj:text-[clamp(2.1rem,5vw,3.5rem)]">Přihláška na tábor</h1>
				<p class="tj:mt-4 tj:mb-0 tj:max-w-136 tj:text-[1.1rem] tj:leading-[1.55] tj:text-on-night-muted">Čtyři krátké kroky: dítě, kontakt na Vás, zdraví a poznámky a kontrola. Sourozence přihlásíte rovnou s ním. Potvrzení pošleme na Váš e-mail.</p>
			</div>
			<?php get_template_part('template-parts/facts', null, ['facts' => Home::facts($season, false)]); ?>
		</div>
	</header>
	<article class="tj:mx-auto tj:w-[min(100%-2rem,60rem)] tj:pb-[clamp(4rem,8vw,6rem)]">
		<div class="tj:pt-8">
			<?php
			$notice = match (true) {
				! $acceptsRegistrations => '<p><strong>Přihlášky na ročník ' . esc_html((string) $season->year()) . ' jsou uzavřené.</strong> Termín dalšího ročníku zveřejníme na <a href="' . esc_url(home_url('/')) . '">hlavní stránce</a>.</p>'
					. ($debugForm ? '<p class="tj-debug">Ladicí zobrazení: formulář je vidět jen mimo produkci (lokál a stage). ' . (wp_get_environment_type() === 'staging' ? 'Odeslání zapíše přihlášku do databáze a pošle potvrzení jako na produkci.' : 'Odeslání se pouze simuluje.') . '</p>' : ''),
				$season->isFull() => '<p><strong>Tábor je již obsazen.</strong> Přihlášku zařadíme na seznam náhradníků. Když se uvolní místo, ozveme se.</p>',
				$remainingPlaces !== null && $remainingPlaces < 20 => '<p><strong>Tábor se rychle plní.</strong> Počet volných míst: ' . esc_html((string) $remainingPlaces) . '.</p>',
				default => '',
			};
			if ($reservation && ($acceptsRegistrations || $debugForm)) {
				$notice .= '<p><strong>Letos formou závazné rezervace.</strong> Zapisujeme se do spolkového rejstříku, a proto přihláška letos slouží jako závazná rezervace místa. Dokumenty a pokyny k platbě Vám pošleme e-mailem hned, jak bude zápis úředně hotový. Zatím prosím nic neplaťte.</p>';
			}
			?>
			<?php if ($notice !== '') : ?>
				<div class="tj-caption tj:mb-6 tj:rounded-xl tj:bg-sand tj:px-5 tj:py-4 tj:leading-normal tj:text-ink tj:[&_a]:font-bold tj:[&_a]:text-link tj:[&_p]:m-0 tj:[&_p+p]:mt-2" role="status"><?php echo $notice; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above ?></div>
			<?php endif; ?>

			<?php if ($acceptsRegistrations || $debugForm) : ?>
			<ol class="tj:sticky tj:top-18 tj:z-10 tj:m-0 tj:mb-6 tj:-mx-2 tj:grid tj:scroll-mt-24 tj:list-none tj:grid-cols-4 tj:gap-2 tj:bg-paper/95 tj:px-2 tj:py-3 tj:backdrop-blur-sm tj:[[hidden]]:hidden" data-registration-steps hidden>
				<?php foreach (['Dítě', 'Kontakt', 'Zdraví', 'Kontrola'] as $index => $step) : ?>
					<li><button class="tj:group tj:flex tj:min-h-[48px] tj:w-full tj:cursor-pointer tj:items-center tj:gap-[.6rem] tj:rounded-xl tj:border tj:border-ink/15 tj:bg-surface tj:px-[.8rem] tj:py-2 tj:text-left tj:font-semibold tj:text-muted tj:transition-colors tj:duration-150 tj:enabled:hover:border-ink/40 tj:disabled:cursor-default tj:disabled:opacity-55 tj:aria-[current=step]:border-night tj:aria-[current=step]:bg-night tj:aria-[current=step]:text-on-night tj:[&.is-done]:text-ink tj:max-md:flex-col tj:max-md:gap-1 tj:max-md:px-1 tj:max-md:text-center tj:max-md:text-[.8rem]" type="button" data-step-target="<?php echo $index + 1; ?>"<?php echo $index === 0 ? ' aria-current="step"' : ' disabled'; ?>><span class="tj:grid tj:size-[1.75rem] tj:flex-none tj:place-items-center tj:rounded-full tj:bg-ink/8 tj:text-[.9rem] tj:tabular-nums tj:text-ink tj:group-aria-[current=step]:bg-sun tj:group-aria-[current=step]:text-night tj:group-[.is-done]:bg-grass tj:group-[.is-done]:text-night"><?php echo $index + 1; ?></span> <?php echo esc_html($step); ?></button></li>
				<?php endforeach; ?>
			</ol>

			<form id="eprihlaska" class="tj:group/form tj:grid tj:gap-5" action="<?php echo esc_url(home_url('/' . \TaborovaJizda\Theme\Forms\Forms::PATH . '/')); ?>" method="post" data-registration-form>
				<input type="hidden" name="action" value="tj_registration_submit">
				<?php wp_nonce_field('tj_form_submit', 'tj_nonce'); ?>
				<p class="tj:m-0 tj:leading-normal tj:text-muted">Pole označená <span class="tj:text-ember">*</span> jsou povinná. <strong class="tj:text-ink">Odeslaná přihláška je závazná</strong>, před odesláním si ji ještě zkontrolujete.</p>

				<fieldset class="<?php echo $fieldset; ?>" data-step="1">
					<legend class="<?php echo $legend; ?>">Údaje o dítěti</legend>
					<div class="<?php echo $grid; ?>">
						<?php
						$field('jmeno', 'Jméno', $input('text', 'jmeno', ' autocomplete="given-name" required'), ['required' => true]);
						$field('prijmeni', 'Příjmení', $input('text', 'prijmeni', ' autocomplete="family-name" required'), ['required' => true]);
						$field('datum_nar', 'Datum narození', $input('date', 'datum_nar', ' autocomplete="bday" required data-czech-date'), ['required' => true, 'date' => true]);
						$field('rodne_c', 'Rodné číslo', $input('text', 'rodne_c', ' inputmode="numeric" required data-personal-id'), ['required' => true, 'hint' => 'S lomítkem i bez něj.']);
						$field('adresa', 'Adresa bydliště', $input('text', 'adresa', ' autocomplete="street-address" required'), ['required' => true, 'wide' => true, 'hint' => 'Ulice a číslo domu, obec a PSČ.']);
						$field('spolubydlici', 'S kým chci být ve stanu', $input('text', 'spolubydlici'), ['wide' => true]);
						$field('nastup', 'Kde se k vám připojím', $select('nastup', RegistrationHandler::ARRIVALS), ['required' => true]);
						$field('vystup', 'Z tábora s vámi pojedu do', $select('vystup', RegistrationHandler::DEPARTURES), ['required' => true]);
						?>
					</div>
					<div class="tj:grid" data-siblings></div>
					<div class="tj:mt-6 tj:flex tj:flex-wrap tj:items-center tj:gap-x-4 tj:gap-y-2 tj:rounded-xl tj:bg-sand tj:px-5 tj:py-4 tj:nojs:hidden">
						<button class="tj-btn tj-btn-quiet" type="button" data-sibling-add>+ Přidat sourozence</button>
						<p class="tj:m-0 tj:min-w-0 tj:flex-1 tj:basis-60 tj:text-[.95rem] tj:leading-snug tj:text-muted">Jede s ním bratr nebo sestra? Přidejte je sem, přihlásíte všechny najednou<?php $sibling_price = $season->siblingDiscount() > 0 ? $season->formattedSiblingPrice() : null; echo $sibling_price ? ' a každý další sourozenec stojí <strong class="tj:text-ink tj:whitespace-nowrap">' . esc_html($sibling_price) . '</strong>' : ' a sourozenci mají slevu'; ?>.</p>
					</div>
					<template data-sibling-template>
						<section class="tj:mt-7 tj:border-t tj:border-ink/14 tj:pt-6" data-sibling="__N__">
							<div class="tj:mb-5 tj:flex tj:items-center tj:justify-between tj:gap-4">
								<h3 class="tj:m-0 tj:text-[1.25rem] tj:font-bold tj:text-ink" data-sibling-title data-summary-heading>Sourozenec</h3>
								<button class="tj-link tj:cursor-pointer tj:border-0 tj:bg-transparent tj:p-0" type="button" data-sibling-remove>Odebrat</button>
							</div>
							<div class="<?php echo $grid; ?>">
								<?php
								$sibling = static fn (string $key): string => 'sourozenci[__N__][' . $key . ']';
								$field('s__N__-jmeno', 'Jméno', $input('text', $sibling('jmeno'), ' autocomplete="off" required data-sibling-name'), ['required' => true]);
								$field('s__N__-prijmeni', 'Příjmení', $input('text', $sibling('prijmeni'), ' autocomplete="off" required data-copy-from="prijmeni"'), ['required' => true]);
								$field('s__N__-datum_nar', 'Datum narození', $input('date', $sibling('datum_nar'), ' required data-czech-date'), ['required' => true, 'date' => true]);
								$field('s__N__-rodne_c', 'Rodné číslo', $input('text', $sibling('rodne_c'), ' inputmode="numeric" required data-personal-id'), ['required' => true]);
								$field('s__N__-spolubydlici', 'S kým chci být ve stanu', $input('text', $sibling('spolubydlici')), ['wide' => true]);
								$field('s__N__-nastup', 'Kde se k vám připojím', str_replace(' required', ' required data-copy-from="nastup"', $select($sibling('nastup'), RegistrationHandler::ARRIVALS)), ['required' => true]);
								$field('s__N__-vystup', 'Z tábora s vámi pojedu do', str_replace(' required', ' required data-copy-from="vystup"', $select($sibling('vystup'), RegistrationHandler::DEPARTURES)), ['required' => true]);
								?>
							</div>
							<p class="tj:mt-4 tj:mb-0 tj:text-[.95rem] tj:text-muted">Adresu a kontakt mají sourozenci společné, zdravotní potřeby vyplníte každému zvlášť v kroku Zdraví.</p>
						</section>
					</template>
					<?php $stepNav(false); ?>
				</fieldset>

				<fieldset class="<?php echo $fieldset; ?>" data-step="2">
					<legend class="<?php echo $legend; ?>">Kontakt na zákonného zástupce</legend>
					<p class="tj:mt-0 tj:mb-5 tj:leading-normal tj:text-muted">Vyplňte prosím jen <strong>jeden</strong> kontakt. Další můžete připsat v dalším kroku do poznámek.</p>
					<div class="<?php echo $grid; ?>">
						<?php
						$field('kontakt_jmeno', 'Jméno a příjmení', $input('text', 'kontakt_jmeno', ' autocomplete="name"'));
						$field('kontakt_tel', 'Telefon', $input('tel', 'kontakt_tel', ' autocomplete="tel"'));
						$field('kontakt_email', 'E-mail', $input('email', 'kontakt_email', ' autocomplete="email" required'), ['required' => true, 'wide' => true, 'hint' => 'Sem pošleme potvrzení přihlášky.']);
						?>
					</div>
					<?php $stepNav(true); ?>
				</fieldset>

				<fieldset class="<?php echo $fieldset; ?>" data-step="3">
					<legend class="<?php echo $legend; ?>">Zdraví a poznámky</legend>
					<div class="tj:grid tj:min-w-0 tj:gap-[.6rem]">
						<label class="tj:font-semibold tj:text-ink" for="dotaz">Zdravotní potřeby a poznámky<span data-first-name></span> <?php echo $required; ?></label>
						<div class="tj:rounded-xl tj:bg-sand tj:px-5 tj:py-4 tj:leading-normal tj:text-ink" id="dotaz-hint">
							<p class="tj:m-0">Napište prosím vše, o čem by měl vědět náš zdravotník a vedoucí, například:</p>
							<ul class="tj:m-0 tj:mt-2 tj:grid tj:gap-1 tj:pl-5 tj:list-disc">
								<li><strong>Alergie</strong> – na jídlo, léky, pyl, bodnutí hmyzem… a jak se projevují.</li>
								<li><strong>Léky</strong>, které dítě pravidelně bere – název, dávka a kdy.</li>
								<li><strong>Dieta</strong> – bezlepková, bez laktózy, vegetariánská a podobně.</li>
								<li><strong>Nemoci a omezení</strong> – astma, cukrovka, epilepsie, nesmí plavat nebo dlouho běhat…</li>
								<li><strong>Cokoli dalšího</strong>, co nám pomůže se o dítě dobře postarat.</li>
							</ul>
							<p class="tj:m-0 tj:mt-3 tj:font-semibold">Nemá-li dítě nic z toho, napište „žádné“.</p>
						</div>
						<textarea class="tj-input" id="dotaz" name="dotaz" rows="6" required aria-describedby="dotaz-hint" placeholder="Např.: alergie na ořechy (otok rtů), bere lék na alergii 1× denně ráno. Nebo: žádné"></textarea>
						<div class="tj:grid tj:gap-[.6rem]" data-sibling-notes></div>
						<template data-sibling-note-template>
							<div class="tj:mt-4 tj:grid tj:gap-[.6rem]" data-sibling-note="__N__">
								<label class="tj:font-semibold tj:text-ink" for="s__N__-dotaz">Zdravotní potřeby a poznámky – <span data-note-name>sourozenec</span> <?php echo $required; ?></label>
								<textarea class="tj-input" id="s__N__-dotaz" name="sourozenci[__N__][dotaz]" rows="5" required aria-describedby="dotaz-hint" placeholder="Alergie, léky, dieta, omezení… Nebo: žádné"></textarea>
							</div>
						</template>
					</div>
					<?php // Health data are special-category data (GDPR art. 9): explicit consent of the legal guardian, its own unticked box. ?>
					<label class="tj:mt-6 tj:flex tj:items-start tj:gap-3 tj:rounded-xl tj:bg-sand tj:px-5 tj:py-4 tj:leading-normal tj:text-ink">
						<input class="tj:mt-1 tj:size-5 tj:flex-none" type="checkbox" name="souhlas_zdravi" value="1" required>
						<span>Souhlasím se zpracováním údajů z přihlášky včetně údajů o zdraví dítěte. <?php echo $required; ?></span>
					</label>
					<?php $stepNav(true); ?>
				</fieldset>

				<fieldset class="<?php echo $fieldset; ?>" data-step="4">
					<legend class="<?php echo $legend; ?>">Kontrola a odeslání</legend>
					<p class="tj:mt-0 tj:mb-5 tj:leading-normal tj:text-muted tj:nojs:hidden">Projděte si prosím údaje. Cokoli můžete ještě upravit.</p>
					<div class="tj:grid tj:gap-6 tj:empty:hidden" data-registration-summary></div>
					<p class="tj:mt-6 tj:mb-0 tj:text-[.95rem] tj:leading-normal tj:text-muted">Údaje z přihlášky zpracováváme, abychom mohli tábor uspořádat (smlouva a povinnosti pořadatele zotavovací akce). Co s nimi děláme, kdo je vidí a kdy je smažeme, je v <a class="tj-link" href="<?php echo esc_url(home_url('/ochrana-osobnich-udaju/#menu')); ?>">zásadách ochrany osobních údajů</a>.</p>
					<?php // Payment, cancellation and health-data rules; the link opens a new tab so the filled form stays. Checked on the server too (RegistrationHandler). ?>
					<label class="tj:mt-6 tj:flex tj:items-start tj:gap-3 tj:rounded-xl tj:bg-sand tj:px-5 tj:py-4 tj:leading-normal tj:text-ink">
						<input class="tj:mt-1 tj:size-5 tj:flex-none" type="checkbox" name="souhlas_podminky" value="1" required>
						<span>Jsem srozuměn/a s <a class="tj-link" href="<?php echo esc_url(home_url('/podminky-prihlasky/')); ?>" target="_blank" rel="noopener">podmínkami přihlášky<span class="tj:sr-only"> (nové okno)</span></a> (platba, storno poplatky a zdravotní stav dítěte). <?php echo $required; ?></span>
					</label>
					<?php $stepNav(true, 'Závazně přihlásit dítě', 'submit'); ?>
				</fieldset>
			</form>
			<?php
			// Last word before a binding registration (initialiseRegistrationConfirm): who is registered and where the confirmation goes.
			// Without JavaScript it never opens and the form sends straight away.
			get_template_part('template-parts/dialog', null, [
				'id' => 'potvrzeni-prihlasky',
				'meta' => 'Přihláška',
				'title' => 'Odeslat přihlášku?',
				'close' => 'Zpět ke kontrole',
				'attributes' => ' data-registration-confirm',
				'content' => static function () use ($reservation): void {
					?>
					<p class="tj:m-0 tj:text-[1.1rem] tj:leading-normal"><?php // Names and the e-mail never break inside: each moves to the next line whole, and only one longer than a line breaks. ?>Přihlašujete <span data-confirm-children></span> Potvrzení pošleme na <span class="tj:inline-block tj:max-w-full tj:wrap-anywhere"><strong data-confirm-email></strong>.</span></p>
					<p class="tj:mt-4 tj:mb-0 tj:leading-normal tj:text-muted">Odeslaná přihláška je závazná.<?php echo $reservation ? ' Místo tím závazně rezervujete, pokyny k platbě pošleme později.' : ''; ?> Když je potřeba něco opravit, vraťte se ke kontrole.</p>
					<?php // On phones both buttons span the width, the registering one on top, next to the thumb. ?>
					<div class="tj:mt-8 tj:flex tj:flex-wrap tj:justify-between tj:gap-3 tj:max-sm:flex-col-reverse tj:max-sm:[&>.tj-btn]:w-full">
						<button class="tj-btn tj-btn-quiet" type="button" data-dialog-close>Zpět ke kontrole</button>
						<button class="tj-btn" type="button" data-confirm-submit></button>
					</div>
					<?php
				},
			]);
			?>
			<?php endif; ?>
		</div>
	</article>
</main>
<?php get_footer(); ?>
