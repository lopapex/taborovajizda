// Informace pro rodiče (page 289): the binding-reservation texts of 7. 12. 2026.
// Paste into the browser console of a signed-in WordPress admin on stage (https://taborovajizda.cz/test/wp-admin/)
// or production (https://taborovajizda.cz/wp-admin/). It reads the page, checks every old text, shows what it will
// change and saves only after you confirm. Nothing is saved when an old text is missing; WordPress keeps the previous
// content as a revision. Section "Informace pro rodiče and the binding reservation" in ../SKILL.md lists the same changes.
(async () => {
  const base = location.pathname.startsWith('/test/') ? '/test' : '';
  if (location.host !== 'taborovajizda.cz') throw new Error('Run on taborovajizda.cz (stage /test/ or production).');
  const where = base ? 'STAGE' : 'PRODUKCE';
  const nonce = (await (await fetch(base + '/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin' })).text()).trim();
  const url = base + '/?rest_route=/wp/v2/pages/289';
  const page = await (await fetch(url + '&context=edit', { headers: { 'X-WP-Nonce': nonce } })).json();
  if (!page.content) throw new Error('Page 289 cannot be read: ' + JSON.stringify(page).slice(0, 200));
  let s = page.content.raw;
  if (s.includes('Letos přihláška slouží jako <strong>závazná rezervace</strong> místa na táboře.')) {
    console.log(`TJ 289 (${where}): already done, nothing to change.`);
    return;
  }
  const missing = [];
  const done = [];
  const lit = (name, from, to) => { if (s.split(from).length !== 2) missing.push(name); else { s = s.replace(from, () => to); done.push(name); } };
  const re = (name, rx, to) => { if (!rx.test(s)) missing.push(name); else { s = s.replace(rx, () => to); done.push(name); } };
  lit('Co jsme zač', 'a jehož základnu také využíváme. Rozhodně se dá říci',
    'a jehož základnu také využíváme. Po dvanácti letech táborů jsme se rozhodli pro zápis do spolkového rejstříku a tábory budeme pořádat jako vlastní spolek. Rozhodně se dá říci');
  lit('Jak se přihlásit: úvod', '<p>Není na tom nic složitého. Formuláře k odevzdání',
    '<p>Není na tom nic složitého. Letos přihláška slouží jako <strong>závazná rezervace</strong> místa na táboře. Formuláře k odevzdání');
  s = s.replace('Dáme Vám vědět e-mailem.<br></p>', 'Dáme Vám vědět e-mailem.</p>');
  lit('Jak se přihlásit: e-mail po přihlášce', 'Po odeslání přihlášky Vám přijde na vyplněnou adresu e-mail s instrukcemi k platbě. Pokud by se stalo, že e-mail nedorazí',
    'Po odeslání přihlášky Vám na vyplněnou adresu přijde e-mail, který rezervaci potvrdí. Pokyny k platbě pošleme zvlášť, až bude zápis do spolkového rejstříku hotový, do té doby prosím nic neplaťte. Pokud by se stalo, že potvrzovací e-mail nedorazí');
  re('Jak se přihlásit: odkaz na potvrzení lékaře', new RegExp('<a [^>]*/wp-content/uploads/2024/05/zdravotni_zpusobilost[.]pdf"[^>]*>potvrzení o zdravotní způsobilosti dítěte</a> zúčastnit se letního dětského tábora potvrzené lékařem[.]'),
    'potvrzení o zdravotní způsobilosti dítěte zúčastnit se letního dětského tábora potvrzené lékařem (na podobě formuláře právě pracujeme).');
  re('Jak se přihlásit: odkaz na bezinfekčnost', new RegExp('<a [^>]*/wp-content/uploads/2020/06/bezinfekcnost_souhlas_rodicu[.]pdf"[^>]*>potvrzení o bezinfekčnosti</a>[.]'),
    'potvrzení o bezinfekčnosti (i na tomto formuláři pracujeme).');
  lit('Jak to bude s placením', '<p>Cenu tábora je nutné uhradit nejpozději do konce května. Letos přihláška slouží jako <strong>závazná rezervace</strong>: aktuální cenu tábora najdete na hlavní stránce i v potvrzovacím e-mailu přihlášky a pokyny k platbě (číslo účtu, variabilní symbol) Vám pošleme e-mailem hned, jak bude náš zápis do spolkového rejstříku úředně hotový. Do té doby prosím nic neplaťte. I letos platí,',
    '<p>Letos přihláška slouží jako <strong>závazná rezervace</strong>: pokyny k platbě (číslo účtu, variabilní symbol) Vám pošleme e-mailem hned, jak bude náš zápis do spolkového rejstříku úředně hotový. Do té doby prosím nic neplaťte. Aktuální cenu tábora najdete na hlavní stránce i v potvrzovacím e-mailu přihlášky a uhradit ji bude potřeba nejpozději do konce května. I letos platí,');
  if (missing.length) {
    console.error(`TJ 289 (${where}): old text not found, nothing saved:`, missing);
    return;
  }
  if (!window.confirm(`${where}: stránka Informace pro rodiče (289)\n\nZmění se:\n- ${done.join('\n- ')}\n\nUložit?`)) {
    console.log(`TJ 289 (${where}): cancelled, nothing saved.`);
    return;
  }
  await fetch(url, { method: 'POST', headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ content: s }) });
  const back = await (await fetch(url + '&context=edit', { headers: { 'X-WP-Nonce': nonce } })).json();
  console.log(back.content.raw === s ? `TJ 289 (${where}): saved and read back, modified ${back.modified}` : `TJ 289 (${where}): the saved content differs, check the page!`,
    { pdfLinks: (back.content.raw.match(/\.pdf/g) || []).length });
})();
