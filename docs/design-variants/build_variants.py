#!/usr/bin/env python3
"""Baut 5 Design-Varianten der Vote-Seite als statische Mockups (einmalig generiert).
Quelle: echtes Rendering von /vote/36525 + aktuelle style.css. Jede Variante ueberschreibt
nur Token-Ebene (Canvas/Card/Border/Kanten) und faltet SR/NR-Blue-Blocks in native <details>."""
import re, pathlib

BASE = pathlib.Path(__file__).parent
main = (BASE / 'vote_main.html').read_text()
css = (BASE / 'style.css').read_text()

TITLE = 'Folter als eigener Straftatbestand im Schweizer Strafrecht'

FOLD_JS = """
<script>
/* Nur-Mockup: jeden Abschnitt ausser Parteibalken in <details> falten (default closed),
   Summary = Abschnittsstitel inkl. Zahlen. Simuliert den geplanten Triangle-Zustand. */
function fold(){
  var keep = /^So haben die Parteien/;
  var hs = document.querySelectorAll('main h2');
  hs.forEach(function(h2){
    var t = (h2.textContent || '').replace(/\\s+/g,' ').trim();
    if (keep.test(t)) return;
    var d = document.createElement('details');
    var s = document.createElement('summary');
    s.innerHTML = t + ' <span class="foldhint">aufklappen</span>';
    d.appendChild(s);
    var node = h2.nextElementSibling;
    d.insertBefore(h2.cloneNode(true), null); /* Titel bleibt in der Summary */
    while (node) {
      var next = node.nextElementSibling;
      if (next === null && !node.nextElementSibling) {}
      d.appendChild(node);
      node = next;
      if (node && node.tagName === 'H2') break;
    }
    h2.parentNode.replaceChild(d, h2);
    d.querySelector('h2') && d.querySelector('h2').remove();
  });
}
document.addEventListener('DOMContentLoaded', fold);
</script>
"""

CHROME_CSS = """
/* --- Mockup-Chrome (in allen Varianten) --- */
.summary-fold summary{cursor:pointer;padding:.6rem 0;font-weight:600}
.summary-fold summary::marker{color:var(--red)}
.foldhint{font-weight:400;color:var(--muted);font-size:.85rem;margin-left:.6rem}
"""

def chrome(canvas, card, border, header_bg, header_color, nav_hover, footer_bg,
           radius='0', shadow='none', banner_bg='#fff7e6', banner_color='#5a4416',
           extra=''):
    return CSS_BASE + f"""
/* === VARIANTE-CHROME === */
body{{background:{canvas};display:flex;flex-direction:column;min-height:100vh}}
.wip{{background:{banner_bg};color:{banner_color};border-bottom:1px solid rgba(0,0,0,.08)}}
header.top{{background:{header_bg};color:{header_color}}}
header.top nav a:hover{{color:{nav_hover}}}
main{{flex:1;max-width:1060px;width:100%;background:{card};border:1px solid {border};border-radius:{radius};
  box-shadow:{shadow};margin:2.2rem auto;padding:2.4rem 2.8rem 3rem}}
footer.bot{{background:{header_bg};color:{header_color};border-top:0;margin:0;padding:1.4rem 1rem;max-width:none}}
footer.bot a{{color:{header_color};text-decoration:underline}}
footer.bot p{{max-width:1060px;margin:0 auto}}
{CHROME_CSS}
{extra}
@media(max-width:760px){{main{{margin:0;border-left:0;border-right:0;border-radius:0;padding:1.2rem 1rem 2rem}}}}
"""

CSS_BASE = css

variants = []

# A — srf-ruhig: warmgrau, randlos, weiss
variants.append(('A', 'srf ruhig',
  'Warmgrauer Canvas, weiss randlos, dunkler Header wie heute. Ruhigste Variante: '
  'Trennung nur durch Farbe + Leerraum, keine Linie.',
  chrome('#f0f0ee', '#ffffff', 'transparent', '#1a1a1a', '#fff', '#d52b1e', '#f0f0ee')))

# B — admin strukturiert: kühles Grau, weisse Card mit Hairline
variants.append(('B', 'admin strukturiert',
  'Kühles Grau, weisse Card mit feiner 1px-Linie und eckigen Kanten (Berner Schule). '
  'Klarster "Schnitt" zwischen Page und Inhalt, wirkt wie eine Behördenseite.',
  chrome('#eef1f4', '#ffffff', '#d6dbe0', '#2b3a4a', '#fff', '#4f9cf0', '#eef1f4')))

# C — schwebend: sehr helles Grau, weiche Card mit Schatten
variants.append(('C', 'schwebende Card',
  'Fast-weisser Canvas, weisse Card mit feinem Schatten und abgerundeten Ecken. '
  'Modern/produktartig; der Cut kommt über Tiefe statt Linie.',
  chrome('#f6f7f8', '#ffffff', '#e8eaec', '#1a1a1a', '#fff', '#d52b1e', 'transparent',
         radius='10px', shadow='0 10px 30px rgba(20,35,50,.09)')))

# D — weiss + Hairlines: flach, Zeitungs-Look
variants.append(('D', 'flach & weiss',
  'Weisser Canvas, Content optisch unlimitiert, Trennung nur über kräftige horizontale '
  'Hairlines unter Header und über Footer. SRF-Lesart: maximale Ruhe, minimaler Cut.',
  chrome('#ffffff', '#ffffff', '#1a1a1a', '#ffffff', '#1a1a1a', '#d52b1e', '#ffffff',
         extra="""
header.top{border-bottom:3px solid #1a1a1a}
header.top .bname{color:#1a1a1a} header.top nav a{color:#1a1a1a}
footer.bot{border-top:3px solid #1a1a1a}
main{margin-top:0;padding-top:2.6rem}
.wip{border-bottom:1px solid #f0d9a8}
a.brand img{filter:none}
""")))

# E — starker Kontrast: dunkler Canvas
variants.append(('E', 'starker Cut',
  'Dunkler Graphit-Canvas, weisse Card leuchtet darauf. Maximale Trennung zwischen Page '
  'und Inhalt; rot bleibt Akzent nur im Content.',
  chrome('#23272b', '#ffffff', '#3a4046', '#16191c', '#fff', '#ff6b5e', '#23272b',
         extra='main{margin:3rem auto}')))

# E2 — E, signiert mit: Card bündig an Header/Footer, Header-/Footer-Inhalt in Cardbreite
variants.append(('E2', 'E — bündig, gleiche Breite',
  'Gewählte Richtung: weisse Card ohne Abstand direkt unter dem Header und über dem Footer '
  '(randlos, eckig). Header-Inhalt (Wappen+Name+Navigation) und Footer-Text exakt in der '
  'Breite der Card — wie eine Behördenseite mit kopierter Spurlinie.',
  chrome('#23272b', '#ffffff', '#3a4046', '#16191c', '#fff', '#ff6b5e', '#23272b',
         radius='0', extra="""
main{margin:0 auto;border-radius:0}
header.top{padding-inline:max(1rem,calc((100% - 1060px)/2))}
footer.bot{padding-inline:max(1rem,calc((100% - 1060px)/2))}
footer.bot p{max-width:none;margin:0}
.wip{padding-inline:max(1rem,calc((100% - 1060px)/2))}
@media(max-width:760px){header.top,footer.bot,.wip{padding-inline:1rem}}
""")))


# E3a/b/c — E2-Rahmen, hellerer Canvas (3 Abtönungs-Stufen)
for key, name, canvas, border, note in [
    ('E3a', 'E2 hellgrau', '#dfe3e7', '#c8ced4',
     'Kuehles Mittelgrau: deutlich heller als E2, aber klarer Unterschied zum weissen Inhalt.'),
    ('E3b', 'E2 silbern', '#eceef0', '#d5d9dd',
     'Silbrig-hell: ruhigster der drei; Cut kommt ueber die feine Border-Linie der Card.'),
    ('E3c', 'E2 warm', '#e7e4df', '#d2cec7',
     'Warmes Hellgrau (Papier-Anmutung, srf-Naehe): nimmt dem Dunkel die Kaelte.'),
]:
    variants.append((key, name,
      'Wie E2 (bündig, gleiche Spur) — nur der Canvas heller: ' + note,
      chrome(canvas, '#ffffff', border, '#16191c', '#fff', '#ff6b5e', canvas,
             radius='0', extra="""
main{margin:0 auto;border-radius:0}
header.top{padding-inline:max(1rem,calc((100% - 1060px)/2))}
footer.bot{padding-inline:max(1rem,calc((100% - 1060px)/2))}
footer.bot p{max-width:none;margin:0}
.wip{padding-inline:max(1rem,calc((100% - 1060px)/2))}
@media(max-width:760px){header.top,footer.bot,.wip{padding-inline:1rem}}
""")))


# E4a/b/c — Mitte zwischen E2-Graphit und den hellen E3-Stufen
for key, name, canvas, border, note in [
    ('E4a', 'E4 schiefer', '#4d555d', '#3c434a',
     'Dunkelste Mittelstufe: Schiefer-Grau, Card steht noch klar ab, wirkt weniger hart als Graphit.'),
    ('E4b', 'E4 stahl', '#828b93', '#707981',
     'Mittleres Kuehlgrau: genau die Halfte zwischen E2 und E3a.'),
    ('E4c', 'E4 beton', '#aab3ba', '#98a1a8',
     'Helles Mittelgrau (Beton): gerade noch deutlich dunkler als E3a.'),
]:
    variants.append((key, name,
      'Mitte zwischen E2 (Graphit) und E3a (hell): ' + note,
      chrome(canvas, '#ffffff', border, '#16191c', '#fff', '#ff6b5e', canvas,
             radius='0', extra="""
main{margin:0 auto;border-radius:0}
header.top{padding-inline:max(1rem,calc((100% - 1060px)/2))}
footer.bot{padding-inline:max(1rem,calc((100% - 1060px)/2))}
footer.bot p{max-width:none;margin:0}
.wip{padding-inline:max(1rem,calc((100% - 1060px)/2))}
@media(max-width:760px){header.top,footer.bot,.wip{padding-inline:1rem}}
""")))


TPL = """<!DOCTYPE html>
<html lang="de"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Variante {k} — electioninfo Design-Vergleich</title>
<style>{css}</style></head>
<body>
<div class="wip"><b>Baustelle:</b> electioninfo.ch ist ein unabhängiges Projekt in Arbeit. Feedback schreiben — wir lesen es, bauen ein was hilft und löschen die Nachricht anschliessend.</div>
<header class="top">
  <a class="brand" href="#"><img class="wappen" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg'/%3E" width="28" height="28"><span class="bname">electioninfo<b>.ch</b></span></a>
  <nav><a href="#">Abstimmungen</a> <a href="#">Parteien</a> <a href="#">Politikerinnen &amp; Politiker</a> <a class="cta" href="#">Vergleich starten</a></nav>
</header>
<main>{main}</main>
<footer class="bot"><p>Daten: parlament.ch (offizielle Datenschnittstelle) · zuletzt aktualisiert 19.06.2026 09:41 Uhr. Dieses Projekt ist unabhängig und nicht offiziell. · Feedback · Spenden · Datenschutz</p></footer>
<script>document.querySelectorAll('main details').forEach(function(d){{d.classList.add('summary-fold')}});</script>
{fold}
</body></html>
"""

index = ['<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><title>electioninfo — 5 Canvas-Varianten</title><style>',
 'body{font-family:Helvetica,Arial,sans-serif;margin:2rem;background:#fff;color:#1a1a1a}',
 'h1{font-size:1.3rem} .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:1.5rem}',
 '.card a{display:block;border:1px solid #ccc;text-decoration:none;color:inherit}',
 '.card iframe{width:1440px;height:1800px;border:0;transform:scale(.205);transform-origin:0 0;pointer-events:none}',
 '.clip{height:370px;overflow:hidden;background:#eee}',
 'p{font-size:.85rem;color:#555} a.open{color:#d52b1e;font-weight:600}', '</style></head><body>',
 '<h1>electioninfo.ch — wo liegt der Cut? (Vote-Seite, real gerendert, SR/NR gefaltet)</h1>',
 '<div class="grid">']

for key, name, desc, vcss in variants:
    fn = f'variant-{key}.html'
    (BASE / fn).write_text(TPL.format(k=key, css=vcss, main=main, fold=FOLD_JS))
    index.append(f'<div class="card"><div class="clip"><iframe src="{fn}" loading="lazy" title="{name}"></iframe></div>'
                 f'<h2>{key} — {name}</h2><p>{desc}</p><a class="open" href="{fn}">voll öffnen ↗</a></div>')

index.append('</div></body></html>')
(BASE / 'index.html').write_text('\n'.join(index))
print('built:', [f'variant-{k}.html' for k, *_ in variants], '+ index.html')
