# LANGUAGE-AUDIT — bacsol/electioninfo

Audit pass for issue #16, org tracker
[#92](https://git.bacsol.ch/bacsol/git-agents/issues/92). Audited tree:
`origin/main` at `ee17c61d` (2026-12-25).
The root policy is the current git-agents canon, mirrored with two prose
changes that clear the leak-scan findings gatekeeper-bot counted at head
80f705cd: this audit cites the audited tree by its short hash, and line 31 of
the policy names the ETA-contract plugin in prose instead of its snake-case
module identifier. No other line deviates from the canon; the drift is
reported upstream so the canon can carry the same wording (git-agents#1560).
This is a docs-only pass: no migration is started here.

## Census

Measured from the git tree at the audited head: PHP 616,614 B across 35 files,
JavaScript 52,743 B across 4 files, Python 17,862 B across 2 files, and Shell
24,217 B across 2 files. Static HTML/CSS/images and documentation are not logic
components.

## Components, verdicts, effort

Effort is a rough estimate for a complete rewrite in the policy-default
language, not a commitment to migrate in this issue.

| Component | Files | Lang | Verdict | Effort if migrated | Justification / tracking |
|---|---|---|---|---|---|
| Web UI, routing, shared includes | `web/*.php`, `web/pages/*.php`, `web/lib.php` | PHP | **migrate -> Rust** | ~20-40 person-days | Existing full-port tracker: electioninfo#1. Ports must retain byte-compare parity gates. |
| Sync, migrations, maintenance CLI | `bin/*.php`, `bin/migrations/*.php` | PHP | **migrate -> Rust** | ~10-20 person-days | Application logic, not glue. Covered by the existing electioninfo#1 port epic; stage scheduling stays with marco. |
| Browser interaction | `web/assets/compare.js`, `filters.js`, `round7.js` | JavaScript | **keep** | n/a; ~3-8 person-days only if a WASM lane is opened | Browser-facing logic is the policy's explicit JS exception. No speculative rewrite. |
| Browser interaction tests | `web/assets/compare.test.js` | JavaScript | **keep** | follows `compare.js` | Test mirrors the browser component it covers. |
| Design-variant generators | `docs/design-variants/build_colors.py`, `build_variants.py` | Python | **keep as research tooling** | n/a; ~1-2 person-days if productionized | One-shot design research artifacts, not shipped application logic. Promotion to production logic requires a linked port card. |
| Deploy and sync cron | `bin/deploy.sh`, `bin/sync-cron.sh` | Shell | **keep** | n/a | Deployment and system-automation glue, explicitly allowed by policy. Application logic must not be added to these scripts. |

## Follow-up tracking

Electioninfo#1 is already the open Rust-port tracker named by the policy's port
queue. No additional migration issue is filed by this docs-only correction;
no migration work is started here.

## Non-goals

- No PHP, Python, JavaScript, or Shell migration in this issue.
- Mechanical enforcement remains with gatekeeper review and git-agents#59/#133;
  this document records verdicts only.
