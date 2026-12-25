# REST API: izdaja računa

Zunanji sistem pošlje račun v formatu **eSlog 2.0**. Arhint ga vpiše v izbrani števec izdanih računov, po potrebi opravi
davčno potrjevanje (FURS) in vrne PDF računa.

- [Klic](#klic)
- [Avtentikacija](#avtentikacija)
- [Glave](#glave)
- [Telo zahtevka (eSlog 2.0)](#telo-zahtevka-eslog-20)
- [Odgovor ob uspehu](#odgovor-ob-uspehu)
- [Napake](#napake)
- [Idempotentnost](#idempotentnost)
- [Davčno potrjevanje](#davčno-potrjevanje)
- [Primeri](#primeri)
- [Nastavitve in omejitve](#nastavitve-in-omejitve)

## Klic

```
POST /documents/api/invoices?counter=<id števca>
```

| Parameter | Obvezen | Opis |
|---|---|---|
| `counter` | da | UUID števca. Števec mora biti aktiven, vrste *Invoices* in smeri *Issued* ter pripadati podjetju uporabnika. ID najdeš na strani Lookups → Counters (povezava za urejanje števca). |

Podprta je samo metoda `POST`; `GET` in ostale vrnejo `404`.

## Avtentikacija

HTTP **Basic**: uporabniško ime in geslo obstoječega uporabnika aplikacije.

```
Authorization: Basic base64(uporabnik:geslo)
```

Uporabnik mora imeti dostop do modula Documents in vlogo *editor* ali višjo. Račun se izda v imenu tega uporabnika:

- **izdajatelj** računa so vedno podatki podjetja uporabnika (element `SE` v XML-ju se prezre),
- za davčno potrjevanje se uporabi **certifikat tega uporabnika** (stran Poslovni prostori → Certificate).

Priporočamo posebnega uporabnika za povezavo. Povezava mora biti prek HTTPS.

## Glave

| Glava | Obvezna | Opis |
|---|---|---|
| `Authorization` | da | `Basic …` |
| `Content-Type` | ne | `application/xml` (telo se vedno bere kot XML) |
| `Idempotency-Key` | ne | Ključ za varno ponavljanje klica. 1–255 tiskljivih ASCII znakov. Glej [Idempotentnost](#idempotentnost). |

## Telo zahtevka (eSlog 2.0)

Telo je surov XML dokument eSlog 2.0 (`<Invoice xmlns="urn:eslog:2.00"><M_INVOIC>…`). Upoštevajo se samo spodnji
elementi.

| Podatek na računu | Element eSlog 2.0 | Opomba |
|---|---|---|
| Številka računa | `S_BGM/C_C106/D_1004` | Če ima števec masko, se številka vedno ustvari iz števca. |
| Naslov | `S_FTX` z `D_4451 = AAI`, `C_C108/D_4440` | Privzeto naslov števca. |
| Datum izdaje | `S_DTM` `D_2005 = 137` | Privzeto današnji datum. |
| Datum storitve | `S_DTM` `D_2005 = 35` | Privzeto datum izdaje. |
| Datum zapadlosti | `G_SG8/S_DTM` `D_2005 = 13` | Privzeto datum izdaje + rok plačila števca (zaradi združljivosti spletnih trgovin je pri vrednosti 0 ali manjkajoči vrednosti privzeti rok 8 dni). Za plačilo na dan izdaje pošlji izrecen datum zapadlosti. |
| Sklic | `G_SG1/S_RFF/C_C506` `D_1153 = PQ`, `D_1154` | Npr. `SI00123456` → vrsta `SI`, model `00`, sklic `123456`. Mora ustrezati [pravilom sklica](sklic-si.md) (SI ali RF); brez sklica se ta ustvari iz številke računa. |
| Kupec | `G_SG2/S_NAD` `D_3035 = BY` | `C_C080/D_3036` naziv (obvezen), `C_C059/D_3042` ulica, `D_3164` kraj, `D_3251` pošta, `D_3207` država |
| Davčna št. kupca | `G_SG2/G_SG3/S_RFF` `D_1153 = VA`, `D_1154` | Pošlje se tudi FURS. |
| E-pošta kupca | `G_SG2/G_SG5/S_COM/C_C076/D_3148` | |
| Postavka: opis | `G_SG26/S_IMD/C_C273/D_7008` | |
| Postavka: količina, enota | `G_SG26/S_QTY/C_C186` `D_6060`, `D_6411` | |
| Postavka: cena | `G_SG26/G_SG29/S_PRI/C_C509` `D_5125 = AAA`, `D_5118` | Cena brez DDV. |
| Postavka: stopnja DDV | `G_SG26/G_SG34/S_TAX/C_C243/D_5278` | Stopnja mora obstajati v šifrantu DDV podjetja. |
| Že plačani znesek | `G_SG50/S_MOA/C_C516` `D_5025 = 113`, `D_5004` | Če pokrije skupni znesek računa, ima račun način plačila »Račun je bil že plačan« (`pmt_kind = 2`); pri delnem plačilu se znesek odšteje od zneska za plačilo. |

Arhint izračuna zneske iz postavk. Količino in ceno pred izračunom zaokroži na štiri decimalke. Neveljavni zapisi stopnje DDV ali predplačila se zavrnejo. Za običajne postavke vedno pošlji stopnjo DDV, tudi če je nič.

Za nove povezave uporabi neto ceno na enoto `AAA`. Če pošlješ tudi prvotno ceno na enoto `AAB`, priloži neto znesek vrstice `203`. Starejše povezave so v `AAB` pošiljale znižan znesek cele vrstice. Pri dvoumnih cenah se izbira preveri z zneskom vrstice ali vsoto brez DDV `389` oziroma z DDV `388`. Če zneski ne ustrezajo nobeni razlagi, se zahtevek zavrne. Brez podatkov za primerjavo API ohrani stari izračun.

Znesek `113` predstavlja predplačilo. Če je bruto znesek pozitiven, znesek za plačilo `9` pa nič in ni predplačila, se račun označi kot račun brez obveznosti plačila. Številčni sklic brez predpone se obravnava kot `SI00`. Sklic `SI000` ohrani vrednost 0, `SI99` pomeni brez sklica.

Primer celotnega dokumenta: `plugins/Documents/tests/TestCase/Controller/data/testInvoice_eslog20.xml`.

## Odgovor ob uspehu

`201 Created`, `Content-Type: application/pdf`, telo je PDF računa (`Content-Disposition: attachment`).

| Glava odgovora | Opis |
|---|---|
| `X-Invoice-Id` | UUID ustvarjenega računa v Arhintu |
| `X-Invoice-No` | številka računa (URL kodirana) |
| `X-Tax-Zoi` | ZOI (samo pri davčno potrjenih računih) |
| `X-Tax-Eor` | EOR (samo pri davčno potrjenih računih) |
| `Idempotent-Replayed` | `true` pri ponovljenem klicu z istim `Idempotency-Key` (status je tedaj `200`) |

## Napake

Vse napake so JSON (razen `401`, ki nima telesa):

```json
{ "error": "tax_confirmation_failed", "message": "s005: …", "tax_error_code": "CONFIRMATION_ERROR_XML" }
```

| Status | `error` | Pomen | Ponovi? |
|---|---|---|---|
| 401 | – | Manjkajoča ali napačna prijava (`WWW-Authenticate: Basic`) | po popravku |
| 403 | `forbidden` | Uporabnik nima dostopa do Documents ali vloge editor | ne |
| 404 | `counter_not_found` | Števec ne obstaja ali ni od podjetja uporabnika | ne |
| 400 | `invalid_idempotency_key` | `Idempotency-Key` ni 1–255 tiskljivih ASCII znakov | po popravku |
| 400 | `empty_body` | Prazno telo | po popravku |
| 400 | `invalid_xml` | Telo ni veljaven eSlog 2.0 (`message` vsebuje razlog) | po popravku |
| 422 | `invalid_counter` | Števec ni aktiven števec izdanih računov | ne |
| 422 | `invalid_invoice` | Brez postavk, brez kupca ali neznana stopnja DDV | po popravku |
| 422 | `invoice_not_saved` | Račun ni prestal preverjanja (`errors` vsebuje polja) | po popravku |
| 422 | `idempotency_key_reused` | Isti ključ je bil uporabljen z drugačnim zahtevkom | preveri prvotni račun |
| 422 | `tax_confirmation_failed` | Napaka nastavitev: manjka certifikat, poslovni prostor ali davčna št. izdajatelja (`tax_error_code`) | po popravku nastavitev |
| 409 | `request_in_progress` | Zahtevek z istim ključem se še obdeluje (`Retry-After: 5`) | da, čez nekaj sekund |
| 410 | `invoice_removed` | Račun, povezan s ključem, je bil odstranjen | ne |
| 502 | `tax_confirmation_failed` | Račun je shranjen. FURS ga je zavrnil ali pa potrditev še ni znana (`invoice_id`, `tax_zoi`, `tax_error_code`) | samo z istim ključem |
| 500 | `server_error` | Notranja napaka, račun ni nastal | da |
| 500 | `pdf_failed` | Račun je **nastal** in je potrjen, PDF pa se ni izrisal (`invoice_id`, `tax_zoi`, `tax_eor`) | da, **z istim ključem** |

Vrednosti `tax_error_code`: `CONFIRMATION_ERROR_NO_CERTIFICATE`, `CONFIRMATION_ERROR_NO_PREMISE`,
`CONFIRMATION_ERROR_TAXNO`, `CONFIRMATION_ERROR_SIGN`, `CONFIRMATION_ERROR_REQUEST` (transport, npr. timeout) in
`CONFIRMATION_ERROR_XML` (FURS je vrnil napako).

Če preverjanje ali priprava podpisa ne uspe, se račun ne shrani in števec se ne poveča.
Pred pošiljanjem na FURS se skupaj shranijo račun, številka, podpisano sporočilo, ZOI in povezava s ključem.
Pri časovni prekoračitvi ali nejasnem odgovoru ponovitev pošlje isto podpisano sporočilo.
Po izrecni zavrnitvi preveri razlog pred ponovitvijo. Ponovitev ohrani isti račun in ZOI.
Brez ključa po napaki 502 preveri shranjeni račun in ponovno sproži potrditev na njem.

## Idempotentnost

Če odjemalec ne prejme odgovora (izgubljena povezava, timeout), ne ve, ali je račun nastal. Zato pošlje ob vsakem
računu unikaten `Idempotency-Key` (npr. UUID ali ID naročila) in ob ponovitvi pošlje **isti ključ z istim telesom**.

- Ključ velja **na uporabnika**: isti ključ različnih uporabnikov je neodvisen.
- Prvi klic: račun se ustvari, odgovor `201`.
- Ponovitev po uspehu: račun se **ne ustvari znova**, vrne se PDF istega računa, status `200`,
  `Idempotent-Replayed: true`, enake glave `X-Invoice-*` in `X-Tax-*`.
- Ob napaki pred shranjevanjem se rezervacija sprosti. Po shranjevanju ostane ključ vezan na isti račun, tudi po napaki potrditve ali izrisa PDF.
- Isti ključ z drugačnim telesom ali števcem: `422 idempotency_key_reused`.
- Hkratni klic z istim ključem: `409 request_in_progress`. Ključ prekinjenega zahtevka se po 5 minutah sprosti.
- Brez glave API začasno poveže uporabnika, števec in nespremenjene bajte XML z računom, dokler ne pripravi uspešnega odgovora s PDF. Po napaki potrditve ali izrisa ponovitev istega klica uporabi obstoječi račun. Uspešen odgovor ima tudi pri takšni ponovitvi status `201`. Naslednji enak klic po uspehu ustvari nov račun.
- Če se povezava prekine po pripravi PDF, odjemalec brez ključa ne more vedeti, ali je zahtevek uspel. Pred ponovitvijo preveri račun. Za zanesljive ponovitve in ločevanje enakih naročil uporabi stalni ključ za vsako naročilo.

Izrecni ključi se hranijo trajno v tabeli `documents_api_requests`. Istega ključa ne uporabi za drug račun.

## Davčno potrjevanje

Če ima števec vklopljeno *Tax Confirmation*, Arhint pred vrnitvijo računa izračuna ZOI, ga podpiše s certifikatom
uporabnika, pošlje FURS in shrani EOR. Pogoji:

- na števcu sta izbrana **poslovni prostor** (prijavljen pri FURS) in **oznaka naprave**,
- uporabnik ima naložen **certifikat** (Poslovni prostori → Certificate),
- davčna številka izdajatelja (podjetje uporabnika) je enaka številki v certifikatu.

PDF davčno potrjenega računa vsebuje QR kodo, ZOI in EOR. FURS klic ima omejitev 30 sekund
(`Documents.furs.timeout`).

## Primeri

### curl

```bash
curl -i -X POST \
  -u api-uporabnik:geslo \
  -H "Content-Type: application/xml" \
  -H "Idempotency-Key: narocilo-1001" \
  --data-binary @racun.xml \
  -o racun.pdf \
  "https://arhint.example.com/documents/api/invoices?counter=1d53bc5b-de2d-4e85-b13b-81b39a97fc89"
```

Uspeh:

```
HTTP/1.1 201 Created
Content-Type: application/pdf
X-Invoice-Id: 6c9c8f0e-5d0c-4b52-9d31-1c1d7d6f7a11
X-Invoice-No: 2026-0012
X-Tax-Zoi: 065584a8af4bba9d0423f0a9fc16f3e0
X-Tax-Eor: 99997245-7a89-4053-8221-c50d785bfbbf
```

Zavrnitev FURS:

```
HTTP/1.1 502 Bad Gateway
Content-Type: application/json

{"error":"tax_confirmation_failed","message":"s005: Davčna številka ni enaka davčni številki v potrdilu",
 "tax_error_code":"CONFIRMATION_ERROR_XML","invoice_id":"<UUID>","tax_zoi":"<ZOI>"}
```

### PHP

```php
$ch = curl_init('https://arhint.example.com/documents/api/invoices?counter=' . $counterId);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $eslogXml,
    CURLOPT_HTTPHEADER => ['Content-Type: application/xml', 'Idempotency-Key: ' . $orderId],
    CURLOPT_USERPWD => 'api-uporabnik:geslo',
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_TIMEOUT => 60,
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
```

Ob `201` ali `200` shrani PDF in ID računa. Ob `409`, nejasnem izidu potrditve ali prekinjeni povezavi omeji število ponovitev in z zamikom ponovi **isti klic z istim ključem**. Ob izrecni zavrnitvi FURS ustavi samodejne ponovitve in preveri shranjeni račun ter vzrok napake. Ob `pdf_failed` odpravi napako izrisa in pridobi PDF istega računa. Ob `410` ali `422` preveri prvotni zahtevek, preden ustvariš novo naročilo.

## Nastavitve in omejitve

- `Documents.furs.production` (`config/app_local.php`): `false` = FURS testno okolje, `true` = produkcija.
- `Documents.furs.timeout`: skupni čas FURS klica v sekundah (privzeto 30). Nastavi `max_execution_time` in
  timeout spletnega strežnika nad tem časom (klic vključuje še izris PDF).
- HTTP Basic zahteva, da strežnik PHP-ju posreduje `PHP_AUTH_USER` in `PHP_AUTH_PW` (Apache `mod_php` to naredi;
  pri FastCGI je treba glavo `Authorization` posredovati v nastavitvi strežnika).
- Dokument mora vsebovati stopnje DDV, ki obstajajo v šifrantu DDV podjetja. Neznana stopnja se zavrne, ker bi jo
  FURS sicer prejel kot oproščeno DDV.
- Vsak klic ustvari en račun. Paketnega uvoza ni.
