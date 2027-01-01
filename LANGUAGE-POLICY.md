# LANGUAGE-POLICY.md — binding for ALL bacsol projects

Owner ruling 2026-11-25 established Rust-first for new code. Owner ruling
2026-12-08 14:35 opens the LOGIC PHASE and supersedes the legacy-freeze clause:
every project we own moves to Rust as fast as capacity allows. Verbatim scope:
"Literal everything from us. So no rewrite of hermes in Rust, nothing on the
forks. But for every project of our own."

## The policy (v2, logic phase)

- Rust is the implementation language for ALL logic in owned projects: new code
  AND existing PHP/Python/Dart logic, migrated as fast as capacity allows.
- "Owned projects" = bacsol repos that are ours. Out of scope by owner words:
  hermes-agent (upstream product), third-party forks (own patches only, in the
  upstream language), throwaway research archives.
- Bash/sh remains glue ONLY: build tasks, deployment, system automation. Glue is
  not logic; do not migrate it, do not let new logic hide in it.
- JavaScript survives only where the browser demands it. Browser-facing logic
  moves to Rust->WASM when a concrete lane needs it; no speculative rewrites.
- Dart (einkaufsapp): UI stays Flutter for now, core logic goes to Rust via FFI.
- Python is no longer an acceptable target for new agent-written logic. Existing
  Python lanes get port cards under git-agents#943; a Python file may only gain
  new logic with a one-line justification AND a linked port card.
- The pre-08.12 clause "legacy code is NOT retroactively converted" is VOID for
  owned repos. It survives only for forks and upstream products.

## Port queue (live inventory, /languages scan 08.12)

Tracked in git-agents#943 with per-repo cards: git-agents#945 (wake pipeline),
code-graph#30, electioninfo#1, bacsol-site#1. Next in line: traegersystem,
the git-agents ETA-contract plugin, categorizer-training, kalkulator, wiki-frontend, wiki-generation,
agent-frontend, albatross-play, einkaufsapp FFI. Already compliant: agentos,
kg-intake, eval-harness, usbkeeper, day-trading, agent-harness.

## Dependency rules (unchanged from v1)

- Minimal deps by default; every new dependency must survive the question
  "can we own ~100 lines of this instead?".
- Vendoring/copying external code requires an explicit license check recorded
  in the PR. Unsure license -> clean-room reimplementation, not a copy.
- Removing our own indirection layers counts as progress.

## Enforcement (mechanical, prompt rules alone regress)

1. Gatekeeper PR review flags any PR that ADDS net-new logic in PHP/Python to an
   owned repo without a linked #943 port card, and suggests the Rust placement.
   Exceptions need the short justification in the PR body or path-scoped via
   `<Lang>-justification: <path-or-glob> -- reason`. Commit-message whitewash
   across other commits stays banned (issue #133). Missing exemption ->
   REQUEST-CHANGES.
2. Lane briefs restate this section; an agent that does not see the file violates it.
3. New-project bootstrap: first commit includes a pointer line to this file.
4. Ports ship behind parity gates: old vs new differential-tested on fixtures
   before cutover (pattern: sealed-gate doctrine), never big-bang rewrites.
