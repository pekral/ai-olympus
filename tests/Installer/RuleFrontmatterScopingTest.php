<?php

declare(strict_types = 1);

test('security/backend.md is scoped to backend paths via Claude Code\'s documented `paths:` field (issue #162)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $content = (string) file_get_contents($packageDir . '/rules/security/backend.md');

    expect($content)->toContain("paths:\n");
    expect($content)->toContain('  - "app/**/*.php"');
    expect($content)->toContain('  - "src/**/*.php"');
    expect($content)->toContain('  - "packages/**/*.php"');
    expect($content)->toContain('  - "Modules/**/*.php"');
    expect($content)->toContain('  - "bootstrap/**/*.php"');
    expect($content)->toContain('  - "config/**/*.php"');
    expect($content)->toContain('  - "database/**/*.php"');
    expect($content)->toContain('  - "routes/**/*.php"');
    expect($content)->toContain('  - "tests/**/*.php"');
    // Cursor-only keys (not part of Claude Code's rule schema — see
    // https://code.claude.com/docs/en/memory, "Path-specific rules") must not reappear.
    expect($content)->not->toContain('globs:');
    expect($content)->not->toContain('alwaysApply:');
});

test('security/frontend.md is scoped to frontend paths via Claude Code\'s documented `paths:` field (issue #162)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $content = (string) file_get_contents($packageDir . '/rules/security/frontend.md');
    $frontendPaths = [
        'resources/**/*.js', 'resources/**/*.ts', 'resources/**/*.jsx', 'resources/**/*.tsx',
        'resources/**/*.vue', 'resources/**/*.blade.php', 'resources/**/*.css', 'resources/**/*.scss',
        'public/**/*.js',
    ];

    expect($content)->toContain("paths:\n");

    foreach ($frontendPaths as $path) {
        expect($content)->toContain('  - "' . $path . '"');
    }

    expect($content)->not->toContain('globs:');
    expect($content)->not->toContain('alwaysApply:');
});

test('security/mobile.md is scoped to mobile paths via Claude Code\'s documented `paths:` field (issue #162)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $content = (string) file_get_contents($packageDir . '/rules/security/mobile.md');

    expect($content)->toContain("paths:\n");
    expect($content)->toContain('  - "mobile/**"');
    expect($content)->toContain('  - "**/*.swift"');
    expect($content)->toContain('  - "**/*.kt"');
    expect($content)->toContain('  - "**/*.dart"');
    expect($content)->not->toContain('globs:');
    expect($content)->not->toContain('alwaysApply:');
});

test('the three security rule bodies stay byte-identical below the frontmatter (issue #162)', function (): void {
    // These SHA-256 digests were computed from the rule bodies (everything after the
    // closing "---" of the frontmatter block) BEFORE this fix touched only the
    // frontmatter. A digest mismatch means the body itself changed, not just scoping
    // metadata — this is the real byte-identity guarantee the test name promises,
    // rather than the weaker `toStartWith($heading)` check iteration 1 shipped.
    // Note: the pre-existing `tests/Installer/SecurityContentTest.php` pins are the
    // durable, human-readable protection against a rule-wording regression; this test
    // is a narrower, exact-byte cross-check specific to this frontmatter-only change.
    $packageDir = dirname(__DIR__, 2);
    $expectedBodyHashes = [
        // Re-baselined by issue #63, which adds the *Scope boundary* paragraph dividing this
        // section from the container lens, and again by its first CR round, which gives that
        // paragraph the *dimensions* half and the same conditionality the CR carrier states.
        // Re-baselined once more when the Czech glosses were removed from the four
        // Malicious Code & Supply-Chain Indicators bullet headings.
        // The digest records the current body; it never forbids a deliberate edit to it, only
        // an accidental one.
        // Re-baselined: a project that accepts the DNS-rebinding gap states the acceptance in the
        // PR description instead of a comment at the sink, because a PHP comment carries only
        // `@` annotations. Nothing else in the file moved.
        // Re-baselined: the prompt audit removed history narration and stale references and resolved contradictions.
        // Re-baselined: every decision point of a dashboard access path must deny a guest, gate hooks and the Ignition guard included.
        // Re-baselined: the Ignition guard rule names its three inputs, `app.debug`, the runnable-solutions flag, and the environment.
        // Re-baselined: the Ignition finding is decided by the result, a guard that passes anywhere but a developer's own machine.
        // Re-baselined: the file gained the `## State Change on a Plain Page Load` section and a pointer bullet in `### CSRF Protection`. Nothing else in the file moved.
        // Re-baselined: the page selection of the plain page load section also covers a page whose handler reaches a changed line.
        // Re-baselined: a page that the security rule and the API rule both match gets one finding at the Critical severity of the API rule.
        'backend.md' => '5df65d3be5149e9f9efd4622c2017d920639e5ead292cadc8bfaa7c9a69120d4',
        'frontend.md' => 'e0e70a6cb2be15e314a933c788a333bb77f98fc00d9149fae9fe11b9d83476cf',
        // Re-baselined: the prompt audit removed history narration and stale references and resolved contradictions.
        'mobile.md' => '5ab7dccc7d2b066e1f4da8461ec8f35a2899b1429c97deb3dfca23f493146e04',
    ];

    foreach ($expectedBodyHashes as $file => $expectedHash) {
        expect(ruleBodyDigest($packageDir . '/rules/security/' . $file))->toBe($expectedHash);
    }
});

test('every rule scoped in issue #274, #275 or #277 declares exactly the `paths:` list it was scoped to', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $violations = [];

    foreach (ruleScopingExpectedGlobs() as $relativePath => $expectedGlobs) {
        $content = (string) file_get_contents($packageDir . '/' . $relativePath);

        if (ruleScopingGlobs($packageDir . '/' . $relativePath) !== $expectedGlobs) {
            $violations[] = $relativePath . ': `paths:` list is not the one this rule was scoped to';
        }

        // Cursor-only keys (not part of Claude Code's rule schema — see
        // https://code.claude.com/docs/en/memory, "Path-specific rules") must never appear.
        if (str_contains($content, 'globs:') || str_contains($content, 'alwaysApply:')) {
            $violations[] = $relativePath . ': carries a Cursor-only frontmatter key';
        }
    }

    expect($violations)->toBe([]);
    expect(array_keys(ruleScopingExpectedGlobs()))->toBe([
        'rules/api/general.md',
        'rules/compound-engineering/orchestration.md',
        'rules/laravel/laravel.md',
        'rules/php/core-standards.md',
        'rules/sql/optimalize.md',
        'rules/laravel/architecture.md',
        'rules/laravel/dynamodb.md',
        'rules/laravel/filament.md',
        'rules/laravel/livewire.md',
        'rules/laravel/queue-debouncing.md',
        'rules/code-testing/general.md',
        'rules/php/dependency-selection.md',
        'rules/code-review/core-analysis.md',
        'rules/code-review/general.md',
        'rules/code-review/review-process.md',
        'rules/compound-engineering/general.md',
        'rules/compound-engineering/memory.md',
        'rules/compound-engineering/tracker.md',
        'rules/git/general.md',
        'rules/git/pull-requests.md',
        'rules/jira/general.md',
        'rules/refactoring/general.md',
        'rules/reports/general.md',
        'rules/code-review/hotfix-review.md',
        'rules/code-review/product-documentation.md',
        'rules/code-review/publishing-cases.md',
        'rules/code-review/review-rounds.md',
        'rules/code-review/several-pull-requests.md',
    ]);
});

test('every glob a rule scoped in issue #274, #275 or #277 declares matches at least one real path', function (): void {
    // A glob that matches nothing silences its rule as completely as deleting the file would,
    // and nothing else in the build would notice. The corpus is this repository's own files plus
    // the consumer-project paths this package writes rules for, since it ships no `app/`,
    // no migrations and no `.sql` file of its own — and, for `.claude/run/**`, a representative
    // dispatch-time scratch path every consuming project gets once it installs this package.
    $corpus = array_merge(array_keys(packageTextFiles()), ruleScopingConsumerProjectPaths());
    $unmatched = [];

    // Without these the test passes vacuously the moment the corpus or the matcher degrades.
    expect($corpus)->toContain('src/Installer.php');
    expect($corpus)->toContain('app/Http/Controllers/OrderController.php');
    expect(ruleScopingGlobMatchesAny('app/Htpp/**/*.php', $corpus))->toBeFalse();
    expect(ruleScopingGlobMatchesAny('routes/*.php', ['routes/nested/api.php']))->toBeFalse();
    // A trailing `**` spans separators where a single `*` stops at one, and `?` matches exactly
    // one character that is not a separator. No glob the four rules declare reaches either
    // translation today, so without these the other half of the matcher is asserted by nothing.
    expect(ruleScopingGlobMatchesAny('src/**', ['src/Installer/Path.php']))->toBeTrue();
    expect(ruleScopingGlobMatchesAny('src/*', ['src/Installer/Path.php']))->toBeFalse();
    expect(ruleScopingGlobMatchesAny('src/Installer?.php', ['src/InstallerX.php']))->toBeTrue();
    expect(ruleScopingGlobMatchesAny('src/Installer?.php', ['src/InstallerXY.php']))->toBeFalse();

    foreach (ruleScopingExpectedGlobs() as $relativePath => $globs) {
        foreach ($globs as $glob) {
            if (!ruleScopingGlobMatchesAny($glob, $corpus)) {
                $unmatched[] = $relativePath . ' → ' . $glob;
            }
        }
    }

    expect($unmatched)->toBe([]);
});

test('a rule scoped to every PHP file still loads over the PHP this repository itself ships (issue #274)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $repositoryPaths = array_keys(packageTextFiles());

    expect($repositoryPaths)->toContain('src/Installer.php');

    foreach (['rules/laravel/laravel.md', 'rules/php/core-standards.md'] as $relativePath) {
        $globs = ruleScopingGlobs($packageDir . '/' . $relativePath);

        expect($globs)->toBe(['**/*.php']);
        expect(ruleScopingGlobMatchesAny($globs[0], $repositoryPaths))->toBeTrue();
    }
});

test('the four rules scoped in issue #274 keep byte-identical bodies below the frontmatter', function (): void {
    // Digests of everything after the closing `---`, taken from the files as they stood before
    // the scoping change. A mismatch means a normative sentence moved, which this change is not
    // allowed to do — it may only add frontmatter.
    // Re-baselined for the pekral/ai-olympus agent + namespace rename; no sentence moved.
    // `rules/sql/optimalize.md` carries one further re-baseline: issue #20 added the
    // **Deploy-safe schema changes** section, and `rules/php/core-standards.md` one more: issue #22
    // added the **Never generate a docblock that describes the logic** bullet to `## Documentation`.
    // `rules/php/core-standards.md` carries one more: the code-review rule set split into three
    // files to get under Claude Code's 150 000-character per-file limit, so the two coverage-gate
    // cross-references in this file now name `code-review/review-process.md`, the file that
    // carries that gate. Only the pointers moved; no sentence of this rule changed.
    // The pin is scoped to the issue #274 scoping change,
    // which was allowed to add frontmatter and nothing else — it is not a freeze on the rule
    // corpus, so a later assignment that deliberately edits a rule body re-baselines it here with
    // the reason, exactly as `rules/reports/general.md` did below.
    $packageDir = dirname(__DIR__, 2);
    $expectedBodyHashes = [
        // Re-baselined: the Minor tier is gone, so the CR Severity Rules drop their Minor-only list.
        // Nothing else in the file moved.
        'rules/api/general.md' => 'fbbbe696d17c6adead016197cc37505a33e728e162d40780d579d25e8d0a3bdf',
        // Re-baselined: the file gained a `## Collections` section — a sequence of collection
        // transformations is chained into one fluent pipeline instead of being reassigned
        // through a single variable. Nothing else in the file moved.
        // Re-baselined again: `## Testing` gained the one-line job counterpart to its
        // `Artisan::call()` sibling — a job under test is invoked through
        // `app()->call([$job, 'handle'])`, pointing at `rules/code-testing/general.md` *Jobs* for
        // the contract. Nothing else in the file moved.
        // Re-baselined: the file gained `## Time` (the configured zone is read from
        // `config('app.timezone')`, never from a literal or the ambient default), `## String
        // Emptiness Checks` gained the reason whitespace-only input must reach the same branch,
        // and `## Collections` dropped its `foreach` clause and gained the gating bullet saying a
        // `foreach` is never a finding. Nothing else in the file moved.
        // Re-baselined: `## Database and Eloquent` gained the reuse-first gate on query scopes —
        // a new scope is written only once the model, its traits, and its parents were searched
        // for one that already applies the same condition. Nothing else in the file moved.
        // Re-baselined: Controllers must return an explicit HTTP response instead of relying on
        // Laravel to implicitly normalize a domain value. The related Core Analysis bullet is
        // pinned by `agentic-vibes/ai-team` in `tests/language_rules.rs`.
        // Re-baselined: `## Testing` gained the ban on a real DNS lookup or raw network socket in a
        // test, with the fake bound in `tests/TestCase.php`. Nothing else in the file moved.
        // Re-baselined once more: the DNS bullet now names the seam an injectable seam class
        // dedicated to that capability, matching the per-capability wording in
        // `rules/code-testing/general.md`. Nothing else in the file moved.
        // Re-baselined: `## Queue and Jobs` gained the rule that every dispatched queue has a
        // consumer, the file gained `## Agent Tool Output (`laravel/pao`)`, `## Time` names the
        // manifest `timezone` as the zone that wins, and the exact-semantics exception in `## String
        // Emptiness Checks` is stated in the PR description instead of at the call site.
        // Re-baselined: the prompt audit removed history narration and stale references and resolved contradictions.
        // Re-baselined: *Database and Eloquent* points to the CR *N+1 queries* walk.
        // Re-baselined: a query condition applied in two or more places is a local scope on the model.
        // Re-baselined: *Carbon and Framework Helpers* reuses the classes the framework ships and states the reuse order.
        // Re-baselined: a growing table is walked from the last processed record, and a read-only loop takes the same choice as a writing one (issue #696).
        // Re-baselined: testing guidance now isolates synchronous external jobs and named storage disks (issue #904).
        // Re-baselined: the two testing bullets point to *External Calls* of the code-testing rule instead of restating it (#904 review round 1).
        // Re-baselined: *Migrations* points to the SQL naming and recovery sections and names the Laravel versions that have `Schema::hasForeignKey()` (#906).
        // Re-baselined: `Schema::hasForeignKey()` exists from Laravel 13.10, so 11.x, 12.x, and 13.0 to 13.9 check `getForeignKeys()` (#906 review round 1).
        'rules/laravel/laravel.md' => 'b0ed50cc3d9fd44ab026d3c5d39b3c9f58c29d2a65af7eccf3752b918606c072',
        // Re-baselined: the Minor bucket is retired, so the misleading-name gating no longer
        // hands a merely-less-descriptive name to a Minor default that no longer exists, and its
        // stratification citation now names the section that carries the default after the retired
        // walk was removed. Re-baselined once more: the >4-parameter rule's exemption list was an
        // absolute that could not accommodate a second category, so it now names exactly two —
        // the signature fixed outside the project, and the data carrier's own constructor, whose
        // prescribed fix was circular. `tests/Installer/DtoConstructorParamExemptionTest.php`
        // pins the new wording.
        // Re-baselined: `## Structure` gained the size ratchet — a file already over the
        // threshold must not gain net lines — and the file gained `## Time`, the
        // framework-agnostic half of the timezone contract. Nothing else in the file moved.
        // Re-baselined: `## Structure` gained the private-visibility rule for a method only its own
        // class calls, `## PHP Practices` gained the unnecessary-local-variable rule, `## Testing`
        // gained the ban on widening visibility for a test, and `## CR Severity Rules` gained their
        // severities. `tests/Installer/VisibilityAndLocalVariableRuleTest.php` pins the wording.
        // The same change states that a string or array callable needs first-class callable syntax
        // before its method turns private, and the reflection bullet in `## Testing` now forbids
        // reaching a private member, so the two Testing bullets no longer disagree.
        // Re-baselined: Documentation now retains comments only for type analysis, security or
        // operational context, and deliberately non-intuitive behaviour. The content policy is
        // pinned by `tests/Installer/SkillsContentTest.php`; the frontmatter scope is unchanged.
        // Re-baselined: Documentation now allows `@` annotations only — the *what* goes into
        // names, the *why* into the commit message and the PR description — `## Testing` drops the
        // optional AAA comments and points at the project's discovered coverage command, `## Time`
        // names the manifest `timezone`, `## Naming` requires English identifiers, and the Minor
        // tier is gone from the `mixed` severity and the misleading-name gating. `## CR Severity Rules`
        // gained the Moderate entry for a comment block carrying prose.
        // Re-baselined: `## Design Principles` gained *Do not create a class for simple logic that
        // does not repeat*, which keeps simple, non-repeated logic inline instead of in a new Action,
        // Service, DTO, Data Builder, Data Validator, helper, or trait.
        // Re-baselined: the prompt audit removed history narration and stale references and resolved contradictions.
        // Re-baselined: file and method size is never a code-review finding.
        // Re-baselined: an Action's constructor is the third exemption from the >4-parameter rule.
        // Re-baselined: *Structure* and *CR Severity Rules* — a subclass does not copy a parent method to change one step of it.
        // Re-baselined: comment removal is bounded to the lines the change writes (`rules/compound-engineering/general.md` *The assignment is the scope*).
        // Re-baselined: a data transformation moved out of an Enum goes to a Data Builder even when it is simple and has one caller.
        // Re-baselined: every coverage run goes through `run-gate.sh --exclusive` (issue #409).
        // Issue #678 moved the cited command assets. The rule body otherwise matches the previous revision.
        // Re-baselined: a command names a shipped script as `<skills>/_shared/<name>`, the installed copy (#749).
        // Re-baselined: every shipped `run-gate.sh --exclusive` text declares the resource it uses (#764).
        // Re-baselined: a command names a shipped script as `<commands>/_shared/<name>`, the installed copy (#755).
        'rules/php/core-standards.md' => '8e6f53e3133f6ba8411d445d24cac6e68365bac62f65a2017daf8d1c4480ffcf',
        // Re-baselined: `## Query Analysis` gained the connection and blast-radius statement a
        // review of a changed query makes, and the per-row exception is justified in the PR
        // description instead of a code comment. Nothing else in the file moved.
        // Re-baselined: the prompt audit removed history narration and stale references and resolved contradictions.
        // Re-baselined: the chunked-read example keeps its query inside an `OrderRepository` method.
        // Re-baselined: a DDL duration is measured on production or a production-size copy, or listed
        // as not verified — never estimated (`rules/general/general.md` *Verified statements only*).
        // Re-baselined: an agent never measures on production; a production-size copy or a person with production access supplies the value.
        // Re-baselined: *Index and Constraint Naming* gained the 64-character MySQL limit, *Deploy-safe schema changes* gained the in-place repair of a half-applied migration, and the file gained *Code Review Application* with the portable-name severities (#906).
        // Re-baselined: the forbidden recovery commands hold on the deploy target without a row condition, every index, unique key, and foreign key leaves the create closure, and the naming check gates one finding per violation (#906 review round 1).
        'rules/sql/optimalize.md' => 'd65f833b7f95d460a5b33c0cea6cfbcc288b2f97fe4d8dbc0fabf6f98a07df46',
    ];

    foreach ($expectedBodyHashes as $relativePath => $expectedHash) {
        expect(ruleBodyDigest($packageDir . '/' . $relativePath))->toBe($expectedHash);
    }
});

test('rules/jira/general.md sanctions no status change once the code review has started', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $content = (string) file_get_contents($packageDir . '/rules/jira/general.md');

    expect($content)->toContain('**No status change once the code review has started.**');
    expect($content)->toContain('An owned issue already in review keeps its status: the helper changes nothing and succeeds.');
    expect($content)->not->toContain('Undoing the owner\'s return');
    expect($content)->not->toContain('Reverting exception (3)');
});

test('every rule renamed in issue #277 keeps a byte-identical body below the frontmatter', function (): void {
    // Digests of everything after the closing `---`, taken from each file while it was still a
    // `.mdc`. Issue #277 was allowed to change the extension and the frontmatter keys and nothing
    // else, so a mismatch here means a normative sentence moved during the rename.
    // Re-baselined when the package moved to pekral/ai-olympus: the agent rename
    // (daidalos -> splinter, hefaistos -> donatello) and the PHP namespace rename
    // are the only edits these bodies carry. `rules/reports/general.md` carries one further
    // re-baseline: #11 deleted the skill whose report was the second half of the GitHub-PR English
    // exception, so that exception dropped back to a single one. `rules/code-review/general.md` and
    // `rules/laravel/architecture.md` carry the same kind of re-baseline for issue #20, which added
    // the **Deploy-safe schema changes** Core Analysis bullet and the **Action-to-Action
    // pass-through rule**; `rules/code-review/general.md` carries one more for issue #22, which
    // extended the issue #53 bullet with the declaration-level generated-docblock shapes.
    // `rules/code-testing/general.md` and `rules/php/core-standards.md` carry a re-baseline for the
    // quality-gate deferral, which moved the gate to the end of the work and retired the
    // "pre-push" vocabulary those sections used.
    // `rules/code-testing/general.md` carries one more, for the same three-way split: its coverage
    // cross-reference now names `code-review/review-process.md`. Only the pointer moved.
    // `rules/code-review/general.md` carries one further re-baseline for the project `CLAUDE.md`
    // gate, which added the *Project `CLAUDE.md` as an additional review input* section and then
    // bound its conflict-resolution rule by subject as well as severity, so a project convention can
    // never override a security finding that the S1-S3 carve-out protects at any severity.
    // `rules/code-review/general.md` carries one final re-baseline: the file passed the 150 000-
    // character limit Claude Code enforces per rule file, so the loader stopped loading it and the
    // whole code-review rule set went silently inactive. The fix split it into three files at its
    // own structural seams — `general.md`, `core-analysis.md`, `review-process.md` — and moved no
    // normative sentence: the bytes below the frontmatter of the three files, concatenated in that
    // order, read as the one file did but for a single line — the `Strict rule compliance`
    // cross-reference inside the Core Analysis walk-through, repointed at the file that now carries
    // that section. The digest here therefore covers only what stayed in
    // `general.md` plus the pointer section that names the other two.
    // `rules/code-review/general.md` carries one further re-baseline for the incremental review
    // scope: a pull request under a multi-round review was re-read from its first commit on every
    // round, so each later round re-derived findings an earlier one had already settled. The new
    // *Incremental Review Scope — Diff Since the Last Reviewed Revision* section scopes a later
    // round's detection to the diff since the revision the previous round reviewed, carries every
    // unsettled finding over unconditionally, and makes each finding declare whether it is a
    // regression of this revision or a pre-existing issue. The *Context Awareness* bullet that
    // already said "do not repeat already reported findings" gained the cross-reference that makes
    // it concrete; nothing else in the file moved.
    // `rules/code-review/general.md` carries one last re-baseline for the latency lens: the CR gained a
    // conditional trigger for `latency-critical-systems`, which reads the same hot-path lines the
    // *Bulk Data & Batch Processing (issue #223)* section already walks. That section's own Gating
    // paragraph now names the lens, states which dimension each owner keeps, and states that the two
    // divide the dimensions of a hot-path change rather than its lines — so the hand-over never
    // suppresses a budget or freshness finding no other owner raises. Nothing else in the file moved.
    // `rules/code-review/general.md` carries one more re-baseline: the blanket *Strict rule
    // compliance* walk is retired, so the two sentences that cited it as a live walk were repointed
    // and the severity stratification it defined moved into this file as *Default severity for a
    // rule violation* — surviving bullets still need a default when their own rule file declares
    // none. Nothing else in the file moved.
    // `rules/code-review/general.md` carries one more re-baseline: both refactoring sections of the
    // published review are retired, so the Two-Part output contract no longer lists them and the
    // late-iteration drop list no longer names them. Nothing else in the file moved.
    // `rules/code-review/general.md` carries one last re-baseline: the Minor bucket is retired, so
    // *Late-Iteration Report Scope* — a filter whose whole job was suppressing Minor findings and
    // the two now-retired refactoring sections — is replaced by *Minor findings are not detected*,
    // which keeps the one exception the package holds everywhere: a security-lens finding is
    // published at whatever severity its own scale assigns.
    // `rules/code-review/general.md` carries a final re-baseline from the merge-gate sweep: the two
    // sentences that spelled the convergence gate out as a count now cite the one place that
    // computes it, so the package holds exactly one definition of convergence.
    // `rules/reports/general.md` carries one re-baseline of its own: the bullet naming what falls
    // outside the English CR exception described `pr-summary`'s per-target field list (the four
    // GitHub fields, JIRA's reduced "only How to test" shape), and `pr-summary` now renders one
    // shape on every target. The bullet describes that shape instead, and states the consequence
    // this rule owns — headings and field labels are prose, so they are translated with the rest of
    // the comment. Nothing else in the file moved.
    // `rules/jira/general.md` carries one re-baseline of its own: the status-transition ban listed
    // two sanctioned exceptions, and the tracker phase invariant gained a third phase — ready to
    // merge, written when the code review converges — so the ban now lists three and names
    // `transition-to-ready-to-merge.sh`. The revert direction adds no fourth exception: moving back
    // to the review column is the second transition, run again. Nothing else in the file moved.
    // `rules/code-review/general.md` and `rules/jira/general.md` each carry one final re-baseline
    // from the same sweep's second pass: the JIRA rule still stated the phase-3 trigger in the
    // withdrawn `zero Critical and zero Moderate` words, so the package held two definitions of
    // convergence for one write, and the Two-Part output contract still routed direction-2 findings
    // to the retired strict rule compliance walk. Both now cite the section that survived; nothing
    // else in either file moved.
    // The pin is scoped to the issue #277 rename, which was allowed to change
    // the extension and the frontmatter keys and nothing else — it is not a freeze on the rule
    // corpus.
    $packageDir = dirname(__DIR__, 2);
    $expectedBodyHashes = [
        // Re-baselined: Action Rules gained the one-DTO-per-`__invoke()` cap and CR Severity
        // Rules its matching Moderate entry, so a use case carries one payload in one typed
        // carrier. Nothing else in the file moved.
        // ...and once more: the request now stops at the controller, so an Action `__invoke()`
        // takes neither an `Illuminate\Http\Request` nor a `FormRequest` — the input-side
        // mirror of the HTTP-response ban, at the same Critical severity.
        // ...and once more: `## Actions` now opens with the reuse-first gate, so a new Action is
        // written only after `app/Actions/**` was searched for one that already orchestrates the
        // same use case. Nothing else in the file moved.
        // Re-baselined: DTOs gained the `spatie/laravel-data` contract and the `readonly class`
        // fatal-error trap, Data Builders gained the exclusive-suffix and one-shape-per-builder
        // rules, Validation Rules (Traits) gained the `ValidationRules` suffix and the
        // parameterised-trait rule, and CR Severity Rules gained the matching entries.
        // Re-baselined: `## Model Services` now opens with the rule that an Action is the default
        // home for new logic, so a new Model Service is added only once a second flow needs the
        // same single-model operation, and CR Severity Rules gained the matching Moderate entry.
        // Re-baselined: `## Actions` now opens with the rule that an Action is the entry-point
        // contract, so an Action every non-test caller of which is another Action is a finding. The
        // two places that used to license Action-to-Action composition unconditionally now qualify
        // it to an Action an entry point also calls, and CR Severity Rules gained the entry.
        // Re-baselined: `## Data Validators` now states that a Data Validator returns `bool` or
        // throws and never returns data, and CR Severity Rules gained the matching Critical entry.
        // The old single-`validate()` restriction is replaced by named methods of those two shapes.
        // Re-baselined: `Resolver` joined the forbidden bare suffixes with the walk that routes each
        // of its responsibilities to a layer, the multitenancy bullet gained the manifest
        // `tenancy: database` case, `## Controllers and Other Entry Points` gained the rule that
        // only an entry point reads the authenticated user, CR Severity Rules gained the matching
        // Moderate entry, and the per-row exception is justified in the PR description only.
        // Re-baselined: the Action-pattern Critical, *Before you create an Action*, the Moderate
        // severities, and `## Exceptions` now keep simple logic that does not repeat inline instead
        // of in a new Action or another layer class, per `rules/php/core-standards.md`.
        // Re-baselined: the prompt audit removed history narration and stale references and resolved contradictions.
        // Re-baselined: all SQL query composition stays in the Repository; *Basic queries only* and the
        // Moderate finding on a feature-specific Repository method gave way to a finding on composition outside it.
        // Re-baselined: *Before you create an Action* searches every Action for repeated steps, and CR Severity Rules hands a repeated fragment to *Reuse Existing Logic*.
        // Re-baselined: an Enum carries no data transformation, and a Data Builder method is never `static`.
        // Re-baselined: an Enum may hold a dependency-free conversion over its own cases (issue #652).
        // Re-baselined: a raw-body pass-through endpoint may keep the generic `Illuminate\Http\Request` under four conditions (issue #653).
        'rules/laravel/architecture.md' => 'fc7ae75bd72a04efa9ecc8d0d4bdbec515d952e0feccee2ba31102d6db1aeb36',
        // Re-baselined: a modified `Scan` is re-justified in the PR description only, because a
        // PHP comment carries only `@` annotations. Nothing else in the file moved.
        // Re-baselined: the file gained `## Local Scopes on DynamoDB Models`.
        // Re-baselined: Tinker checks run against a local or test DynamoDB, never production, and never read `.env`.
        'rules/laravel/dynamodb.md' => 'e33fcc78eb5ba0cf0b5b5ce8fb6ada2cc9b92a517de7b4cccef522680ad13372',
        // Re-baselined: the prompt audit removed history narration and stale references and resolved contradictions.
        'rules/laravel/filament.md' => '51ae5a679770d117ce4ee0301f99d59a5f397c6d462b2d1383a1dc0563d8b675',
        // Re-baselined: the view-size exemption is stated in the PR description instead of the file
        // header, and the Minor tier of the layout-splitting severity rules is gone.
        // Re-baselined: the prompt audit removed history narration and stale references and resolved contradictions.
        // Re-baselined: a component never runs a direct Eloquent / `DB::` query; reads go through a Repository.
        'rules/laravel/livewire.md' => 'a578a55d64e7569067cd825993245900b7605dc9b3ad9c6d0921cccc82784654',
        'rules/laravel/queue-debouncing.md' => '4c774f289f7c4a01b7f19637858887ee00053497d412bb505c779147836b3d8b',
        // Re-baselined: a review-only run writes no missing test; the author of the changes writes it.
        // Re-baselined: every review comment carries a `Merge risk:` header line graded by `classify-risk.sh --merge-risk`.
        // Re-baselined: the agent-marker namespaces gain `analysis-plan`, the plan artifact `analyze-problem` publishes.
        // Re-baselined: the `Merge risk:` grade passes the assignment text to `classify-risk.sh --assignment`.
        // Re-baselined: a review-only run updates its comments in place instead of passing `--create`.
        // Re-baselined: a converged comment may carry `## Interactive testing` and `## Database report` from a parallel CR round.
        // Re-baselined: the orchestrator `splinter` is renamed to `krang`.
        // Re-baselined: the DRY check names each rule, searches it by its mechanics, opens the siblings, and publishes `## Reuse (DRY)`.
        // Re-baselined: the evidence sections are the one exception to the no-confirmation rule, and `Reuse (DRY):` without evidence reads `not verified`.
        // Re-baselined: the review floor gains item 4 (environment values, production), and the not-verified example names a person with replica access.
        // Re-baselined: every code-review report is a new comment published with `--create`, and it carries no line over from an earlier comment.
        // Re-baselined: on JIRA every `cr-comment` publish passes `--create`, and a retry identifies the comment of this run by the IDs recorded before the call.
        // Re-baselined: *Safety* and the header block name the settle step and the conditional `Settled points:` line (issue #330).
        // Re-baselined: the history exposure lens runs on every review of a public repository and joins the S1 source-lens test (issue #336).
        // Re-baselined: the marker family gains the `proposal-review` namespace (issue #368).
        // Re-baselined: a second, independent security view (`splinter`) runs in every round and merges into the one review (issue #379).
        // Re-baselined: the merge rules of the two views live in `rules/code-review/review-process.md`, and the rule points there (issue #379).
        // Re-baselined: the DRY check records an unestablished reason to change as *Not a duplicate* and raises nothing (issue #426).
        // Re-baselined: the answer to a reviewer's question takes its prose from `@skills/agent-voice/SKILL.md` instead of the writing rule (issue #432).
        // Re-baselined: a test that settles a review question runs through `run-gate.sh --exclusive` (issue #409).
        // Re-baselined: a later review round raises only new Critical findings and security findings, and a review covers four areas and nothing else (issue #455).
        // Re-baselined: a later round is an iteration of one review-and-fix loop, and the scripts record every reported finding and the reviewer alone applies the later-round rule (issue #455, review round 3).
        // Re-baselined: a GitHub review is one pull-request review whose body carries the hidden record (issue #522).
        // Re-baselined: the inline comment shape points to its template, and the baseline reads the newest trusted code-review report (issue #522, review round 1).
        // Re-baselined: the `Merge risk:` grade selects the merge path at the merge instead of being informational (issue #495).
        // Re-baselined: the project instruction sources are read through the default-branch ref that git alone resolves.
        // Re-baselined: the review gate reads the project manifest by git ref, and the accepted ref shape lives in `merge-exemptions.md` item 3.
        // Re-baselined: a name that an added or removed line of the change carries is the reviewed project's own text (issue #567).
        // Re-baselined: a run that only processes the owner's answers and lands no change publishes nothing (issue #575).
        // Re-baselined: the GitHub review body opens with a visible TL;DR of the inline findings and the CI result (issue #556).
        // Re-baselined: a round after a small delta runs only the lenses the delta can affect, and the security lenses read the whole PR diff in every round of `full` depth (issue #599).
        // Re-baselined: a round past the cap is never light, the light history scan keeps the whole PR range, and only krang's own `review depth:` line counts (issue #599, review round 1).
        // Re-baselined: every review range names the dispatched `<head SHA>`, never the symbolic `HEAD` of the tree the command runs in (issue #599, review round 2).
        // Re-baselined: the visible review body has one owner, `review-body.md`, and a review carries no code (issue #595).
        // Re-baselined: the code ban covers the published review outputs only, rules keep their code examples, and the entry of a
        // finding with no inline comment carries the author mention (issue #595, fix round 1).
        // Re-baselined: rebased onto #599, with restated sentences tightened so the file stays under its size limit (issue #595).
        // Re-baselined: a GitHub review posts no inline comment; every finding is an entry of the Actionable comments block,
        // and the `cr-inline` marker stays for the threads of an earlier release (operator request, release 0.5.2).
        // Re-baselined: the parts only some review runs need moved verbatim into five on-demand companions, and a pointer names
        // each one where it used to sit (issue #607).
        // Re-baselined: the operator-line pointer keeps the section's original name (issue #607, review round 1).
        // Re-baselined: a walkthrough that could not run for want of an environment is not reported, a JIRA comment
        // leaves out the criteria section when the assignment states none, and the review summary holds 500 characters.
        // Re-baselined: the prompt audit of 2026-11-18 rewrote migration-relative phrasing ("no longer", "used to") as present-tense statements.
        // Re-baselined: a fence outside a list item stays open until its closing line, whatever the indent of its lines, and a fence in a list item is bound by a stack of item offsets (issue #589).
        // Re-baselined: an Actionable comments entry may carry the suggested code of its finding, the one code a review shows (issue #654).
        // Re-baselined: the marker family names the `pr-body-overflow` namespace, the upserted pull-request body overflow comment (issue #662).
        // Re-baselined: the Exclusion Gate sees only the Moderate findings that the findings verification kept.
        // Re-baselined: *Bulk Data & Batch Processing* gains a fourth check, in-memory work that grows faster than the data (issue #680).
        // Re-baselined: the offset-paging check also covers a growing set that the loop only reads, and the gating gives that call to this section alone (issue #696).
        // Re-baselined: a project that switched interactive testing off gets the one switched-off sentence in the review (issue #666).
        // Re-baselined: floor item 1 of *Conflict resolution* points at its one exception, the switched-off walkthrough (issue #666).
        // Re-baselined: a review that the session wrote itself because the project forbids helper agents says so in its header (issue #667).
        // Re-baselined: a known point is shown and never counted in the merge verdict, and the visible review lists it in its own block (issue #682).
        // Re-baselined: the strictest security gate names a security known point as the one case that is no finding (issue #682).
        // Re-baselined: the rebase onto master keeps the known-point sentences beside the changes of issue #709.
        // Re-baselined for the verified security decisions and separate blocker counts (#711).
        // Issue #678 moved the cited command assets. The rule body otherwise matches the previous revision.
        // Re-baselined: the rebase onto master keeps the known-point sentences beside the changes of issue #712.
        // #712 changes the JIRA review shape and screenshot boundaries.
        // #712: a JIRA summary is machine output by its marker, and the retired byline stays recognised when read.
        // Re-baselined: the merge risk command takes the exact base and head, so a focused tooling scope fails closed (#676).
        // Re-baselined: a focused tooling review carries the `Focused scope:` header line that the merge gate reads (#676).
        // Re-baselined: the focused scope line is the canonical form, and the merge gate reads the record through `cr-header.sh --focused-marker` (#676).
        // Re-baselined: a command names a shipped script as `<skills>/_shared/<name>`, the installed copy (#749).
        // Re-baselined: every shipped `run-gate.sh --exclusive` text declares the resource it uses (#764).
        // Re-baselined: a command names a shipped script as `<commands>/_shared/<name>`, the installed copy (#755).
        // Re-baselined: the `Review scope:` line has a carry form, and a carried record is never the security proof of a review-only run (#738).
        // Re-baselined: the focused tooling merge mode lives in `commands/_shared/orchestration/leonardo-analysis-modes.inc` (#763).
        // Re-baselined: the header has a `Gate basis:` line for a gate that green CI on the head carried (#759).
        // Re-baselined: the merge-risk grade reads the diff only, and the line renders the `merge-risk-segments=` value verbatim.
        // Re-baselined: the GitHub review opens with a summary paragraph, lists no covered finding, and mentions the author on each finding to fix (#823).
        // #794 replaces only the published-code rule with the executed proof and assignment-deferral contract.
        // The functional review names the source and evidence for effective requirements from comments.
        // The review delegates assignment decisions, including relayed Jira notes, to their owning rules.
        // A verified external fix is reported separately from actionable findings and can block merge pending integration.
        // Jira relays explicit operator decisions through a dedicated marker (#870).
        // Re-baselined: browser-scenario exceptions now remain visible only after the
        // round binds the exact observed scenario report to its rendered review record.
        // Re-baselined: publication of the verified review moves to April.
        // Re-baselined: a stacked pull request takes its round-1 range and fingerprint from the tip of its own base branch (#911).
        // Re-baselined: the executed reproducer runs before the consolidation and copies its assertion verbatim from the failing output.
        // Re-baselined: the companion pointer names *A finding discussed after the previous report is not reported again*.
        // #929 makes an immutable artifact the primary technical destination.
        // Re-baselined: only an environment limitation qualifies, with the tester's evidence and Krang's own check.
        // Re-baselined: logging that no local or test environment shows is not reported.
        // Re-baselined: the machine-output note on a JIRA CR summary points at `@rules/compound-engineering/tracker.md` instead of repeating it (#947).
        // Re-baselined: background and rationale without a requirement are gone from the rule (#949).
        'rules/code-review/general.md' => 'a5465973b925c9f5043212654b7fbcba8fbd152f5501a07a909913f5c590b58e',
        // Re-baselined: `## Jobs` gained the preferred invocation for a job's own test —
        // `app()->call([$job, 'handle'])`, so the container resolves the `handle()` dependencies
        // and the test builds no double just to satisfy the signature. Nothing else in the file
        // moved; the sibling *assert the dispatch, never the payload* bullet is untouched.
        // Re-baselined: `## Testing Rules` gained the one-line pointer to the ban on widening
        // visibility for a test in `rules/php/core-standards.md`. Nothing else in the file moved.
        // Re-baselined: E2E behaviour evidence is preferred, and an isolated test requires a
        // prior failure inventory. `tests/Installer/SkillsContentTest.php` pins the new policy.
        // Re-baselined: `## External Calls` replaced "Avoid DNS lookups in tests." with the
        // no-network-below-HTTP contract — the named functions, the injectable seam faked by the
        // base test case, and the Critical CR severity. Nothing else in the file moved.
        // Re-baselined once more: the seam bullet now states one seam per capability, and a new
        // bullet exempts the seam's own delegation line from Coverage — it is a single call to the
        // native function with no logic, excluded via `@codeCoverageIgnore` or covered only in the
        // isolated integration group. Nothing else in the file moved.
        // Re-baselined: the file gained `## Acceptance-Criteria Test Contract` — every criterion has
        // a test, every test proves a criterion, coverage comes from those tests, and the code is the
        // simplest design that meets the criteria. `CodeTestingContentTest.php` pins it.
        // Re-baselined: coverage and gate discovery point to the manifest-first order in
        // `skills/resolve-issue/references/quality-gates.md`, the gate run is attributed to
        // Finalization or the merge, and AAA phases are separated by blank lines, never comments.
        // Re-baselined: *Flaky Test Prevention* points a flaky test outside the diff and the
        // assignment to the leave-alone section in `skills/resolve-issue/references/quality-gates.md`.
        // Re-baselined: the prompt audit removed history narration and stale references and resolved contradictions.
        // Re-baselined: *Data Handling* requires test data to be inserted in one batch whenever possible and names the cases where a batch fails.
        // Re-baselined: *Flaky Test Prevention* keeps a date test correct across a daylight saving transition and names the manifest zone as the winner over the application config zone.
        // Re-baselined: the affected tests run through `run-gate.sh --exclusive` (issue #409).
        // Issue #678 moved the cited command assets. The rule body otherwise matches the previous revision.
        // Re-baselined: every shipped `run-gate.sh --exclusive` text declares the resource it uses (#764).
        // Re-baselined: a command names a shipped script as `<commands>/_shared/<name>`, the installed copy (#755).
        // Re-baselined: External Calls gained exact fakes, failure-path, status, and coverage guidance (issue #904).
        // Re-baselined: the sync-queue advice names the external-call exception, and the job and factory bullets point to *Jobs* (#904 review round 1).
        'rules/code-testing/general.md' => '62431a064186bc5d3cc7a84fe0686729b1284e029780effc36b82fbb4478eec6',
        // Re-baselined: the JIRA publisher now updates the comment it already owns. It appends the
        // visible marker line `_cr-comment:actor=<acli-email>_`, converts the source to ADF, and
        // applies that ADF to the existing marker-carrying comment, creating one only when none
        // exists. The ADF-only write path and the self-assignment rule are unchanged.
        // Re-baselined: a failed helper with no JIRA MCP tool in the session now stops as blocked,
        // quoting the helper's stderr verbatim instead of paraphrasing a cause.
        // Re-baselined: comments are read through the loaders, whose body is rendered from the
        // view ADF, and a comment is deleted only through `~/.local/bin/ai-team delete-comment <skills> -- jira`.
        // Re-baselined: an issue carries one comment per actor holding the final result, a retry
        // goes through the helper again, and a JIRA MCP fallback updates that comment instead of
        // adding a second one. Nothing else in the file moved.
        // Re-baselined: the In Progress helper also returns an issue from review to In Progress
        // for the owner who resumes work on the code, and never returns a finished issue.
        // Re-baselined once more: the review-phase and finished detections are now synonym-aware
        // and cover Ready to Merge, `Canceled`, and `Merged` (issue #154); exception (1) in the
        // status-transition ban now names the owner's return from review explicitly, split into a
        // numbered sub-list to stay under the 800-character line bound.
        // Re-baselined again (issue #154, round 2): the package owner corrected the criterion —
        // Ready to Merge already means an approved review sits behind the issue, so it is never
        // returned to In Progress by anyone; only a Code Review status returns, and only for its
        // owner. The finished list also gained `Hotovo`, a status containing `deploy`, and
        // `Testování`/`testovani`. The reverting sentence now names exception (2), not (1).
        // Re-baselined again (issue #156): the JIRA MCP fallback TL;DR now states that it still
        // carries the `cr-comment:actor=` marker, per `@rules/compound-engineering/tracker.md`
        // *Every agent write to a tracker carries a marker* — it no longer says the fallback
        // "carries none".
        // Re-baselined once more (issue #156, round 2): the generic "helper that fails" fallback
        // bullet now also states that its JIRA MCP payload carries the marker line, an agent
        // marker per `@rules/code-review/general.md` *Authorship trust*.
        // Re-baselined once more (issue #156, round 4): the marker rule it cites is renamed to
        // *Every comment an agent publishes on GitHub or JIRA carries a marker*, and the generic
        // fallback bullet names the no-e-mail case, where the MCP fallback cannot compute the
        // digest either and the run stops as blocked.
        // Re-baselined: the file gained `## Issue Description Format` — an issue description reaches
        // JIRA as ADF converted by `wiki-to-adf`, never as raw Wiki Markup.
        // Re-baselined: a review-only run (`/report-code-review`) passes `--create`, so each run creates its own comment.
        // Re-baselined: the JIRA helper publishes into a named marker namespace, so one issue keeps
        // one comment per actor and marker namespace. Its MCP fallback carries the caller's namespace,
        // and a duplicate outside `cr-comment` stays for a human.
        // Re-baselined: the deferral boundary is the cap round of `review.max-iterations`, not a fixed round 3 (issue #225).
        // Re-baselined: a review-only run updates its comment in place instead of passing `--create`.
        // Re-baselined: two sanctioned transitions; no status change once the code review has started.
        // Re-baselined: a code-review report is a new comment on every run (`--create`); every other namespace keeps one comment per actor.
        // Re-baselined: every other publish in the JIRA `cr-comment` namespace passes `--create` too, and a retry references the one identity rule.
        // Re-baselined: the new `## Attachments` section and its `## Code Review Application` entries.
        // Re-baselined: *Attachments* fetches a referenced attachment on its own, into a new folder read
        // only through its manifest, never executes `attachmentsFetch`, and reports a failed fetch with
        // the printed setup step; `## Code Review Application` gained the matching entry (issue #640).
        // Re-baselined: the fetch takes the loader's `key` of the assigned issue, creates its folder below the
        // physical toplevel after the symbolic-link check, and audits the site host (issue #640, review round 1).
        // Re-baselined: a third sanctioned transition, to the ready-to-deploy status on the operator's own word,
        // through `~/.local/bin/ai-team jira-transition ready-to-deploy <skills>`, with its deny list and the re-read of the resolution (issue #688).
        // Re-baselined: the sentence on the duties of every transition helper takes singular verbs (issue #688, review round 1).
        // Re-baselined: the original run binds screenshot publication and operator edits to the public API (#712).
        // Re-baselined: *Issue Description Format* points an assignment to the JIRA shape and a rewrite to
        // `~/.local/bin/ai-team jira-rewrite <skills>`, never a raw `acli jira workitem edit` (issue #713).
        // Issue #678 moved the cited command assets. The rule body otherwise matches the previous revision.
        // Re-baselined: a CR summary is known by its shape and its final marker block, not by a byline (#712).
        // Re-baselined: a command names a shipped script as `<skills>/_shared/<name>`, the installed copy (#749).
        // Re-baselined: a command names a shipped script as `<commands>/_shared/<name>`, the installed copy (#755).
        // The pre-review conflict handoff adds the guarded waiting-for-author transition.
        // Re-baselined: the CR publisher uploads the verified marked whole page, not a crop (#921).
        // Re-baselined: ai-team now projects comments from the same ADF-aware Jira loader.
        // Jira document preparation and the four authorized transitions use ai-team with the installed skills directory.
        'rules/jira/general.md' => '86f34d94e4771580cbc7ba49df1ba5e2131282b0fb2550b2747ad69c52377a8f',
        // Re-baselined: the prompt audit removed history narration and stale references and resolved contradictions.
        'rules/php/dependency-selection.md' => 'ecfcb332242c0faad4dc895124ca7ead1f24ccb120cc98c1bff65d8765de72fa',
        // Re-baselined: the review stopped walking commit history, so the two commit-history
        // steps of the Test Coverage Contract became authoring guidance and the rule now states
        // what that costs — the proof that behaviour was preserved across a refactor.
        // Re-baselined: step 3 *Introduce the Action pattern* now keeps simple logic that does not
        // repeat in the entry point, per `rules/php/core-standards.md` Design Principles.
        // Re-baselined: the prompt audit removed history narration and stale references and resolved contradictions.
        // Re-baselined: *Behaviour stays identical — bugs included* — a refactoring-only change keeps every
        // behaviour, bugs included, and files every discrepancy it finds as a follow-up issue (issue #175).
        // Re-baselined: the behaviour-change bullet carries its gating, one finding per behaviour change (issue #175).
        // Re-baselined: behaviour preservation is the primary check of a refactoring-only review, and a
        // behaviour change in it is a Moderate finding instead of a Critical one.
        // Re-baselined: the deferral boundary is the cap round of `review.max-iterations`, not a fixed round 3 (issue #225).
        // Re-baselined: the pre-existing problems of a mixed assignment follow `rules/compound-engineering/general.md` *The assignment is the scope*.
        // Re-baselined: the prompt audit of 2026-11-18 rewrote migration-relative phrasing ("no longer", "used to") as present-tense statements.
        // Issue #678 moved the cited command assets. The rule body otherwise matches the previous revision.
        // Re-baselined: every shipped `run-gate.sh --exclusive` text declares the resource it uses (#764).
        // Re-baselined: a command names a shipped script as `<commands>/_shared/<name>`, the installed copy (#755).
        // Re-baselined: from the cap round on the orchestrator decides, so a behaviour change is never judged outside the assignment either (#754).
        'rules/refactoring/general.md' => 'c1ed35b301cee5dec8a85ac1ea2ba3a0eed037ee09f1621f35e236c86166f1ce',
        // Re-baselined: the file gained `## A JIRA comment is written for a non-technical
        // reader` — the banned-content list, its two exceptions, the 3 000-character cap, and
        // the sentence naming the pull-request comment as where the technical evidence moves
        // to. The language rule above it is unchanged apart from the JIRA section order.
        // Re-baselined: the manifest's `language.github` fixes the language of every GitHub report,
        // the technical CR comment included; JIRA and Bugsnag keep the assignment language. The
        // severity vocabulary lost `Minor`.
        // Re-baselined: a review-only run (`/report-code-review`) replaces *How to test* with *Review findings*.
        // Re-baselined: a JIRA comment renders one shape on every run — status line, *Acceptance criteria*,
        // *Review findings*, *What changed* — with each open question inside the bullet it concerns, and no *How to test*.
        // Re-baselined: the JIRA shape gains *Impact after deployment* after *What changed*, and the length cap
        // shortens *What changed* first, then merges *Impact after deployment* bullets.
        // Re-baselined: a JIRA comment may link related tracker items and product documentation articles.
        // Re-baselined: with no language signal, the footer says the assignment language was not verified
        // instead of stating an assumption (`rules/general/general.md` *Verified statements only*).
        // Re-baselined: the prose of a report takes the voice of `@skills/agent-voice/SKILL.md` (issue #432);
        // every marker, heading, field, finding identifier, severity label, and link this rule requires stays.
        // Re-baselined: the scope clarification hands the sentence shape of a report to the voice, and the
        // length limits stay with this rule (issue #432, review round 1).
        // Re-baselined: the review-only section retells only the points of the review that must be resolved (issue #455).
        // Re-baselined: every tracker output is rendered from a template (issue #499).
        // Re-baselined: the GitHub code review is one pull-request review with a hidden record (issue #522).
        // Re-baselined: the JIRA length note points to the pull-request length limit instead of saying the description has no cap (PR #524).
        // Re-baselined: the GitHub exception names the visible body of `review-body.md` instead of the visible lines (issue #595).
        // Re-baselined: the GitHub exception names the visible body with its Actionable comments and no inline comment (release 0.5.2).
        // Re-baselined: a JIRA comment has no status line, renders *Acceptance criteria* only for explicit criteria,
        // and writes *What changed* and *Impact after deployment* as a TL;DR each.
        // Re-baselined: the prose of a tracker report goes through `unslop` before the publish.
        // Issue #678 moved the cited command assets. The rule body otherwise matches the previous revision.
        // #712 changes the JIRA review shape and screenshot boundaries.
        // Re-baselined: exception 2 keeps the line under the findings heading that links the whole change (#712 review round 1).
        // Re-baselined: a command names a shipped script as `<commands>/_shared/<name>`, the installed copy (#755).
        // Re-baselined: the code-review summary on JIRA has a 4 500-character cap and shows severity only by icon and colour (#823).
        // Re-baselined: the GitHub review-only comment is technical English output as a whole (#823).
        // Re-baselined: published comments open with the summary content and no summary label.
        // Re-baselined: published Jira reviews move scenarios into findings and pending interactive work.
        'rules/reports/general.md' => 'edb441b3e632edc1a6e9844e6beb3019a01d4b2e31e4ef295a6baca4d6b8d57f',
    ];

    foreach ($expectedBodyHashes as $relativePath => $expectedHash) {
        expect(ruleBodyDigest($packageDir . '/' . $relativePath))->toBe($expectedHash);
    }
});

test('no rule declares the empty `paths: []` list the loader reads as always-on (issue #45)', function (): void {
    // Measured in a live session: a rule with `paths: []` is present in the system prompt from the
    // first turn, exactly like a rule with no `paths:` key, while a rule with a real glob is absent
    // until the session touches a matching file. The empty list is therefore always-on wearing
    // path-scoping's spelling — the one state that reads as a third option and is not one.
    $packageDir = dirname(__DIR__, 2);
    $ruleFiles = ruleTreeFiles();
    $violations = [];

    foreach ($ruleFiles as $relativePath) {
        $frontmatter = ruleExtensionFrontmatter($packageDir . '/' . $relativePath);

        if (str_contains($frontmatter, 'paths: []')) {
            $violations[] = $relativePath . ': declares `paths: []`, which loads it into every session rather than none';
        }
    }

    // Without this the walk could stop finding rules and the assertion would pass vacuously.
    expect($ruleFiles)->toContain('rules/security/general.md');
    expect($violations)->toBe([]);
});

test('every rule declares exactly one of the two scopes the loader has (issue #45)', function (): void {
    // No key means "load everywhere" and a `paths:` list means "load when a file matches". A rule
    // that omits the key without being claimed as always-on is loading everywhere unnoticed, and a
    // rule claimed as always-on while carrying a key is not always-on at all.
    $packageDir = dirname(__DIR__, 2);
    $alwaysOn = ruleExtensionAlwaysOnFiles();
    $violations = [];

    foreach (ruleTreeFiles() as $relativePath) {
        $declaresPaths = preg_match('/^paths:/m', ruleExtensionFrontmatter($packageDir . '/' . $relativePath)) === 1;
        $claimedAlwaysOn = in_array($relativePath, $alwaysOn, strict: true);

        if ($declaresPaths === $claimedAlwaysOn) {
            $violations[] = $relativePath . ($declaresPaths
                ? ': is claimed always-on yet declares a `paths:` list'
                : ': declares no `paths:` key, so it loads everywhere, yet is not claimed always-on');
        }
    }

    expect($violations)->toBe([]);
    expect($alwaysOn)->toHaveCount(3);
    expect(array_intersect($alwaysOn, array_keys(ruleScopingExpectedGlobs())))->toBe([]);
});

test('the two rules issue #45 scoped carry the globs that name their trigger', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $testing = ruleExtensionFrontmatter($packageDir . '/rules/code-testing/general.md');
    $dependency = ruleExtensionFrontmatter($packageDir . '/rules/php/dependency-selection.md');

    expect($testing)->toContain('  - "tests/**"');
    expect($testing)->toContain('  - "**/*Test.php"');
    expect($dependency)->toContain('  - "composer.json"');
    expect($dependency)->toContain('  - "**/composer.json"');
    expect(ruleScopingGlobsAddedByIssue45())->toHaveCount(2);
});

test('a rule scoped to a narrow glob is still reached by an explicit reference (issue #45)', function (): void {
    // `tests/**` and `composer.json` do not match every session that needs these two rules, so the
    // explicit `@rules/…` references are what carry them into a run the glob misses. A rule that
    // loses its last reference is silenced exactly as completely as a glob that matches nothing,
    // and nothing else in the build would say so.
    $walked = packageTextFiles();
    $unreferenced = [];

    foreach (array_keys(ruleScopingGlobsAddedByIssue45()) as $relativePath) {
        $referencingFiles = array_filter(
            $walked,
            static fn (string $contents, string $file): bool => $file !== $relativePath
                && str_contains($contents, '@' . $relativePath),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($referencingFiles === []) {
            $unreferenced[] = $relativePath;
        }
    }

    expect($walked)->toHaveKey('skills/code-review/SKILL.md');
    expect($unreferenced)->toBe([]);
});

test('a rule scoped in issue #274, #275 or #277 is no longer claimed as always-on', function (): void {
    $alwaysOn = ruleExtensionAlwaysOnFiles();

    expect($alwaysOn)->toBe([
        'rules/general/general.md',
        'rules/writing/general.md',
        'rules/security/general.md',
    ]);

    foreach (array_keys(ruleScopingExpectedGlobs()) as $relativePath) {
        expect($alwaysOn)->not->toContain($relativePath);
    }
});

test('every rule the instruction-budget fix scoped to its own path is named by a skill or an agent', function (): void {
    // A rule scoped to its own installed path attaches only when an agent reads that path, and an
    // agent reads it only because a skill or an agent names it. A rule that loses its last
    // `@rules/…` reference in `skills/` or `agents/` is therefore never loaded again, and nothing
    // else in the build would say so. Rule files naming each other do not count: no rule reaches an
    // agent on its own any more once all of them are on demand.
    $walked = packageTextFiles();
    $unreferenced = [];

    foreach (array_keys(ruleScopingGlobsAddedByTotalBudget()) as $relativePath) {
        $referencingFiles = array_filter(
            $walked,
            static fn (string $contents, string $file): bool => preg_match('#^(skills|agents)/#', $file) === 1
                && str_contains($contents, '@' . $relativePath),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($referencingFiles === []) {
            $unreferenced[] = $relativePath;
        }
    }

    expect($walked)->toHaveKey('skills/code-review/SKILL.md');
    expect($unreferenced)->toBe([]);
});

test('the startup rule directs active workflows to the scoped rules', function (): void {
    $startup = packageSource('rules/general/general.md');

    expect($startup)->toContain('Read and apply `@rules/compound-engineering/general.md` before implementing or reviewing an assignment')
        ->toContain('delegating work, or working with project memory')
        ->toContain('Read and apply `@rules/git/general.md` before applying branch policy or changing Git state')
        ->toContain('Read and apply `@rules/git/pull-requests.md` before operating on a pull request')
        ->toContain('Never push directly to the default branch.')
        ->toContain(
            'Before running builds, tests, dependency installs, or other heavy project commands, '
            . 'apply the gate placement and shared resource locks in `@rules/git/general.md`.',
        );
});

test('the compound-engineering rule points every tracker run at its on-demand sibling', function (): void {
    // The tracker workflow moved out of the always-on file to keep the total budget; the pointer is
    // what still tells a run that never touches `.claude/run/` that the file exists and applies.
    $packageDir = dirname(__DIR__, 2);
    $general = (string) file_get_contents($packageDir . '/rules/compound-engineering/general.md');
    $tracker = (string) file_get_contents($packageDir . '/rules/compound-engineering/tracker.md');

    expect($general)->toContain('## Tracker workflow — the companion file');
    expect($general)->toContain('reads and applies `@rules/compound-engineering/tracker.md` first');
    expect($general)->not->toContain('## Claim a tracker issue before working on it');

    foreach ([
        '## Analyze every comment before you act on a tracker assignment',
        '## Fix the cause first, then repair the data it already wrote',
        '## Claim a tracker issue before working on it',
        '## Tracker status tracks the phase of work',
        '## Every pull request links back to its tracker issue',
        '## File deferred points as follow-up tracker issues',
        '## Label tracker issues, and keep the labels true',
    ] as $heading) {
        expect($tracker)->toContain($heading);
        expect($general)->toContain('*' . substr($heading, 3) . '*');
    }
});

test('the always-on rules point at every section the second budget pass moved on demand', function (): void {
    // Each pointer is what still tells a session that never read the on-demand file that it exists
    // and applies. Losing one silences the moved sections exactly as deleting them would.
    $packageDir = dirname(__DIR__, 2);
    $read = static fn (string $path): string => (string) file_get_contents($packageDir . '/' . $path);

    $git = $read('rules/git/general.md');
    $pullRequests = $read('rules/git/pull-requests.md');
    expect($git)->toContain('reads and applies `@rules/git/pull-requests.md` first');

    foreach (['## Issue Linking', '## Pull Requests', '## PR Lifecycle', '## Merging'] as $heading) {
        expect($pullRequests)->toContain("\n" . $heading . "\n");
        expect($git)->not->toContain("\n" . $heading . "\n");
    }

    $compound = $read('rules/compound-engineering/general.md');
    expect($compound)->toContain('reads and applies `@rules/compound-engineering/memory.md` first');
    expect($compound)->not->toContain('## Compound Memory (per project)');
    expect($read('rules/compound-engineering/memory.md'))->toContain('## Compound Memory (per project)');

    expect($read('rules/writing/general.md'))->toContain('reads and applies `@rules/reports/general.md` first');
});
