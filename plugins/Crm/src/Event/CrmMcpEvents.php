<?php
declare(strict_types=1);

namespace Crm\Event;

use App\Mcp\Tool\DefinesAiBackedToolsTrait;
use ArrayObject;
use Cake\Event\Event;
use Cake\Event\EventListenerInterface;

/**
 * Tools of the MCP server for CRM contacts; the logic is that of the AI assistant tools
 * (`CrmAIToolsEvents`), see `AiBackedTool`.
 */
class CrmMcpEvents implements EventListenerInterface
{
    use DefinesAiBackedToolsTrait;

    /**
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        return [
            'App.Mcp.tools' => 'mcpTools',
            'App.Mcp.instructions' => 'mcpInstructions',
        ];
    }

    /**
     * @param \Cake\Event\Event $event Event.
     * @param \ArrayObject $instructions Lines of the instructions.
     * @return void
     */
    public function mcpInstructions(Event $event, ArrayObject $instructions): void
    {
        $instructions->append(
            '- Contacts (CRM): find a contact with search_contacts, then read it whole with get_contact. '
            . 'Kind C is a company, T a person. Emails, phones, addresses and bank accounts are separate '
            . 'entries with their own ids (see get_contact); change them with the add_/edit_/delete_contact_* '
            . 'tools. Check a company by tax number with lookup_company before creating it.',
        );
    }

    /**
     * @param \Cake\Event\Event $event Event.
     * @param \ArrayObject $tools List of tools.
     * @return void
     */
    public function mcpTools(Event $event, ArrayObject $tools): void
    {
        $text = fn(string $what): array => ['type' => 'string', 'description' => $what];
        $flag = fn(string $what): array => ['type' => 'boolean', 'description' => $what];
        $kind = $text('"C" for a company, "T" for a person.');

        $definitions = [
            $this->read(
                'search_contacts',
                'Crm.search_contacts',
                'Search contacts',
                'Searches CRM contacts by name, phone number or other indexed text. Returns up to 20 contacts '
                . 'with their primary email, phone and address.',
                ['search' => $text('Search term.'), 'kind' => $text('Optional type, T for people or C for companies.')],
            ),
            $this->read(
                'get_contact',
                'Crm.get_contact',
                'Get a contact',
                'Returns one contact with all its emails, phones, addresses and bank accounts.',
                ['id' => $text('Contact id.')],
                ['id'],
            ),
            $this->read(
                'get_contact_logs',
                'Crm.get_contact_logs',
                'Get contact log',
                'Returns the communication history (notes, emails) of a contact, newest first.',
                [
                    'contact_id' => $text('Contact id.'),
                    'limit' => ['type' => 'integer', 'description' => 'Entries to return, 1-100 (default 20).'],
                ],
                ['contact_id'],
            ),
            $this->read(
                'lookup_company',
                'Crm.lookup_company',
                'Look up a company by tax number',
                'Looks up a Slovenian company by VAT number in a public registry: name, registration number, '
                . 'address and bank account. Use it to fill in create_contact.',
                ['tax_no' => $text('Slovenian VAT / tax number.')],
                ['tax_no'],
            ),
            $this->write(
                'create_contact',
                'Crm.create_contact',
                'Create a contact',
                'Creates a company or a person with an optional primary email, phone and address.',
                [
                    'kind' => $kind,
                    'name' => $text('First name (person).'),
                    'surname' => $text('Last name (person).'),
                    'title' => $text('Display or company name; required for a company.'),
                    'tax_no' => $text('VAT / tax number.'),
                    'mat_no' => $text('Registration number.'),
                    'job' => $text('Job title (person).'),
                    'email' => $text('Primary email.'),
                    'phone' => $text('Primary phone.'),
                    'street' => $text('Primary address street.'),
                    'zip' => $text('Primary address postal code.'),
                    'city' => $text('Primary address city.'),
                    'country_code' => $text('Country code, default "SI".'),
                ],
                ['kind'],
            ),
            $this->write(
                'update_contact',
                'Crm.update_contact',
                'Update a contact',
                'Updates the main fields of a contact; only the given fields change.',
                [
                    'id' => $text('Contact id.'),
                    'name' => $text('First name.'),
                    'surname' => $text('Last name.'),
                    'title' => $text('Display or company name.'),
                    'tax_no' => $text('VAT / tax number.'),
                    'mat_no' => $text('Registration number.'),
                    'job' => $text('Job title.'),
                    'descript' => $text('Notes.'),
                ],
                ['id'],
            ),
            $this->write(
                'add_contact_log',
                'Crm.add_contact_log',
                'Add a log entry to a contact',
                'Records a note or an email in the communication history of a contact.',
                [
                    'contact_id' => $text('Contact id.'),
                    'descript' => $text('Content; HTML allowed.'),
                    'kind' => $text('"N" note (default) or "E" email.'),
                ],
                ['contact_id', 'descript'],
            ),
        ];

        // emails, phones, addresses and bank accounts: add / edit / delete share one shape
        $parts = [
            'phone' => [
                'label' => 'phone',
                'fields' => [
                    'no' => $text('Phone number.'),
                    'kind' => $text('H home, M mobile, W work (default), F fax, P other.'),
                    'primary' => $flag('Primary phone.'),
                ],
                'required' => ['no'],
            ],
            'email' => [
                'label' => 'email address',
                'fields' => [
                    'email' => $text('Email address.'),
                    'kind' => $text('P personal, W work (default).'),
                    'primary' => $flag('Primary email.'),
                ],
                'required' => ['email'],
            ],
            'address' => [
                'label' => 'address',
                'fields' => [
                    'street' => $text('Street and number.'),
                    'zip' => $text('Postal code.'),
                    'city' => $text('City.'),
                    'country' => $text('Country name.'),
                    'country_code' => $text('Country code, default "SI".'),
                    'kind' => $text('P permanent, H home, W work (default), O other.'),
                    'primary' => $flag('Primary address.'),
                ],
                'required' => ['street'],
            ],
            'account' => [
                'label' => 'bank account',
                'fields' => [
                    'iban' => $text('IBAN.'),
                    'bic' => $text('BIC / SWIFT.'),
                    'bank' => $text('Bank name.'),
                    'kind' => $text('P personal, B business (default).'),
                    'primary' => $flag('Primary account.'),
                ],
                'required' => ['iban'],
            ],
        ];

        foreach ($parts as $part => $spec) {
            $label = $spec['label'];
            $definitions[] = $this->write(
                'add_contact_' . $part,
                'Crm.add_contact_' . $part,
                'Add a ' . $label . ' to a contact',
                'Adds a ' . $label . ' to a contact.',
                ['contact_id' => $text('Contact id.')] + $spec['fields'],
                array_merge(['contact_id'], $spec['required']),
            );
            $definitions[] = $this->write(
                'edit_contact_' . $part,
                'Crm.edit_contact_' . $part,
                'Edit a ' . $label . ' of a contact',
                'Updates a ' . $label . ' entry; only the given fields change. The id is that of the entry '
                . '(from get_contact), not of the contact.',
                ['id' => $text('Entry id.')] + $spec['fields'],
                ['id'],
            );
            $definitions[] = $this->write(
                'delete_contact_' . $part,
                'Crm.delete_contact_' . $part,
                'Delete a ' . $label . ' of a contact',
                'Deletes a ' . $label . ' entry of a contact. Cannot be undone.',
                ['id' => $text('Entry id.')],
                ['id'],
                true,
            );
        }

        foreach ($definitions as $tool) {
            $tools->append($tool);
        }
    }
}
