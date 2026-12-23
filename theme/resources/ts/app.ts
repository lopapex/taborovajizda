import '../css/app.css';

const $ = <T extends Element = HTMLElement>(selector: string, root: ParentNode = document) => root.querySelector<T>(selector);
const $$ = <T extends Element = HTMLElement>(selector: string, root: ParentNode = document) => Array.from(root.querySelectorAll<T>(selector));
const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const formFields = (root: ParentNode) => $$<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>('input:not([type="hidden"]), select, textarea', root);

/** Calls back with true once a sentinel of `height` at the page top leaves the viewport grown by `margin` (no scroll listener). */
function onScrolledPast(height: string, margin: string, callback: (past: boolean) => void): void {
  const sentinel = document.createElement('div');
  sentinel.setAttribute('aria-hidden', 'true');
  sentinel.style.cssText = `position:absolute;top:0;left:0;width:1px;height:${height};pointer-events:none;`;
  document.body.prepend(sentinel);
  new IntersectionObserver(([entry]) => callback(!entry.isIntersecting), { rootMargin: `${margin} 0px 0px 0px` }).observe(sentinel);
}

/** Post or page content from app/PostContentEndpoint.php. */
async function fetchContent(endpoint: string, query: string): Promise<{ html?: string; title?: string; meta?: string; file?: string }> {
  const response = await fetch(`${endpoint}&${query}`, { credentials: 'same-origin' });
  const payload = await response.json() as { success: boolean; data?: { html?: string; title?: string; meta?: string; file?: string } };
  if (!response.ok || !payload.success || !payload.data) throw new Error('unavailable');
  return payload.data;
}

/** Content loaded later into a dialog gets the same enhancements as the page. */
function enhance(root: HTMLElement): void {
  $$('.youtube-player', root).forEach(createYouTubePreview);
  // Gallery plugins (Photonic) print thumbnails with data-src and keep them hidden until
  // their own script runs at page load; content added later has to be woken up here.
  $$<HTMLImageElement>('img[data-src]:not([src])', root).forEach((img) => {
    if (img.dataset.srcset) img.srcset = img.dataset.srcset;
    img.src = img.dataset.src ?? '';
    img.style.visibility = 'visible';
  });
  markZoomable(root);
}

/* ---------- Header ---------- */

function initialiseMobileMenu(): void {
  $$('[data-mobile-menu]').forEach((container) => {
    const button = $<HTMLButtonElement>('[data-menu-toggle]', container);
    if (!button) return;
    // The page under the open menu is dimmed like under a dialog. It lives in <body>: the header's
    // backdrop-filter would pin a fixed child to the header instead of the viewport.
    const scrim = document.createElement('div');
    scrim.className = 'tj-menu-scrim';
    scrim.setAttribute('aria-hidden', 'true');
    document.body.append(scrim);
    const setOpen = (open: boolean) => {
      container.classList.toggle('is-open', open);
      scrim.classList.toggle('is-open', open);
      button.setAttribute('aria-expanded', String(open));
    };
    const isOpen = () => button.getAttribute('aria-expanded') === 'true';
    button.addEventListener('click', () => setOpen(!isOpen()));

    $$('a', container).forEach((link) => link.addEventListener('click', () => setOpen(false)));

    // A tap outside only closes the menu: it is caught before it reaches the page, so it does not
    // also follow a link or open a dialog the person could not see under the open menu.
    window.addEventListener('click', (event) => {
      if (!isOpen() || container.contains(event.target as Node)) return;
      event.preventDefault();
      event.stopPropagation();
      setOpen(false);
    }, true);
    document.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || !isOpen()) return;
      setOpen(false);
      button.focus();
    });
    // Tabbing past the last item closes it too, so it never stays open behind the focus. Keyboard
    // only: a press on an outside link moves focus before its click, which the handler above eats.
    let keyboard = false;
    window.addEventListener('keydown', () => { keyboard = true; }, true);
    window.addEventListener('pointerdown', () => { keyboard = false; }, true);
    container.addEventListener('focusout', (event) => {
      const next = event.relatedTarget as Node | null;
      if (keyboard && next && !container.contains(next)) setOpen(false);
    });
  });
}

/**
 * The link of the section crossing a thin reading line at a third of the viewport is marked current.
 * A line, not a band: a band also catches the last strip of the previous section after a menu jump.
 */
function initialiseNavScrollSpy(): void {
  const links = $$<HTMLAnchorElement>('[data-nav] a').filter((link) => link.hash && link.pathname === window.location.pathname);
  const sectionOf = (hash: string) => document.getElementById(hash.slice(1))?.closest('section') ?? null;
  const sections = [...new Set(links.map((link) => sectionOf(link.hash)))].filter((section): section is HTMLElement => section !== null);
  if (sections.length === 0) return;

  const visible = new Set<Element>();
  const observer = new IntersectionObserver((entries) => {
    entries.forEach((entry) => (entry.isIntersecting ? visible.add(entry.target) : visible.delete(entry.target)));
    const current = [...sections].reverse().find((section) => visible.has(section));
    links.forEach((link) => {
      if (current && sectionOf(link.hash) === current) link.setAttribute('aria-current', 'true');
      else link.removeAttribute('aria-current');
    });
    dropStaleHash(current);
  }, { rootMargin: '-33% 0px -66% 0px' });
  sections.forEach((section) => observer.observe(section));

  // A clicked section anchor (#kontakt) leaves the address once that section is scrolled away,
  // so the URL stays clean and a reload restores the scroll position instead of jumping back.
  // Only section anchors are touched (an open dialog keeps its #id); replaceState adds no history.
  // The anchor goes only after its section was reached: a smooth scroll passes other sections first.
  const sectionHashes = new Set(links.map((link) => link.hash));
  let reached = '';
  function dropStaleHash(current: HTMLElement | undefined): void {
    const now = window.location.hash;
    const section = sectionHashes.has(now) ? sectionOf(now) : null;
    if (!section) return;
    const box = section.getBoundingClientRect();
    if (section === current || (box.bottom > 0 && box.top < window.innerHeight)) {
      reached = now;
      return;
    }
    if (reached !== now) return;
    reached = '';
    window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
  }
}

/** Desktop navigation: one underline slides to the current section (transform only). */
function initialiseNavIndicator(): void {
  const list = $('[data-nav="desktop"]');
  if (!list) return;
  const links = $$<HTMLAnchorElement>('a', list);
  const indicator = document.createElement('span');
  indicator.className = 'tj:pointer-events-none tj:absolute tj:bottom-[.3rem] tj:left-0 tj:h-[2px] tj:w-[100px] tj:origin-left tj:rounded-[2px] tj:bg-ember tj:opacity-0 tj:transition-[transform,opacity] tj:duration-250 tj:ease-out tj:[&.is-active]:opacity-100';
  indicator.setAttribute('aria-hidden', 'true');
  list.append(indicator);

  const place = () => {
    const current = links.find((link) => link.getAttribute('aria-current') === 'true');
    indicator.classList.toggle('is-active', Boolean(current));
    if (!current) return;
    // Same inset as the link padding, so the line sits under the text only.
    const inset = Number.parseFloat(getComputedStyle(current).paddingLeft) || 0;
    indicator.style.transform = `translateX(${current.offsetLeft + inset}px) scaleX(${Math.max(0, current.offsetWidth - inset * 2) / 100})`;
  };
  const observer = new MutationObserver(place);
  links.forEach((link) => observer.observe(link, { attributes: true, attributeFilter: ['aria-current'] }));
  new ResizeObserver(place).observe(list);
  void document.fonts?.ready.then(place);
}

/**
 * The link row never wraps: when logo, links and the registration button do
 * not fit on one line, the header switches to the hamburger layout.
 */
function initialiseHeader(): void {
  const header = $('[data-site-header]');
  const inner = header?.firstElementChild;
  const nav = header && $('nav', header);
  if (!header || !(inner instanceof HTMLElement) || !nav) return;

  const fit = () => {
    header.classList.remove('is-compact');
    // At phone widths CSS already hides the link row and shows the hamburger.
    if (getComputedStyle(nav).display === 'none') return;
    // The link row may also overflow inside the nav, which shrinks to fit (min-width: 0).
    header.classList.toggle('is-compact', inner.scrollWidth > inner.clientWidth + 1 || nav.scrollWidth > nav.clientWidth + 1);
  };
  new ResizeObserver(fit).observe(inner);
  void document.fonts?.ready.then(fit);
  // Stronger shadow and a smaller logo once the page is scrolled.
  onScrolledPast('64px', '0px', (past) => header.classList.toggle('is-scrolled', past));
}

/**
 * "Back to top" appears once the visitor is about two screens down. It steps aside over the footer (its links sit in
 * that corner), and on a phone, where it covers the text being read, it shows only while the visitor scrolls back up.
 */
function initialiseBackToTop(): void {
  const button = $<HTMLAnchorElement>('[data-to-top]');
  if (!button) return;
  const phone = window.matchMedia('(width < 48rem)');
  let past = false;
  let footer = false;
  let rising = false;
  const update = () => button.classList.toggle('is-shown', past && !footer && (rising || !phone.matches));
  onScrolledPast('1px', '200%', (value) => {
    past = value;
    update();
  });
  const end = $('body > footer');
  if (end) {
    new IntersectionObserver(([entry]) => {
      footer = entry.isIntersecting;
      update();
    }).observe(end);
  }
  // Direction only, read once a frame: a small dead zone keeps the button from flickering on a jittery finger.
  let last = window.scrollY;
  let queued = false;
  window.addEventListener('scroll', () => {
    if (queued) return;
    queued = true;
    requestAnimationFrame(() => {
      queued = false;
      const delta = window.scrollY - last;
      if (Math.abs(delta) < 12) return;
      last = window.scrollY;
      if (rising !== delta < 0) {
        rising = delta < 0;
        update();
      }
    });
  }, { passive: true });
  phone.addEventListener('change', update);
  button.addEventListener('click', (event) => {
    event.preventDefault();
    window.scrollTo({ top: 0, behavior: reducedMotion() ? 'auto' : 'smooth' });
    // Focus the content start for keyboard and screen reader users, without a second jump.
    $('#main-content')?.focus({ preventScroll: true });
  });
}

/** Stories this visitor has opened, newest first (localStorage; without it, private mode, nothing is remembered). */
const newsReadKey = 'tj-news-read';
function readNews(): string[] {
  try {
    const value: unknown = JSON.parse(localStorage.getItem(newsReadKey) ?? '[]');
    return Array.isArray(value) ? value.map(String) : [];
  } catch {
    return [];
  }
}

/** Remembers an opened story and takes its "Novinka!" away at once. */
function markNewsRead(id: string): void {
  try {
    localStorage.setItem(newsReadKey, JSON.stringify([id, ...readNews().filter((item) => item !== id)].slice(0, 50)));
  } catch {
    // Storage full or blocked: the badge stays, nothing breaks.
  }
  $$<HTMLElement>(`[data-news-new="${CSS.escape(id)}"]`).forEach((badge) => (badge.hidden = true));
}

/**
 * "Novinka!" on the newest story shows until this visitor opens it, any way: its card on the homepage (the dialog),
 * the arrows of a dialog stepping onto it (updatePager) or the post's own page.
 */
function initialiseNewsBadge(): void {
  const opened = $<HTMLElement>('[data-news-read]')?.dataset.newsRead;
  if (opened) markNewsRead(opened);
  const seen = new Set(readNews());
  $$<HTMLElement>('[data-news-new]').forEach((badge) => {
    const id = badge.dataset.newsNew ?? '';
    badge.hidden = seen.has(id);
    // The badge sits inside the story's own link.
    badge.closest('[data-news-id]')?.addEventListener('click', () => markNewsRead(id));
  });
}

/** The social rail steps aside while the homepage's first screen or the footer, which have the same links, is on screen. */
function initialiseSocialRail(): void {
  const rail = $('[data-social-rail]');
  if (!rail) return;
  const covering = new Set<Element>();
  const observer = new IntersectionObserver((entries) => {
    entries.forEach((entry) => (entry.isIntersecting ? covering.add(entry.target) : covering.delete(entry.target)));
    rail.classList.toggle('is-away', covering.size > 0);
  });
  [$('[aria-labelledby="hero-title"]'), $('body > footer')].forEach((element) => element && observer.observe(element));
}

/** Past seasons: phones start with the latest six; the ticker of their names can be paused. */
function initialiseSeasons(): void {
  const list = $('[data-seasons]');
  const all = $<HTMLButtonElement>('[data-seasons-all]');
  if (list && all) {
    const more = all.textContent ?? '';
    const less = all.dataset.less ?? more;
    all.addEventListener('click', () => {
      const first = $$<HTMLElement>(':scope > li', list).find((item) => item.offsetParent === null);
      if (list.classList.toggle('is-all')) first?.querySelector('a')?.focus();
      // Hiding shortens the page above the button: bring it back into view (a smooth scroll gets cancelled by the layout change).
      else all.scrollIntoView({ block: 'center', behavior: 'instant' });
    });
    // The button follows the list, also when a shared season link revealed it.
    const sync = () => {
      const shown = list.classList.contains('is-all');
      all.textContent = shown ? less : more;
      all.setAttribute('aria-expanded', String(shown));
    };
    new MutationObserver(sync).observe(list, { attributes: true, attributeFilter: ['class'] });
    sync();
  }
  const toggle = $<HTMLButtonElement>('[data-ticker-toggle]');
  const ticker = toggle && $('.tj-ticker', toggle.closest('section') ?? document);
  if (!toggle || !ticker) return;
  toggle.addEventListener('click', () => {
    const paused = ticker.classList.toggle('is-paused');
    toggle.setAttribute('aria-pressed', String(paused));
    toggle.setAttribute('aria-label', paused ? 'Spustit běžící názvy ročníků' : 'Zastavit běžící názvy ročníků');
  });
}

/** Accordions where only one item may be open (FAQ, past season articles). */
/**
 * The hero countdown to the departure (front-page.php): ticks every second from the visitor's clock, so a cached page
 * stays right, and removes itself at zero. The word after the days follows the number like Home::dayWord().
 */
function initialiseCountdown(): void {
  const boxes = [...document.querySelectorAll<HTMLElement>('[data-countdown]')];
  const target = Date.parse(boxes[0]?.dataset.countdown ?? '');
  if (!boxes.length || Number.isNaN(target)) return;

  const pad = (value: number) => String(value).padStart(2, '0');
  const set = (el: Element | null, text: string) => {
    if (el && el.textContent !== text) el.textContent = text;
  };
  const tick = (): void => {
    const left = Math.floor((target - Date.now()) / 1000);
    if (left <= 0) {
      boxes.forEach((box) => box.remove());
      window.clearInterval(timer);
      return;
    }
    const days = Math.floor(left / 86400);
    const values: Record<string, string> = {
      d: String(days),
      h: pad(Math.floor((left % 86400) / 3600)),
      m: pad(Math.floor((left % 3600) / 60)),
      s: pad(left % 60),
    };
    for (const box of boxes) {
      for (const el of box.querySelectorAll<HTMLElement>('[data-countdown-unit]')) {
        set(el, values[el.dataset.countdownUnit ?? ''] ?? '');
      }
      set(box.querySelector('[data-countdown-word]'), days === 1 ? 'den' : days >= 2 && days <= 4 ? 'dny' : 'dní');
    }
  };
  const timer = window.setInterval(tick, 1000);
  tick();
}

function initialiseExclusiveDetails(): void {
  $$('[data-exclusive-details], [data-exclusive-accordion]').forEach((group) => {
    const items = $$<HTMLDetailsElement>('details', group);
    items.forEach((item) => item.addEventListener('toggle', () => {
      if (!item.open) return;
      const above = items.some((other) => other !== item && other.open && other.compareDocumentPosition(item) === Node.DOCUMENT_POSITION_FOLLOWING);
      items.forEach((other) => { if (other !== item) other.open = false; });
      // An item closing above would slide the clicked row away from the pointer; on the page
      // (dialogs scroll themselves, see initialiseSeasonArticles) keep it where it was.
      if (above && !item.closest('dialog')) keepInPlace(item);
    }));
  });
}

/** Scrolls the page while an accordion above animates, so the element stays put on screen. */
function keepInPlace(element: HTMLElement, duration = 400): void {
  const top = element.getBoundingClientRect().top;
  const start = performance.now();
  const follow = (): void => {
    const shift = element.getBoundingClientRect().top - top;
    if (shift !== 0) window.scrollBy({ top: shift, behavior: 'instant' });
    if (performance.now() - start < duration) requestAnimationFrame(follow);
  };
  requestAnimationFrame(follow);
}

/** Past season articles load their content the first time they are opened. */
function initialiseSeasonArticles(): void {
  $$('[data-exclusive-accordion]').forEach((group) => {
    const endpoint = group.closest<HTMLElement>('[data-post-content-url]')?.dataset.postContentUrl;
    $$<HTMLDetailsElement>('details', group).forEach((item) => item.addEventListener('toggle', async () => {
      if (!item.open) return;
      // Closing the previous article shifts the list; keep the opened one near the top.
      const dialog = item.closest('dialog');
      const summary = $('summary', item);
      if (dialog && summary) dialog.scrollTop += summary.getBoundingClientRect().top - dialog.getBoundingClientRect().top - 16;

      const body = $('[data-article-body]', item);
      if (!endpoint || !body || body.dataset.loaded) return;
      body.dataset.loaded = 'loading';
      const fallback = body.innerHTML;
      body.setAttribute('aria-busy', 'true');
      body.innerHTML = '<p class="tj-loading tj:text-muted">Načítám článek…</p>';
      try {
        body.innerHTML = (await fetchContent(endpoint, `id=${encodeURIComponent(body.dataset.postId ?? '')}`)).html || '';
        if (!body.innerHTML) throw new Error('empty');
        delete body.dataset.error;
        body.dataset.loaded = 'true';
        enhance(body);
      } catch {
        body.innerHTML = `<p class="tj:text-muted">Článek se nepodařilo načíst.</p>${fallback}`;
        body.dataset.error = 'true';
        delete body.dataset.loaded;
      } finally {
        body.removeAttribute('aria-busy');
      }
    }));
  });
}

/* ---------- Dialogs ---------- */

/**
 * Every open dialog has an address, so it can be shared and the Back button
 * closes it: a dialog printed in the page uses "#<id>", the page dialog the
 * real URL of the post it shows.
 */
const dialogState = (): string | null => (window.history.state as { tjDialog?: string } | null)?.tjDialog ?? null;

/**
 * While a dialog covers the page, the sections fully out of sight skip rendering.
 * Otherwise every change in the dialog (a step, content arriving, a slide) repaints
 * the whole page behind it: 50–120 ms per step on a phone. Each keeps its measured
 * height, the scroll is locked, and the sections on screen render as before, so
 * nothing visible changes. The section holding the open dialog always renders.
 */
const resting = new Set<HTMLElement>();
function restPage(rest: boolean): void {
  if (!rest) {
    resting.forEach((section) => {
      section.classList.remove('is-resting');
      section.style.containIntrinsicSize = '';
    });
    resting.clear();
    return;
  }
  if (resting.size > 0) return;
  const open = $$('dialog[open]');
  // A band's curve reaches a little above its section.
  const margin = 200;
  $$<HTMLElement>('main > section, body > footer').forEach((section) => {
    if (open.some((dialog) => section.contains(dialog))) return;
    const box = section.getBoundingClientRect();
    if (box.bottom > -margin && box.top < window.innerHeight + margin) return;
    const style = getComputedStyle(section);
    const edges = ['paddingTop', 'paddingBottom', 'borderTopWidth', 'borderBottomWidth'] as const;
    const content = box.height - edges.reduce((sum, edge) => sum + (Number.parseFloat(style[edge]) || 0), 0);
    section.style.containIntrinsicSize = `none ${Math.max(0, content)}px`;
    section.classList.add('is-resting');
    resting.add(section);
  });
}

const lockScroll = () => {
  const open = $('.tj-dialog[open]') !== null;
  document.documentElement.classList.toggle('has-dialog', open);
  restPage(open);
};

/**
 * Sequences: a dialog opened from a list marked data-dialog-sequence (program,
 * people, past seasons) steps to its neighbours with the header arrows, the
 * ← → keys or a sideways swipe, without closing: the current item slides
 * out, the next one slides in from its side. No wrap-around.
 */
type Step = (link: HTMLAnchorElement, direction: number) => void | Promise<unknown>;
const sequences = new WeakMap<HTMLDialogElement, { items: HTMLAnchorElement[]; index: number; step: Step }>();
const sequenceTitle = (link: HTMLAnchorElement) => link.dataset.sequenceTitle ?? link.textContent?.trim() ?? '';

/** Links of the list around `link`, once each (the program's cover image repeats its first link). */
function sequenceOf(link: HTMLAnchorElement): HTMLAnchorElement[] {
  const root = link.closest('[data-dialog-sequence]');
  if (!root) return [];
  const seen = new Set<string>();
  return $$<HTMLAnchorElement>('a[href]', root).filter((item) => {
    if (item.closest('dialog') || item.getAttribute('aria-hidden') === 'true' || seen.has(item.href)) return false;
    seen.add(item.href);
    return true;
  });
}

/** Shows the pager of `dialog` for `link`, or hides it when the dialog was not opened from a list. */
function updatePager(dialog: HTMLDialogElement, link: HTMLAnchorElement | null, step: Step): void {
  const items = link ? sequenceOf(link) : [];
  const index = link ? items.findIndex((item) => item.href === link.href) : -1;
  const shown = items.length > 1 && index >= 0;
  const pager = $('[data-dialog-pager]', dialog);
  if (pager) pager.hidden = !shown;
  const bottom = $('[data-dialog-pager-bottom]', dialog);
  if (bottom) bottom.hidden = !shown;
  if (!shown) {
    sequences.delete(dialog);
    return;
  }
  sequences.set(dialog, { items, index, step });
  // Stepping onto the newest story counts as opening it.
  if (link?.dataset.newsId) markNewsRead(link.dataset.newsId);
  const position = $('[data-dialog-position]', dialog);
  if (position) position.textContent = `${index + 1} / ${items.length}`;
  $$<HTMLButtonElement>('[data-dialog-step]', dialog).forEach((button) => {
    const direction = Number(button.dataset.dialogStep);
    const neighbour = items[index + direction];
    const word = direction < 0 ? 'Předchozí' : 'Další';
    button.setAttribute('aria-label', neighbour ? `${word}: ${sequenceTitle(neighbour)}` : word);
    button.disabled = !neighbour;
    // The bottom pager names the neighbour and leaves out the side that has none.
    const name = $('[data-step-title]', button);
    if (!name) return;
    name.textContent = neighbour ? sequenceTitle(neighbour) : '';
    button.hidden = !neighbour;
  });
}

const slideOf = (dialog: HTMLDialogElement) => $<HTMLElement>('[data-dialog-slide]', dialog);
const slideEasing = 'cubic-bezier(0.2, 0.8, 0.2, 1)';

/** Where a dragged slide is now (its inline drag offset), so the next animation starts there instead of jumping. */
function releaseSlide(slide: HTMLElement): { frame: Keyframe; x: number } {
  const x = Number.parseFloat(slide.style.transform.replace('translateX(', '')) || 0;
  const frame = { transform: `translateX(${x}px)`, opacity: slide.style.opacity || '1' };
  slide.style.transform = '';
  slide.style.opacity = '';
  return { frame, x };
}

/**
 * The item that slid out stays hidden (fill: forwards) until its neighbour slides in,
 * so the old content never flashes back while the next one is still loading.
 */
const slidOut = new WeakMap<HTMLElement, Animation>();
function clearSlideOut(slide: HTMLElement | null): void {
  if (!slide) return;
  slidOut.get(slide)?.cancel();
  slidOut.delete(slide);
}

/** The new item slides in from the side it comes from; under reduced motion it only fades. */
function slideIn(dialog: HTMLDialogElement, direction: number): void {
  const slide = slideOf(dialog);
  clearSlideOut(slide);
  slide?.animate(
    reducedMotion() ? [{ opacity: 0 }, { opacity: 1 }] : [{ opacity: 0, transform: `translateX(${direction * 3}rem)` }, { opacity: 1, transform: 'none' }],
    { duration: 300, easing: slideEasing },
  );
}

/** Keeps the arrow focused, so pressing it again (or Enter) goes on. */
function focusStep(dialog: HTMLDialogElement, direction: number): void {
  const button = $<HTMLButtonElement>(`[data-dialog-pager] [data-dialog-step="${direction}"]`, dialog);
  if (button && !button.disabled) button.focus({ preventScroll: true });
}

/** An element between `target` and the dialog that scrolls sideways keeps the swipe for itself. */
function scrollsSideways(target: EventTarget | null, dialog: HTMLDialogElement): boolean {
  for (let element = target instanceof Element ? target : null; element && element !== dialog; element = element.parentElement) {
    // The overflow style first: only a real scroller is worth measuring (scrollWidth needs a layout).
    if (/auto|scroll/.test(getComputedStyle(element).overflowX) && element.scrollWidth > element.clientWidth + 1) return true;
  }
  return false;
}

/**
 * Items of one list differ in length (people's stories most): after a step the dialog
 * grows or shrinks to its new height smoothly instead of jumping. Seasons swap dialogs,
 * so the height is taken from the one that was open.
 */
function easeHeight(from: number): void {
  const dialog = $$<HTMLDialogElement>('.tj-dialog[open]').pop();
  if (!dialog || reducedMotion()) return;
  const to = dialog.getBoundingClientRect().height;
  if (Math.abs(to - from) < 2) return;
  dialog.animate(
    [{ height: `${from}px`, overflowY: 'hidden' }, { height: `${to}px`, overflowY: 'hidden' }],
    { duration: Math.min(320, 160 + Math.abs(to - from) / 4), easing: slideEasing },
  );
}

function initialiseDialogSequences(): void {
  const leaving = new WeakSet<HTMLDialogElement>();
  // Presses that come while a step is under way: browsing quickly through people goes on
  // from where the step lands instead of losing them.
  let queued: { direction: number; count: number } | null = null;
  const openDialog = () => $$<HTMLDialogElement>('.tj-dialog[open]').pop() ?? null;
  /** Runs the step and settles the height; then takes the next queued press. */
  const land = (sequence: { step: Step }, neighbour: HTMLAnchorElement, direction: number, height: number, dialog: HTMLDialogElement) => {
    void Promise.resolve(sequence.step(neighbour, direction)).catch(() => undefined).then(() => {
      leaving.delete(dialog);
      easeHeight(height);
      const next = queued;
      const current = openDialog();
      if (!next || !current) return;
      queued = next.count > 1 ? { direction: next.direction, count: next.count - 1 } : null;
      if (!go(current, next.direction)) queued = null;
    });
  };
  /** Slides the current item out towards the opposite side, then shows the neighbour. False at the ends. */
  const go = (dialog: HTMLDialogElement, direction: number): boolean => {
    const sequence = sequences.get(dialog);
    const neighbour = sequence?.items[sequence.index + direction];
    if (!sequence || !neighbour) return false;
    // A step already under way: this press waits for it and the slide-out ends at once.
    if (leaving.has(dialog)) {
      queued = queued?.direction === direction ? { direction, count: queued.count + 1 } : { direction, count: 1 };
      const slide = slideOf(dialog);
      if (slide) slidOut.get(slide)?.finish();
      return true;
    }
    const height = dialog.getBoundingClientRect().height;
    const slide = slideOf(dialog);
    if (!slide || reducedMotion()) {
      leaving.add(dialog);
      land(sequence, neighbour, direction, height, dialog);
      return true;
    }
    // A button or key starts from rest and accelerates away; a swipe keeps going the way
    // the finger moved (never back towards the centre) and eases out of its speed.
    const { frame, x } = releaseSlide(slide);
    const dragged = x !== 0;
    const target = -direction * Math.max(48, Math.abs(x) + 64);
    clearSlideOut(slide);
    const out = slide.animate(
      [frame, { opacity: 0, transform: `translateX(${target}px)` }],
      dragged ? { duration: 180, easing: 'cubic-bezier(0.2, 0.6, 0.35, 1)', fill: 'forwards' } : { duration: 160, easing: 'cubic-bezier(0.4, 0, 1, 1)', fill: 'forwards' },
    );
    slidOut.set(slide, out);
    leaving.add(dialog);
    void out.finished.then(() => {
      land(sequence, neighbour, direction, height, dialog);
      // The neighbour's slide-in shows the item again; this only guards a step that never got there.
      window.setTimeout(() => { if (slidOut.get(slide) === out) clearSlideOut(slide); }, 1200);
    }, () => leaving.delete(dialog));
    return true;
  };
  document.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest<HTMLButtonElement>('[data-dialog-step]') : null;
    const dialog = button?.closest('dialog');
    if (!button || !dialog) return;
    const direction = Number(button.dataset.dialogStep);
    // From the bottom pager the next item starts at its top: focus goes to the header arrow there.
    if (go(dialog, direction) && button.closest('[data-dialog-pager-bottom]')) focusStep(dialog, direction);
  });
  document.addEventListener('keydown', (event) => {
    if ((event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') || event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    // Arrows keep their meaning in fields and in the photo viewer above the dialog.
    if (event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable], .tj-lightbox')) return;
    const dialog = $$<HTMLDialogElement>('.tj-dialog[open]').pop();
    if (!dialog || !sequences.has(dialog)) return;
    event.preventDefault();
    go(dialog, event.key === 'ArrowLeft' ? -1 : 1);
  });

  // Phones: the item follows the finger sideways and goes to its neighbour past a quarter
  // of the width or on a quick flick; at the ends it only gives a little and springs back.
  $$<HTMLDialogElement>('.tj-dialog').forEach((dialog) => {
    // A dialog closed mid-step opens with its item shown next time.
    dialog.addEventListener('close', () => clearSlideOut(slideOf(dialog)));
    let start: { x: number; y: number; time: number } | null = null;
    let dragging = false;
    // Read once per drag: reading the layout on every move after writing the transform forces a restyle each time.
    let width = 1;
    let frame = 0;
    const reset = () => { start = null; dragging = false; window.cancelAnimationFrame(frame); };
    dialog.addEventListener('pointerdown', (event) => {
      reset();
      if (event.pointerType !== 'touch' || !event.isPrimary || !sequences.has(dialog) || leaving.has(dialog)) return;
      if (event.target instanceof Element && event.target.closest('input, textarea, select, iframe, .tj-lightbox')) return;
      if (scrollsSideways(event.target, dialog)) return;
      start = { x: event.clientX, y: event.clientY, time: event.timeStamp };
    });
    dialog.addEventListener('pointermove', (event) => {
      const slide = slideOf(dialog);
      const sequence = sequences.get(dialog);
      if (!start || !slide || !sequence || !event.isPrimary) return;
      const dx = event.clientX - start.x;
      const dy = event.clientY - start.y;
      if (!dragging) {
        if (Math.abs(dx) < 10 && Math.abs(dy) < 10) return;
        // Mostly vertical: the dialog scrolls and the swipe is off.
        if (Math.abs(dx) < Math.abs(dy) * 1.3) { reset(); return; }
        dragging = true;
        width = slide.offsetWidth || 1;
      }
      const neighbour = sequence.items[sequence.index + (dx < 0 ? 1 : -1)];
      // At the ends the item resists more the further it is pulled.
      const offset = neighbour ? dx : Math.sign(dx) * Math.sqrt(Math.abs(dx)) * 4;
      // One write per frame, however often the pointer reports.
      window.cancelAnimationFrame(frame);
      frame = window.requestAnimationFrame(() => {
        slide.style.transform = `translateX(${offset}px)`;
        slide.style.opacity = String(1 - Math.min(Math.abs(offset) / width, 0.6) * 0.6);
      });
    });
    const end = (event: PointerEvent) => {
      const slide = slideOf(dialog);
      const was = start;
      const moved = dragging;
      reset();
      if (!was || !moved || !slide) return;
      const dx = event.clientX - was.x;
      const quick = Math.abs(dx) > 30 && Math.abs(dx) / Math.max(event.timeStamp - was.time, 1) > 0.5;
      const far = Math.abs(dx) > width / 4;
      if (event.type === 'pointerup' && (far || quick) && go(dialog, dx < 0 ? 1 : -1)) return;
      slide.animate([releaseSlide(slide).frame, { opacity: 1, transform: 'none' }], { duration: 260, easing: slideEasing });
    };
    dialog.addEventListener('pointerup', end);
    dialog.addEventListener('pointercancel', end);
  });
}

function initialiseDialogs(): void {
  const openers = new WeakMap<HTMLDialogElement, { opener: HTMLElement; pointer: boolean }>();
  // Seasons: every one has its own dialog, so a step swaps the open dialog for its neighbour's.
  const stepFrom = (from: HTMLDialogElement): Step => (link, direction) => {
    const to = document.getElementById(link.dataset.dialogOpen ?? '');
    if (!(to instanceof HTMLDialogElement) || to === from) return;
    const last = openers.get(from);
    openers.delete(from);
    // The address follows without a new history entry: Back still closes the dialog.
    window.history.replaceState({ tjDialog: to.id }, '', `#${to.id}`);
    // A season hidden on phones must be in the page before its dialog can show.
    to.closest('[data-seasons]')?.classList.add('is-all');
    to.classList.add('is-switching');
    to.scrollTop = 0;
    // Open the neighbour on top first, then close this one: the page behind stays inert the
    // whole time, so the browser restyles it once instead of twice (each costs tens of ms).
    to.showModal();
    from.close();
    lockScroll();
    openers.set(to, { opener: link, pointer: last?.pointer ?? true });
    updatePager(to, link, stepFrom(to));
    slideIn(to, direction);
    focusStep(to, direction);
  };
  const open = (dialog: HTMLDialogElement, push: boolean, link?: HTMLAnchorElement) => {
    if (dialog.open) return;
    // A dialog visited before starts at its top again.
    dialog.scrollTop = 0;
    dialog.showModal();
    lockScroll();
    if (push) window.history.pushState({ tjDialog: dialog.id }, '', `#${dialog.id}`);
    updatePager(dialog, link ?? $<HTMLAnchorElement>(`a[data-dialog-open="${dialog.id}"]`), stepFrom(dialog));
  };

  // Openers link to a real URL or to "#<id>", so the content stays reachable without JavaScript.
  $$('[data-dialog-open]').forEach((opener) => {
    const dialog = document.getElementById(opener.dataset.dialogOpen ?? '');
    if (!(dialog instanceof HTMLDialogElement)) return;
    opener.setAttribute('aria-haspopup', 'dialog');
    opener.addEventListener('click', (event) => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) return;
      event.preventDefault();
      // `detail` counts pointer clicks; a keyboard-activated link reports 0.
      openers.set(dialog, { opener, pointer: event.detail > 0 });
      open(dialog, true, opener instanceof HTMLAnchorElement ? opener : undefined);
    });
  });

  $$<HTMLDialogElement>('.tj-dialog').forEach((dialog) => {
    dialog.addEventListener('close', () => {
      dialog.classList.remove('is-switching');
      lockScroll();
      // Stop a trailer started inside the dialog by restoring its preview.
      $$('.youtube-player', dialog).forEach((player) => { if ($('iframe', player)) createYouTubePreview(player); });
      // Closed by the button, Esc or the backdrop: leave its address too.
      if (dialogState() === dialog.id) window.history.back();
      else if (window.location.hash === `#${dialog.id}`) window.history.replaceState(null, '', window.location.pathname + window.location.search);
      const last = openers.get(dialog);
      openers.delete(dialog);
      // Dialogs closed with the mouse return focus without a visible ring.
      last?.opener.focus({ preventScroll: true, focusVisible: !last.pointer } as FocusOptions);
    });
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
  });

  // Back and Forward: the history entry decides which dialog is open.
  window.addEventListener('popstate', () => {
    const wanted = dialogState();
    $$<HTMLDialogElement>('.tj-dialog[open]').forEach((dialog) => { if (dialog.id !== wanted) dialog.close(); });
    const target = wanted ? document.getElementById(wanted) : null;
    if (!(target instanceof HTMLDialogElement) || target.open) return;
    // The page dialog would need its content again: load the real page instead.
    if (target.hasAttribute('data-page-dialog')) window.location.reload();
    else open(target, false);
  });

  document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    target?.closest('[data-dialog-close]')?.closest('dialog')?.close();
    // Form result banner (template-parts/notifications.php): closing it also cleans the address.
    const notice = target?.closest('[data-notice-close]')?.closest('[data-notice]');
    if (!notice) return;
    notice.remove();
    const url = new URL(window.location.href);
    ['success', 'chyba'].forEach((key) => url.searchParams.delete(key));
    window.history.replaceState(window.history.state, '', url);
  });

  // A shared "#rocnik-2025" or "#pribeh" link opens its dialog right away.
  const openLinked = () => {
    const linked = window.location.hash.length > 1 ? document.getElementById(decodeURIComponent(window.location.hash.slice(1))) : null;
    if (!(linked instanceof HTMLDialogElement) || !linked.classList.contains('tj-dialog') || linked.hasAttribute('data-page-dialog')) return;
    // A season hidden on phones must be in the page before its dialog can show.
    linked.closest('[data-seasons]')?.classList.add('is-all');
    open(linked, false);
  };
  window.addEventListener('hashchange', openLinked);
  openLinked();
}

/**
 * Homepage: a link to a post or page of this site (a news item, a person, an
 * activity, the packing list) opens it in the page dialog under its real URL.
 * Files, lists, the registration form, admin and the homepage stay normal
 * links; an attachment page opens its file; on failure the link navigates.
 */
function initialisePageDialog(): void {
  const dialog = $<HTMLDialogElement>('[data-page-dialog]');
  const title = $('#page-dialog-title');
  const meta = dialog && $('[data-dialog-meta]', dialog);
  const body = $('[data-page-dialog-body]');
  const endpoint = dialog?.dataset.postContentUrl;
  if (!dialog || !title || !meta || !body || !endpoint || !document.body.classList.contains('home')) return;

  // The homepage path is the site root ("/" in production, "/test/" on stage).
  const homePath = window.location.pathname.replace(/\/?$/, '/');
  const homeUrl = window.location.pathname + window.location.search;
  const opensHere = (link: HTMLAnchorElement): URL | null => {
    if (link.hasAttribute('data-dialog-open') || link.hasAttribute('download') || link.closest('.tj-lightbox')) return null;
    let url: URL;
    try { url = new URL(link.href); } catch { return null; }
    if (url.origin !== window.location.origin || !url.pathname.startsWith(homePath)) return null;
    // Path relative to the site root, without the "index.php/" of stage permalinks.
    const path = '/' + url.pathname.slice(homePath.length).replace(/^index\.php(?:\/|$)/, '');
    if (path === '/' || /^\/(?:wp-admin|wp-content|wp-includes|wp-json|feed|category|tag|rocnik|author|page|e-prihlaska|odeslat-prihlasku)(?:\/|$)/.test(path) || /\.[a-z0-9]{2,5}$/i.test(path)) return null;
    return url;
  };

  // Content is fetched once per address and as soon as the visitor shows intent
  // (pointer rests on a link, keyboard focus, touch), so the dialog usually opens filled.
  type Content = Awaited<ReturnType<typeof fetchContent>>;
  const cache = new Map<string, Promise<Content>>();
  const load = (url: URL): Promise<Content> => {
    let pending = cache.get(url.href);
    if (!pending) {
      pending = fetchContent(endpoint, `url=${encodeURIComponent(url.href)}`);
      cache.set(url.href, pending);
      pending.catch(() => cache.delete(url.href));
    }
    return pending;
  };
  const linkOf = (event: Event) => (event.target instanceof Element ? event.target.closest<HTMLAnchorElement>('a[href]') : null);
  const prefetch = (event: Event) => {
    const link = linkOf(event);
    const url = link && opensHere(link);
    if (url) void load(url).catch(() => undefined);
  };
  let hover = 0;
  document.addEventListener('pointerover', (event) => {
    if (event.pointerType !== 'mouse') return;
    window.clearTimeout(hover);
    // A pointer only passing over a row of links fetches nothing.
    hover = window.setTimeout(() => prefetch(event), 80);
  });
  document.addEventListener('pointerout', () => window.clearTimeout(hover));
  document.addEventListener('focusin', prefetch);
  document.addEventListener('touchstart', prefetch, { passive: true });

  let request = 0;
  let opener: HTMLAnchorElement | null = null;
  // Program and people step through their list in this one dialog; the neighbours are fetched ahead.
  // The neighbour slides in with its content: while it is still loading (rarely, it was fetched
  // ahead) the old item stays slid out for up to 400 ms instead of an empty item coming in.
  const step: Step = (link, direction) => {
    const url = opensHere(link);
    if (!url) return;
    const current = request;
    // Resolves once the neighbour is in (initialiseDialogSequences then eases the dialog's height).
    return Promise.race([load(url).catch(() => undefined), new Promise((resolve) => { window.setTimeout(resolve, 400); })]).then(() => {
      if (current === request && dialog.open) return show(link, url, direction);
    });
  };
  const show = async (link: HTMLAnchorElement, url: URL, direction: number) => {
    const state = { tjDialog: dialog.id };
    if (dialog.open) {
      // A link followed inside the dialog, or a step to a neighbour, replaces its address.
      window.history.replaceState(state, '', url.href);
      if (direction !== 0) opener = link;
    } else {
      opener = link;
      dialog.showModal();
      lockScroll();
      window.history.pushState(state, '', url.href);
    }
    updatePager(dialog, link, step);
    const sequence = sequences.get(dialog);
    [-1, 1].forEach((offset) => {
      const neighbour = sequence?.items[sequence.index + offset];
      const next = neighbour && opensHere(neighbour);
      if (next) void load(next).catch(() => undefined);
    });
    if (direction !== 0) slideIn(dialog, direction);
    const current = ++request;
    const opened = performance.now();
    title.textContent = link.dataset.sequenceTitle ?? (link.textContent?.trim() || 'Táborová jízda');
    meta.textContent = '';
    body.replaceChildren();
    body.setAttribute('aria-busy', 'true');
    dialog.scrollTop = 0;
    // "Načítám…" appears only when the content really takes a moment.
    const waiting = window.setTimeout(() => {
      if (current === request && body.childElementCount === 0) body.innerHTML = '<p class="tj:text-muted">Načítám…</p>';
    }, 250);
    try {
      const data = await load(url);
      window.clearTimeout(waiting);
      if (current !== request) return;
      if (data.file) {
        // An attachment page: open the document itself and leave the homepage as it is.
        dialog.close();
        window.open(data.file, '_blank', 'noopener');
        return;
      }
      if (!data.html) throw new Error('empty');
      title.textContent = data.title || title.textContent;
      meta.textContent = data.meta ?? '';
      body.innerHTML = data.html;
      enhance(body);
      // Content that arrives after the dialog is on screen eases in instead of popping (prefetched content is there from the first frame).
      if (performance.now() - opened > 50) {
        body.animate(
          reducedMotion() ? [{ opacity: 0 }, { opacity: 1 }] : [{ opacity: 0, transform: 'translateY(0.5rem)' }, { opacity: 1, transform: 'none' }],
          { duration: 220, easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)' },
        );
      }
    } catch {
      window.clearTimeout(waiting);
      // The address already is the page: load it for real.
      if (current === request) window.location.reload();
    } finally {
      if (current === request) body.removeAttribute('aria-busy');
    }
  };
  document.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const link = linkOf(event);
    const url = link && opensHere(link);
    if (!link || !url) return;
    event.preventDefault();
    void show(link, url, 0);
  });
  dialog.addEventListener('close', () => {
    request++;
    // Closed while the history entry was already left (Back): make sure the address is the homepage again.
    if (dialogState() !== dialog.id && window.location.pathname !== homePath) window.history.replaceState(null, '', homeUrl);
    // The page renders fully again before focus returns to a link in it.
    lockScroll();
    if (opener?.isConnected) opener.focus({ preventScroll: true });
    opener = null;
  });
}

/** Every link to another website opens in a new tab, including content loaded later. */
function initialiseExternalLinks(): void {
  const mark = (link: HTMLAnchorElement | null) => {
    if (!link) return;
    try {
      const url = new URL(link.href);
      if (!/^https?:$/.test(url.protocol) || url.origin === window.location.origin) return;
    } catch {
      return;
    }
    link.target = '_blank';
    link.relList.add('noopener');
  };
  $$<HTMLAnchorElement>('a[href]').forEach(mark);
  document.addEventListener('click', (event) => {
    mark(event.target instanceof Element ? event.target.closest<HTMLAnchorElement>('a[href]') : null);
  }, true);
}

/* ---------- Photo viewer ---------- */

const zoomableSelector = '.tj-prose img, [data-zoom] img';

function isZoomable(img: HTMLImageElement): boolean {
  return img.matches(zoomableSelector)
    && !img.classList.contains('emoji')
    && !img.closest('.youtube-player')
    // Card thumbnails open their dialog instead; photos inside a card's dialog are zoomable.
    && (img.closest('dialog') !== null || !img.closest('[data-card]'));
}

/** Best available source: a linked image file, the widest srcset entry, or the current source. */
function largestSource(img: HTMLImageElement): string {
  const link = img.closest('a');
  if (link && /\.(?:jpe?g|png|webp|gif|avif)(?:[?#].*)?$/i.test(link.href)) return link.href;
  const widest = (img.getAttribute('srcset') ?? '').split(',')
    .map((entry) => entry.trim().split(/\s+/))
    .filter(([url, width]) => url && width?.endsWith('w'))
    .sort((a, b) => Number.parseInt(b[1], 10) - Number.parseInt(a[1], 10))[0];
  return widest?.[0] ?? (img.currentSrc || img.src);
}

/** Makes zoomable images reachable and operable from the keyboard. */
function markZoomable(root: ParentNode): void {
  $$<HTMLImageElement>(zoomableSelector, root).forEach((img) => {
    if (!isZoomable(img) || img.dataset.zoomable) return;
    img.dataset.zoomable = 'true';
    const label = img.alt ? `Zvětšit fotografii: ${img.alt}` : 'Zvětšit fotografii';
    const link = img.closest('a');
    if (link) {
      // The surrounding link is the control: name it and avoid a button nested in a link.
      if (!link.hasAttribute('aria-label')) link.setAttribute('aria-label', label);
      link.setAttribute('aria-haspopup', 'dialog');
      return;
    }
    img.tabIndex = 0;
    img.setAttribute('role', 'button');
    img.setAttribute('aria-label', label);
  });
}

/**
 * One photo viewer: its own modal dialog (so it stacks above open dialogs),
 * never navigates away and replaces plugin lightboxes.
 */
function initialiseLightbox(): void {
  const viewer = document.createElement('dialog');
  viewer.className = 'tj-lightbox';
  viewer.setAttribute('aria-label', 'Prohlížení fotografií');
  viewer.innerHTML = '<figure><img alt=""><figcaption></figcaption></figure>'
    + '<button class="tj-arrow" data-dir="close" type="button" aria-label="Zavřít prohlížení"></button>'
    + '<button class="tj-arrow" data-dir="prev" type="button" aria-label="Předchozí fotografie"></button>'
    + '<button class="tj-arrow" data-dir="next" type="button" aria-label="Další fotografie"></button>'
    + '<p aria-live="polite"></p>';
  document.body.append(viewer);
  const stage = $('figure', viewer)!;
  const image = $<HTMLImageElement>('img', viewer)!;
  const caption = $('figcaption', viewer)!;
  const counter = $('p', viewer)!;
  const previous = $<HTMLButtonElement>('[data-dir="prev"]', viewer)!;
  const next = $<HTMLButtonElement>('[data-dir="next"]', viewer)!;
  let items: HTMLImageElement[] = [];
  let index = 0;

  const show = (target: number, animate = true) => {
    index = (target + items.length) % items.length;
    const current = items[index];
    image.src = largestSource(current);
    image.classList.remove('is-swapping');
    // Paging with the arrow keys is instant; pointer and touch get a short fade.
    if (animate) {
      void image.offsetWidth;
      image.classList.add('is-swapping');
    }
    image.alt = current.alt;
    caption.textContent = current.closest('figure')?.querySelector('figcaption')?.textContent?.trim() || current.alt || '';
    caption.hidden = !caption.textContent;
    const single = items.length < 2;
    previous.hidden = next.hidden = single;
    counter.textContent = single ? '' : `${index + 1} / ${items.length}`;
    [items[index + 1], items[index - 1]].forEach((neighbour) => { if (neighbour) new Image().src = largestSource(neighbour); });
  };
  const open = (img: HTMLImageElement) => {
    // Browsing scope: every visible photo of the surrounding dialog, article or section
    // (collapsed articles are skipped).
    const scope: ParentNode = img.closest('dialog') ?? img.closest('article') ?? img.closest('section') ?? document;
    items = $$<HTMLImageElement>(zoomableSelector, scope).filter((candidate) => isZoomable(candidate) && !candidate.closest('details:not([open])'));
    if (!items.includes(img)) items = [img];
    show(items.indexOf(img));
    viewer.showModal();
  };

  // Capture phase: runs before plugin lightboxes and before links navigate.
  document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element) || viewer.contains(event.target)) return;
    const img = event.target.closest('img') ?? event.target.closest('a')?.querySelector('img');
    if (!(img instanceof HTMLImageElement) || !isZoomable(img)) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    open(img);
  }, true);
  document.addEventListener('keydown', (event) => {
    if ((event.key !== 'Enter' && event.key !== ' ') || !(event.target instanceof HTMLImageElement) || !event.target.dataset.zoomable) return;
    event.preventDefault();
    open(event.target);
  });

  previous.addEventListener('click', () => show(index - 1));
  next.addEventListener('click', () => show(index + 1));
  $('[data-dir="close"]', viewer)?.addEventListener('click', () => viewer.close());
  viewer.addEventListener('click', (event) => { if (event.target === viewer || event.target === stage) viewer.close(); });
  viewer.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowLeft') show(index - 1, false);
    if (event.key === 'ArrowRight') show(index + 1, false);
  });
  let startX: number | null = null;
  viewer.addEventListener('pointerdown', (event) => { startX = event.clientX; });
  viewer.addEventListener('pointerup', (event) => {
    if (startX === null || items.length < 2) return;
    const delta = event.clientX - startX;
    startX = null;
    if (Math.abs(delta) > 50) show(index + (delta < 0 ? 1 : -1));
  });
  markZoomable(document);
}

/** Click-to-load YouTube player: a thumbnail button that becomes the iframe. */
function createYouTubePreview(container: HTMLElement): void {
  const id = container.dataset.id;
  if (!id) return;
  const title = container.dataset.title || 'YouTube video';
  const fallbackThumbnail = `https://i.ytimg.com/vi/${encodeURIComponent(id)}/hqdefault.jpg`;

  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'youtube-player__button';
  button.setAttribute('aria-label', `Přehrát ${title}`);
  const image = document.createElement('img');
  // loading must be set before src, otherwise the download starts immediately.
  image.loading = 'lazy';
  image.alt = '';
  image.src = container.dataset.thumbnail || fallbackThumbnail;
  image.addEventListener('error', () => { if (image.src !== fallbackThumbnail) image.src = fallbackThumbnail; }, { once: true });
  const playIcon = document.createElement('span');
  playIcon.className = 'play';
  playIcon.setAttribute('aria-hidden', 'true');
  button.append(image, playIcon);
  button.addEventListener('click', () => {
    const iframe = document.createElement('iframe');
    iframe.src = `https://www.youtube-nocookie.com/embed/${encodeURIComponent(id)}?autoplay=1`;
    iframe.title = title;
    iframe.allow = 'autoplay; encrypted-media; picture-in-picture';
    iframe.allowFullscreen = true;
    container.replaceChildren(iframe);
  }, { once: true });
  // Server markup may contain a no-JS fallback link; replace it with the preview.
  container.replaceChildren(button);
}

/* ---------- Registration form ---------- */

const czechMonths = ['leden', 'únor', 'březen', 'duben', 'květen', 'červen', 'červenec', 'srpen', 'září', 'říjen', 'listopad', 'prosinec'];

/**
 * Replaces the native date picker (which follows the browser language) with
 * Czech day / month / year selects; the original input receives the ISO date.
 */
function initialiseCzechDateInputs(root: ParentNode = document): void {
  $$<HTMLInputElement>('input[type="date"][data-czech-date]', root).forEach((input) => {
    const pad = (value: number) => String(value).padStart(2, '0');
    const makeSelect = (label: string, options: Array<[string, string]>) => {
      const select = document.createElement('select');
      select.className = `${input.className} tj:pr-6 tj:pl-[.55rem] tj:bg-position-[calc(100%-.95rem)_55%,calc(100%-.6rem)_55%]`;
      select.required = input.required;
      select.setAttribute('aria-label', label);
      select.append(new Option(label, ''), ...options.map(([value, text]) => new Option(text, value)));
      return select;
    };
    const thisYear = new Date().getFullYear();
    const day = makeSelect('Den', Array.from({ length: 31 }, (_, index) => [pad(index + 1), `${index + 1}.`]));
    const month = makeSelect('Měsíc', czechMonths.map((name, index) => [pad(index + 1), name]));
    const year = makeSelect('Rok', Array.from({ length: 26 }, (_, index) => [String(thisYear - 3 - index), String(thisYear - 3 - index)]));
    day.id = input.id;
    input.id = `${input.id}-value`;

    const group = document.createElement('div');
    group.className = 'tj:grid tj:grid-cols-[1fr_1.35fr_1.05fr] tj:gap-2';
    group.setAttribute('role', 'group');
    group.setAttribute('aria-labelledby', `${day.id}-label`);
    group.append(day, month, year);
    [year.value, month.value, day.value] = input.value ? input.value.split('-') : ['', '', ''];

    const sync = () => {
      day.setCustomValidity('');
      input.value = '';
      if (!day.value || !month.value || !year.value) return;
      if (new Date(Number(year.value), Number(month.value) - 1, Number(day.value)).getDate() !== Number(day.value)) {
        day.setCustomValidity('Tento den v zadaném měsíci neexistuje.');
        return;
      }
      input.value = `${year.value}-${month.value}-${day.value}`;
    };
    [day, month, year].forEach((select) => select.addEventListener('change', sync));
    input.type = 'hidden';
    input.removeAttribute('required');
    input.after(group);
  });
}

const personalIdPattern = /^\d{0,2}((0[1-9]|1[0-2])|(2[1-9]|3[0-2])|(5[1-9]|6[0-2])|(7[1-9]|8[0-2]))(0[1-9]|[1-2][0-9]|3[01])\/?[0-9]{3,4}$/;

/** Format of every personal ID, and no child twice in one registration. */
function initialisePersonalIdValidation(root: ParentNode = document): void {
  $$<HTMLInputElement>('input[data-personal-id]', root).forEach((input) => {
    const validate = () => {
      const value = input.value.trim();
      const digits = value.replace(/\D/g, '');
      const twice = digits !== '' && $$<HTMLInputElement>('input[data-personal-id]', input.form ?? document)
        .some((other) => other !== input && other.value.replace(/\D/g, '') === digits);
      input.setCustomValidity(
        value !== '' && !personalIdPattern.test(value) ? 'Rodné číslo nemá správný formát.'
          : twice ? 'Toto rodné číslo už má v přihlášce jiné dítě.' : '',
      );
    };
    input.addEventListener('input', validate);
    input.addEventListener('blur', validate);
  });
}

/**
 * "Přidat sourozence": another child card in step 1 (from a template) with its
 * own health notes in step 3, as many as the family needs. The surname and the
 * travel choices start as the first child's. Without JavaScript the form stays
 * for one child.
 */
function initialiseSiblings(): void {
  const form = $<HTMLFormElement>('[data-registration-form]');
  const template = $<HTMLTemplateElement>('template[data-sibling-template]', form ?? document);
  const noteTemplate = $<HTMLTemplateElement>('template[data-sibling-note-template]', form ?? document);
  const list = $('[data-siblings]', form ?? document);
  const notes = $('[data-sibling-notes]', form ?? document);
  const add = $<HTMLButtonElement>('[data-sibling-add]', form ?? document);
  if (!form || !template || !noteTemplate || !list || !notes || !add) return;

  const maxChildren = 10;
  let next = 0;
  const fromTemplate = (source: HTMLTemplateElement, index: number) => {
    const holder = document.createElement('div');
    holder.innerHTML = source.innerHTML.replaceAll('__N__', String(index));
    return holder.firstElementChild as HTMLElement;
  };
  const value = (selector: string, root: ParentNode = form) => $<HTMLInputElement>(selector, root)?.value.trim() ?? '';
  const refresh = () => {
    const cards = $$('[data-sibling]', list);
    cards.forEach((card, index) => {
      const name = value('[data-sibling-name]', card);
      const label = `${index + 2}. dítě`;
      const title = $('[data-sibling-title]', card);
      if (title) title.textContent = name ? `${label}: ${name}` : label;
      const noteName = $(`[data-sibling-note="${card.dataset.sibling}"] [data-note-name]`, notes);
      if (noteName) noteName.textContent = name || label;
    });
    const firstName = $('[data-first-name]', form);
    if (firstName) firstName.textContent = cards.length ? ` – ${value('#jmeno') || '1. dítě'}` : '';
    const submit = $<HTMLButtonElement>('button[type="submit"]', form);
    if (submit) submit.textContent = cards.length ? `Závazně přihlásit děti (${cards.length + 1})` : 'Závazně přihlásit dítě';
    add.hidden = cards.length + 1 >= maxChildren;
  };

  add.addEventListener('click', () => {
    const index = next++;
    const card = fromTemplate(template, index);
    $$<HTMLInputElement | HTMLSelectElement>('[data-copy-from]', card).forEach((field) => {
      field.value = $<HTMLInputElement | HTMLSelectElement>(`#${field.dataset.copyFrom}`, form)?.value ?? '';
    });
    list.append(card);
    notes.append(fromTemplate(noteTemplate, index));
    initialiseCzechDateInputs(card);
    initialisePersonalIdValidation(card);
    refresh();
    $<HTMLInputElement>('[data-sibling-name]', card)?.focus();
  });
  list.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-sibling-remove]') : null;
    const card = button?.closest<HTMLElement>('[data-sibling]');
    if (!card) return;
    $(`[data-sibling-note="${card.dataset.sibling}"]`, notes)?.remove();
    card.remove();
    refresh();
    add.focus();
  });
  form.addEventListener('input', (event) => {
    if (event.target instanceof Element && event.target.matches('#jmeno, [data-sibling-name]')) refresh();
  });
}

/** Validated steps and a final review of everything entered; without JavaScript the whole form stays on one page. */
function initialiseRegistrationSteps(): void {
  const form = $<HTMLFormElement>('[data-registration-form]');
  const indicator = $('[data-registration-steps]');
  if (!form || !indicator) return;
  const steps = $$<HTMLFieldSetElement>('fieldset[data-step]', form);
  const targets = $$<HTMLButtonElement>('[data-step-target]', indicator);
  if (steps.length < 2) return;

  let current = 0;
  let reached = 0;
  form.classList.add('is-stepped');
  indicator.hidden = false;

  // Review step: what was entered in each earlier step, with a way back to it.
  const summary = $('[data-registration-summary]', form);
  const fieldValue = (field: HTMLElement): string => {
    if (field instanceof HTMLSelectElement && field.closest('[role="group"]')) {
      const [year, month, day] = ($<HTMLInputElement>(`#${field.id}-value`, form)?.value ?? '').split('-');
      return year ? `${Number(day)}. ${Number(month)}. ${year}` : '';
    }
    if (field instanceof HTMLSelectElement) return field.value ? field.selectedOptions[0]?.textContent?.trim() ?? '' : '';
    return field instanceof HTMLInputElement || field instanceof HTMLTextAreaElement ? field.value.trim() : '';
  };
  const buildSummary = () => {
    if (!summary) return;
    summary.replaceChildren(...steps.slice(0, -1).map((step, stepIndex) => {
      const section = document.createElement('section');
      section.className = 'tj:border-t tj:border-ink/14 tj:pt-4';
      const head = document.createElement('div');
      head.className = 'tj:flex tj:items-center tj:justify-between tj:gap-4';
      const heading = document.createElement('h3');
      heading.className = 'tj:m-0 tj:text-[1.1rem] tj:font-bold tj:text-ink';
      heading.textContent = $('legend', step)?.textContent?.trim() ?? '';
      const edit = document.createElement('button');
      edit.type = 'button';
      edit.className = 'tj-link tj:cursor-pointer tj:border-0 tj:bg-transparent tj:p-0';
      edit.textContent = 'Upravit';
      edit.addEventListener('click', () => show(stepIndex));
      head.append(heading, edit);
      const list = document.createElement('dl');
      list.className = 'tj:m-0 tj:mt-3 tj:grid tj:gap-x-6 tj:gap-y-2 tj:sm:grid-cols-[minmax(0,14rem)_minmax(0,1fr)]';
      $$<HTMLElement>('label[for], [data-summary-heading]', step).forEach((label) => {
        if (!(label instanceof HTMLLabelElement)) {
          const title = document.createElement('dt');
          title.className = 'tj:col-span-full tj:mt-3 tj:font-bold tj:text-ink';
          title.textContent = label.textContent?.trim() ?? '';
          list.append(title);
          return;
        }
        const field = document.getElementById(label.htmlFor);
        const value = field ? fieldValue(field) : '';
        if (!value) return;
        const term = document.createElement('dt');
        term.className = 'tj:text-[.95rem] tj:text-muted';
        term.textContent = (label.textContent ?? '').replace('*', '').trim();
        const detail = document.createElement('dd');
        detail.className = 'tj:m-0 tj:font-semibold tj:whitespace-pre-line tj:text-ink tj:max-sm:mb-2';
        detail.textContent = value;
        list.append(term, detail);
      });
      section.append(head, list);
      return section;
    }));
  };

  const show = (index: number, focus = true) => {
    if (index === steps.length - 1) buildSummary();
    current = index;
    reached = Math.max(reached, index);
    steps.forEach((step, stepIndex) => { step.hidden = stepIndex !== index; });
    targets.forEach((target, targetIndex) => {
      target.disabled = targetIndex > reached;
      target.classList.toggle('is-done', targetIndex < index);
      if (targetIndex === index) target.setAttribute('aria-current', 'step');
      else target.removeAttribute('aria-current');
    });
    if (focus) {
      indicator.scrollIntoView({ block: 'start', behavior: reducedMotion() ? 'auto' : 'smooth' });
      (formFields(steps[index])[0] ?? $<HTMLButtonElement>('button[type="submit"]', steps[index]))?.focus({ preventScroll: true });
    }
  };
  const firstInvalid = (index: number) => formFields(steps[index]).find((field) => !field.checkValidity());
  const stepIsValid = (index: number) => {
    const invalid = firstInvalid(index);
    invalid?.reportValidity();
    return !invalid;
  };

  form.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-step-next], [data-step-prev]') : null;
    if (button?.hasAttribute('data-step-prev')) show(Math.max(current - 1, 0));
    else if (button && stepIsValid(current)) show(Math.min(current + 1, steps.length - 1));
  });
  targets.forEach((target, index) => target.addEventListener('click', () => {
    if (index <= reached && (index < current || stepIsValid(current))) show(index);
  }));
  form.addEventListener('submit', (event) => {
    const invalidStep = steps.findIndex((_, index) => firstInvalid(index));
    if (invalidStep === -1) return;
    event.preventDefault();
    show(invalidStep);
    stepIsValid(invalidStep);
  });
  show(0, false);
}

/**
 * A binding registration is sent only after a last confirmation in a dialog that
 * names the children and the e-mail for the confirmation. Runs after the steps'
 * own submit check, so an invalid form goes back to its step instead.
 */
function initialiseRegistrationConfirm(): void {
  const form = $<HTMLFormElement>('[data-registration-form]');
  const dialog = $<HTMLDialogElement>('[data-registration-confirm]');
  const confirm = dialog && $<HTMLButtonElement>('[data-confirm-submit]', dialog);
  if (!form || !dialog || !confirm) return;
  let confirmed = false;
  const text = (selector: string) => $<HTMLInputElement>(selector, form)?.value.trim() ?? '';
  const names = () => {
    const first = `${text('[name="jmeno"]')} ${text('[name="prijmeni"]')}`.trim();
    const siblings = $$<HTMLInputElement>('[name^="sourozenci["][name$="[jmeno]"]', form).map((field) => {
      const surname = $<HTMLInputElement>(`[name="${field.name.replace('[jmeno]', '[prijmeni]')}"]`, form)?.value.trim() ?? '';
      return `${field.value.trim()} ${surname}`.trim();
    }).filter(Boolean);
    // "Anna Nová, Petr Nový a Ema Nová.": every name in bold and on one line with its comma or the full stop.
    return [first, ...siblings].flatMap((name, index, all) => {
      const last = index === all.length - 1;
      const holder = document.createElement('span');
      holder.className = 'tj:inline-block tj:max-w-full tj:wrap-anywhere';
      const strong = document.createElement('strong');
      strong.textContent = name;
      holder.append(strong, last ? '.' : index === all.length - 2 ? '' : ',');
      return index === 0 ? [holder] : [last ? ' a ' : ' ', holder];
    });
  };

  form.addEventListener('submit', (event) => {
    if (event.defaultPrevented || confirmed) return;
    event.preventDefault();
    const children = $('[data-confirm-children]', dialog);
    const email = $('[data-confirm-email]', dialog);
    children?.replaceChildren(...names());
    if (email) email.textContent = text('[name="kontakt_email"]');
    confirm.textContent = $<HTMLButtonElement>('button[type="submit"]', form)?.textContent ?? 'Závazně přihlásit';
    dialog.scrollTop = 0;
    dialog.showModal();
    lockScroll();
    confirm.focus();
  });
  confirm.addEventListener('click', () => {
    // One registration per click: the button stays off while the page leaves.
    confirmed = true;
    confirm.disabled = true;
    confirm.textContent = 'Odesílám…';
    form.submit();
  });
  // Back from the result page restores this page from the cache: the button works again.
  window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return;
    confirmed = false;
    confirm.disabled = false;
    if (dialog.open) dialog.close();
  });
}

document.addEventListener('DOMContentLoaded', () => {
  initialiseMobileMenu();
  initialiseNavScrollSpy();
  initialiseNavIndicator();
  initialiseHeader();
  initialiseBackToTop();
  initialiseSocialRail();
  initialiseNewsBadge();
  initialiseSeasons();
  initialiseCountdown();
  initialiseExclusiveDetails();
  initialiseSeasonArticles();
  initialiseLightbox();
  initialisePageDialog();
  initialiseDialogs();
  initialiseDialogSequences();
  initialiseExternalLinks();
  initialiseCzechDateInputs();
  initialisePersonalIdValidation();
  initialiseSiblings();
  initialiseRegistrationSteps();
  initialiseRegistrationConfirm();
  $$('.youtube-player').forEach(createYouTubePreview);
});
