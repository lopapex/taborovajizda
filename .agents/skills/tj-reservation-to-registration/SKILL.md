---
name: tj-reservation-to-registration
description: End the binding reservations of a Táborová jízda season and switch to ordinary registrations with payment (after the association is registered and the payment is ready). Use when the user says the payment is OK, "zápis je hotový", "přejdeme z rezervací na přihlášky", or asks how registrations.bindingReservation works.
---

# From binding reservations to registrations

Read `AI-README.md` first. Production, the registration database and the mailbox are real: change nothing there, and send no e-mail to parents, without the user's explicit request. Ask before commit, push or deploy unless the user said "Ano, nasaď".

## How the reservation works

- The season turns it on in `theme/config/season.json`: `"registration": { …, "bindingReservation": true }` (`Season::bindingReservation()`, schema in `season.schema.json`).
- It applies only while **Pošta → Po přihlášce → Platba → „Posílat platbu“ is off** (`RegistrationEmail::reservation()`). So turning the payment on ends the reservation at once, without a release.
- While it applies:
  - the form stays „Přihláška na tábor“ with „Přihlásit dítě“;
  - above the form is the note „Letos formou závazné rezervace“ (spolkový rejstřík, documents and payment later, „Zatím prosím nic neplaťte“);
  - the success banner adds „Místo máte závazně rezervované, pokyny k platbě pošleme později.“;
  - the e-mail is the ordinary one; `{platba}` gets the text „Když je platba vypnutá“ (Platba section; on stage the paragraph „Letos formou závazné rezervace“ with the spolkový rejstřík and „Zatím prosím nic neplaťte“). Once the payment is on, `{platba}` is the payment with the QR code;
  - no payment is sent or remembered as sent. **Parents who registered during the reservation have never received payment instructions.**
- Each environment has its own payment settings. In split mode only the branch whose `season.json` has the flag shows it (see `$tj-deploy`).

## Steps when the user says the payment is ready

1. **Collect the facts from the user:**
   - the account number;
   - the due date;
   - any change of price (`price.amount`, `price.siblingDiscount` in season.json);
   - whether the documents (forms) changed.

   Never guess an account number.
2. **Set the payment on the environment the user names** (the user signs in). Use Pošta → Po přihlášce → Platba:
   - fill in the account and price, then *Náhled*;
   - the user scans the QR code with the bank app and checks the account and amount (**nothing is paid**);
   - tick „Posílat platbu s QR kódem v tomto e-mailu“, then *Uložit*.

   The top banner must change from „Přihláška jako závazná rezervace“ to „Platba je zapnutá“.
3. **Check the web without a release.**
   - On `/e-prihlaska/` (stage: `/test/index.php/e-prihlaska/`) there is no note „Letos formou závazné rezervace“.
   - The preview of the e-mail has the Platba section with the QR code.
4. **Payment for the parents who reserved.** Draft a text in Pošta → Napsat e-mail → Všem rodičům (its own payment settings: fill the same account and price; the per-child QR codes come from `{platba}`):
   - the association is registered;
   - the documents are at /dokumenty/;
   - pay by the due date.

   Show the draft and the recipient count to the user. Send only on their explicit yes. Do not send it from stage to real parents unless they ask. `ParentMail` remembers who got the payment, so a later repeat does not double it.
5. **Clean up the season in code** (a release, ask first):
   - remove `"bindingReservation": true` from season.json on the branch that has it, so the reservation cannot come back if the payment is switched off later;
   - put back a plain „Když je platba vypnutá“ text if the reservation paragraph should not return when the payment is off;
   - update `FORMS-AND-EMAILS.md` only if the behaviour changed;
   - deploy by `$tj-deploy`. In split mode, season.json goes only to its branch.
6. **Put back the web texts written for the reservation** (WordPress content of each environment: production, stage, local; via the REST API from a signed-in page, as in `$tj-migrate-content`). Show the user the new wording first; the year and reason may need a tweak.
   - **Informace pro rodiče** (page 289), section „Jak to bude s placením“, first paragraph. During the reservation it reads „Letos přihláška slouží jako závazná rezervace: pokyny k platbě (číslo účtu, variabilní symbol) Vám pošleme e-mailem hned, jak bude náš zápis do spolkového rejstříku úředně hotový. Do té doby prosím nic neplaťte. Aktuální cenu tábora najdete na hlavní stránce i v potvrzovacím e-mailu přihlášky a uhradit ji bude potřeba nejpozději do konce května. I letos platí, že pokud…“. Restore the original (with the May deadline of 6. 12. 2026):

     ```html
     <p>Cenu tábora je nutné uhradit nejpozději do konce května. Aktuální cena tábora je vždy uvedena v potvrzujícím e-mailu přihlášky, a to včetně pokynů k platbě (číslo účtu, variabilní symbol). Pokud Váš zaměstnavatel nabízí možnost úhrady části nebo celé ceny tábora (například z fondu FKSP), pošlete nám fakturační údaje a my Vašemu zaměstnavateli vystavíme fakturu.</p>
     ```

     The storno paragraph below it stays (its last sentence „V ojedinělých případech lze výši storno poplatku po dohodě změnit.“ was removed for good on 1. 12. 2026).
   - **Informace pro rodiče** (page 289), other reservation texts of 7. 12. 2026 (the exact wording is in `$tj-migrate-content`, section „Informace pro rodiče and the binding reservation“):
     - „Jak se přihlásit“: remove „Letos přihláška slouží jako <strong>závazná rezervace</strong> místa na táboře.“ from the intro; in the first bullet, „Po odeslání přihlášky Vám na vyplněnou adresu přijde e-mail, který rezervaci potvrdí. Pokyny k platbě pošleme zvlášť, až bude zápis do spolkového rejstříku hotový, do té doby prosím nic neplaťte. Pokud by se stalo, že potvrzovací e-mail nedorazí“ becomes „Po odeslání přihlášky Vám přijde na vyplněnou adresu e-mail s instrukcemi k platbě. Pokud by se stalo, že e-mail nedorazí“;
     - the notes „(na podobě formuláře právě pracujeme)“ and „(i na tomto formuláři pracujeme)“ in bullets 2–3 become links to the new PDFs once they are on the Dokumenty page;
     - „Co jsme zač“: „tábory budeme pořádat jako vlastní spolek“ becomes „tábory pořádáme jako vlastní spolek“.
   - **Pošta → Po přihlášce → Platba → „Když je platba vypnutá“**: it holds the reservation paragraph (spolkový rejstřík, price `{cena}`). Once the payment is on it is not used. Still, set it back to the plain default from `Payment::defaults()['off']`, so it does not come back if the payment is switched off later.
   - Search all pages and posts for „závazn“ and „rezerv“ and list any other hits to the user. Leave the news post „Do roku 2027 s novinkami“ as it is.
7. **Optional, ask the user:** a short news post that the payment instructions went out. The announcement „Do roku 2027 s novinkami“ stays as it is.

## Turning it on for a future season

Add `"bindingReservation": true` to that season's `registration` and keep „Posílat platbu“ off. Review the reservation texts:
- the note in `theme/page-e-prihlaska.php`;
- the banner in `theme/template-parts/notifications.php`;
- the „Když je platba vypnutá“ text in Pošta → Po přihlášce → Platba of each environment.

They mention the spolkový rejstřík, so rewrite the reason for the new season.
