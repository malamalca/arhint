# Nadgradnja evidenc v Projects

Migraciji `ProtectProjectRecords` in `TrackProjectTimers` namestite skupaj s spremembami vtičnika. Pred nadgradnjo zaključite tekoče časovnike in začasno ustavite uvoz. Starejši zapisi ne vsebujejo zanesljive oznake, ali časovnik še teče. Zato se po nadgradnji obravnavajo kot ročni vnosi in samostojen dogodek `stop` njihovega trajanja ne spremeni.

## Preverjanje pred migracijo

Prva migracija se ustavi pred spreminjanjem sheme, če katera od spodnjih poizvedb vrne rezultate. Pri osirotelih zapisih preverite povezave v izvirni evidenci. Pri podvojenih številkah ohranite sklice na pravilno opravilo. Migracija teh odločitev ne sprejme samodejno.

```sql
SELECT m.id, m.project_id, m.title
FROM projects_milestones m
LEFT JOIN projects p ON p.id = m.project_id
WHERE p.id IS NULL;

SELECT t.id, t.no, t.project_id, t.milestone_id, m.project_id AS milestone_project
FROM projects_tasks t
LEFT JOIN projects_milestones m ON m.id = t.milestone_id
WHERE m.id IS NULL OR t.project_id IS NULL OR m.project_id <> t.project_id;

SELECT project_id, no, COUNT(*) AS occurrences
FROM projects_tasks
GROUP BY project_id, no
HAVING COUNT(*) > 1;
```

Migracija pri ponovljenih članstvih ohrani eno vrstico za vsak par projekta in uporabnika. Podvojene povezave nimajo drugih podatkov. Povrnitev migracije ne obnovi dvojnikov. Pred nadgradnjo naredite varnostno kopijo in med migracijo preprečite sočasne vpise.

```powershell
bin\cake migrations migrate -p Projects
```

## Spremembe vedenja

- Projekt s povezanimi zapisi arhivirate tako, da izključite polje »Aktiven«. Pred brisanjem mejnika premaknite njegova opravila drugam.
- Pri ustvarjanju in urejanju opravila prek AI/MCP parameter `user_id` izbira izvajalca. Rezultat vsebuje lastnika v `user_id` in izvajalca v `assigned_user_id`. Obstoječe dodelitve ostanejo nespremenjene.
- Prehod v stanje »Neveljavno« se upošteva med zaključenimi opravili. Zgodovina sprememb mejnikov od nadgradnje dalje shrani obe imeni.
- Ure potrjuje skrbnik podjetja. Množične spremembe veljajo za celoten izbor. Posamezne izbrise oddajte s POST ali DELETE, zapiranje in ponovno odpiranje mejnikov s POST.
- Uvoz vrne `results` z izidom po indeksu vhodnega dogodka. `saved` pomeni uspeh, `duplicate_start` ponovljen začetek ali že odprt interval, `no_open_interval` manjkajoč začetek, `invalid_order` konec pred začetkom ali ob istem času. `invalid_registration`, `invalid_datetime` in `invalid_mode` označujejo neveljavne vhodne podatke, `save_failed` pa neuspešen zapis. Istočasno lahko za enega uporabnika teče po en časovnik na projekt.
