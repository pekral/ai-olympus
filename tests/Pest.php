<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

// A fixture can change HOME without changing the location of the installed executable.
define('TEST_AI_TEAM_BINARY', (getenv('HOME') !== false && getenv('HOME') !== '' ? getenv('HOME') : getenv('USERPROFILE')) . '/.local/bin/ai-team');

define('TEST_AI_POLICY_BINARY', dirname(TEST_AI_TEAM_BINARY) . '/ai-agent-policy');
define('TEST_AI_ROUTER_BINARY', dirname(TEST_AI_TEAM_BINARY, 2) . '/share/ai-olympus/bin/ai-agent-router');

function installerEnsureDirectory(string $directory): void
{
    if (is_dir($directory)) {
        return;
    }

    mkdir($directory, 0777, recursive: true);
}

function installerCreateProjectRoot(): string
{
    $root = sys_get_temp_dir() . '/ai-olympus-' . bin2hex(random_bytes(4));
    installerEnsureDirectory($root);
    file_put_contents($root . '/composer.json', '{}');

    return $root;
}

function installerWriteFile(string $path, string $content): void
{
    $directory = dirname($path);
    installerEnsureDirectory($directory);
    file_put_contents($path, $content);
}

function installerRemoveDirectory(string $directory): void
{
    if (is_file($directory)) {
        unlink($directory);

        return;
    }

    if (!is_dir($directory)) {
        return;
    }

    /** @var \RecursiveIteratorIterator<\RecursiveDirectoryIterator> $iterator */
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $fileInfo) {
        if ($fileInfo instanceof SplFileInfo) {
            installerRemoveFileSystemEntry($fileInfo);
        }
    }

    rmdir($directory);
}

/**
 * A symlink must be checked before isDir() — isDir() follows the link and would route a
 * directory symlink into rmdir(), which POSIX refuses ("Not a directory") since the link itself,
 * not a directory, sits at that path. unlink() removes the link entry only, never whatever it
 * points to (PR #150 CR fix — a test fixture creating a directory symlink surfaced this).
 */
function installerRemoveFileSystemEntry(SplFileInfo $fileInfo): void
{
    if ($fileInfo->isLink() || !$fileInfo->isDir()) {
        unlink($fileInfo->getPathname());

        return;
    }

    rmdir($fileInfo->getPathname());
}

/**
 * Returns `skill directory => raw front-matter description` for every shipped skill.
 * `_shared/` carries no SKILL.md and is therefore not a skill.
 *
 * @return array<string, string>
 */
function skillFrontMatterDescriptions(): array
{
    $skillsDir = __DIR__ . '/../skills';
    $entries = scandir($skillsDir);
    assert($entries !== false);
    $descriptions = [];

    foreach ($entries as $entry) {
        $file = $skillsDir . '/' . $entry . '/SKILL.md';

        if ($entry === '.' || $entry === '..' || !is_file($file)) {
            continue;
        }

        $source = (string) file_get_contents($file);

        if (preg_match('/^---\n(.*?)\n---\n/s', $source, $frontMatter) !== 1) {
            continue;
        }

        if (preg_match('/^description:\s*(.*?)(?=\n[a-z_]+:|\z)/ms', $frontMatter[1], $match) !== 1) {
            continue;
        }

        $descriptions[$entry] = (string) preg_replace('/\s+/', ' ', trim($match[1]));
    }

    return $descriptions;
}

/**
 * Derives the one-line catalog description from a skill's own front-matter: drop the
 * `Use when` prefix so the column reads as a statement, then keep only the summary that
 * precedes the detail list (an em dash), the alternative trigger (`, or when`), or the
 * end of the first sentence. Nothing is added — the output is always a substring of the
 * declared description, which is what makes "no invented capabilities" checkable.
 */
function skillCatalogDescription(string $frontMatterDescription): string
{
    $line = trim(trim(trim($frontMatterDescription), '"'));
    $line = (string) preg_replace('/^Use when\s+/i', '', $line);
    $line = rtrim(skillCatalogSummary($line), ' .,;:');

    return str_replace('|', '\|', skillCatalogCapitalise($line));
}

/**
 * Keeps only the summary that precedes the detail list, the alternative trigger, or the first sentence end.
 */
function skillCatalogSummary(string $line): string
{
    foreach ([' — ', ', or when '] as $cut) {
        $position = strpos($line, $cut);

        if ($position !== false && $position > 0) {
            $line = substr($line, 0, $position);
        }
    }

    if (preg_match('/\.\s+(?=[A-Z])/', $line, $sentence, PREG_OFFSET_CAPTURE) !== 1) {
        return $line;
    }

    return substr($line, 0, $sentence[0][1]);
}

/**
 * Leaves a leading path or identifier (`docs/memory/PROJECT_MEMORY.md`) in its own casing.
 */
function skillCatalogCapitalise(string $line): string
{
    $firstWord = strtok($line, ' ');

    if ($line === '' || !ctype_alpha($line[0]) || !is_string($firstWord)) {
        return $line;
    }

    return strpbrk($firstWord, '/.-') === false ? ucfirst($line) : $line;
}

/**
 * Returns every test file in this suite as `relative path => source`, so a rule can be
 * enforced against the suite itself rather than only documented.
 *
 * @return array<string, string>
 */
function codeTestingSuiteFiles(): array
{
    // This file lives in the suite root, so __DIR__ is the canonical tests/ path — no
    // `/../` segment that a str_replace prefix strip would then fail to match.
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS));
    $files = [];

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $files['tests/' . ltrim(substr($file->getPathname(), strlen(__DIR__)), '/')] = (string) file_get_contents($file->getPathname());
    }

    return $files;
}

/**
 * Splits a Pest file into `test name => body`. Top-level `test(` / `it(` calls start at
 * column zero, so the next one is the reliable end of the previous body.
 *
 * @return array<string, string>
 */
function codeTestingTestBlocks(string $source): array
{
    $parts = preg_split('/^(?=(?:test|it)\()/m', $source);

    if ($parts === false) {
        return [];
    }

    $blocks = [];

    foreach ($parts as $part) {
        if (preg_match('/^(?:test|it)\(\s*[\'"](.+?)[\'"]\s*,/s', $part, $match) !== 1) {
            continue;
        }

        $blocks[$match[1]] = $part;
    }

    return $blocks;
}

/**
 * An empty audit ledger in its own temporary directory, with the environment that points a package
 * wrapper at it (`~/.local/bin/ai-agent-policy audit-trail`).
 *
 * @return array{directory: string, env: array<string, string>, file: string}
 */
function auditLedgerCreate(string $role = 'donatello'): array
{
    $directory = sys_get_temp_dir() . '/ai-olympus-audit-' . bin2hex(random_bytes(6));
    installerEnsureDirectory($directory);
    $file = $directory . '/run.audit';
    file_put_contents($file, '');

    return [
        'directory' => $directory,
        'env' => ['AUDIT_TRAIL_FILE' => $file, 'AUDIT_TRAIL_ROLE' => $role],
        'file' => $file,
    ];
}

/**
 * Every ledger line split into its five fields: role, time, class, target, result.
 *
 * @param array{directory: string, env: array<string, string>, file: string} $ledger
 * @return list<list<string>>
 */
function auditLedgerRows(array $ledger): array
{
    $rows = [];

    $lines = file($ledger['file'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    foreach ($lines === false ? [] : $lines as $line) {
        $rows[] = explode('|', $line);
    }

    return $rows;
}

/**
 * @param array{directory: string, env: array<string, string>, file: string} $ledger
 */
function auditLedgerRemove(array $ledger): void
{
    installerRemoveDirectory($ledger['directory']);
}

function manifestRepositoryGit(string $dir, string ...$arguments): string
{
    $process = new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@t', ...$arguments], $dir);
    $process->mustRun();

    return trim($process->getOutput());
}

/**
 * Returns the body of a Markdown section, from its `## Heading` to the next same-level
 * heading or the end of the document, so a section that closes the file still slices.
 */
function installerDocsSection(string $document, string $heading): string
{
    $start = strpos($document, $heading);
    assert($start !== false);

    $end = strpos($document, "\n## ", $start + 1);

    return $end === false ? substr($document, $start) : substr($document, $start, $end - $start);
}

function installerRestoreEnvAndCleanup(string|false $homeBefore, string $originalCwd, string $root): void
{
    if ($homeBefore !== false && $homeBefore !== '') {
        putenv('HOME=' . $homeBefore);
        putenv('USERPROFILE=' . $homeBefore);
    } else {
        putenv('HOME');
        putenv('USERPROFILE');
    }

    if ($originalCwd !== '') {
        chdir($originalCwd);
    }

    installerRemoveDirectory($root);
}

/**
 * The git rule set as one string: the Git workflow in `general.md` plus the
 * `pull-requests.md` its pull-request and merge sections moved into to keep the always-on total
 * inside the instruction budget. A test asking whether the git rules state something asks it of
 * both, so the split cannot make an assertion pass or fail by which file a sentence landed in.
 */
function gitRuleContents(): string
{
    $packageDir = dirname(__DIR__);

    return (string) file_get_contents($packageDir . '/rules/git/general.md') . "\n"
        . (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');
}

/**
 * The compound-engineering rule plus its on-demand `memory.md`, for the same reason as
 * `gitRuleContents()`: the Compound Memory sections moved out of the always-on file.
 */
function compoundEngineeringRuleContents(): string
{
    $packageDir = dirname(__DIR__);

    return (string) file_get_contents($packageDir . '/rules/compound-engineering/general.md') . "\n"
        . (string) file_get_contents($packageDir . '/rules/compound-engineering/memory.md');
}

/**
 * The code-review rule set as one string. It ships as three files — `general.md` carries the
 * review's constraints, gates, and output contract, `core-analysis.md` the catalog of what counts
 * as a finding, `review-process.md` the passes the review runs and how it reports — because one
 * file passed the 150 000-character limit Claude Code enforces per rule file and the loader
 * stopped loading it. A test that asks whether the rule set states something asks it of all three,
 * so the split cannot make an assertion pass or fail by which file a sentence landed in.
 *
 * The on-demand companions in the same directory (issue #607) are part of the set too: a section
 * moved out of `general.md` so that only the runs that need it load it is still a rule of the set.
 */
function codeReviewRuleContents(): string
{
    $packageDir = dirname(__DIR__);
    $contents = '';

    foreach (codeReviewRuleFiles() as $file) {
        $contents .= (string) file_get_contents($packageDir . '/' . $file) . "\n";
    }

    return $contents;
}

/**
 * Every file of the code-review rule set, as a package-relative path: the three files every review
 * applies first, then the on-demand companions `general.md` points to, in name order.
 *
 * @return array<int, string>
 */
function codeReviewRuleFiles(): array
{
    $packageDir = dirname(__DIR__);
    $always = ['rules/code-review/general.md', 'rules/code-review/core-analysis.md', 'rules/code-review/review-process.md'];
    $found = glob($packageDir . '/rules/code-review/*.md');
    $companions = [];

    foreach ($found === false ? [] : $found as $path) {
        $relativePath = 'rules/code-review/' . basename($path);

        if (!in_array($relativePath, $always, strict: true)) {
            $companions[] = $relativePath;
        }
    }

    sort($companions);

    return [...$always, ...$companions];
}

/**
 * The globs a rule declares under `paths:`, in declaration order, or an empty list when the rule
 * carries no `paths:` key and is therefore always-on.
 *
 * @return array<int, string>
 */
function ruleScopingGlobs(string $path): array
{
    $globs = [];
    $inPathsList = false;

    foreach (explode("\n", ruleExtensionFrontmatter($path)) as $line) {
        if ($line === 'paths:') {
            $inPathsList = true;

            continue;
        }

        if (!$inPathsList) {
            continue;
        }

        if (preg_match('#^  - "(.+)"$#', $line, $matches) !== 1) {
            break;
        }

        $globs[] = $matches[1];
    }

    return $globs;
}

/**
 * Returns a rule file's YAML frontmatter, or an empty string when it carries none.
 */
function ruleExtensionFrontmatter(string $path): string
{
    $lines = explode("\n", (string) file_get_contents($path));

    if (($lines[0] ?? null) !== '---') {
        return '';
    }

    $closing = array_search('---', array_slice($lines, 1), strict: true);

    return $closing === false ? '' : implode("\n", array_slice($lines, 1, (int) $closing));
}

/**
 * The effective text a package file applies: its own text, plus the shared file it delegates to,
 * for every package file that references a shared source instead of restating it. Any other file
 * is returned unchanged. The path may be package-relative or absolute, because the guards that
 * call this hold it both ways.
 *
 * Two independent delegations share this one helper (both concatenate own-text + shared-text, so a
 * second near-identical function would just be this same logic twice):
 * - The three CR tracker wrappers (`code-review-github` / `code-review-jira` / `code-review-bugsnag`
 *   `SKILL.md`) used to carry their own copy of every shared rule, so a pin could read the rule off
 *   the wrapper file directly. They now state a shared rule once, in
 *   `skills/code-review-github/references/cr-wrapper-contract.md`, and keep only what their own
 *   tracker decides (issue #279) — so a pin asking whether a wrapper declares a rule has to read the
 *   contract the wrapper actually applies, not only the file it is written in.
 * - The JIRA and Bugsnag GitHub-PR-comment output templates used to carry their own byte-identical
 *   copy of the rendered CR template. They now point at the canonical
 *   `skills/code-review-github/templates/pr-comment-output.md` and state only their own tracker's
 *   header-field-name / status-wording slots (issue #289) — so a pin asking what the rendered
 *   comment contains has to read the canonical template the pointer file applies, not only the
 *   two-slot pointer file itself.
 *
 * Reading the delegating file alone would miss a rule stated once in the shared file; reading the
 * shared file alone would miss the tracker-specific half.
 */
function codexPackageHelper(string $definition, string $relativePath): string
{
    $isCommand = str_starts_with($relativePath, 'commands/');
    $mapping = $isCommand
        ? 'A bare `commands/<path>` means the matching file below `.codex/commands/<path>`'
        : 'means the matching file below `.agents/skills/<path>`';

    if (!str_contains($definition, $mapping) || !is_file(__DIR__ . '/../' . $relativePath)) {
        return '';
    }

    return ($isCommand ? '.codex/' : '.agents/') . $relativePath;
}

function workflowWithWorkContract(string $operation, string $workContract): string
{
    $protocol = packageSource('commands/_shared/orchestration/' . $operation . '.inc');

    if (!str_contains($protocol, '`@' . $workContract . '`')) {
        throw new RuntimeException($operation . ' does not load ' . $workContract);
    }

    return $protocol . "\n" . packageSource($workContract);
}

function installedRoleInstructions(string $name): string
{
    $definition = packageSource('agents/' . $name . '.md');
    $workflow = 'commands/_shared/krang-workflow.inc';

    return $name === 'krang' && str_contains($definition, '`' . $workflow . '`') ? packageSource($workflow) : $definition;
}

/**
 * The whole `krang` orchestration contract: its base prompt plus the rare
 * procedures extracted into `commands/_shared/orchestration/`.
 *
 * Those procedures were moved out so the orchestrator stops carrying ~30 KB of
 * crash-recovery and merge-preparation detail on every ordinary run (progressive
 * disclosure). The rules themselves did not change, so a content test that pins
 * one must keep passing — this helper is what makes "extracted" and "removed"
 * distinguishable to the suite. It mirrors `crContractText()`, which already
 * folds a skill's references back into the skill for the same reason.
 */
function krangContractText(): string
{
    $pending = ['commands/_shared/krang-workflow.inc'];
    $protocols = [];

    while ($pending !== []) {
        $path = array_pop($pending);

        if (isset($protocols[$path])) {
            continue;
        }

        $protocols[$path] = packageSource($path);
        preg_match_all('~`(commands/_shared/(?:orchestration/)?[a-z0-9-]+\.inc)`~', $protocols[$path], $references);
        $pending = [...$pending, ...$references[1]];
    }

    return implode("\n", $protocols);
}

/**
 * Read the instructions in execution order for content assertions. Only expand
 * the mandatory section links. Size and layout tests read the entry file itself.
 */
function skillContractSource(string $path): string
{
    $source = (string) file_get_contents($path);

    return (string) preg_replace_callback(
        '/^(#{2,4} .+)\R\RRead and apply `(references\/[a-z0-9-]+\.md)` [^\r\n]+$/m',
        static function (array $match) use ($path): string {
            $section = rtrim((string) file_get_contents(dirname($path) . '/' . $match[2]));

            expect(strtok($section, "\n"))->toBe($match[1]);

            return $section;
        },
        $source,
    );
}

function crContractText(string $path): string
{
    $packageDir = dirname(__DIR__);
    $relativePath = ltrim(str_replace($packageDir, '', $path), '/');
    $content = packageSource($relativePath);
    $sharedReferenceFiles = [
        'skills/code-review-bugsnag/SKILL.md' => 'skills/code-review-github/references/cr-wrapper-contract.md',
        'skills/code-review-bugsnag/templates/github-output.md' => 'skills/code-review-github/templates/pr-comment-output.md',
        'skills/code-review-github/SKILL.md' => 'skills/code-review-github/references/cr-wrapper-contract.md',
        'skills/code-review-jira/SKILL.md' => 'skills/code-review-github/references/cr-wrapper-contract.md',
        'skills/code-review-jira/templates/github-output.md' => 'skills/code-review-github/templates/pr-comment-output.md',
        'skills/code-review/SKILL.md' => 'skills/code-review/references/specialized-reviews.md',
    ];

    if (!array_key_exists($relativePath, $sharedReferenceFiles)) {
        return $content;
    }

    return $content . "\n" . (string) file_get_contents($packageDir . '/' . $sharedReferenceFiles[$relativePath]);
}

/**
 * Every text file the package ships, keyed by its package-relative path. Shared by the content
 * guards that have to prove a pattern appears nowhere in the tree — a retired rule path (issue
 * #187), a forbidden test assertion (issue #181). Walked from disk rather than asked of
 * `git ls-files`, because `@rules/code-testing/general.md` forbids a test from spawning a real
 * system process.
 *
 * @return array<string, string>
 */
function packageTextFiles(): array
{
    $packageDir = dirname(__DIR__);
    // `build/` is gitignored tooling output, and PHPStan's result cache echoes the source of every
    // analysed line back as a PHP string — so an absence guard that walks it matches its own
    // assertion and fails on a name the tree no longer carries (issue #231).
    $skipped = ['vendor', 'node_modules', '.git', '.claude', '.codex', '.cursor', '.agents', '.idea', 'build'];
    $extensions = ['md', 'mdc', 'inc', 'php', 'sh', 'json', 'yml', 'yaml', 'toml'];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($packageDir, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $file): bool => !in_array($file->getFilename(), $skipped, strict: true),
        ),
    );

    $files = [];

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile() || !in_array($file->getExtension(), $extensions, strict: true)) {
            continue;
        }

        $files[ltrim(substr($file->getPathname(), strlen($packageDir)), '/')] = (string) file_get_contents($file->getPathname());
    }

    return $files;
}

/**
 * The text that `specialized-reviews.inc` held before issue #763 split its lenses by view: the index and the four lens
 * files put back in the order of the original file, with one "Always run" list and one "Run conditionally" list. The
 * rules did not change, so a pin on one of them reads this text.
 */
function specializedReviewsText(): string
{
    $read = static fn (string $name): string => (string) file_get_contents(__DIR__ . '/../commands/_shared/orchestration/' . $name . '.inc');
    $after = static fn (string $text, string $marker): string => substr($text, (int) strpos($text, $marker) + strlen($marker));
    $before = static fn (string $text, string $marker): string => substr($text, 0, (int) strpos($text, $marker));
    $index = $read('specialized-reviews');
    $quality = $read('review-lenses-quality');
    $securityAlwaysMarker = '- Always run (security lenses';
    $securityConditionalMarker = '- Run conditionally (security lenses';
    $stub = '## Database report — the `casey` agent';
    $securityBlock = $after($index, $securityAlwaysMarker);
    $securityBlock = substr($securityBlock, (int) strpos($securityBlock, "\n") + 1);
    $securityAlways = $before($securityBlock, $securityConditionalMarker);
    $securityConditional = $after($before($securityBlock, $stub), $securityConditionalMarker);
    $securityConditional = substr($securityConditional, (int) strpos($securityConditional, "\n") + 1);
    $qualityAlways = $before($after($quality, "- Always run:\n"), "\n- Run conditionally:\n");

    return $before($index, $securityAlwaysMarker)
        . "- Always run:\n"
        . $after($read('review-lenses-assignment'), "- Always run:\n") . "\n"
        . $securityAlways
        . $qualityAlways . "\n"
        . "- Run conditionally:\n"
        . $after($read('review-lenses-database'), "- Run conditionally:\n") . "\n"
        . $after($quality, "\n- Run conditionally:\n") . "\n"
        . $securityConditional
        . $after($read('review-lenses-tests'), "- Run conditionally:\n") . "\n"
        . substr($securityBlock, (int) strpos($securityBlock, $stub));
}

/**
 * The content of one package file, read by its package-relative path. Shared by the content tests
 * that pin a sentence of a rule, a skill, or an agent file.
 */
function packageSource(string $relativePath): string
{
    if (str_ends_with($relativePath, '/SKILL.md')) {
        return skillContractSource(__DIR__ . '/../' . $relativePath);
    }

    $source = (string) file_get_contents(__DIR__ . '/../' . $relativePath);

    // Issue #763 moved text out of two files without changing a rule: the lenses of `specialized-reviews.inc` into one
    // lens file for each view, and the lens agendas and analysis modes of `leonardo.md` into the view definitions, the
    // shared view contract, and an on-demand include. A pin on one of those rules reads the whole contract, as
    // `crContractText()` does for a skill. The size budgets pin the files themselves, so the text cannot grow back.
    if ($relativePath === 'commands/_shared/orchestration/specialized-reviews.inc') {
        return specializedReviewsText();
    }

    $moved = [
        'agents/leonardo.md' => [
            'commands/_shared/orchestration/leonardo-analysis-modes.inc',
            'commands/_shared/orchestration/review-view-contract.inc',
            'agents/baxter.md',
            'commands/_shared/orchestration/review-lenses-assignment.inc',
            'commands/_shared/orchestration/review-lenses-quality.inc',
            'commands/_shared/orchestration/review-lenses-tests.inc',
        ],
    ];

    foreach ($moved[$relativePath] ?? [] as $part) {
        $source .= "\n" . (string) file_get_contents(__DIR__ . '/../' . $part);
    }

    return $source;
}

/**
 * The text of a package file between two headings, from the first heading up to the second one.
 * Shared by the content tests that pin a sentence inside one section of a rule or a skill.
 */
function packageSection(string $text, string $startHeading, string $endHeading): string
{
    $start = (int) strpos($text, $startHeading);

    return substr($text, $start, (int) strpos($text, $endHeading, $start) - $start);
}

/**
 * The content of one package file with every run of whitespace collapsed to one space, so a pin
 * never depends on where a Markdown paragraph wraps.
 */
function normalizedPackageSource(string $relativePath): string
{
    return (string) preg_replace('/\s+/', ' ', packageSource($relativePath));
}

/**
 * The four groups of *Skills deliberately not run*
 * (`skills/code-review/references/specialized-reviews.md`), keyed by group number, each holding the
 * skill names its bullets classify. Only the lead of a bullet — everything before the em-dash that
 * opens the reason — is read, so a skill this section merely mentions inside a reason is never
 * mistaken for a classified one. Shared, because both the section's own coverage guard and the
 * leonardo non-duplication guard classify against the same parse.
 *
 * @return array<int, list<string>>
 */
function deliberatelyNotRunGroups(string $section): array
{
    $groups = [];

    foreach (array_slice(explode("\n### Group ", $section), 1) as $rawGroup) {
        $group = explode("\n### ", $rawGroup)[0];
        preg_match_all('/^- (.+?) —/m', $group, $bullets);

        $names = [];

        foreach ($bullets[1] as $lead) {
            preg_match_all('/`([a-z0-9-]+)`/', $lead, $matches);
            $names = [...$names, ...$matches[1]];
        }

        $groups[(int) substr($group, 0, 1)] = $names;
    }

    return $groups;
}

/**
 * Reads a dot-separated path out of a decoded JSON document, or null when any segment is missing.
 *
 * The contract tests assert against the JSON a loader script prints. `json_decode()` returns
 * `mixed`, which PHPStan cannot narrow, and the project forbids `assert()` and inline `@var` to
 * override it — so the narrowing happens here, once, instead of at every assertion.
 */
function decodedJsonField(string $json, string $path): mixed
{
    $value = json_decode($json, associative: true);

    foreach (explode('.', $path) as $segment) {
        if (!is_array($value)) {
            return null;
        }

        $key = ctype_digit($segment) ? (int) $segment : $segment;
        $value = $value[$key] ?? null;
    }

    return $value;
}

/**
 * Returns the indented body of one job of the PR workflow.
 */
function prWorkflowJobBlock(string $workflow, string $job): string
{
    expect(preg_match('/^  ' . preg_quote($job, '/') . ':\n((?:    .*\n|\n)+)/m', $workflow, $block))->toBe(1);

    return $block[1] ?? '';
}

function teamSkillLink(string $name): string
{
    return sprintf('[`%s`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/%s/SKILL.md)', $name, $name);
}

function writeTrackerContextRecords(string $root): void
{
    installerWriteFile($root . '/root', json_encode([
        'comments' => [['body' => 'Visible', 'visibility' => 'role']],
        'descriptionAssignmentText' => 'Current',
        'descriptionOriginalText' => 'Original',
        'descriptionText' => 'Full',
        'id' => 'event',
        'key' => 'root',
        'kind' => 'issue',
        'linkedIssues' => [['url' => 'child']],
        'mentionedKeys' => ['child'],
        'number' => 1,
        'summary' => 'Root',
        'title' => 'Root',
        'url' => 'root',
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    installerWriteFile($root . '/child', json_encode([
        'authorAssociation' => 'OWNER',
        'comments' => [['body' => 'https://related.example/path']],
        'descriptionTrusted' => true,
        'key' => 'child',
        'kind' => 'issue',
        'linkedIssues' => [['url' => 'root']],
        'mentionedKeys' => ['root'],
        'number' => 2,
        'summary' => 'Linked item',
        'title' => 'Linked item',
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
}

/**
 * A local fixture returns a multiline document for each requested tracker ID.
 */
function trackerContextFixture(string $tracker, int $depth = 1, int $max = 25): string
{
    $root = installerCreateProjectRoot();

    try {
        $loader = $root . '/code-review-' . $tracker . '/scripts/load-issue.sh';
        installerEnsureDirectory(dirname($loader));
        installerWriteFile($loader, <<<'PHP'
#!/usr/bin/env php
<?php
if (!in_array($argv[1], ['root', 'child'], true)) {
    exit(1);
}
readfile(dirname(__DIR__, 2) . '/' . $argv[1]);
PHP);
        chmod($loader, 0700);
        writeTrackerContextRecords($root);

        $process = new Process([TEST_AI_TEAM_BINARY, 'issue-context', $tracker, $loader, 'root'], $root, [
            'GITHUB_CONTEXT_DEPTH' => (string) $depth,
            'GITHUB_CONTEXT_MAX_ITEMS' => (string) $max,
            'JIRA_CONTEXT_DEPTH' => (string) $depth,
            'JIRA_CONTEXT_MAX_ISSUES' => (string) $max,
        ]);
        $process->mustRun();

        return $process->getOutput();
    } finally {
        installerRemoveDirectory($root);
    }
}

function nativeRoutePlan(string $arguments): string
{
    $process = new Process([TEST_AI_TEAM_BINARY, 'route', ...explode(' ', $arguments)]);
    $process->mustRun();

    return $process->getOutput();
}

function verifiedRouteScenarios(): string
{
    $process = new Process([TEST_AI_TEAM_BINARY, 'verify-routes']);
    $process->mustRun();

    return $process->getOutput();
}
