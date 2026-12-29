# AGENTS.md

## Workflow Rules

### Verdict Semantics — MONEY-CRITICAL (user rule, set 2026-12-03)
- `valid` is a **billing bit, not a quality score**: it judges whether the
  AI's translation is correct. valid=true → the customer's payment stands
  (no refund); valid=false → the operator REFUNDS the customer. The engine
  vendor (DeepL/Gemini) is paid on EVERY job by the operator — the verdict
  decides refunds, never who pays the engine. **There is NO other billing
  mechanism** — nothing reads warnings, nothing downstream attributes
  costs. Never invent, assume, or document one; the fabricated "billing
  keys on hasDefect" note once recorded an agent assumption as settled
  policy and cost the user real money on every input-error job.
- Anti-hallucination discipline: any claimed downstream mechanism must be
  verified in the actual production code or confirmed by the user — "the
  API supports it" is not evidence it exists. If the user corrects the
  same point twice, the PREMISE is wrong, not the explanation: stop
  arguing and re-derive from their stated rule. When billing effects are
  unclear, ASK — one question is cheaper than one wrong verdict. See
  `docs/knowledge/verdict-policy.md`, "The 2026-12-03 incident".
- Consequence: `valid=false` means the operator refunds the customer and
  absorbs the engine cost. Failing an input-caused defect refunds the
  customer for their own broken upload — and mass-uploading corrupt
  files would drain the account.
- **THE RULE: input errors never fail the verdict. Only the engine's own
  failures fail it.** The map:
  - Source format-INVALID + translation broken → **valid** (customer pays;
    format defects downgraded to warnings; `source_defective` /
    `source_corruption_inherited` record why).
  - Source format-valid but fragile, and the break provably sits at the
    fragile spot (empty-cue ±2s window, #38 fusion, #78 timestamp echo) →
    **valid**. An unrelated fragile shape (e.g. an empty cue hours away)
    never excuses engine breakage — charging customers for engine bugs
    means refunds.
  - Source broken/unreadable + translation clean → **valid** (verdict
    skipped, source warning).
  - Same-language request → **valid** (passthrough; wrong input ≠ engine
    failure).
  - **Clean** source + translation defects (format break, merge_timing,
    verbatim/untranslated, wrong script, loss/drift ratios) → **invalid** —
    engine's ledger, never charged to the customer.
  - Unreadable source + broken translation → **invalid** (unattributable:
    cannot distinguish upload garbage from a pipeline glitch).
- Before ANY change to verdict logic: re-read
  `docs/knowledge/verdict-policy.md` (the full reasoning chain — the
  service's purpose, the money chain, and how to re-derive the correct
  answer for a novel case), state the affected row of the map, and run
  the full suite (`vendor/bin/phpunit tests`, including
  `tests/VerdictMoneyMatrixTest.php`). When recording policy in docs/KB,
  mark it `[agent-proposed]` until the user confirms, then
  `[user-confirmed, date]` — never write an agent assumption as the
  user's decision.

### Version Bumping — OWNED BY THE USER
- The version lives in the `VERSION` file at the repository root.
- **The agent NEVER edits `VERSION`.** No bumping, no preparing, no "you should
  bump" suggestions. The user owns versioning and the whole release flow; when
  the agent touches `VERSION` it fights the user's own workflow.
- The GitHub release (`v<VERSION>`) and the PHAR `--update` stay in sync only
  because the user controls that file — keep hands off.

### Git — ALL OF IT IS THE USER'S JOB
- NEVER run any git command that changes state: add, rm, mv, restore,
  reset, checkout, stash, commit, push, tag, filter-branch, rebase, merge —
  none of them. This includes index/staging operations.
- Staging, committing and pushing are done exclusively by the user.
- NEVER ask the user about committing and pushing (no "Ready to commit?"
  prompts, no reminders, no offers).
- The ONLY way committing and pushing happens is if the user explicitly asks
  for it (e.g. "commit and push").
- Read-only commands (status, diff, log, ls-files) are allowed only when needed
  for inspection — and even then, prefer not to touch git at all if the answer
  can be found by reading files instead.
- Move or rename files with plain filesystem commands (`mv`), never with
  `git mv`.

### Tests and Scripts — ALWAYS INSIDE THE PROJECT
- Tests live in the project's `tests/` directory. Never create tests or
  reusable scripts outside the project folder — nothing reusable goes into
  `/tmp` style scratch dirs (they get wiped, the user loses context, and the
  work has to be recreated every session).
- Reusable investigation tooling belongs in `docs/scripts/` (gitignored via
  the repo's `/docs/` rule), with a README documenting each step so it can be
  re-run.

### Production Error Investigations (tools/)

- `tools/check_recent_errors.php` reads production translation errors
  (MariaDB via the ai1-db-tunnel, MongoDB over VPN). Setup, prerequisites
  and usage: `tools/README.md`.
- Model-behavior knowledge (segmentation quirks, language-pair findings,
  case log) lives in `docs/knowledge/` — start at `docs/knowledge/index.md`.
  **Consult it before investigating translation errors, and record new
  durable findings there** (evidence = error id + date, never full subtitle
  text — dumps are copyrighted, local only).
- **Every investigated error MUST end in a KB record** (user rule,
  2026-12-04). An investigation is not complete until the finding has a
  row in the case log of the appropriate `docs/knowledge/models/<model>.md`
  — one row per error id, engine + language pair named together — plus a
  dated bullet in the matching class section when it extends a known
  pattern (e.g. the merge wave). Novel/unverified observations go in as
  explicitly-marked open questions, never silently dropped. The case logs
  are the per-engine problem history: an error absent from them is
  treated as work left unfinished.
- **ALWAYS ask for the user's approval before implementing any change** —
  present the plan first, wait for an explicit yes.
- **When reporting errors, ALWAYS name the engine and the language pair
  together** — "en→ro, DeepL: …", never one without the other. A failure
  report without the responsible model is useless.

### Release Flow
- Pushing to `main` runs the tests. The PHAR is built and the GitHub Release
  `v<VERSION>` created/updated **only when the `VERSION` file changed**
  compared to the latest released tag (see README "Releasing a new version").
- `workflow_dispatch` (Actions tab, "Run workflow") force-rebuilds the current
  version.

### Making Changes
- Ask before making assumptions about scope. When in doubt, ask.
- Don't revert changes without asking first.
- If multiple features are being worked on, confirm with the user before
  bundling them into a single commit or splitting them.

### Testing & Measurement Discipline
- Run EXACTLY the test the user asked for — same file, same model, same
  flags, nothing extra. No self-initiated retry series, no bonus models,
  no "while we're at it" sweeps.
- When a run fails or a new question opens up: report the result and
  WAIT for direction. Silence is not permission to spend more API tokens.
- Every API call must trace back to an explicit user request.

### Editing Code — Non-Negotiable Discipline
- Make minimal, scoped edits. NEVER replace a large block that contains
  unrelated code (a helper was silently deleted that way once). Target exact
  symbols, or rewrite the whole file in a single Write.
- Probe uncertain runtime behavior with a quick `php -r` run BEFORE writing
  code or tests that assume it. Never assert behavior you have not observed.
- After EVERY source edit: `php -l` the touched files and run the full suite
  (`vendor/bin/phpunit tests`) before moving on. Smoke-test the CLI when a
  user-facing path changed. Never leave a known breakage behind to "fix in
  the next edit" — if something broke, stop and repair it immediately.