<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme\Forms;

use TaborovaJizda\Theme\ExternalDatabase;
use TaborovaJizda\Theme\Season\Season;

final class RegistrationHandler
{
    public function __construct(private FormResponse $response, private PersonalIdValidator $personalIdValidator)
    {
    }

    public function handle(): never
    {
        foreach (['jmeno', 'prijmeni', 'datum_nar', 'rodne_c', 'adresa', 'nastup', 'vystup', 'kontakt_email', 'dotaz'] as $field) {
            if ($this->post($field) === '') {
                $this->response->redirect('error', 2);
            }
        }
        $email = sanitize_email($this->post('kontakt_email'));
        if (! is_email($email)) {
            $this->response->redirect('error', 1);
        }
        $personalId = $this->post('rodne_c');
        if (! $this->personalIdValidator->isValid($personalId)) {
            $this->response->redirect('error', 15);
        }
        $this->response->simulateLocally('registration');

        $database = new ExternalDatabase();
        $connection = $database->connection();
        $season = Season::current();
        $camp = RegistrationEmail::camp($connection, $season);
        if (! is_array($camp)) {
            $this->response->redirect('error', 3);
        }

        $values = [
            'firstName' => $this->post('jmeno'), 'lastName' => $this->post('prijmeni'),
            'birthDate' => $this->post('datum_nar'), 'personalId' => $personalId,
            'address' => $this->post('adresa'), 'campId' => (int) $camp['id'],
            'roommate' => $this->nullablePost('spolubydlici'), 'arrival' => $this->post('nastup'),
            'departure' => $this->post('vystup'), 'contactName' => $this->nullablePost('kontakt_jmeno'),
            'contactPhone' => $this->nullablePost('kontakt_tel', true), 'email' => $email,
            'note' => $this->nullablePost('dotaz'),
        ];
        $statement = $connection->prepare('INSERT INTO prihlasky (jmeno, prijmeni, datum_nar, rc, adresa, id_tabora, spolubydlici, nastup, vystup, kontakt_jmeno, kontakt_tel, kontakt_email, poznamka) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $statement->bind_param(
            'sssssisssssss',
            $values['firstName'], $values['lastName'], $values['birthDate'], $values['personalId'], $values['address'],
            $values['campId'], $values['roommate'], $values['arrival'], $values['departure'], $values['contactName'],
            $values['contactPhone'], $values['email'], $values['note']
        );
        if (! $statement->execute()) {
            $this->response->redirect('error', $statement->errno === 1062 ? 5 : 4);
        }

        $contactEmail = $season->contactEmail();
        $mail = RegistrationEmail::compose(RegistrationEmail::template(), RegistrationEmail::values($season, $camp, $values), $season->isFull());
        wp_mail($email, $mail['subject'], $mail['html'], [
            "From: Táborová jízda <$contactEmail>",
            'Content-Type: text/html; charset=UTF-8',
            "Cc: Táborová jízda <$contactEmail>",
        ]);
        $this->response->redirect('success', 1);
    }

    private function post(string $key): string
    {
        return isset($_POST[$key]) ? sanitize_text_field(wp_unslash((string) $_POST[$key])) : '';
    }

    private function nullablePost(string $key, bool $removeSpaces = false): ?string
    {
        $value = $key === 'dotaz' && isset($_POST[$key])
            ? sanitize_textarea_field(wp_unslash((string) $_POST[$key]))
            : $this->post($key);
        if ($removeSpaces) {
            $value = preg_replace('/\s+/', '', $value) ?? '';
        }
        return $value === '' ? null : $value;
    }
}
