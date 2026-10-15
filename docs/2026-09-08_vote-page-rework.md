# T05 — ANALYSE & UMBAU-VORSCHLAG: Volksabstimmungs-Seite

**Datum:** 8. September 2026 · **Typ:** read-only-Analyse zur Absegnung durch BacSol
**Status:** Vorschlag — es wurde KEIN Code und KEINE DB geändert.

## 0. Methodik und Belegquellen

| Belegart | Quelle |
|---|---|
| Prod-HTML (gemessen, nicht geschätzt) | `curl https://example.org/vote/35949` (113 195 B), `/vote/34503` (95 443 B), `/vote/35035` = Gegenvorschlag Bargeld (94 132 B), `/vote/36536` = plain Ratsvorlage ALV (73 796 B); Abruf 08.09., zweiter Abruf 35949 byte-identisch |
| Code-Stand | Repo `~/electioninfo`, HEAD `cce3dfd` (Prod rendert diesen Stand). Achtung: Im Arbeitsverzeichnis liegen **fremde, uncommitted Änderungen** (u. a. `web/pages/vote.php`: namentliche Tabelle neu in `<details class="rollcall">` — sichtbar an `prod? details class="rollcall" → False`); alle Zeilenbezüge unten gelten für HEAD = Prod-Verhalten. |
| DB (read-only) | `sqlite3 -readonly data/electioninfo.db` — Auszüge zitiert |
| Messgrösse «Zeichen» | jeweils **Text** nach Entfernen aller Tags und Whitespace-Normalisierung (`strip_tags`-Zählung), also gelesener Text, nicht HTML-Bytes |

Aktuelle Sektionsreihenfolge Prod `/vote/35949` (Position im HTML belegt): H1 (pos 3390) → Aggregat-Badge + Tabs → **NR half_meta** (pos ~4600) → half_hint → PV-Block «Volksabstimmung» (5553) → «Ausgangslage (Details)» (7339) → erl-summary (11500) → NR-Tabellen (33853) → SR-Hälfte (95134) → Fassungsdissens. Das stimmt mit dem Ticket-Befund (vote.php Z. 275–401, HEAD) überein: `half_meta($halves[0])` Z. 275, biz-Block Z. 319–337, erl-Block Z. 349–385, `$half_tables($halves[0])` Z. 386, SR-Schleife Z. 387–393.

---

## 1. Duplikat-Inventar

Gemessen auf Prod; «Zeilenbezug» = HEAD-Stand `web/pages/vote.php` bzw. `web/lib.php`.

| # | Textblock | Wo dupliziert (Beleg) | Messwert | Empfehlung |
|---|---|---|---|---|
| **D1** | **Amtlicher Titel (heute 180-Zchn-Stummel)** | H1 (vote.php Z. 267); Subjekt-Zeile NR-half_meta «…des Geschäfts „<voller Titel>“» (Z. 148); SR-half_meta «Entwurf 1 «<bill_title>» des Geschäfts „<business_title>“» (Z. 149 — **zwei** Volltitel verschachtelt); `pv_badge` title-Attribut (lib.php Z. 1146); JSON-LD `Campaign.name` + Mention (vote.php Z. 63/85); Meta-Description (Z. 46, bewusst elliptisiert — ok) | Prod 35949: Wortstamm «Ernährungsinitiative» **×25** im gerenderten Text, Stummel-Endung «». Volksinitia» **×6**; half_meta NR = 706 Zchn, SR = 668 Zchn (davon je ~2×180 Titel) | PV-Seiten: in half_meta **keine Volltitel** mehr — Kurznummer + «Geschäft»-Link trägt sie (Links: D5). halbiert −~360 Zchn pro Hälfte |
| **D2** | **Erläuterungs-Anfangssatz** (erl_common-Absatz 1) | (a) PV-Block-Zeile `class="small"` = erster Satz via `preg_split` (vote.php Z. 284–286); (b) erlshort «Kurz-Zusammenfassung» (Z. 356/373); (c) Dreieck-Körper «In Kürze» = erl_common ganz (Z. 353/379) — dort nochmal als collapse-short **und** collapse-lang | Prod 35949: «Die Bevölkerung in der Schweiz soll jederzeit Zugang …» erscheint **×4** im gerenderten HTML. SQL: `kurz_summary`-Anfang ist wörtlicher Substring von `erl_common` bei allen 3 Stichproben (PV 9001/683/682, own 8-gram-Prüfung) | Nur **einmal** als aufklappbarer Kurztext (erlshort); PV-Block-Lead-Zeile streichen (→ nur Datum+Link); T09-Trennung der Dreiecke verhindert (c)-Doppelung |
| **D3** | **«Ausgangslage (Details gemäss Parlament)» = biz_initial** | Eigener `<details open>`-Block (vote.php Z. 332–335) vs. erl-Bundesratsblock: beide Botschafts-/MM-Prosa zum selben Geschäft. Beispiel 35949: biz_initial beginnt «Medienmitteilung des Bundesrates … Bundesrat empfiehlt Ablehnung der Ernährungsinitiative» — dieselbe Aussage wie Polaritätszeile Z. 296 («Das Parlament … Ablehnung empfohlen») und wie erl_common-Ende («Der Bundesrat empfiehlt daher … zur Ablehnung») | Prod 35949: biz-Block = **4 206 Zchn** (davon biz_initial gerendert 3 875; DB `length(biz_initial)=3544`). **Ehrliche Präzisierung:** wortwörtliche 8-gram-Überlappung biz_initial ∩ (erl_common+erl_detail) ist klein (PV 9001: 1 %; 683: 0 %; 682: 1 %) — die Duplikatur ist **inhaltlich** (gleiche Botschaft, andere Formulierung), nicht wörtlich | Auf **PV-Seiten streichen** (Bundesrat-Erläuterungen + Botschafts-Link decken denselben Stoff ab); biz_initial **behalten** auf Nicht-PV-Seiten (dort einzige Kontextquelle — Prod 36536 nutzt ihn: 3 500 Zchn) |
| **D4** | **half_hint-Ergebnisprosa** «Mehr Ja- als Nein-Stimmen — …» (vote.php Z. 190–204) | Redet Badge + Zählerstand (Z. 180–183 desselben Blocks) nach; Zusatz «Massgebend ist das jeweils erforderliche Mehr…» steht in beiden Hälften identisch | Prod: NR-Hint 266 Zchn, SR-Hint 210 Zchn (35949); auf jeder Seite 2× («Massgebend…» ×2) | Ergebnisprosa nur dort behalten, wo sie Erklärungswert hat (Flip/GE-Fall auf PV-Seiten — dort warnt sie vor der Achsen-Kippung); auf Nicht-PV-Seiten ist «Mehr Ja- als Nein-Stimmen — Vorlage angenommen» reine Badge-Nachsprache → streichen («Nicht gezählt: …»-Satz bleibt). Pro Hälfte −~200 Zchn |
| **D5** | **Volksfrage-Achsen-Erklärung** (3 Formulierungen für 1 Tatsache) | (a) Badge-Zusatz «— auf der Volksfrage-Achse (Protokoll: „angenommen“ …)» Z. 181; (b) «— Ja im Protokoll = Empfehlung des Parlaments annehmen» Z. 183; (c) half_hint-Flip-Prosa Z. 198; (d) Balken-Hinweis Z. 227; (c′) Polaritäts-«hint» im PV-Block Z. 301–306 («…Ablehnung empfohlen… Diese Abstimmung trägt die Empfehlungs-Klausel») | Prod 35949: «Volksfrage» ×3, «Empfehlung» allein im sichtbaren Vordersatz-Bereich (3 180 Zchn) ×4; hint-Zeile «Das Parlament hat die Vorlage verworfen…» wiederholt zudem die half_meta-Achse | Eine **Achsen-Erklärung pro Seite** als eigenständige Kurzzeile oben (siehe §2), die vier Detail-Formulierungen auf Verweise kürzen; text_starts_like-Dedup-Muster (Z. 330) als Vorbild für programmatische Dedup |
| **D6** | **Volksabstimmungs-Datum/Titel** im PV-Block (Z. 279–283) | «🗳 Volksabstimmung / <Datum>» + Titel fett — derselbe Titel nochmal als pv_badge title-Attribut (Z. 184→lib.php 1146) und als H1; Datum auch im JSON-LD + «angedeutet»-Hint Z. 308–309 | Prod 35949 PV-Block 689 Zchn; «Der Abstimmungssonntag ist angesetzt…» ×1 zusätzlich zu «Volksabstimmung angesetzt 27. September 2026»-Badge | PV-Block-Kopf zu einer Zeile kompaktieren (Sonntag + Parlamentsresultat + Empfehlungs-Link); Titel dort streichen (steht als H1 direkt darüber) |
| **D7** | **Übersetzungs-/Renderartefakte in half_meta** | NR-35949 rendered: «Ja bedeutet: „Annehmen: die Vorlage (Empfehlung: ablehnen **l'Volksinitiative**)“» — `meaning_label()` (lib.php Z. 1279 ff.) halbiert den frz. Nebensatz «recommandation de rejeter l'initiative populaire». SR-35949 rendered: Referenz «**-1**» (business_short leer, vote_ref lib.php Z. 485–491 liefert nur «-1») und «2026-03-20 Uhr» **ohne Uhrzeit** (vote_end leer, vote.php Z. 145) | Prod 35949, beide half_meta (706/668 Zchn, Stellen gemessen) | Bei PV-Seiten kann die ganze «Ja bedeutet»-Zeile entfallen, sobald die Achsenzeile (D5) steht — Protokoll-Bedeutung bleibt per Mouseover/Link; SR-Referenz auf Kurznummer/Geschäfts-Nr. fangen, leere Zeit weglassen. mind. Artefakte nachziehen |

**Querschnitt über die Stichproben** (renderter Text je Region, Prod-Messung):

| Region | 35949 (PV, gepaart) | 34503 (PV, SR fehlt → T10) | 35035 (Gegenvorschlag) | 36536 (plain Ratsvorlage) |
|---|---|---|---|---|
| H1→half_meta | 282 | 102 | 222 | 238 |
| half_meta+hint | 972 | 857 | 935 | 258 (kein Titel-Nest — keine Multi-Vorlage, Bedingung Z. 148/149 greift nicht) |
| PV-Block | 689 | 491 | 822 | — (kein Block) |
| Ausgangslage | 4 206 | 4 981 | 4 614 | 3 990 |
| erl-summary | 20 751 | 20 476 | 15 816 | — |
| Tabellen NR (+SR) | 7 987 (+3 554) | 8 050 (SR fehlt) | 6 740 (+3 413) | 6 773 (+3 534) |

→ Duplikat-Nester D1/D2/D3/D6 betreffen **nur PV-Seiten**; plain Ratsvorlagen sind bereits schlank und müssen unverändert bleiben (Regressionsschutz aus T07-Acceptance).
*Kantonsvorlagen (Ticket-Option):* existieren nicht — `vote` enthält ausschliesslich Parlamentsgeschäfte (business_number ausschliesslich Jahrepräfix `20xx`, SQL `GROUP BY substr(business_number,1,4)`; kein subject/Business mit «Kanton»), DB-Prüfung 08.09. → für das Inventar erledigt.

---

## 2. Vorschlag: neue Sektionsreihenfolge

### Fixe Randbedingungen (BacSol, 08.09. — nicht verhandelbar)
1. **Erläuterungen zur Abstimmung OBEN** (vor den Kammern).
2. Danach die Kammern: **SR vor NR**.
3. **Titel ausgeschrieben** (Datenpipeline → T06; Presentation → D1).

### Variante A (Empfehlung)

| # | Sektion | Inhalt | Entlehnung/Änderung |
|---|---|---|---|
| 1 | H1 + Meta-Badges | ausgeschriebener Titel, Abstimmungssonntag, Aggregat-Badge | heute Z. 267–274; Tabs **umlabeln** (heute hart «Nationalrat»-zuerst, Z. 272 — bei SR-re-first falsch) |
| 2 | **Erläuterungen zur Abstimmung** (ein Block) | Kopfzeile: Sonntag + Resultat-Stand + **eine** Achsenzeile (D5) + Parlaments-Link; dann heute-PV-Block-Inhalte (Datum/Ergebnis/«angedeutet»-Zeile, kompaktiert nach D6) **verschmolzen mit** dem erl-summary-Block (Kurz-Zusammenfassung, Pro, Contra, Gesetzestext — Dreiecks-Mechanik → T09); biz_summary (1 Satz, 217 Zchn bei 35949) als **Lede-Zeile** in diesem Block | Standorte heute Z. 278–317 (PV) und Z. 349–385 (erl) rücken zusammen; Ausgangslage-Abschnitt (D3) entfällt auf PV-Seiten |
| 3 | **Ständerat** (H2 #kammer-staenderat) | kompakter half_meta: `25.067-1 · Ständerat · 20.03.2026 · Sitzung … · Schlussabstimmung · Badge · 44:0:0 · Links` **ohne Titel-Nester** (D1); dann Parteibalken + namentliche Tabelle | Rendering vereinheitlichen: `$halves` zentral SR→NR sortieren, `$halves[0]`-Sonderast + `array_slice(…,1)`-Schleife (Z. 386–393) zu EINEM Loop (T07-Hinweis) |
| 4 | **Nationalrat** (H2 #kammer-nationalrat) | wie 3 | Anker-IDs bleiben stabil (`grep 'kammer-'`: vote.php Tabs/H2 Z. 272–273/388 HEAD; compare.php-Kammerlink `#kammer-staenderat` existiert und verlinkt per Anker-ID, nicht per Position — IDs sind unabhängig von der Reihenfolge, also sicher) |
| 5 | Fassungsdissens | unverändert unten (Z. 393–401) | — |

**Begründung:** BacSols Lesereihenfolge ist amtlich: erst «worüber stimmen wir ab und was sagt der Bundesrat», dann «wie haben die Räte befunden», SR zuerst. Ausgangslage (biz_initial) ist auf PV-Seiten Bundesrats-Prosa in zweiter Erzählung (D3) → raus; für Nicht-PV-Seiten bleibt alles, wie es ist (Spalte 36536 oben).

### Variante B (Alternative zur Absegnung)
Wie A, aber «Ausgangslage» bleibt als **geschlossenes** `<details>` (heute: `open`!) **unter** den Erläuterungen stehen — für Nutzer, die die Parlamentssicht getrennt von der Bundesrats-Sonntagszeitung lesen wollen. Kosten: +4 200 Zchn versteckt, kein sichtbarer Gewinn auf PV-Seiten; Empfehlung bleibt A (Streichen), B nur wenn BacSol biz_initial als Referenz behalten will.

### half_meta-Bereinigung (Punkt «Duplikat-Nest» aus dem Ticket)
Heute SR (prod 35949, 668 Zchn): `Subjekt: Schlussabstimmung · Entwurf 1 «Bundesbeschluss über die Volksinitiative „Für eine sichere Ernährung …“» des Geschäfts „«Für eine sichere Ernährung …». Volksinitiative“`. Vorschlag: Entwurf-/Vorlage-Zeile auf `Vorlage <?= bill_number ?> von <?= n ?>` **ohne Titel** reduzieren; der Geschäftstitel ist H1, der Link auf parlament.ch (Z. 185) trägt alle Detailtitel. Ersparnis ~330–360 Zchn pro Hälfte; auf 35949 beide Hälften: −~700 Zchn.

---

## 3. Titel-Bedarf: wo ausgeschrieben, wo Kurzfassung reicht

| Ort | heute | braucht | Aktion |
|---|---|---|---|
| H1 (vote.php Z. 267) | DB-Titel unverkürzt → zeigt Stummel | **vollständig** | Datenfix T06 (Quelle: `mb_substr(…,0,180)` in `bin/sync-links.php` `pv_parse_lines()` Z. 123 **und** Z. 140) |
| JSON-LD `Campaign.name`, Mention (Z. 63, 85) | DB-Titel | **vollständig** | mit T06 automatisch heil |
| `pv_badge` title-Attribut (lib.php Z. 1146) | DB-Titel | vollständig | mit T06 heil |
| `<title>`-Tag / og:title (vote.php Z. 34) | `mb_substr(vote_title,0,70)` — **hart, Wortabschneider**: prod endet «…nachhaltigen inländ ·» | bewusst kurz, aber **ganze Wörter + …** | auf `mb_ellipsize(…, 70)` (lib.php Z. 279) stellen; gleiche rohe `mb_substr(…,0,70)` auch compare.php Z. 526, deviations.php Z. 121, politician.php Z. 242 |
| Meta-Description (vote.php Z. 46–49) | `mb_ellipsize` 60 + 160 | elliptisiert ok | unverändert |
| Breadcrumb (Z. 50), Liste `?p=votes` (votes.php Z. 218, ellipsize 90) | `mb_ellipsize` | elliptisiert ok | unverändert |
| Kammer-Tabs + H2 (Z. 272–273/388) | Kammername + Datum/Subjekt/Zahlen | **kein Titel** | unverändert |
| half_meta-Geschäftstitel (Z. 148–149) | Volltitel ×2 | **keiner** (D1) | streichen |
| DB `popular_vote.title` | max length 255; genau **1 nachweislich kaputter Stummel** (nr 9001, endet «Volksinitia»); nr 85 endet exakt bei 180 sauber auf «…)» (Kappung an Wortgrenze möglich, Quelle prüfen); nr 195/556 bei 179 | vollständig | T06-Backfill-Selektion: `SELECT nr FROM popular_vote WHERE length(title)>=179;` |

---

## 4. Umkehrvotum-Check SR (Punkt 6 der BacSol-Liste)

### Was Prod `/vote/35949` heute zeigt (gerenderte Werte, gemessen)

| Element | NR-Hälfte (35949) | SR-Hälfte (5012071) |
|---|---|---|
| Badge | «**abgelehnt**» + «— auf der Volksfrage-Achse (Protokoll: „angenommen“ bezog sich auf die Empfehlung)» + «— Ja im Protokoll = Empfehlung des Parlaments annehmen» | «**angenommen**» — **ohne jeden Achsens-Zusatz** |
| Ja bedeutet | «Annehmen: die Vorlage (Empfehlung: ablehnen l'Volksinitiative)» (D7-Artefakt) | «Ja bedeutet: „Annahme des Bundesbeschlusses“, Nein bedeutet: „Ablehnung“» |
| Zählerstand | 194 : 0 : 0 | 44 : 0 : 0 |
| half_hint | «…die Ablehnungsempfehlung wurde angenommen, die Vorlage ist damit ABGELEHNT» | «…**Vorlage angenommen**. Massgebend ist das jeweils erforderliche Mehr…» |
| Aggregat-Badge (Z. 268–270, lib.php `vote_aggregate` Z. 816) | — | — | **«Gescheitert — Kammern uneins»** ← prod gemessen |

### Root-Cause (DB + Code, read-only belegt)
```
sqlite> SELECT id,chamber,popular_nr,meaning_yes,result FROM vote WHERE id IN (35949,5012071);
35949   |NR|9001|Adopter le projet (recommandation de rejeter l'initiative populaire)|angenommen
5012071 |SR|    |Annahme des Bundesbeschlusses                                       |angenommen
sqlite> SELECT count(*) FROM vote WHERE chamber='SR' AND popular_nr IS NOT NULL AND popular_nr<>'';  → 0
```
`vote_reco_flip()` (lib.php Z. 1003) hängt an `popular_nr`; SR-Zeilen haben nie einen → `pv_reco(null) = null` → Flip kann nie feuern. Der Code weiss das: vote.php Z. 106–107 «PV-Achsenflip … gilt unverändert nur für die Host-Zeile; die SR-Hälfte zeigt ihr Protokoll (popular_nr ist dort null).» Bei 44 Ja zur Annahme des Bundesbeschlusses gegen die Ablehnungsempfehlung heisst das auf der Volksfrage: **Initiative abgelehnt** — die SR-Hälfte behauptet textlich «Vorlage angenommen», ohne das aufzulösen.

*Randbemerkung zum Ticket:* T05/T08 nennen für die Ernährung-Initiative die ID 5010046; die SR-Zeile desselben Geschäfts ist **5012071**. 5010046 ist der SR-Zwilling der **SRG-Initiative** (20240060, PV 683) — dort derselbe Befund: `meaning_yes='Annahme des Bundesbeschlusses'`, popular_nr NULL, result «angenommen» (37:7). Beide geprüft; Muster identisch.

### Urteil: **Bug, nicht Absicht** — mit Begründung
Die *Begrenzung* (kein Flip ohne popular_nr) ist dokumentierter Designzustand; der *Effekt* ist aber faktisch falsch und nicht bloss «ROH wie Protokoll»: (1) Die zwei Hälften **derselben Seite** widersprechen sich im Ergebnis (abgelehnt vs. angenommen) für denselben Schlussabstimmungs-Gegenstand vom selben Tag. (2) Der Aggregat-Badge zieht daraus die falsche Gesamtaussage «Gescheitert — Kammern uneins» — in Wahrheit waren **beide Räte einmütig** auf Ablehnungskurs (194:0 und 44:0), nur die Achse wird je Hälfte anders gelesen (lib.php Z. 818 verwendet `vote_axis_result($sr)` = Protokoll, Z. 1023–1030). (3) «Ja bedeutet Annahme des Bundesbeschlusses» ist auf einer Seite, deren H1 die **Initiative** ist, ohne Achsen-Kontext irreführend. Betroffenheits-Zahl (SQL): **32 SR-Zeilen** sind Zwillinge von PV-Geschäften mit `parl_reco IN ('ablehnen','gegenvorschlag')` — überall derselbe Blinde-Fleck.

### Optionen (T08 entscheidet — hier nicht implementieren)
- **O1 (empfohlen):** `popular_nr` **renderseitig** durchreichen: `merged_view()`/`vote_companion` (lib.php Z. 860 ff.) kennen die Host-Zeile → Gast-Hälfte erbt die PV-Kopplung *nur für Flip-Berechnung*. Kein DB-Fill (schützt `cat=1`-Katalog-Achse, T08-Warnung). SR-Hälfte bekommt Badge-Zusatz + hint-Prosa + Achsen-Balken wie NR.
- O2 (Minimal): SR-Hälfte protokoll-treu lassen, aber eine Pflichtzeile unter jedem SR-Badge: «Ja = Bundesbeschluss annehmen = Empfehlung umsetzen; auf der Volksfrage-Achse zählt die NR-Hälfte.» — billiger, aber die zwei Widersprüche pro Seite bleiben.
- O3: Aggregat-Badge separat korrigieren (`vote_axis_result` für SR aus der Host-PV-Kopplung) — nötig in jedem Fall, wenn O1/O2 greifen soll; O1 macht O3 überflüssig.

---

## 5. Mengen-Lehre (Prod `/vote/35949`, gerenderte Textzeichen)

| Sektion | heute (gemessen) | nach Umbau | Basis |
|---|---|---|---|
| H1/Badges/Tabs | 282 | ~250 | Restrukturierung D6 |
| half_meta + hint ×2 Hälften | 972 + 878 (SR) = **1 850** | ~**900** | D1 (−~700), D4 (−~400) |
| PV-Block | 689 | ~450 | D6/D2 (Merge-Kopf) |
| Ausgangslage-Block | **4 206** | **~250** (biz_summary als Lede; biz_initial gestrichen) | D3 |
| erl-summary | **20 751** | ~19 500 | D2 (−400), D7 (−850); Kerninhalt bleibt — er ist «der gewünschte Text» |
| Parteibalken + Tabellen | 7 987 + 3 554 | −~200 (hint-Einmalmung D4/D5) | Messwert SR-Block |
| **Summe sichtbarer Text** (inkl. Tabellenzeilen) | **14 713** First-Paint; davon **3 180** proseartiger Text vor den Tabellen | geschätzt **~9 500–10 500** total, Vordersatz **~1 900** | ≈ **−30 % Gesamt, −40 % Vordersatz** — *Schätzung aus den Einzel-Deleten oben, nicht prod-gemessen* |

Kontext: Die erl-Dreiecke enthalten DB-seitig 8 627 Zchn Bundesrats-Prosa (`erl_common`+`erl_detail`, SQL gemessen) + je ~2 800 Pro/Contra + 4 004 Gesetzestext — das ist Absicht (BacSol: Erläuterungen nach oben, nicht weg). Der Ballast ist alles, **was diesen Stoff ein- bis zweimal zusätzlich umformuliert** (D1–D7).

---

## 6. Umsetzungsfährplan (nach Sign-off)

- **T06** (Daten): 180-Kappung `sync-links.php` Z. 123/140 + Backfill 9001 (Selektion §3). H1/JSON-LD/pv_badge heilen damit automatisch.
- **T07** (Seite): Reihenfolge Variante A/B, half_meta ohne Titel-Nester, biz_initial nur noch auf Nicht-PV-Seiten, Tabs-Label + `$halves`-Sortierung SR→NR zentral; Nicht-PV-Regressionsschutz: 34503 ist **ungepairt** (T10-Akt), dort ändert sich nur die Section-Reihenfolge.
- **T08** (SR-Flip): Option O1/O2/O3 gemäss §4-Urteil (Bug).
- **T09** (Dreiecke): unabhängig; bei T07-Merge von PV-Block + erl-Block mitdenken (Standort-Festlegung §2, Punkt 2).

---

## Absegnungs-Checkliste (BacSol: ja/nein pro Zeile)

| # | Entscheidung | Empfehlung | ☐ |
|---|---|---|---|
| 1 | Sektionsreihenfolge **Variante A** (biz_initial auf PV-Seiten ersatzlos streichen, biz_summary als Lede in die Erläuterungen) | **A** | ☐ ja / ☐ B / ☐ anders |
| 2 | Sektionsreihenfolge **Variante B** (biz_initial als *geschlossenes* `<details>` unter den Erläuterungen behalten) | nur bei Bedarf | ☐ |
| 3 | PV-Block (🗳-Badge, Datum, Resultat) **mit** dem erl-Block zu einem «Erläuterungen zur Abstimmung»-Block verschmelzen | ja | ☐ |
| 4 | half_meta ohne Geschäftstitel-/Entwurf-Nester (nur Kurznummer, Kammer, Datum, Sitzung, Subjekt, Badge, Zahlen, Links) | ja | ☐ |
| 5 | half_hint «Mehr Ja- als Nein-Stimmen — …» auf Nicht-Flip-Seiten ganz streichen (Badge + 44:0:0 genügen) | ja | ☐ |
| 6 | Eine einzige Achsen-Erklärung pro Seite (D5); Badge-Zusatz/Zähler-Zusatz/Balken-Hinweis auf Kurverweise kürzen | ja | ☐ |
| 7 | biz_initial auf **Nicht-PV-Seiten** unverändert behalten (36536-Muster) | ja | ☐ |
| 8 | SR-Vor-NR gilt **nur für PV-Seiten**; reine Ratsvorlagen bleiben NR zuerst (Parlamentschronologie) | ja | ☐ |
| 9 | Umkehrvotum SR = **Bug** (Urteil §4), Fix-Richtung **O1** (renderseitige popular_nr-Durchreichung, kein DB-Fill) | O1 | ☐ ja / ☐ O2 / ☐ O3 |
| 10 | `<title>`/og + compare/deviations/politician-Links: rohes `mb_substr(…,0,70)` → `mb_ellipsize` (Wortgrenze + …) | ja | ☐ |
| 11 | D7-Übersetzungsartefakt («ablehnen l'Volksinitiative») als eigener kleiner Fix-Eintrag zu T07 | ja | ☐ |
| 12 | Zielmenge: Vordersatz-Prosa ~−40 % (≈1 900 statt 3 180 Zchn auf 35949) akzeptiert als Lenkungsgrösse | ja | ☐ |
