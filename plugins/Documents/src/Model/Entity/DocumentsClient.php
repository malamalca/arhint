<?php
declare(strict_types=1);

namespace Documents\Model\Entity;

use App\Model\Entity\User;
use Cake\ORM\Entity;
use Cake\ORM\TableRegistry;
use Crm\Model\Entity\Contact;

/**
 * DocumentsClient Entity.
 *
 * @property string $id
 * @property string|null $document_id
 * @property string|null $contact_id
 * @property string|null $model
 * @property string|null $kind
 * @property string|null $title
 * @property string|null $street
 * @property string|null $city
 * @property string|null $zip
 * @property string|null $country
 * @property string|null $country_code
 * @property string|null $iban
 * @property string|null $bic
 * @property string|null $bank
 * @property string|null $tax_no
 * @property string|null $mat_no
 * @property string|null $person
 * @property string|null $phone
 * @property string|null $fax
 * @property string|null $email
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 */
class DocumentsClient extends Entity
{
    /**
     * Fields that can be mass assigned using newEntity() or patchEntity().
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
    ];

    /**
     * Patch DocumentsClient with data from specified user
     *
     * @param \App\Model\Entity\User $user Source data entity.
     * @return void
     */
    public function patchWithAuth(User $user): void
    {
        $this->contact_id = $user->company_id;

        if (empty($user->company)) {
            /** @var \Crm\Model\Entity\Contact $company */
            $company = TableRegistry::getTableLocator()->get('Crm.Contacts')->get(
                $user->company_id,
                contain: ['PrimaryAddresses', 'PrimaryAccounts'],
            );
        } else {
            /** @var \Crm\Model\Entity\Contact $company */
            $company = $user->company;
        }
        $this->title = $company->title;
        $this->mat_no = $company->mat_no;
        $this->tax_no = $company->tax_no;

        if (isset($company->primary_address)) {
            $this->street = $company->primary_address->street;
            $this->city = $company->primary_address->city;
            $this->zip = $company->primary_address->zip;
            $this->country = $company->primary_address->country;
            $this->country_code = $company->primary_address->country_code;
        }

        if (isset($company->primary_account)) {
            $this->iban = $company->primary_account->iban;
            $this->bic = $company->primary_account->bic;
            $this->bank = $company->primary_account->bank;
            // todo: convert bic to bank name
        }

        $this->person = $user->name;
    }

    /**
     * Fill the party with the data of a CRM contact, as the contact picker of the edit form does: the
     * title, numbers, primary address, account, email and phone. Contact data that is missing clears the
     * field, so nothing of a previous party stays behind. The person is kept only for the same contact.
     *
     * @param \Crm\Model\Entity\Contact $contact Contact with PrimaryAddresses, PrimaryAccounts,
     *  PrimaryEmails and PrimaryPhones.
     * @return void
     */
    public function patchWithContact(Contact $contact): void
    {
        if ($this->contact_id !== $contact->id) {
            $this->person = null;
            $this->fax = null;
        }
        $this->contact_id = $contact->id;
        $this->title = $contact->title;
        $this->mat_no = $contact->mat_no;
        $this->tax_no = $contact->tax_no;

        $address = $contact->primary_address ?? null;
        $this->street = $address?->street;
        $this->city = $address?->city;
        $this->zip = $address?->zip;
        $this->country = $address?->country;
        $this->country_code = $address?->country_code;

        $account = $contact->primary_account ?? null;
        $this->iban = $account?->iban;
        $this->bic = $account?->bic;
        $this->bank = $account?->bank;

        $this->email = ($contact->primary_email ?? null)?->email;
        $this->phone = ($contact->primary_phone ?? null)?->no;
    }
}
