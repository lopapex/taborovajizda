<?php
/**
 * Temporary countdown page, see app/Countdown.php. Self-contained: it loads nothing of the season, so neither
 * the page nor its source gives the theme away.
 *
 * @var int $remaining Seconds to the opening.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

$file = static fn (string $path): string => esc_url(get_theme_file_uri($path));
$image = $file('/web_images/odpocet.webp');
?>
<!doctype html>
<html lang="cs">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Něco se chystá | Táborová jízda</title>
<meta name="description" content="Odhalení letošního tématu a spuštění přihlášek ve čtvrtek 24. prosince v 17:00.">
<meta property="og:title" content="Něco se chystá | Táborová jízda">
<meta property="og:description" content="Odhalení letošního tématu a spuštění přihlášek ve čtvrtek 24. prosince v 17:00.">
<meta property="og:image" content="<?php echo $image; ?>">
<meta name="theme-color" content="#a9d3e0">
<link rel="icon" href="<?php echo $file('/web_images/favicon-32.png'); ?>" sizes="32x32" type="image/png">
<link rel="apple-touch-icon" href="<?php echo $file('/web_images/apple-touch-icon.png'); ?>">
<link rel="preload" as="image" href="<?php echo $image; ?>" fetchpriority="high">
<link rel="preload" as="font" type="font/woff2" href="<?php echo $file('/fonts/bangers-latin-normal.woff2'); ?>" crossorigin>
<link rel="preload" as="font" type="font/woff2" href="<?php echo $file('/fonts/bangers-latin-ext-normal.woff2'); ?>" crossorigin>
<noscript><meta http-equiv="refresh" content="<?php echo $remaining + 2; ?>"></noscript>
<style>
@font-face { font-family: Bangers; src: url("<?php echo $file('/fonts/bangers-latin-ext-normal.woff2'); ?>") format("woff2"); unicode-range: U+0100-02FF, U+1E00-1EFF; font-display: swap; }
@font-face { font-family: Bangers; src: url("<?php echo $file('/fonts/bangers-latin-normal.woff2'); ?>") format("woff2"); unicode-range: U+0000-00FF, U+2000-206F; font-display: swap; }
:root {
  --ink: #17130f;
  --paper: #fff8e6;
  --sun: #ffd91a;
  --paint: #2450d6;
  --out: cubic-bezier(.23, 1, .32, 1);
  /* The drawing (1280 × 720) covers the screen; --u is one of its pixels, --s the same but never too wide for a phone. */
  --w: max(100vw, 100svh * 16 / 9);
  --u: calc(var(--w) / 1280);
  --s: min(var(--u), 100vw / 392);
}
* { box-sizing: border-box; margin: 0; }
html, body { height: 100%; }
body {
  position: relative;
  overflow: hidden;
  background: #a9d3e0;
  color: var(--ink);
  font-family: Bangers, Impact, sans-serif;
  letter-spacing: .03em;
}
/* The middle of the wall (552, 335) keeps to the middle of the screen as far as the drawing reaches. */
.scene {
  position: absolute;
  top: clamp(100svh - var(--w) * 9 / 16, 50svh - 335 * var(--u), 0px);
  left: clamp(100vw - var(--w), 50vw - 552 * var(--u), 0px);
  width: var(--w);
  height: calc(var(--w) * 9 / 16);
  background: url("<?php echo $image; ?>") 0 0 / 100% 100%;
}
.sign {
  position: absolute;
  bottom: calc(100% - 214 * var(--u));
  left: calc(552 * var(--u));
  display: grid;
  justify-items: center;
  gap: calc(6 * var(--s));
  width: calc(350 * var(--s));
  padding: calc(12 * var(--s)) calc(16 * var(--s)) calc(13 * var(--s));
  border: 3px solid var(--ink);
  background: var(--paper);
  box-shadow: .35rem .35rem 0 var(--ink);
  text-align: center;
  translate: -50% 0;
  rotate: -1.2deg;
}
.sign img { display: block; width: calc(92 * var(--s)); height: auto; }
.sign h1 { font-size: max(1.15rem, 24 * var(--s)); font-weight: 400; line-height: 1.12; text-wrap: balance; }

/* Painted on the wall: multiplied, so the grain of the print shows through the paint. */
.paint {
  position: absolute;
  top: calc(372 * var(--u));
  left: calc(556 * var(--u));
  color: var(--paint);
  mix-blend-mode: multiply;
  translate: -50% 0;
  rotate: -2.2deg;
  white-space: nowrap;
}
.clock { display: flex; align-items: flex-start; justify-content: center; font-size: calc(90 * var(--s)); line-height: .95; }
.clock > div { text-align: center; }
.digits { display: flex; }
.digits span { display: inline-block; width: .56em; text-align: center; }
.digits span.is-new { animation: stamp .28s var(--out); }
@keyframes stamp { from { transform: translateY(-.1em) scale(1.14) rotate(-3deg); } }
.clock small { display: block; margin-top: .3em; font-size: max(.85rem, 17 * var(--s)); line-height: 1; }
.clock i { width: .27em; font-style: normal; text-align: center; }
.now { display: none; font-size: calc(128 * var(--s)); line-height: .95; }
.is-final .clock { animation: pulse 1s var(--out) infinite; }
@keyframes pulse { from { transform: scale(1.1); } 60%, to { transform: none; } }
.is-open .clock { display: none; }
.is-open .now { display: block; animation: slam .45s var(--out); }
@keyframes slam { from { transform: scale(2.6) rotate(8deg); opacity: 0; } }

.poster {
  position: absolute;
  top: calc(300 * var(--u));
  left: calc(1186 * var(--u));
  font-size: calc(62 * var(--u));
  line-height: 1;
  translate: -50% 0;
  rotate: -14deg;
}

/* Behind the wall: the box ends at the wall's top edge, whoever stands in it is cut off by it. */
.behind {
  position: absolute;
  top: calc(236 * var(--u));
  left: calc(338 * var(--u));
  width: calc(430 * var(--u));
  height: calc(104 * var(--u));
  overflow: hidden;
  transform-origin: 0 100%;
  rotate: -1.1deg;
  pointer-events: none;
}
.head {
  position: absolute;
  bottom: 0;
  left: var(--x);
  width: calc(78 * var(--s));
  height: calc(64 * var(--s));
  padding: 0;
  border: 0;
  background: none;
  cursor: pointer;
  transform: translateY(105%);
  transition: transform .22s ease-in;
  pointer-events: auto;
}
.head svg { display: block; width: 100%; height: 100%; overflow: visible; }
.head.is-up { transform: none; transition: transform .45s cubic-bezier(.34, 1.5, .64, 1); }
.pupils { transition: transform .12s ease-out; }
.lids { transform: scaleY(0); transform-box: fill-box; transform-origin: 50% 0; animation: blink 4.2s infinite; }
@keyframes blink { 0%, 94%, 100% { transform: scaleY(0); } 97% { transform: none; } }

.bubble {
  position: absolute;
  z-index: 2;
  top: calc(262 * var(--u));
  left: 0;
  width: max-content;
  padding: .45em .75em .35em;
  border: 3px solid var(--ink);
  border-radius: 1.1em;
  background: #fff;
  font-size: max(1.1rem, 19 * var(--s));
  line-height: 1.1;
  opacity: 0;
  transform: translate(-50%, -80%) scale(.6);
  transition: opacity .12s, transform .12s;
  pointer-events: none;
}
.bubble::after {
  position: absolute;
  top: calc(100% - 1px);
  left: 50%;
  width: .8em;
  height: .6em;
  background: var(--ink);
  clip-path: polygon(0 0, 100% 0, 40% 100%);
  content: "";
}
.bubble.is-on { opacity: 1; transform: translate(-50%, -100%); transition: opacity .1s, transform .3s cubic-bezier(.34, 1.6, .64, 1); }

:focus-visible { outline: 3px solid var(--paint); outline-offset: 4px; }

/* The opening: a comic burst grows over the whole screen and the site loads under its cover. */
.burst {
  position: fixed;
  z-index: 5;
  top: 50%;
  left: 50%;
  width: 60vmax;
  height: 60vmax;
  margin: -30vmax;
  background: var(--sun);
  clip-path: polygon(50% 0, 58% 24%, 79% 9%, 74% 33%, 100% 32%, 81% 50%, 100% 68%, 74% 67%, 79% 91%, 58% 76%, 50% 100%, 42% 76%, 21% 91%, 26% 67%, 0 68%, 19% 50%, 0 32%, 26% 33%, 21% 9%, 42% 24%);
  transform: scale(0) rotate(-50deg);
  pointer-events: none;
}
.burst.is-edge { background: var(--ink); }
.is-leaving .burst { transform: scale(6); transition: transform .9s cubic-bezier(.7, 0, .84, 0); }
.is-leaving .burst.is-edge { transition-duration: .84s; }

/* Low screens (a phone on its side): the sign keeps to one strip at the top. */
@media (max-height: 640px) and (orientation: landscape) {
  .sign { bottom: auto; top: calc(clamp(0px, 335 * var(--u) - 50svh, var(--w) * 9 / 16 - 100svh) + .5rem); width: max-content; padding: .35rem .9rem .3rem; }
  .sign img { display: none; }
}
@media (prefers-reduced-motion: reduce) {
  *, *::before, *::after { animation: none !important; transition-duration: .01s !important; }
}
</style>
</head>
<body>
<main class="scene" id="scene">
	<div class="behind" id="behind">
<?php
// Three children by hair: a mop, a cap, a ponytail.
$hair = [
    ['14%', '#3a2416', '<path d="M12 40C8 14 22 6 30 12 32 2 46 0 50 9 58 0 72 4 70 13 84 10 92 24 87 40 80 30 72 26 64 28 56 22 48 30 40 25 32 32 20 28 12 40Z"/>'],
    ['43%', '#d9402b', '<path d="M14 34C12 12 30 4 50 4S88 12 86 34C62 26 38 26 14 34Z"/><path d="M50 27C70 25 92 29 102 38 86 42 66 38 50 35Z"/>'],
    ['70%', '#e2912c', '<path d="M12 40C10 16 26 5 48 5 70 4 90 16 88 40 76 34 66 24 58 18 48 28 28 32 12 40Z"/><path d="M80 12C92-2 108 8 103 24 100 32 94 30 92 24 90 18 86 16 80 18Z"/>'],
];
foreach ($hair as [$x, $color, $shape]) : ?>
		<button class="head" type="button" tabindex="-1" aria-hidden="true" style="--x:<?php echo $x; ?>">
			<svg viewBox="0 0 100 82" stroke="#17130f" stroke-width="3.2" stroke-linejoin="round" stroke-linecap="round">
				<path d="M14 90V44C14 22 30 12 50 12S86 22 86 44V90Z" fill="#f3c79c"/>
				<g fill="<?php echo $color; ?>"><?php echo $shape; ?></g>
				<ellipse cx="37" cy="54" rx="10" ry="11.5" fill="#fff"/><ellipse cx="63" cy="54" rx="10" ry="11.5" fill="#fff"/>
				<g class="pupils" fill="#17130f" stroke="none"><circle cx="37" cy="55" r="4.6"/><circle cx="63" cy="55" r="4.6"/></g>
				<g class="lids" fill="#f3c79c"><ellipse cx="37" cy="54" rx="10" ry="11.5"/><ellipse cx="63" cy="54" rx="10" ry="11.5"/></g>
				<path d="M2 90V76q4-6 8 0 4-6 8 0 4-6 8 0V90ZM74 90V76q4-6 8 0 4-6 8 0 4-6 8 0V90Z" fill="#f3c79c"/>
			</svg>
		</button>
<?php endforeach; ?>
	</div>
	<p class="bubble" id="bubble" aria-live="polite"></p>
	<div class="sign">
		<img src="<?php echo $file('/web_images/logo_color_320.png'); ?>" width="320" height="226" alt="Táborová jízda">
		<h1>Odhalení letošního tématu a spuštění přihlášek za:</h1>
	</div>
	<div class="poster" aria-hidden="true">???</div>
	<div class="paint" id="paint">
		<div class="clock" id="clock" role="timer" aria-label="Zbývající čas">
			<div><div class="digits" data-unit="h"><span>-</span><span>-</span></div><small>hodin</small></div><i>:</i>
			<div><div class="digits" data-unit="m"><span>-</span><span>-</span></div><small>minut</small></div><i>:</i>
			<div><div class="digits" data-unit="s"><span>-</span><span>-</span></div><small>sekund</small></div>
		</div>
		<div class="now" id="now">Teď!</div>
	</div>
</main>
<div class="burst is-edge"></div><div class="burst"></div>
<script>
(() => {
  // The server says how much is left, so a wrong clock or time zone of the visitor's device does not matter.
  const opens = Date.now() + <?php echo $remaining; ?> * 1000;
  const site = <?php echo wp_json_encode(home_url('/'), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES); ?>;
  const calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const wait = (ms) => new Promise((done) => setTimeout(done, ms));
  const $ = (id) => document.getElementById(id);
  const heads = [...document.querySelectorAll('.head')];
  const quips = ['Ještě ne!', 'Nekoukej sem!', 'My nic neřekneme.', 'Kdo je tam?', 'Pšššt!', 'Vydrž do pěti!', 'Ani za bonbon!', 'Ty to nevydržíš, viď?', 'Zeď mlčí a my taky.'];
  let opened = false;
  let hideBubble = 0;
  let quip = Math.floor(Math.random() * quips.length);

  const forms = { h: ['hodina', 'hodiny', 'hodin'], m: ['minuta', 'minuty', 'minut'], s: ['sekunda', 'sekundy', 'sekund'] };
  const show = (unit, value) => {
    const box = document.querySelector(`[data-unit="${unit}"]`);
    const text = String(value).padStart(2, '0');
    [...box.children].forEach((cell, i) => {
      if (cell.textContent === text[i]) return;
      const first = cell.textContent === '-';
      cell.textContent = text[i];
      cell.classList.remove('is-new');
      if (!first) { void cell.offsetWidth; cell.classList.add('is-new'); }
    });
    box.nextElementSibling.textContent = forms[unit][value === 1 ? 0 : value > 1 && value < 5 ? 1 : 2];
  };

  const say = (head, text) => {
    const bubble = $('bubble');
    const box = head.getBoundingClientRect();
    bubble.textContent = text;
    const half = bubble.offsetWidth / 2 + 10;
    const middle = Math.min(innerWidth - half, Math.max(half, box.left + box.width / 2));
    bubble.style.left = `${middle - $('scene').getBoundingClientRect().left}px`;
    bubble.classList.add('is-on');
    clearTimeout(hideBubble);
    hideBubble = setTimeout(() => bubble.classList.remove('is-on'), 1700);
  };
  const visible = () => heads.filter((head) => {
    const box = head.getBoundingClientRect();
    return box.left > -box.width * .2 && box.right < innerWidth + box.width * .2;
  });
  const any = (list) => list[Math.floor(Math.random() * list.length)];
  const peek = async (head, ms) => {
    head.classList.add('is-up');
    const turn = head.turn = (head.turn ?? 0) + 1;
    await wait(ms);
    if (head.turn === turn && !document.body.classList.contains('is-final')) head.classList.remove('is-up');
  };
  const answer = (head) => { say(head, quips[quip++ % quips.length]); peek(head, 1900); };
  heads.forEach((head) => head.addEventListener('click', () => answer(head)));
  addEventListener('pointermove', (event) => heads.forEach((head) => {
    const box = head.getBoundingClientRect();
    const x = event.clientX - box.left - box.width / 2;
    const y = event.clientY - box.top - box.height / 2;
    const far = Math.hypot(x, y) || 1;
    head.querySelector('.pupils').style.transform = `translate(${x / far * 4.5}px, ${y / far * 5}px)`;
  }), { passive: true });
  (async () => {
    await wait(900);
    while (!opened) {
      if (!document.hidden) peek(any(visible()), 1800 + Math.random() * 1500);
      await wait(2600 + Math.random() * 2600);
    }
  })();

  // The site is open once the server stops marking its answers; only then is it safe to go there.
  const siteIsOpen = async () => {
    try {
      const answer = await fetch(site, { cache: 'no-store', credentials: 'same-origin' });
      return answer.ok && !answer.headers.has('<?php echo \TaborovaJizda\Theme\Countdown::HEADER; ?>');
    } catch { return false; }
  };
  const open = async () => {
    opened = true;
    document.body.classList.add('is-final', 'is-open');
    heads.forEach((head) => head.classList.add('is-up'));
    const shown = wait(calm ? 600 : 1500);
    while (!(await siteIsOpen())) await wait(1500);
    await shown;
    document.body.classList.add('is-leaving');
    await wait(calm ? 100 : 950);
    location.replace(site);
  };
  const tick = () => {
    if (opened) return;
    const left = Math.max(0, Math.ceil((opens - Date.now()) / 1000));
    if (left === 0) { open(); return; }
    show('h', Math.floor(left / 3600));
    show('m', Math.floor(left / 60) % 60);
    show('s', left % 60);
    if (left <= 10) {
      document.body.classList.add('is-final');
      heads.forEach((head) => head.classList.add('is-up'));
    }
    setTimeout(tick, (opens - Date.now()) % 1000 || 1000);
  };
  tick();
  // A sleeping phone or a tab in the background may miss the moment; it catches up when it wakes.
  ['visibilitychange', 'pageshow', 'focus'].forEach((name) => addEventListener(name, () => { if (!document.hidden && Date.now() >= opens && !opened) open(); }));
})();
</script>
</body>
</html>
