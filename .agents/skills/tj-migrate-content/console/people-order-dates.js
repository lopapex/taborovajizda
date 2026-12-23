// Lidé: the profiles' dates of 9. 12. 2026. The team list sorts each group oldest date first (a new person comes last),
// so the old profiles get their dates mirrored: the list keeps the order it had (Elen last among the leaders).
// Hlavní vedoucí (matej-mates-vasek) is alone in his group and keeps his date. The dates are not shown on the site.
// Paste into the browser console of a signed-in WordPress admin on stage (https://taborovajizda.cz/test/wp-admin/)
// or production (https://taborovajizda.cz/wp-admin/), with the theme that sorts by date ascending. It saves only after
// you confirm, and nothing when a profile is missing. A second run changes nothing.
(async () => {
  if (location.host !== 'taborovajizda.cz') throw new Error('Run on taborovajizda.cz (stage /test/ or production).');
  const base = location.pathname.startsWith('/test/') ? '/test' : '';
  const where = base ? 'STAGE' : 'PRODUKCE';
  const nonce = (await (await fetch(base + '/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin' })).text()).trim();
  const get = async (route) => (await fetch(base + '/?rest_route=' + route, { headers: { 'X-WP-Nonce': nonce } })).json();
  const dates = [ // slug, new date (site time), oldest first = order in the list
    ['matej-lopatak-novotny-vedouci', '2018-11-18T13:50:00'],
    ['mikulas-suchous-suchodol', '2018-11-18T13:55:00'],
    ['kuba-sevcik', '2018-11-18T14:00:00'],
    ['ondra-kopecky-fotograf-instruktor', '2018-11-18T14:05:00'],
    ['daniel-danda-janata', '2018-11-18T14:10:00'],
    ['nelca-sevcikova-vedouci', '2018-11-18T14:15:00'],
    ['lucka-brozkova-vedouci', '2018-11-18T14:20:38'],
    ['honza-dostal', '2018-11-18T14:25:26'],
    ['natalie-hladikova-vedouci', '2018-11-18T14:30:33'],
    ['emma-dzurbanova-vedouci', '2018-11-18T14:35:00'],
    ['honza-jordy-jordan-vedouci', '2018-11-18T14:40:19'],
    ['max-kubicek-vedouci', '2018-11-18T14:43:03'],
    ['kristyna-polackova-vedouci', '2018-11-18T14:45:02'],
    ['tomas-xejxou-beier-fotograf', '2018-11-18T15:00:46'],
    ['barbora-kopecka-vedouci', '2018-11-18T15:05:54'],
    ['anezka-krskova-vedouci', '2018-11-18T15:10:05'],
    ['mikulas-rydval-vedouci', '2018-11-18T15:15:52'],
    ['elen-cholevova-fotografka-vedouci', '2018-11-18T15:20:49'],
    ['miluse-miluska-koskova-zdravotnice', '2018-11-18T15:30:59'],
  ];
  const posts = [];
  const missing = [];
  for (const [slug, date] of dates) {
    const [post] = await get('/wp/v2/posts&context=edit&slug=' + slug);
    if (!post) missing.push(slug);
    else if (post.date !== date) posts.push({ id: post.id, title: post.title.raw, from: post.date, date });
  }
  if (missing.length) { console.error(`TJ lidé (${where}): profiles not found, nothing saved:`, missing); return; }
  if (!posts.length) { console.log(`TJ lidé (${where}): already done, nothing to change.`); return; }
  console.table(posts);
  if (!window.confirm(`${where}: data ${posts.length} profilů v rubrice Lidé (pořadí na úvodní stránce, viz tabulka v konzoli)

Uložit?`)) {
    console.log(`TJ lidé (${where}): cancelled, nothing saved.`);
    return;
  }
  const wrong = [];
  for (const post of posts) {
    const saved = await (await fetch(base + '/?rest_route=/wp/v2/posts/' + post.id, { method: 'POST', headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ date: post.date }) })).json();
    if (saved.date !== post.date) wrong.push(post.title);
  }
  console.log(wrong.length ? `TJ lidé (${where}): these did not save, check them: ${wrong.join(', ')}` : `TJ lidé (${where}): ${posts.length} dates saved and read back.`);
})();
