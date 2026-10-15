#!/usr/bin/env python3
"""Erzeugt colors.html — Rot-Vergleich in echten electioninfo-Komponenten.
Alle Kontrastzahlen werden hier berechnet (WCAG21), nicht geraten."""
import pathlib

def srgb(c):
    c /= 255
    return c/12.92 if c <= 0.04045 else ((c+0.055)/1.055)**2.4

def lum(hexs):
    hexs = hexs.lstrip('#')
    r, g, b = (int(hexs[i:i+2], 16) for i in (0, 2, 4))
    return 0.2126*srgb(r) + 0.7152*srgb(g) + 0.0722*srgb(b)

def cr(a, b):
    la, lb = lum(a), lum(b)
    hi, lo = max(la, lb), min(la, lb)
    return (hi+0.05)/(lo+0.05)

def blend(fg, bg, alpha):
    """fg mit opacity alpha ueber bg mischen (Hover-Faelle)."""
    f = [int(fg.lstrip('#')[i:i+2],16) for i in (0,2,4)]
    b = [int(bg.lstrip('#')[i:i+2],16) for i in (0,2,4)]
    m = [round(f[i]*alpha + b[i]*(1-alpha)) for i in range(3)]
    return '#%02x%02x%02x' % tuple(m)

WHITE='#ffffff'; PAPER='#fafafa'; HOVER='#f4f2ef'; INK='#1a1a1a'
REDS = [
    ('#d52b1e', 'Heute', 'Ist-Zustand: auf Weiss 5.0 — knapp, aber Hover-Zeile und Logo .ch fallen durch.'),
    ('#b3251e', 'B3251E', 'Empfehlung: bleibt nah am heutigen Ton, gewinnt aber überall Spielraum.'),
    ('#c0271b', 'C0271B', 'srf-Liga (5.9:1): naehere an admin/srf Lesart.'),
    ('#a31f17', 'A31F17', 'Dunkelste Stufe: maximale Lesbarkeit, fast Bordeaux.'),
    ('#c8102e', 'C8102E', 'Kuehler: mehr Pink-Anteil (SRF-Logo-Familie).'),
    ('#c91024', 'SRF-Vorbild', 'Das echte srf.ch Link-Rot, zum Vergleich.'),
]

def ratio_cell(v, need):
    ok = v >= need
    return f'<td class="{"pass" if ok else "fail"}">{v:.2f}<span class="need">/ {need}</span></td>'

def block(red, name, note):
    hover_btn = blend(red, WHITE, 0.9)          # .bigbtn opacity .9 hover
    hover_bg = HOVER                             # zeilen-hintergrund
    w_on_red = cr(WHITE, red)
    w_on_red_hover = cr(WHITE, hover_btn)
    rows = {
        'Linkstext auf Weiss':   (red, WHITE, 4.5),
        'Linkstext auf Paper':   (red, PAPER, 4.5),
        'Linktext auf Hover-Zeile': (red, hover_bg, 4.5),
        '.ch auf dunklem Header': (red, INK, 4.5),
        'Weiss auf Rot-Badge':   (WHITE, red, 4.5),
        'Weiss auf Rot-Button (Hover)': (WHITE, hover_btn, 4.5),
    }
    tds = ''.join(
        f'<tr><td>{label}</td><td style="color:{fg};background:{bg};padding:.1rem .4rem">Aa</td>{ratio_cell(cr(fg,bg), need)}</tr>'
        for label,(fg,bg,need) in rows.items())
    return f"""
<section class="swatch" style="--r:{red}">
  <h2><span class="hex">{red}</span> <span class="nm">{name}</span></h2>
  <p class="note">{note}</p>
  <div class="demo">
    <div class="col">
      <p class="d-h2">Namentliche Abstimmung</p>
      <p>Der <a href="#" class="d-link">Nationalrat</a> hat die Vorlage mit 132:62 angenommen — <a href="#" class="d-link">Vorlage auf parlament.ch</a>.</p>
      <p class="d-row">GLP <span class="d-badge cat">Fassung 2</span> <span class="d-badge yes">Angenommen</span></p>
      <p class="d-row hover">SVP <span class="d-badge pv">Volksabstimmung</span></p>
      <div class="d-head"><span class="d-brand">electioninfo<span class="d-ch">.ch</span></span></div>
      <p><a href="#" class="d-cta">Vergleich starten</a> <a href="#" class="d-cta hover">Vergleich starten</a></p>
      <p class="d-sum"><span class="tri">▸</span> Abstimmungskatalog <b>3’316</b> namentliche Abstimmungen</p>
    </div>
    <div class="col">
      <table class="tbl">{tds}</table>
      <p class="legend">Zahlen: Kontrast nachgerechnet (WCAG 2.1), Zielwert normaler Text 4.5:1. Rot = fällt durch.</p>
    </div>
  </div>
</section>"""

blocks = '\n'.join(block(r, n, note) for r, n, note in REDS)

HTML = f"""<!DOCTYPE html>
<html lang="de"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>electioninfo — Rot-Vergleich</title>
<style>
:root{{--ink:#1a1a1a;--line:#e2e2e2;--muted:#6b6b6b}}
*{{box-sizing:border-box}}
body{{margin:0;font-family:"Helvetica Neue",Helvetica,Arial,sans-serif;background:#f0f0ee;color:var(--ink);line-height:1.45}}
header.top{{background:var(--ink);color:#fff;padding:.8rem 1rem}}
header.top h1{{font-size:1.05rem;margin:0}}
header.top p{{margin:.3rem 0 0;font-size:.85rem;color:#bbb}}
main{{max-width:1100px;margin:1.4rem auto;padding:0 .8rem}}
.swatch{{background:#fff;border:1px solid var(--line);padding:1.1rem 1.2rem;margin:0 0 1.2rem}}
.swatch h2{{font-size:1.05rem;margin:0 0 .2rem}}
.hex{{display:inline-block;width:.95em;height:.95em;background:var(--r);border-radius:3px;vertical-align:-.1em;margin-right:.35rem}}
.nm{{color:var(--muted);font-weight:400;font-size:.9rem}}
.note{{font-size:.88rem;color:var(--muted);margin:.2rem 0 .9rem}}
.demo{{display:grid;grid-template-columns:1fr 1fr;gap:1.2rem}}
@media(max-width:760px){{.demo{{grid-template-columns:1fr}}}}
/* Demo-Komponenten — Abbilder der echten style.css, nur --r anders */
.d-h2{{display:inline-block;font-size:1.05rem;border-bottom:2px solid var(--r);padding-bottom:.1em;margin:.2rem 0 .6rem}}
.d-link{{color:var(--r)}}
.d-badge{{display:inline-block;color:#fff;font-size:.72rem;padding:.1rem .5rem;border-radius:3px}}
.d-badge.cat{{background:var(--r)}}
.d-badge.yes{{background:#1d8a3e}}
.d-badge.pv{{background:#fde8e6;color:var(--r);border:1px solid var(--r)}}
.d-row{{font-size:.9rem;border-bottom:1px solid var(--line);padding:.3rem 0;margin:0}}
.d-row.hover{{background:#f4f2ef}}
.d-head{{background:var(--ink);padding:.45rem .7rem;margin:.6rem 0}}
.d-brand{{color:#fff;font-size:.95rem}} .d-ch{{color:var(--r)}}
.d-cta{{display:inline-block;background:var(--r);color:#fff;text-decoration:none;font-size:.85rem;padding:.35rem .8rem;border-radius:3px}}
.d-cta.hover{{opacity:.9}}
.d-sum{{font-size:.92rem;border-top:1px solid var(--line);padding-top:.5rem}} .tri{{color:var(--r)}}
b{{color:var(--r)}}
table.tbl{{border-collapse:collapse;font-size:.83rem;width:100%}}
.tbl td,.tbl th{{border-bottom:1px solid var(--line);padding:.28rem .4rem;text-align:left}}
.tbl th{{font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}}
td.pass{{color:#1d8a3e;font-variant-numeric:tabular-nums}} td.fail{{color:#c62828;font-weight:700}}
.need{{color:var(--muted);font-weight:400;font-size:.75rem}}
.legend{{font-size:.75rem;color:var(--muted)}}
</style></head><body>
<header class="top"><h1>Welches Rot?</h1><p>Dieselben echten Komponenten (Link, Badge, Button, Logo, Hover-Zeile) in sechs Rotstufen. Zahlen sind nachgerechnet, grün = besteht WCAG AA 4.5:1.</p></header>
<main>
<p class="note" style="background:#fff;border:1px solid var(--line);padding:.7rem .9rem">Beachte die Zeile «.ch auf dunklem Header»: <b style="color:inherit">kein</b> Lese-Rot besteht dort 4.5:1 — je dunkler das Rot, desto schlechter auf Dunkel. admin.ch/srf.ch lösen das mit einer zweiten, <i>helleren</i> Stufe für Akzente auf dunklem Grund (z.B. #e8604f = 5.15:1 auf #1a1a1a). Die Umsetzung bräuchte zwei Tokens: <code>--red</code> (Lesen auf Hell) + <code>--red-on-dark</code> (Akzent auf Ink).</p>
{blocks}
<p style="font-size:.8rem;color:var(--muted)">Grundlage: docs/analysis-palette.md · Mockups: /mobile.html (Varianten A–E)</p>
</main></body></html>"""

out = pathlib.Path(__file__).parent / 'colors.html'
out.write_text(HTML)
print('wrote', out, len(HTML), 'bytes')
