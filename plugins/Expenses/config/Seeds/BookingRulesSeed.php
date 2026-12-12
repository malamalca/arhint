<?php
declare(strict_types=1);

use Migrations\BaseSeed;
use Ramsey\Uuid\Uuid;

/**
 * Tipična pravila knjiženja za malo storitveno podjetje.
 *
 * Pravilo zna uporabiti polja entitete (lahko z minusom za stran v dobro) ali numerični
 * znesek. Pri računih so pred ujemanjem na voljo tudi navidezna polja iz
 * InvoiceBooking::applyAmounts(): vat_total, base_22, vat_22, vat_9_5, vat_5, base_0 …
 * in market (SI, EU, OTHER). Vrstica, katere polje je 0, se v predlog ne doda.
 *
 * Filtri lahko sledijo povezavam (documents_counter.direction). Besedilo se primerja
 * brez razlike med velikimi in malimi črkami, števila kot števila.
 *
 * Izdanih računov in prejetih računov iz tujine pravila ne pokrivajo namenoma: ujeto
 * pravilo nadomesti vgrajeni predlog (InvoiceBooking::propose), ki že loči trg
 * (12x/22x/76x), DDV po stopnjah in samoobdavčitev. Zato tudi ni pravila, ki bi ujelo
 * vse prejete račune.
 *
 * Vrstni red ujemanja je po naslovu pravila (title ASC, prvo zadetje zmaga),
 * zato naslovi začenjajo z zaporedno številko. Pravilo brez filtrov ujame vse.
 *
 * Zagon (potrebuješ AccountsSeed in eno podjetje v bazi):
 *   bin/cake seeds run BookingRules --plugin Expenses
 * Podjetje se razreši iz EXPENSES_SEED_COMPANY_ID, sicer iz prve vrstice
 * tabele companies, sicer iz prvega company_id med uporabniki.
 */
class BookingRulesSeed extends BaseSeed
{
    /**
     * Vstopni DDV po stopnjah; vrstica brez zneska odpade.
     *
     * @var array<int, array{string, string}>
     */
    private const INPUT_VAT = [
        ['1600', 'vat_22'],
        ['1601', 'vat_9_5'],
        ['1602', 'vat_5'],
    ];

    /**
     * Prejeti računi domačih dobaviteljev: naslov => [konto stroška, ključne besede, odbitni DDV].
     * Ključna beseda se išče v naslovu in opisu računa.
     *
     * @var array<string, array{string, array<string>, bool}>
     */
    private const RECEIVED = [
        '10 Prejeti računi – vzdrževanje' => ['412', ['vzdrževanj', 'servis', 'popravil'], true],
        '11 Prejeti računi – oprema' => ['040', ['oprema', 'opreme', 'računalnik', 'monitor'], true],
        '12 Prejeti računi – pisarniški material' => ['406', ['pisarn', 'papir', 'toner', 'literatur'], true],
        '13 Prejeti računi – material' => ['409', ['material'], true],
        '14 Prejeti računi – energija' => ['403', ['elektri', 'ogrevanj', 'gorivo', 'bencin', 'dizel'], true],
        '15 Prejeti računi – najemnina' => ['413', ['najemn', 'zakupnin'], true],
        '16 Prejeti računi – zavarovanje' => ['415', ['zavarovan'], true],
        '17 Prejeti računi – intelektualne storitve' => ['416', ['računovod', 'odvetni', 'svetovanj', 'notar'], true],
        '18 Prejeti računi – telekomunikacije in naročnine' => ['419', ['telefon', 'internet', 'mobilni', 'naročnin', 'licenc'], true],
        '19 Prejeti računi – članarine' => ['485', ['članarin'], true],
        // DDV od reprezentance ni odbiten (66. člen ZDDV-1), zato gre celoten znesek na strošek.
        '20 Prejeti računi – reprezentanca' => ['417', ['reprezent', 'gostinsk', 'pogostitev'], false],
        '21 Prejeti računi – storitve' => ['410', ['storit'], true],
    ];

    /**
     * Bančni promet: naslov, filtri in vnosi.
     * Filter: [field, operator, value, end_operator, left_bracket_count, right_bracket_count].
     * end_operator stoji za zaklepajem, zato ga skupina (a or b) and c nosi v zadnji vrstici skupine.
     *
     * @var array<int, array<string, mixed>>
     */
    private const BANK = [
        [
            'title' => '10 Banka – provizije in stroški vodenja',
            'filters' => [
                ['descript', 'contains', 'provizij', 'or', 1, 0],
                ['descript', 'contains', 'vodenj', 'and', 0, 1],
                ['debit', 'isGreaterThan', '0', null, 0, 0],
            ],
            'entries' => [['415', 'debit'], ['110', '-debit']],
        ],
        [
            'title' => '11 Banka – prejete obresti',
            'filters' => [
                ['descript', 'contains', 'obresti', 'and', 0, 0],
                ['credit', 'isGreaterThan', '0', null, 0, 0],
            ],
            'entries' => [['110', 'credit'], ['772', '-credit']],
        ],
        [
            'title' => '12 Banka – plačane obresti',
            'filters' => [
                ['descript', 'contains', 'obresti', 'and', 0, 0],
                ['debit', 'isGreaterThan', '0', null, 0, 0],
            ],
            'entries' => [['744', 'debit'], ['110', '-debit']],
        ],
        [
            // "plač" sam bi ujel tudi "plačilo", zato iskanje s presledkom ali na koncu opisa.
            'title' => '13 Banka – izplačilo plač',
            'filters' => [
                ['descript', 'contains', 'plača ', 'or', 1, 0],
                ['descript', 'contains', 'plače ', 'or', 0, 0],
                ['descript', 'endsWith', 'plača', 'or', 0, 0],
                ['descript', 'endsWith', 'plače', 'and', 0, 1],
                ['debit', 'isGreaterThan', '0', null, 0, 0],
            ],
            'entries' => [['250', 'debit'], ['110', '-debit']],
        ],
        [
            // Uporabnik razdeli znesek na 261 (DDV), 262 (prispevki), 252 (dohodnina) …
            'title' => '14 Banka – plačila FURS',
            'filters' => [
                ['client', 'contains', 'furs', 'or', 1, 0],
                ['client', 'contains', 'finančna uprava', 'or', 0, 0],
                ['client', 'contains', 'davčni podračun', 'or', 0, 0],
                ['client', 'contains', 'davcni podracun', 'and', 0, 1],
                ['debit', 'isGreaterThan', '0', null, 0, 0],
            ],
            'entries' => [['269', 'debit'], ['110', '-debit']],
        ],
        [
            'title' => '15 Banka – poravnava poslovne kartice',
            'filters' => [
                ['descript', 'contains', 'kartic', 'and', 0, 0],
                ['debit', 'isGreaterThan', '0', null, 0, 0],
            ],
            'entries' => [['285', 'debit'], ['110', '-debit']],
        ],
        [
            'title' => '16 Banka – dvig gotovine',
            'filters' => [
                ['descript', 'contains', 'dvig', 'and', 0, 0],
                ['debit', 'isGreaterThan', '0', null, 0, 0],
            ],
            'entries' => [['100', 'debit'], ['110', '-debit']],
        ],
        [
            'title' => '17 Banka – polog gotovine',
            'filters' => [
                ['descript', 'contains', 'polog', 'and', 0, 0],
                ['credit', 'isGreaterThan', '0', null, 0, 0],
            ],
            'entries' => [['110', 'credit'], ['100', '-credit']],
        ],
        [
            'title' => '98 Banka – drugi prilivi (kupci)',
            'filters' => [
                ['credit', 'isGreaterThan', '0', null, 0, 0],
            ],
            'entries' => [['110', 'credit'], ['120', '-credit']],
        ],
        [
            'title' => '99 Banka – drugi odlivi (dobavitelji)',
            'filters' => [
                ['debit', 'isGreaterThan', '0', null, 0, 0],
            ],
            'entries' => [['220', 'debit'], ['110', '-debit']],
        ],
    ];

    /**
     * Potni nalogi.
     *
     * @var array<int, array<string, mixed>>
     */
    private const TRAVEL = [
        [
            'title' => '10 Potni nalog',
            'filters' => [],
            'entries' => [['414', 'total'], ['280', '-total']],
        ],
    ];

    /**
     * Vsa pravila: model, naslov, filtri in vnosi [koda konta, vrednost].
     *
     * @return array<int, array<string, mixed>>
     */
    public static function rules(): array
    {
        $rules = [];

        foreach (self::RECEIVED as $title => [$cost, $keywords, $deductible]) {
            $filters = [
                ['documents_counter.direction', 'isEqual', 'received', 'and', 0, 0],
                ['market', 'isEqual', 'SI', 'and', 0, 0],
            ];
            $words = [];
            foreach ($keywords as $keyword) {
                $words[] = ['title', 'contains', $keyword];
                $words[] = ['descript', 'contains', $keyword];
            }
            $last = count($words) - 1;
            foreach ($words as $i => [$field, $operator, $value]) {
                $filters[] = [$field, $operator, $value, $i < $last ? 'or' : null, $i === 0 ? 1 : 0, $i === $last ? 1 : 0];
            }

            $entries = $deductible
                ? [[$cost, 'net_total'], ...self::INPUT_VAT, ['220', '-total']]
                : [[$cost, 'total'], ['220', '-total']];

            $rules[] = ['model' => 'Invoice', 'title' => $title, 'filters' => $filters, 'entries' => $entries];
        }

        foreach (self::BANK as $rule) {
            $rules[] = ['model' => 'BankStatementEntry'] + $rule;
        }
        foreach (self::TRAVEL as $rule) {
            $rules[] = ['model' => 'TravelOrder'] + $rule;
        }

        return $rules;
    }

    /**
     * @inheritDoc
     */
    public function run(): void
    {
        $ownerId = $this->resolveOwnerId();
        if ($ownerId === null) {
            $this->getIo()?->error(
                'Ni podjetja: nastavi EXPENSES_SEED_COMPANY_ID ali ustvari podjetje/uporabnika.',
            );

            return;
        }

        $existing = $this->fetchRow(sprintf(
            "SELECT COUNT(*) AS cnt FROM booking_rules WHERE owner_id = '%s'",
            $ownerId,
        ));
        if ($existing && (int)$existing['cnt'] > 0) {
            $this->getIo()?->warning(
                'Podjetje že ima pravila knjiženja; seed ne bo ničesar spremenil.',
            );

            return;
        }

        $accountIds = $this->fetchAccountIds();

        $now = date('Y-m-d H:i:s');
        $ruleRows = [];
        $filterRows = [];
        $entryRows = [];
        foreach (self::rules() as $rule) {
            $ruleId = Uuid::uuid4()->toString();
            $ruleRows[] = [
                'id' => $ruleId,
                'owner_id' => $ownerId,
                'model' => $rule['model'],
                'title' => $rule['title'],
                'created' => $now,
                'modified' => $now,
            ];
            foreach ($rule['filters'] as $sort => [$field, $operator, $value, $endOperator, $left, $right]) {
                $filterRows[] = [
                    'id' => Uuid::uuid4()->toString(),
                    'rule_id' => $ruleId,
                    'left_bracket_count' => $left,
                    'field' => $field,
                    'operator' => $operator,
                    'value' => $value,
                    'right_bracket_count' => $right,
                    'end_operator' => $endOperator,
                    'sort' => $sort,
                    'created' => $now,
                    'modified' => $now,
                ];
            }
            foreach ($rule['entries'] as $sort => [$code, $value]) {
                if (!isset($accountIds[$code])) {
                    throw new RuntimeException(sprintf('Konto %s ne obstaja; zaženi najprej AccountsSeed.', $code));
                }
                $entryRows[] = [
                    'id' => Uuid::uuid4()->toString(),
                    'rule_id' => $ruleId,
                    'account_id' => $accountIds[$code],
                    'value' => $value,
                    'sort' => $sort,
                    'created' => $now,
                    'modified' => $now,
                ];
            }
        }

        $this->table('booking_rules')->insert($ruleRows)->save();
        $this->table('booking_rule_filters')->insert($filterRows)->save();
        $this->table('booking_rule_account_entries')->insert($entryRows)->save();

        $this->getIo()?->success(sprintf(
            'Vnesenih %d pravil knjiženja za podjetje %s.',
            count($ruleRows),
            $ownerId,
        ));
    }

    /**
     * Razreši podjetje iz okolja, tabele companies ali uporabnikov.
     *
     * @return string|null UUID podjetja ali null.
     */
    private function resolveOwnerId(): ?string
    {
        $env = getenv('EXPENSES_SEED_COMPANY_ID');
        if (is_string($env) && $env !== '') {
            return $env;
        }

        if ($this->hasTable('companies')) {
            $row = $this->fetchRow('SELECT id FROM companies ORDER BY created LIMIT 1');
            if (!empty($row['id'])) {
                return (string)$row['id'];
            }
        }

        $row = $this->fetchRow(
            'SELECT company_id FROM users WHERE company_id IS NOT NULL ORDER BY created LIMIT 1',
        );

        return empty($row['company_id']) ? null : (string)$row['company_id'];
    }

    /**
     * @return array<string, int> koda konta => id
     */
    private function fetchAccountIds(): array
    {
        $ids = [];
        foreach ($this->fetchAll('SELECT id, code FROM accounts') as $row) {
            $ids[(string)$row['code']] = (int)$row['id'];
        }

        return $ids;
    }
}
