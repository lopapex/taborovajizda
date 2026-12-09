<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme\Forms;

use TaborovaJizda\Theme\ExternalDatabase;
use TaborovaJizda\Theme\Payment;
use TaborovaJizda\Theme\Season\Season;
use TaborovaJizda\Theme\Theme;

final class RegistrationHandler
{
    /** Where the child joins: stored code => what the form and the e-mail show. */
    public const ARRIVALS = ['ŽBK' => 'Žamberk', 'HK' => 'Hradec Králové', 'MS' => 'Malá Skála', 'JINÉ' => 'Dám ještě vědět'];
    /** Where the child goes after the camp: stored code => label. */
    public const DEPARTURES = ['ŽBK' => 'Žamberk', 'HK' => 'Hradec Králové', 'TÁBOR' => 'Budu vyzvednut na táboře', 'JINÉ' => 'Dám ještě vědět'];
    /** In e-mails to parents the choices the form words as the child speaking read as a plain fact, for a girl too. */
    private const MAIL_PLACES = ['TÁBOR' => 'vyzvednutí na táboře', 'JINÉ' => 'upřesníte později'];

    /** A stored ARRIVALS or DEPARTURES code as the e-mails to parents show it. */
    public static function mailPlace(string $code, array $places): string
    {
        return self::MAIL_PLACES[$code] ?? $places[$code] ?? $code;
    }

    public function __construct(private FormResponse $response, private PersonalIdValidator $personalIdValidator)
    {
    }

    /** Children in one registration at most: the first child and its siblings. */
    public const MAX_CHILDREN = 10;

    public function handle(): never
    {
        foreach (['adresa', 'kontakt_email'] as $field) {
            if ($this->post($field) === '') {
                $this->response->redirect('error', 2);
            }
        }
        $email = sanitize_email($this->post('kontakt_email'));
        if (! is_email($email)) {
            $this->response->redirect('error', 1);
        }
        // Health notes are special-category data (GDPR art. 9): no registration without the explicit consent.
        if (($this->post('souhlas_zdravi')) !== '1') {
            $this->response->redirect('error', 18);
        }
        // Payment, cancellation and health-data rules of the page /podminky-prihlasky/.
        if (($this->post('souhlas_podminky')) !== '1') {
            $this->response->redirect('error', 19);
        }
        $children = $this->children();
        if (count($children) > self::MAX_CHILDREN) {
            $this->response->redirect('error', 17);
        }
        $seen = [];
        foreach ($children as $child) {
            foreach (['jmeno', 'prijmeni', 'datum_nar', 'rodne_c', 'nastup', 'vystup', 'dotaz'] as $field) {
                if ($child[$field] === '') {
                    $this->response->redirect('error', 2);
                }
            }
            if (! $this->personalIdValidator->isValid($child['rodne_c'])) {
                $this->response->redirect('error', 15);
            }
            $digits = preg_replace('/\D/', '', $child['rodne_c']) ?? '';
            if (isset($seen[$digits])) {
                $this->response->redirect('error', 16);
            }
            $seen[$digits] = true;
        }
        $this->response->simulateLocally('registration');

        $database = new ExternalDatabase();
        $connection = $database->connection();
        $season = Season::current();
        $camp = RegistrationEmail::camp($connection, $season);
        if (! is_array($camp)) {
            $this->response->redirect('error', 3);
        }
        $campId = (int) $camp['id'];
        // Numeric array keys turn into integers; the comparison needs the digits as strings.
        if ($this->alreadyRegistered($connection, $campId, array_map('strval', array_keys($seen)))) {
            $this->response->redirect('error', 5);
        }

        $family = [
            'address' => $this->post('adresa'), 'campId' => $campId, 'contactName' => $this->nullablePost('kontakt_jmeno'),
            'contactPhone' => $this->nullablePost('kontakt_tel', true), 'email' => $email,
        ];
        $registrations = array_map(static fn (array $child): array => [
            'firstName' => $child['jmeno'], 'lastName' => $child['prijmeni'], 'birthDate' => $child['datum_nar'],
            'personalId' => $child['rodne_c'], 'roommate' => $child['spolubydlici'] === '' ? null : $child['spolubydlici'],
            'arrival' => $child['nastup'], 'departure' => $child['vystup'], 'note' => $child['dotaz'],
        ] + $family, $children);
        $ids = $this->insert($connection, $registrations);

        $full = $season->isFull();
        $siblings = Payment::siblingIds($connection, $campId);
        $paymentChildren = [];
        foreach ($registrations as $index => $registration) {
            $paymentChildren[] = [
                'reference' => (string) $ids[$index],
                'name' => trim($registration['firstName'] . ' ' . $registration['lastName']),                'sibling' => isset($siblings[$ids[$index]]),
            ];
        }
        $valueSets = array_map(static fn (array $registration): array => RegistrationEmail::values($season, $camp, $registration), $registrations);
        $mail = RegistrationEmail::compose(RegistrationEmail::template(), RegistrationEmail::mergeValues($valueSets), $full, [
            Payment::PLACEHOLDER => Payment::forRegistration($camp, $paymentChildren, $full),
            RegistrationEmail::SUMMARY => RegistrationEmail::summary($valueSets),
        ]);
        $contactEmail = $season->contactEmail();
        // Stage sends the real confirmation, so a test registration there shows what parents will get.
        $staging = wp_get_environment_type() === 'staging';
        if ($staging) {
            remove_filter('pre_wp_mail', [Theme::class, 'simulateMail']);
        }
        $sent = wp_mail($email, $mail['subject'], $mail['html'], [
            "From: Táborová jízda <$contactEmail>",
            'Content-Type: text/html; charset=UTF-8',
            "Cc: Táborová jízda <$contactEmail>",
        ]);
        if ($staging) {
            add_filter('pre_wp_mail', [Theme::class, 'simulateMail']);
        }
        if ($sent && ! $full && Payment::confirmationHasPayment($camp) && RegistrationEmail::hasPaymentPlace()) {
            foreach ($ids as $id) {
                Payment::rememberSent($id);
            }
        }
        $this->response->redirect('success', 1);
    }

    /**
     * The first child from the main fields and its siblings from `sourozenci[n][…]`;
     * a sibling card left completely empty is ignored.
     *
     * @return list<array<string, string>>
     */
    private function children(): array
    {
        $keys = ['jmeno', 'prijmeni', 'datum_nar', 'rodne_c', 'spolubydlici', 'nastup', 'vystup', 'dotaz'];
        $children = [array_combine($keys, array_map(fn (string $key): string => $key === 'dotaz' ? $this->note($_POST['dotaz'] ?? '') : $this->post($key), $keys))];
        $siblings = isset($_POST['sourozenci']) && is_array($_POST['sourozenci']) ? wp_unslash($_POST['sourozenci']) : [];
        foreach ($siblings as $sibling) {
            if (! is_array($sibling)) {
                continue;
            }
            $child = [];
            foreach ($keys as $key) {
                $value = is_string($sibling[$key] ?? null) ? $sibling[$key] : '';
                $child[$key] = $key === 'dotaz' ? sanitize_textarea_field($value) : sanitize_text_field($value);
            }
            if (implode('', $child) !== '') {
                $children[] = $child;
            }
        }

        return $children;
    }

    /** Whether any of these personal IDs (digits only) is already registered for the camp, typed with or without the slash. */
    private function alreadyRegistered(\mysqli $connection, int $campId, array $digits): bool
    {
        $statement = $connection->prepare('SELECT rc FROM prihlasky WHERE id_tabora = ?');
        $statement->bind_param('i', $campId);
        $statement->execute();
        foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            if (in_array(preg_replace('/\D/', '', (string) $row['rc']), $digits, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * All children or none: in one transaction, and should a row fail, the rows
     * saved before it are removed again.
     *
     * @return list<int> The new registration IDs, in the order of the children.
     */
    private function insert(\mysqli $connection, array $registrations): array
    {
        $statement = $connection->prepare('INSERT INTO prihlasky (jmeno, prijmeni, datum_nar, rc, adresa, id_tabora, spolubydlici, nastup, vystup, kontakt_jmeno, kontakt_tel, kontakt_email, poznamka) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $connection->begin_transaction();
        $ids = [];
        foreach ($registrations as $values) {
            $statement->bind_param(
                'sssssisssssss',
                $values['firstName'], $values['lastName'], $values['birthDate'], $values['personalId'], $values['address'],
                $values['campId'], $values['roommate'], $values['arrival'], $values['departure'], $values['contactName'],
                $values['contactPhone'], $values['email'], $values['note']
            );
            if (! $statement->execute()) {
                $error = $statement->errno;
                $connection->rollback();
                // A table without transactions keeps the rows; remove them so no child of the family stays half registered.
                foreach ($ids as $id) {
                    $connection->query('DELETE FROM prihlasky WHERE id = ' . (int) $id);
                }
                $this->response->redirect('error', $error === 1062 ? 5 : 4);
            }
            $ids[] = (int) $connection->insert_id;
        }
        $connection->commit();

        return $ids;
    }

    private function post(string $key): string
    {
        return isset($_POST[$key]) ? sanitize_text_field(wp_unslash((string) $_POST[$key])) : '';
    }

    private function nullablePost(string $key, bool $removeSpaces = false): ?string
    {
        $value = $this->post($key);
        if ($removeSpaces) {
            $value = preg_replace('/\s+/', '', $value) ?? '';
        }
        return $value === '' ? null : $value;
    }

    private function note(mixed $value): string
    {
        return is_string($value) ? sanitize_textarea_field(wp_unslash($value)) : '';
    }
}
