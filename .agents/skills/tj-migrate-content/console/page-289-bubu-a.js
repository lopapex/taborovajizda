// Informace pro rodiče (page 289): the two text fixes of 8. 12. 2026 (the paramedic answer, a stray "a").
// Paste into the browser console of a signed-in WordPress admin on stage (https://taborovajizda.cz/test/wp-admin/)
// or production (https://taborovajizda.cz/wp-admin/). It saves only after you confirm, and nothing when an old text is
// missing; WordPress keeps the previous content as a revision. A second run changes nothing.
(async () => {
  if (location.host !== 'taborovajizda.cz') throw new Error('Run on taborovajizda.cz (stage /test/ or production).');
  const base = location.pathname.startsWith('/test/') ? '/test' : '';
  const where = base ? 'STAGE' : 'PRODUKCE';
  const nonce = (await (await fetch(base + '/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin' })).text()).trim();
  const get = async (route) => (await fetch(base + '/?rest_route=' + route, { headers: { 'X-WP-Nonce': nonce } })).json();
  const page = await get('/wp/v2/pages/289&context=edit');
  if (!page.content) throw new Error('Page 289 cannot be read: ' + JSON.stringify(page).slice(0, 200));
  const [nurse] = await get('/wp/v2/posts&slug=miluse-miluska-koskova-zdravotnice');
  if (!nurse) throw new Error('The profile of Miluška Kosková is not published here, nothing saved.');

  const sp = '(?:&nbsp;|\\s)+'; // \s covers a literal non-breaking space too
  const words = (text) => text.split(' ').join(sp);
  let s = page.content.raw;
  const done = [];
  const missing = [];
  const fix = (name, from, applied, to) => {
    if (from.test(s)) { s = s.replace(from, to); done.push(name); }
    else if (!applied.test(s)) missing.push(name);
  };
  fix('Nemoc nebo úraz: jen Miluška, s odkazem na profil',
    new RegExp(words('stará Miluška Kosková, v posledních letech v tandemu s Janou Bublákovou.')),
    new RegExp(words('stará <a [^>]*>Miluška Kosková</a>.')),
    () => `stará <a href="${nurse.link.replace('/index.php/', '/')}">Miluška Kosková</a>.`); // stage stores plain URLs, the theme adds index.php/
  fix('Co dítě čeká: „v ději směrem“ bez „a“',
    new RegExp('(' + words('skupiny v ději') + ')' + sp + 'a' + sp + '(směrem)'),
    new RegExp(words('skupiny v ději směrem')),
    '$1 $2');

  if (missing.length) { console.error(`TJ 289 (${where}): old text not found, nothing saved:`, missing); return; }
  if (!done.length) { console.log(`TJ 289 (${where}): already done, nothing to change.`); return; }
  if (!window.confirm(`${where}: stránka Informace pro rodiče (289)\n\nZmění se:\n- ${done.join('\n- ')}\n\nUložit?`)) {
    console.log(`TJ 289 (${where}): cancelled, nothing saved.`);
    return;
  }
  await fetch(base + '/?rest_route=/wp/v2/pages/289', { method: 'POST', headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ content: s }) });
  const back = await get('/wp/v2/pages/289&context=edit');
  console.log(back.content.raw === s ? `TJ 289 (${where}): saved and read back, modified ${back.modified}` : `TJ 289 (${where}): the saved content differs, check the page!`);
})();
