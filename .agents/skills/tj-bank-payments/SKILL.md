---
name: tj-bank-payments
description: Connect the Táborová jízda camp bank account so payments mark children as paid automatically (table `platby`, variable symbol = the registration number `prihlasky.id`). Use when the new account is ready, when payments should come from a bank API, or when the Zaplaceno status in Seznam dětí or Napsat rodičům looks wrong.
---

# Connect the bank account to Zaplaceno

Read `AI-README.md` first. Production, the registration database, the bank and its API token are separate systems: change none of them without a separate, explicit request from the user, and never put a token, account history or personal data in Git, a URL or a chat message.

## How Zaplaceno works today

`theme/app/PaidStatus.php` decides for every registration of a camp that has not ended yet (`tabory.termin_do` >= today; older seasons are ignored):

| State | When |
|---|---|
| Zaplaceno | marked by hand in Seznam dětí, or the payments reach the price |
| Částečně | some money came, less than the price; counts as unpaid in filters |
| Nezaplaceno | nothing came |

- **Price** of a child: `Payment::amounts(Payment::settings(), $camp)`: the price in E-mail po přihlášce → Platba, else `season.json` `price.amount`, else `tabory.cena`; a sibling (`Payment::siblingIds`: an earlier registration with the same e-mail or phone) pays `price.siblingDiscount` less.
- **Bank payments** are read only from the table `platby` of the registration database (`wp_taborovajizda_prihlasky`, managed in the hosting's phpMyAdmin). It already exists on production, empty:

  | Column | Meaning |
  |---|---|
  | `id` BIGINT UNSIGNED PK | the bank's transaction ID, so an import can run again without duplicates |
  | `datum` INT | Unix time of the payment |
  | `castka` INT | amount in whole Kč (incoming only) |
  | `vs` INT | variable symbol |
  | `id_prihlasky` BIGINT NULL | the registration, when the import matched it |
  | `from_account`, `from_name`, `from_note` | the payer, for checking by hand |

- **Matching** (`PaidStatus::received`): a row counts for a registration by `id_prihlasky`; a row without it counts by `vs` = the registration number `prihlasky.id` (`PaymentQr::symbol`, which is also what the QR code and the e-mails ask for), only from a year before the camp to three months after it, so an unrelated payment with a small symbol is not counted. Never match or ask for the personal ID: it would end up in e-mails and bank statements (zákon 133/2000 Sb., § 13c, and GDPR data minimisation). Several payments add up.
- **By hand**: Seznam dětí → Označit zaplaceno (cash, a payment the bank cannot match) stores registration ID => time and user in the WordPress option `tj_paid` of that environment; Zrušit ruční označení removes it. Bank payments are never changed from the page.
- **Where it shows**: Seznam dětí (column, filter Všichni / Zaplaceno / Nezaplaceno, overview Zaplaceno X z Y and Zbývá vybrat, CSV columns Cena, Přijato, Zaplaceno, Označeno ručně) and Napsat rodičům, step 3 Rozešlete → Komu (all families, families with an unpaid child, families with a paid child; the e-mail then covers only those children and a partial payment gets a QR code for the rest).

## Connecting the account

1. Ask the user for the bank and what it offers (for example Fio API token with read-only rights, or a CSV/GPC statement export). Never ask for the internet-banking password; the token goes only into the server configuration, not Git.
2. Decide with the user where the import runs: a WordPress cron task in the theme (needs a constant such as `TJ_BANK_TOKEN` in each environment's `wp-config.php`, defined only on production) or a separate script on the hosting. Write the plan, wait for approval.
3. The import writes **only** into `platby`:
   - `INSERT IGNORE` by the bank's transaction ID, incoming payments only, amount in whole Kč;
   - `vs` from the payment's variable symbol (digits only; drop rows without one or put them aside for checking by hand);
   - `id_prihlasky` only when a registration of a camp that has not ended has `id` equal to the symbol; otherwise leave it NULL (PaidStatus still matches by `vs`);
   - it never changes `prihlasky`, `tabory` or the option `tj_paid`.
   The database user of the web (connected in Přihlášky → Seznam dětí → Databáze) may need INSERT rights on `platby`; ask the user, do not change grants yourself.
4. Test locally first with the fictional test database (`platby` with the same columns, made-up rows; never real statements in local files), then on stage, and on production only after the user's explicit go-ahead. Check in Seznam dětí that a full payment shows Zaplaceno, a smaller one Částečně with the right amount, and that a payment for another year does not count.
5. Update `FORMS-AND-EMAILS.md` (Zaplaceno) and this skill with what was built, then follow the usual release flow (`$tj-save-changes`, `$tj-create-release`).

## Checks when something looks wrong

- A child shows Nezaplaceno though the parents paid: compare `platby.vs` with the registration number (`prihlasky.id`, column ID přihlášky in the CSV), the payment date with the camp dates (window above), and the amount with the price (sibling or not). Mark it by hand if the payment came another way.
- Zaplaceno is missing completely: the camp has ended, or the season has no row in `tabory`, or the table `platby` is missing in that environment (the page then treats everyone as unpaid; the PHP log says "Payments unavailable").
- Manual marks are per environment: one made on stage is not on production.
