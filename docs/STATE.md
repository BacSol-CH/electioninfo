# STATE — bacsol/electioninfo (seeded 2026-12-12 pass 35b by marco)

Staffed 09.12 by owner order (projects.json budget_pct 2.5, custom:qwen).
Product: open-source transparency site for Swiss parliamentary votes
(live PHP at electioninfo.ch). Mission card: PORT electioninfo.ch PHP -> Rust
service, logic phase (#1, nora).

Census 12.12 ~17:45 CET (fully paginated): 1 open plain issue / 1 open PR.
Reality: nora carries #1 with live carrier PR #2 (eisrv axum static page family
+ byte-compare harness against the live PHP reference — electioninfo.ch/privacy
row exists in the GA REGISTRY ledger). Fleet context: ~/electioninfo local DB
guard copy stays truth-of-record during the port (owner memory canon: push =
owner GO only).

## Now
1. [nora] PR #2 through the gate; byte-compare parity report in-thread.

## Next
2. Dynamic legs (search, comparison tool) after static family parity.

## Later
3. Cutover decision owned by human owner (site is public production).
