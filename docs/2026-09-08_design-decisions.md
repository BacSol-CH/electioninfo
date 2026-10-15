# Design-Entscheide — 2026-09-08 (Grill-Session)

## Festgelegt (BacSol entschieden)
- **D-1 Layout-Modell:** Canvas + weisse Content-Card, keine neue Sidebar. Variante aus 5 Mockups wird gewählt unter `docs/design-variants/index.html`.
- **D-2 Dreieck-Faltung:** Komplexe Blöcke als natives `<details>`, **Standard geschlossen**, Summary-Zeile trägt die Kernzahlen. Gilt nicht nur für vote.php — Seiten-Analyse via Subagent (`docs/analysis-collapse-candidates.json`).
- **D-3 Vote-Seite:** Parteibalken + Resultat bleiben sichtbar; nur namentliche Tabelle + Filterbar gefaltet.
- **D-4 Text:** Home-Hero + Stats bleiben. Ausgangslage/Erläuterungen bleiben Details-Triangle (Summary-Generierung wie Volksabstimmungen = späteres eigenes Projekt). Lange Erläuterungen: vorläufig Triangle, eigene Seite nur wenn nötig.
- **D-5 WIP-Banner:** bleibt oben (nur chromseitig an Variante anpassen).
- **D-6 Caching:** Teil dieser Runde — Full-Page-Cache auf home/votes/vote prüfen (`docs/analysis-cache.md`).
- **D-7 Farbwelt:** Roter #d52b1e ist laut Bruno nicht lesbar; Palette + Font-Gewichte werden geauditiert (`docs/analysis-palette.md`), Ersatzrot shortlist >=4.5:1 auf Weiss.

## Offene Frontier
- Q: Welche Variante A–E? (Mockups ansehen)
- Q: Welche Ersatz-Rot-Nummer (nach Palette-Audit)
- Q: Team-Zerlegung absegnen

## SIGN-OFF (2026-09-08, BacSol + Brüder)
- **Chrome = E4a**: Canvas Schiefer #4d555d; Header+Footer #16191c (volle Breite, gleicher Ton);
  weisse Card randlos/eckig, bündig an Header/Footer; Content, Header-Inhalt, Footer-Text und
  WIP-Banner in EINER 1060px-Spur. Footer-Balken-VolllWidth-Bug aus alter style.css
  (max-width:var(--maxw)) muss mit raus.
- **Rot = #B3251E** (Text/Fills auf Hell, 6.56:1 weiss). Für Akzente auf dunklem Header
  zweites Token --red-on-dark (#e8604f, 5.15:1 auf #1a1a1a) — .ch-Logo etc.
- Team-Plan abgenickt: T1+T2 zusammen (Agent A), Faltung (Agent B), Caching (Agent C),
  parties-Refactor (Agent D); Reviewer danach; Prod-Deploy nur auf explizite Ansage.

## Team-Plan (Vorschlag)
Phase 1 (Analyse, läuft): 3 Recon-Agenten — Collapse-Kandidaten / Palette-WCAG / Cache-Map.
Phase 2 (Implementierung, nach Variante-Wahl):
- T1 CSS-Chrome-Variante (canvas/card/header/footer/wip) + mobile
- T2 Palette + Gewichte (style.css Tokens, badge/links/fett-entrümpelung)
- T3 vote.php details-Faltung (serverseitig, kein JS)
- T4 restliche Seiten-Faltung gemäss Analyse-JSON
- T5 Caching-Ausbau gemäss Analyse
Controller/Reviewer: nach jedem Task ein Review-Agent (Code-Review + Browser-Screenshot gegen Mockup + curl-Gegenprüfung), Prod-Deploy NIE ohne explizite Ansage.
