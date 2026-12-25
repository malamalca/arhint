<?php
declare(strict_types=1);

namespace Crm\Lib;

use Cake\Utility\Text;
use Crm\Model\Entity\Contact;
use Crm\Model\Table\ContactsTable;
use Exception;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Node;
use Sabre\VObject\Property;
use Sabre\VObject\Reader;
use Sabre\VObject\Splitter\VCard as Splitter;

/**
 * CRM owns the mapped fields. Keep other vCard properties and group labels
 * separately so edits through CRM or ActiveSync cannot resurrect stale values.
 */
final class ContactVCard
{
    public const DETAILS = [
        'TEL' => 'ContactsPhones',
        'EMAIL' => 'ContactsEmails',
        'ADR' => 'ContactsAddresses',
    ];
    private const FIELDS = [
        'TEL' => [0 => 'no'],
        'EMAIL' => [0 => 'email'],
        'ADR' => [2 => 'street', 3 => 'city', 5 => 'zip', 6 => 'country'],
    ];
    private const TYPES = [
        'TEL' => ['M' => 'cell', 'H' => 'home', 'W' => 'work', 'F' => 'work,fax', 'P' => 'home'],
        'EMAIL' => ['P' => 'home', 'W' => 'work'],
        'ADR' => ['H' => 'home', 'W' => 'work', 'P' => '', 'O' => ''],
    ];
    private const CORE = ['VERSION', 'UID', 'PRODID', 'REV', 'N', 'FN', 'TITLE', 'NOTE', 'ORG'];

    /**
     * @param \Crm\Model\Table\ContactsTable $contacts CRM contacts.
     */
    public function __construct(private ContactsTable $contacts)
    {
    }

    /**
     * @param string $data One vCard 3.0 or 4.0 document.
     * @return \Sabre\VObject\Component\VCard
     */
    public function parse(string $data): VCard
    {
        try {
            $stream = fopen('php://temp', 'w+b');
            if (!$stream) {
                throw new BadRequest('Cannot read card');
            }
            fwrite($stream, $data);
            rewind($stream);
            $splitter = new Splitter($stream);
            $card = $splitter->getNext();
            if (!$card instanceof VCard || $splitter->getNext() !== null || $card->getComponents()) {
                throw new BadRequest('Expected a single vCard');
            }
            foreach ($card->validate(Node::PROFILE_CARDDAV) as $issue) {
                if ($issue['level'] >= 3) {
                    throw new BadRequest('Invalid vCard');
                }
            }
            $uid = (string)$card->UID;
            if (trim($uid) === '' || mb_strlen($uid) > 255 || trim((string)$card->FN) === '') {
                throw new BadRequest('Invalid UID or formatted name');
            }

            return $card->convert(VCard::VCARD40);
        } catch (Exception $error) {
            throw new BadRequest('Invalid or unsupported vCard', 0, $error);
        }
    }

    /**
     * @param \Crm\Model\Entity\Contact $contact Contact with all details.
     * @return string
     */
    public function serialize(Contact $contact): string
    {
        $extra = $this->extra($contact);
        $name = trim($contact->name . ' ' . $contact->surname);
        $formatted = ($extra['name'] ?? null) === $name ? $extra['fn'] : $name;
        $card = new VCard([
            'PRODID' => 'Arhint',
            'UID' => $contact->dav_uid ?? $contact->id,
            'FN' => $formatted !== '' ? $formatted : ($contact->title ?: $contact->id),
            'N' => array_pad([$contact->surname, $contact->name, ...($extra['n'] ?? [])], 5, ''),
        ]);
        if ($contact->modified) {
            $card->add('REV', gmdate('Ymd\THis\Z', $contact->modified->getTimestamp()));
        }
        $company = $contact->company->title ?? ($extra['org'] ?? null);
        if ($company) {
            $card->add('ORG', [$company, ...($extra['units'] ?? [])]);
        }
        foreach (['job' => 'TITLE', 'descript' => 'NOTE'] as $field => $property) {
            if ((string)$contact->get($field) !== '') {
                $card->add($property, $contact->get($field));
            }
        }

        foreach (self::DETAILS as $type => $alias) {
            $property = $this->contacts->getAssociation($alias)->getProperty();
            foreach ($contact->get($property) as $row) {
                $meta = $extra['rows'][$row->id] ?? [];
                $params = $meta['params'] ?? [];
                $types = self::TYPES[$type][$row->kind ?? ''] ?? '';
                $types = array_merge($types === '' ? [] : explode(',', $types), $meta['types'] ?? []);
                if ($types) {
                    $params['TYPE'] = $types;
                }
                if ($row->primary) {
                    $params['PREF'] = '1';
                }
                // A scoped row identifier keeps links to mailing lists stable across edits.
                $params['X-ARHINT-ID'] = $row->id;
                $value = $type === 'ADR' ? array_fill(0, 7, '') : [];
                foreach ($meta['address'] ?? [] as $i => $part) {
                    $value[$i] = $part;
                }
                foreach (self::FIELDS[$type] as $i => $field) {
                    $value[$i] = (string)$row->get($field);
                }
                $card->add(($meta['group'] ?? '') . $type, $type === 'ADR' ? $value : $value[0], $params);
            }
        }
        if (!empty($extra['properties'])) {
            $lines = implode('', $extra['properties']);
            $extensions = Reader::read("BEGIN:VCARD\r\nVERSION:4.0\r\n" . $lines . "END:VCARD\r\n");
            foreach ($extensions->children() as $item) {
                if ($item->name !== 'VERSION') {
                    $card->add($item);
                }
            }
        }

        return $card->serialize();
    }

    /**
     * @param \Crm\Model\Entity\Contact $contact Contact being synced.
     * @return array
     */
    private function extra(Contact $contact): array
    {
        return $contact->dav_extra ? json_decode($contact->dav_extra, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    /**
     * Apply a full replacement of CRM fields. Extensions omitted by clients
     * that cannot represent them survive unless explicitly emptied.
     *
     * @param \Crm\Model\Entity\Contact $contact Scoped, hydrated contact.
     * @param \Sabre\VObject\Component\VCard $card Validated vCard.
     * @return void
     */
    public function apply(Contact $contact, VCard $card): void
    {
        $extra = $this->extra($contact);
        $formatted = trim((string)$card->FN);
        $parts = $card->N?->getParts() ?? [];
        $name = trim((string)($parts[1] ?? ''));
        $surname = trim((string)($parts[0] ?? ''));
        if ($name === '' && $surname === '') {
            $name = $formatted;
        }
        $full = trim("$name $surname");
        if (mb_strlen($full) > 255 || mb_strlen((string)$card->TITLE) > 255 || strlen((string)$card->NOTE) > 65535) {
            throw new BadRequest('Contact field too long');
        }
        unset($extra['fn'], $extra['name'], $extra['n'], $extra['org'], $extra['units']);
        if ($formatted !== $full) {
            $extra['name'] = $full;
            $extra['fn'] = $formatted;
        }
        if (array_filter(array_slice($parts, 2), fn($part) => $part !== '')) {
            $extra['n'] = array_slice($parts, 2);
        }

        $data = [
            'kind' => 'T',
            'name' => $name !== '' ? $name : null,
            'surname' => $surname,
            'job' => isset($card->TITLE) ? (string)$card->TITLE : null,
            'descript' => isset($card->NOTE) ? (string)$card->NOTE : null,
            'company_id' => null,
        ];
        $org = $card->ORG?->getParts() ?? [];
        $title = trim((string)($org[0] ?? ''));
        if ($title !== '') {
            $data['company_id'] = $this->employer($contact, $title);
            if (!$data['company_id']) {
                $extra['org'] = $title;
            }
            if (count($org) > 1) {
                $extra['units'] = array_slice($org, 1);
            }
        }
        $this->contacts->patchEntity($contact, $data, ['associated' => []]);
        if ($contact->hasErrors()) {
            throw new BadRequest('Invalid contact');
        }

        $metadata = [];
        foreach (self::DETAILS as $type => $alias) {
            $metadata += $this->replaceDetails($contact, $type, $card->select($type), $extra['rows'] ?? []);
        }
        ksort($metadata);
        $extra['rows'] = $metadata;
        $extensions = [];
        foreach ($card->children() as $item) {
            if (isset(self::DETAILS[$item->name]) || in_array($item->name, self::CORE, true)) {
                continue;
            }
            $extensions[$item->name] ??= '';
            if ((string)$item !== '') {
                $extensions[$item->name] .= $item->serialize();
            }
        }
        $extra['properties'] = array_filter($extensions + ($extra['properties'] ?? []));
        $extra = array_filter($extra);
        $json = $extra ? json_encode($extra, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : null;
        if (strlen($json ?? '') > 16777215) {
            throw new BadRequest('vCard extensions too large');
        }
        $contact->dav_extra = $json;
    }

    /**
     * @param \Crm\Model\Entity\Contact $contact Scoped contact.
     * @param string $title Requested organization.
     * @return string|null
     */
    private function employer(Contact $contact, string $title): ?string
    {
        if ($contact->company?->title === $title) {
            return $contact->company_id;
        }
        $ids = $this->contacts->find()->select(['id'])->where([
            'owner_id' => $contact->owner_id, 'kind' => 'C', 'title' => $title,
        ])->limit(2)->all()->extract('id')->toList();

        return count($ids) === 1 ? $ids[0] : null;
    }

    /**
     * @param string $type TEL, EMAIL or ADR.
     * @param \Sabre\VObject\Property $item Individual property with its own parameters.
     * @return array|null
     */
    private function detail(string $type, Property $item): ?array
    {
        $parts = $item->getParts();
        $parameters = $item->parameters();
        $types = array_map('strtolower', ($parameters['TYPE'] ?? null)?->getParts() ?? []);
        $kind = match (true) {
            $type === 'TEL' && in_array('fax', $types, true) => 'F',
            $type === 'TEL' && in_array('cell', $types, true) => 'M',
            in_array('work', $types, true) => 'W',
            $type !== 'EMAIL' && in_array('home', $types, true) => 'H',
            $type === 'ADR' => 'O',
            default => 'P',
        };
        $fields = [];
        foreach (self::FIELDS[$type] as $i => $field) {
            $value = trim((string)($parts[$i] ?? ''));
            if ($field === 'no') {
                $value = preg_replace('/^tel:/i', '', $value) ?? $value;
            } elseif ($field === 'email') {
                $value = preg_replace('/^mailto:/i', '', $value) ?? $value;
                if (preg_match('/^[^<>]*<([^<>]+)>$/u', $value, $match)) {
                    $value = trim($match[1]);
                }
            }
            if (mb_strlen($value) > ($field === 'zip' ? 20 : 255)) {
                throw new BadRequest('Contact detail too long');
            }
            $fields[$field] = $value;
        }
        $address = $type === 'ADR' ? array_intersect_key($parts, [0 => 1, 1 => 1, 4 => 1]) : [];
        $address = array_filter($address, fn($part) => $part !== '');
        if (!array_filter($fields, fn($part) => $part !== '') && !$address) {
            return null;
        }
        $params = [];
        foreach ($parameters as $key => $parameter) {
            if (!in_array($key, ['TYPE', 'PREF', 'X-ARHINT-ID', 'VALUE'], true)) {
                $params[$key] = $parameter->getParts();
            }
        }
        $metadata = array_filter([
            'group' => $item->group ? $item->group . '.' : '',
            'params' => $params,
            'types' => array_values(array_diff($types, ['cell', 'fax', 'home', 'work', 'pref'])),
            'address' => $address,
        ]);
        $pref = in_array('pref', $types, true) ? 1 : (int)(($parameters['PREF'] ?? null)?->getValue() ?? 101);

        return [
            'id' => (string)($parameters['X-ARHINT-ID'] ?? ''),
            'fields' => $fields,
            'kind' => $kind,
            'rank' => $pref > 0 && $pref <= 100 ? $pref : 101,
            'meta' => $metadata,
        ];
    }

    /**
     * Match all unchanged rows before assigning edited ones. Never accept a
     * client-supplied ID as a database key outside this person's loaded rows.
     *
     * @param string $type Detail type.
     * @param array $items Incoming values.
     * @param array $remaining Rows not yet claimed by a vCard property.
     * @return array<int, \Cake\ORM\Entity>
     */
    private function matchRows(string $type, array $items, array &$remaining): array
    {
        $matched = [];
        foreach (['id', 'value', 'kind', 'remaining'] as $pass) {
            foreach ($items as $i => $item) {
                if (isset($matched[$i])) {
                    continue;
                }
                foreach ($remaining as $index => $row) {
                    $matches = match ($pass) {
                        'id' => $row->id === $item['id'],
                        'value' => array_map('strval', $row->extract(self::FIELDS[$type])) === $item['fields'],
                        'kind' => $row->kind === $item['kind'],
                        default => true,
                    };
                    if ($matches) {
                        $matched[$i] = $row;
                        unset($remaining[$index]);
                        break;
                    }
                }
            }
        }

        return $matched;
    }

    /**
     * @param \Crm\Model\Entity\Contact $contact Contact being saved.
     * @param string $type Detail type.
     * @param array $properties All properties of this type.
     * @param array $previous Existing per-row extension metadata.
     * @return array
     */
    private function replaceDetails(Contact $contact, string $type, array $properties, array $previous): array
    {
        $association = $this->contacts->getAssociation(self::DETAILS[$type]);
        $table = $association->getTarget();
        $property = $association->getProperty();
        $remaining = $contact->get($property) ?? [];
        $items = [];
        foreach ($properties as $item) {
            $detail = $this->detail($type, $item);
            if ($detail) {
                $items[] = $detail;
            }
        }
        $matched = $this->matchRows($type, $items, $remaining);
        $best = 101;
        $primary = null;
        foreach ($items as $i => $item) {
            if ($item['rank'] < $best) {
                $best = $item['rank'];
                $primary = $i;
            }
        }
        if ($primary === null) {
            foreach ($matched as $i => $row) {
                if ($row->primary) {
                    $primary = $i;
                    break;
                }
            }
            if ($contact->isNew() || !$matched || $remaining) {
                $primary ??= 0;
            }
        }

        $metadata = [];
        $rows = [];
        $changed = (bool)$remaining;
        foreach ($items as $i => $item) {
            $row = $matched[$i] ?? $table->newEmptyEntity();
            if ($row->isNew()) {
                $row->set('id', Text::uuid());
            }
            $patch = $item['fields'];
            $kind = $item['kind'];
            // E.g. CRM P and H both use TEL;TYPE=home. Retain the original distinction.
            $oldType = self::TYPES[$type][$row->kind ?? ''] ?? '';
            if ($row->isNew() || $oldType !== self::TYPES[$type][$kind]) {
                $patch['kind'] = $kind;
            }
            $patch['primary'] = $primary === $i;
            if ($type === 'ADR' && (string)$row->country !== $patch['country']) {
                $patch['country_code'] = null;
            }
            foreach ($patch as $field => $value) {
                if (!$row->isNew() && (string)$row->get($field) === (string)$value) {
                    unset($patch[$field]);
                }
            }
            if ($patch) {
                $table->patchEntity($row, $patch, ['validate' => 'contact']);
                if ($row->hasErrors()) {
                    throw new BadRequest('Invalid contact detail');
                }
                $changed = true;
            }
            $rows[] = $row;
            $meta = $item['meta'] + ($previous[$row->id] ?? []);
            if ($meta) {
                $metadata[$row->id] = $meta;
            }
        }
        foreach ($remaining as $row) {
            $reference = ['EMAIL' => 'contacts_email_id', 'ADR' => 'contacts_address_id'][$type] ?? null;
            if (
                $reference && $this->contacts->getConnection()->selectQuery()->select(['id'])
                    ->from('adremas_contacts')->where([$reference => $row->id])->limit(1)->execute()->fetch()
            ) {
                throw new Conflict('Cannot remove a detail used in a mailing list');
            }
            $table->deleteOrFail($row, ['touchContact' => false]);
        }
        if ($changed) {
            $contact->set($property, $rows);
        }

        return $metadata;
    }
}
