# Palette & Typography Audit — example.org style.css

**Date:** 2026-09-08 · **File audited:** `web/assets/style.css` (244 lines, read-only — NOT modified)
**Method:** WCAG 2.1 relative luminance implemented in Python (`L = 0.2126R+0.7152G+0.0722B` on linearized sRGB; ratio = (L1+0.05)/(L2+0.05)). Thresholds: AA normal text 4.5:1 · AA large text (≥18.66px bold / ≥24px) 3.0:1 · non-text/UI components 3.0:1.

---

## 1. Contrast ratios — every fg/bg pair actually used

| # | Pair (usage) | Ratio | AA normal (4.5) | AA large (3.0) | UI (3.0) |
|---|---|---|---|---|---|
| 1 | `--red #d52b1e` text on `#fff` (`a`, `.linkbtn`, `th a.sort:hover`) | **5.01** | pass (no margin) | pass | pass |
| 2 | `--red` text on `--paper #fafafa` (body default bg) | **4.80** | pass (no margin) | pass | pass |
| 3 | `--red` text on hover-row `#f4f2ef` (L48 — title links inside `table.list tr:hover`) | **4.48** | **FAIL** | pass | — |
| 4 | `--red` text on zebra `#faf9f7` / answered `#f6faf6` | 4.76 / 4.75 | pass (no margin) | pass | — |
| 5 | white on `--red` button `#d52b1e` (`.btn.big`, `.bigbtn`, `.badge.cat`, `.badge.ch-nr`, `nav a.cta`) | 5.01 | pass | — | — |
| 6 | white on `--red` **at hover, `opacity:.9` over white → #d94034** (L36) | **4.44** | **FAIL** | pass | — |
| 7 | `--red` `.brand b` text on ink header `#1a1a1a` (L21; 20px bold ⇒ "large") | **3.48** | **FAIL** | pass (barely) | — |
| 8 | `--red` as border/accent (h2 underline, `.summary` left border, `.votebox` top border, `.hint` left border, `.popbtn` ring) on paper/white | 4.80 / 5.01 | — | — | pass |
| 9 | white on `--yes #1d8a3e` (`.badge.yes`, `.b.yes` label, `.bigbtn.yes`; badge text is **0.8rem = normal**) | **4.41** | **FAIL (marginal)** | pass | — |
| 10 | white on `--no #c62828` (`.badge.no`, `.bigbtn.no`) | 5.62 | pass | — | — |
| 11 | white on `--abstain #8a8a45` (`.badge.abstain`, `.bigbtn.abstain`) | **3.62** | **FAIL** | pass | — |
| 12 | white on `--other #9e9e9e` (`.badge.other`) | **2.68** | **FAIL** | **FAIL** | — |
| 13 | white on `--red` (`.badge.cat`, `.badge.ch-nr` @ .62–.8rem) | 5.01 | pass | — | — |
| 14 | white on `.badge.uneins #b45309` | 5.02 | pass | — | — |
| 15 | white on `.badge.ch-sr #1f2937` | 14.68 | pass | — | — |
| 16 | `.badge.topic` `#075985` on `#e0f2fe` (hover `#bae6fd`) | 6.59 (5.70) | pass | — | — |
| 17 | `.badge.pv` `#8f1d14` on `#fde8e6` | 7.59 | pass | — | — |
| 18 | `--muted #6b6b6b` on paper `#fafafa` / white `#fff` | 5.11 / 5.33 | pass | — | — |
| 19 | `--muted` on `.hint` bg `#f1f1f1`; on zebra rows | 4.72; 5.06 | pass | — | — |
| 20 | WIP bar: `#5a4416` on `#fff7e6`; WIP link `#8a5a00` on `#fff7e6` | 8.67; 5.56 | pass | — | — |
| 21 | hero lead `#444` on paper | 9.33 | pass | — | — |
| 22 | `--ink` on paper/white; nav `#ddd` on ink; white on ink buttons | 16.67/17.40; 12.81; 17.40 | pass | — | — |
| 23 | white on `.bigbtn.skip #5f6368` | 6.05 | pass | — | — |
| 24 | `--line #e2e2e2` vs paper (decorative rule, informational only) | 1.24 | — | — | (fails UI if load-bearing; borders are decorative here — acceptable) |

### Why the brother is right even though "the red passes"
Row 1/2 pass AA **with zero headroom** (4.8–5.0 vs threshold 4.5). The moment the red leaves pure white it fails: on the hover-row background (4.48, row 3), on the red button's own `opacity:.9` hover state (4.44, row 6), and the brand `.b` on the dark header only manages 3.48 (row 7). On top of that, a 5.0-ratio red is the classic "vibrates against white" case — light-on-dark saturated red text looks blurry at 14–15px because subpixel antialiasing drops the R channel; ratios don't capture that. The real hard failures in the palette are the badge trio (rows 9, 11, 12), not the red itself — but the red has no safety margin anywhere it lands.

---

## 2. Bold / uppercase / letter-spacing inventory & judgement

### In style.css (line: rule)
| Line | Rule | Weight/transform | Verdict |
|---|---|---|---|
| 46 | `table.list th` | uppercase + ls .04em, muted | **Keep** — established label style, consistent rhythm |
| 52 | `.badge.cat` | 600 + ls .02em | keep 600 (badge on red, needs presence) |
| 53 | `.badge.topic` | 500 | fine |
| 54 | `.badge.pv` | 600 | fine (badge) |
| 56 | `.badge.agg` | 600 | fine (badge) |
| **59** | **`.badge.ch`** | **700 + ls .03em at 0.62rem** | **Offender** — heaviest weight in file on the *smallest* text; 700→600, drop letter-spacing |
| 64 | `a.chtab` | 600 | fine (tab label) |
| 68/71/76/168/185 | explicit `font-weight:400` resets | — | evidence the file already fights accidental bold |
| **105** | **`.bigbtn.evaluate`** | **700** | **Offender** — a button doesn't need 700 on top of its bg fill; 700→600 |
| 120 | `.collapse label.more` | 600 | fine (affordance) |
| 122 | `details>summary` | uppercase + ls | keep (matches th rhythm) |
| 128 | `.erl-summary .erlhead` | uppercase + ls | keep |
| 134 | `.erl-summary .erlpart` | 600 | fine |
| **143** | **`.matchpct`** | **700 + red** | **Half-offender** — bold AND colored AND big; pick two. 700→600 |
| **177** | **`.popbtn`** | **700** | borderline: it's a single "?" glyph in a circle; bold is the glyph style, keep but note |
| 239 | `.wip a` | 600 | fine (underline + weight OK in banner) |

### In pages/*.php (`<b>` usage)
| File:line | Usage | Verdict |
|---|---|---|
| parties.php:103 | `<b>` around party abbr **inside a link** (already red underlined) | **Offender** — redundant emphasis on a link; regular weight |
| votes.php:200 / partei.php:479 | `<b>` around vote-ref inside title link | **Offender** — bold-inside-link doubles emphasis; keep ref bold only if it's the scannable anchor, else 500 |
| lib.php:1701 | `<b>.ch</b>` in brand | intentional (color accent), but see row 7 — 3.48:1 on ink |
| compare.php:289,309,551,605,683,685,749 | `<b>` lead-ins inside `.hint` paragraphs | **Overused** — hints already boxed+colored; demote to regular except first-word labels |
| politician.php:194–198, home.php:27–29 | `<b>` stat numbers | fine (semantic figures, 1.8rem) |
| partei.php:418,431 / vote.php:144,219 | `<b>` counts/refs inline | mostly fine; partei.php:418 "N Ja · N Nein · N Enthaltungen" all-bold run reads as shouting |
| privacy.php:14–15 | four `<b>` in one sentence | **Offender** — emphasis inflation; one or none |

**Top 5 offenders overall:** ① `.badge.ch` 700@.62rem, ② white-on-red hover states (opacity .9), ③ `<b>`-inside-link (parties/votes), ④ `.bigbtn.evaluate` 700, ⑤ `.matchpct` 700+red double-encoding. Badge colors `.other`/`.abstain`/`.yes` are the worst contrast regardless of weight.

---

## 3. Alternative reds — tested against both gates
Gate A: ≥4.5:1 as normal text on white. Gate B: ≥3.0:1 as large text/border on paper `#fafafa` (in practice all candidates need paper ≥4.5 too, since red body links sit on paper).

| Hex | on white | on #fafafa | on hover #f4f2ef | white-on @.9 hover | Gate A | Gate B | Verdict |
|---|---|---|---|---|---|---|---|
| `#d52b1e` (current) | 5.01 | 4.80 | 4.48 ✗ | 4.44 ✗ | ✓ floor only | ✓ | no headroom |
| **`#C0271B`** | **5.92** | **5.67** | 5.30 | 5.10 | ✓ | ✓ | brightest keeper; closest to current vividness |
| **`#B3251E`** | **6.56** | **6.29** | 5.87 | 5.54 | ✓ | ✓ | **recommended default** — same warm Swiss hue, +1.5 margin |
| **`#A31F17`** | **7.59** | **7.27** | — | — | ✓ | ✓ | strong, slightly brick |
| `#9E1B14` | 8.01 | 7.68 | — | — | ✓ | ✓ | passes; approaches `--ink` in small text, loses red identity |
| **`#C8102E`** | **5.88** | **5.64** | — | — | ✓ | ✓ | passes numerically but **cool crimson hue-shift** (ICU/USA red, not Swiss warm carmine) |
| `#8F1D14` | 8.92 | 8.55 | — | — | ✓ | ✓ | too dark/maroon for brand accent; only fits the `.pv` text role (where it's already used) |
| `#DA291C` | 4.87 | 4.66 | **4.36 ✗** | **4.34 ✗** | ✗ in context | ✓ | **FLAG: fails** — no margin, repeats current's hover/zebra failures |

**Shortlist (4):** `#B3251E` (primary recommendation), `#C0271B` (if you want to stay visually close to today), `#A31F17` (max readability while warm), `#C8102E` (only if a cooler crimson is acceptable — hue deviation flagged).

---

## 4. What admin.ch and srf.ch actually use (fetched 2026-09-08)

**admin.ch** (https://www.admin.ch/de/home.html → `/_nuxt/entry.DjAqV2m2.css`, note: Akamai denies browser UAs, plain curl works):
Design-token scale `--color-primary-*`: 50 `#ffedee` · 100 `#fae1e2` · 200 `#ffccce` · 300 `#fa9da1` · 400 `#fc656b` · **500 `#e53940`** · **600 `#d8232a`** · 700 `#bf1f25` · 800 `#99191e` · 900 `#801519`. Secondary scale is blue-grey (`#f0f4f7`→`#131b22`). Takeaway: the *default* primary (500, 4.21:1 on white) is even weaker than ours and is used for fills; their **text/interactive red is the 600–700 rung (#d8232a / #bf1f25, 5.0–6.1:1)** and error-states use `#d00`. Confirms the pattern: brand red lives in the fill, a darker rung does the text. Their light greys are neutral (`#f3f3f3`, `#ededed`).

**srf.ch** (https://www.srf.ch → `staticfiles/aron/assets/button-*.css`, `svg-icon-*.css`, homepage SVG logo):
Button/theme tokens: CTA gradient **`#e31f2b → #c91024`**, **link/button text red `#c91024`** (5.86:1 on white, ~5.6 on their paper) with dark-mode alt `#ff6669`; logo mark red **`#AF001E`** (7.39:1). Background greys are **warm**: paper `#fafaf8`, surfaces `#ebebe5`/`#f5f5f2`, borders `#dadad2`/`#cac8bf`, body text `#4e4d47`/`#22211d`. Takeaway: SRF's actual *readable* red is `#c91024` ≈ our shortlist's `#C0271B`/`#B3251E` zone — a Swiss media site converged on ~5.9:1 for text, and keeps brighter red (`#e31f2b`) only inside gradients/fills. Both reference sites' greys are warm-tinted, matching electioninfo's `#f4f2ef` hover choice.

---

## 5. Recommended actions (not applied)
1. `--red: #B3251E` (keeps `--paper` greys fine; fixes rows 3/6/7 contexts with margin).
2. Badge text colors: `.other` white→`#616161` bg (6.19) or ink text; `--abstain`→`#6f6f2e` (5.26); `--yes`→`#157a3a` (5.42).
3. Replace `.btn.big:hover`/`a:hover{opacity}` with explicit darker-red hover; set `.brand b` to `#fa9da1`-class light red on ink.
4. Demote the 5 bold offenders (§2).
