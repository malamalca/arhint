# Pregled stanja projekta

KnowledgeBase prikazuje trenutno stanje projekta. Odjemalec MCP prebere podatke in predlaga spremembe. Aplikacija jih preveri in shrani. Samodejnega osveževanja, pogovora z modelom ali posebne nastavitve za ponudnika AI ni.

## Vsebina

| Poglavje | Ključ MCP | Namen |
| --- | --- | --- |
| Stanje | `status` | Ena vrstica z največ 180 znaki za nadzorno ploščo. |
| Povzetek | `summary` | Trenutna faza, zadnja pomembna sprememba in razlog za morebitni zastoj. |
| Naslednji koraki | `next_steps` | Kratek seznam dejanj v Markdownu. Prvi korak je viden tudi na nadzorni plošči. |
| Opozorila | `warnings` | Težave in tveganja s stopnjo resnosti. |
| Roki | `deadlines` | Datumi obveznosti, ki jih lahko člani projekta dodajo v osebni koledar. |
| Odprta vprašanja | `open_questions` | Odločitve ali informacije, ki še manjkajo. |
| Odločitve | `decisions` | Sprejete odločitve z datumom in virom, kadar sta znana. |

Podrobne projektne zahteve ostanejo v povzetkih dokumentov. V pregled sodijo posledice za trenutno delo, na primer uskladitev odmika na risbah v Archicadu in v tehničnem poročilu. Seznam udeležencev, postopki in dokumenti so na voljo v svojih evidencah.

## Branje in osvežitev prek MCP

1. `get_project_knowledge_base` z argumentom `project_id` vrne poglavja, različico `version`, oznako virov `source_version`, čas pregleda `last_reviewed` in skupine sprememb `pending_changes`.
2. Stanje preveri z `get_project` (tudi postopki, mejniki in izvirni opis pred prvo pretvorbo), `get_project_tasks`, `get_task`, `get_project_logs` in `get_project_documents`. Za povzetke uporabi `include_summaries=true`. Pri daljših seznamih uporabi `page` in `limit`. Zahteve preveri v izvirni prilogi z `read_attachment`.
3. Pripravi spremembe s klicem `update_project_knowledge_base`. V `expected_version` prenesi prebrani `version` in v `source_version` oznako iz istega branja. Privzeti `dry_run=true` prikaže predogled. Za potrjeno shranjevanje ponovi klic z `dry_run=false`.
4. Ob spremembi različice, virov ali dneva znova preberi stanje in preveri predlog. Ob napaki v katerikoli operaciji se zavrne celoten zapis.

Branje zahteva dostop do projekta. Zapis zahteva povezavo MCP s pravico pisanja in pravico urejanja projekta. Pregled je viden članom projekta. Pri povzemanju upoštevaj, kdo lahko vidi izvirne dokumente.

### Primer predogleda

```json
{
  "project_id": "<UUID projekta>",
  "expected_version": 0,
  "source_version": "<oznaka iz branja>",
  "dry_run": true,
  "revision_summary": "Prejeti pogoji za odmik",
  "operations": [
    {"op": "set_section", "section": "status", "text": "Prejeti so pogoji. Pred oddajo je treba uskladiti odmik."},
    {"op": "set_section", "section": "next_steps", "text": "- Preveri odmik v situaciji.\n- Uskladi tehnično poročilo."},
    {"op": "add_item", "section": "warnings", "severity": "high", "text": "Odmik še ni preverjen.", "src": ["document:UUID"]}
  ]
}
```

Besedilna poglavja sprejemajo `set_section` in razen stanja tudi `append_section`. Elementi uporabljajo `add_item`, `update_item`, `resolve_item` in `remove_item`. Za spremembo obstoječega elementa uporabi njegov `id`. Pri roku je obvezen `date` v obliki YYYY-MM-DD. Rok zaključi z `done` ali `cancelled`, opozorilo ali vprašanje z `resolved`. Za ponovno odprtje uporabi `update_item` s stanjem `open`. Viri v `src` so oznake, kot so `document:UUID`, `task:UUID` ali `log:UUID`.

## Shranjevanje in zgodovina

Aktivni pregled je zapisan v `projects.descript`. Prvi uspešen zapis arhivira izvirni opis kot različico 0, če je obstajal. Prejšnja poglavja obstoječih pregledov so dostopna v zgodovini. Običajni obrazec in `update_project` ne moreta prepisati pretvorjenega pregleda.

Vsak uspešen zapis v eni transakciji posodobi pregled, različico in povezane koledarske vnose. V `projects_kb_revisions` se shranijo vsebina, avtor, opis spremembe, operacije in kontrolne vrednosti skupin virov. Povrnitev stare različice ustvari novo revizijo in označi pregled za ponovno preverjanje.

Ob branju se primerjajo podatki projekta, opravila, komentarji, mejniki, dogodki postopkov, pregledi, dnevnik, dostopni dokumenti in shranjene analize. Naknadna analiza se zazna tudi brez spremembe dokumenta. Roki se preverijo glede na današnji datum. Oznaka za pregled sama ne spreminja besedila in ne zažene modela.
