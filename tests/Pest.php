<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;
use Symfony\Component\Process\Process;
use Tests\Support\StderrCapture;

// A fixture can change HOME without changing the location of the installed executable.
define('TEST_AI_TEAM_BINARY', (getenv('HOME') !== false && getenv('HOME') !== '' ? getenv('HOME') : getenv('USERPROFILE')) . '/.local/bin/ai-team');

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

function installerSymlinkUnsupported(): bool
{
    return !function_exists('symlink') || stripos(PHP_OS, 'WIN') === 0;
}

function installerCountFiles(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY,
    );
    $count = 0;

    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile()) {
            $count++;
        }
    }

    return $count;
}

/**
 * Builds a Clover XML document from a list of [file path, list of [line, type, count]] tuples.
 *
 * @param array<array{0: string, 1: array<array{0: int, 1: string, 2: int}>}> $files
 */
function coverageDiffCheckBuildClover(array $files): string
{
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<coverage><project>";

    foreach ($files as [$path, $lines]) {
        $xml .= sprintf('<file name="%s">', htmlspecialchars($path, ENT_XML1 | ENT_QUOTES));

        foreach ($lines as [$num, $type, $count]) {
            $xml .= sprintf('<line num="%d" type="%s" count="%d"/>', $num, $type, $count);
        }

        $xml .= '</file>';
    }

    return $xml . '</project></coverage>';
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
 * wrapper at it (`commands/_shared/audit-trail.sh`).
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
 * Runs one installer invocation with HOME pointed at an isolated directory, so the assertions
 * can distinguish the project skills copy from the home one without touching the real home.
 *
 * The assertions run through $assert rather than on a returned value: both directories are
 * removed on the way out, so anything inspecting them has to do so before the cleanup.
 *
 * @param array<int, string> $arguments extra CLI arguments appended after `install`
 * @param (callable(string $home): void)|null $seedHome populates the home skills directory before the run
 * @param callable(array{home: string, root: string, exitCode: int, output: string, stderr: string}): void $assert
 */
function globalSkillsRunInstall(array $arguments, ?callable $seedHome, callable $assert): void
{
    $root = installerCreateProjectRoot();
    $home = installerCreateProjectRoot();
    $homeEnv = getenv('HOME');
    $homeBefore = $homeEnv !== false && $homeEnv !== '' ? $homeEnv : getenv('USERPROFILE');
    putenv('HOME=' . $home);
    putenv('USERPROFILE=' . $home);

    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        if ($seedHome !== null) {
            $seedHome($home);
        }

        chdir($root);
        ob_start();
        [$exitCode, $stderr] = StderrCapture::run(static fn (): int => Installer::run([...['ai-olympus', 'install'], ...$arguments], TEST_AI_TEAM_BINARY));
        $output = (string) ob_get_clean();

        $assert(['home' => $home, 'root' => $root, 'exitCode' => $exitCode, 'output' => $output, 'stderr' => $stderr]);
    } finally {
        installerRestoreEnvAndCleanup($homeBefore, $originalCwd, $root);
        installerRemoveDirectory($home);
    }
}

/**
 * The rules renamed from `.mdc` to `.md` so Claude Code loads them at all — issue #187 for the
 * first seven, issue #277 for the rest, which finished the job so `rules/` ships one extension.
 * Kept separate from `ruleExtensionAlwaysOnFiles()`: scoping a rule (issue #274) takes it off the
 * always-on list, but it never revives the rule's retired `.mdc` path — a `.mdc` file is still
 * one Claude Code never reads, and a `@rules/….mdc` reference still points a reader at nothing.
 *
 * @return array<int, string>
 */
function ruleExtensionRenamedFromMdcFiles(): array
{
    return [
        'rules/api/general.md',
        'rules/code-review/general.md',
        'rules/code-testing/general.md',
        'rules/compound-engineering/general.md',
        'rules/git/general.md',
        'rules/jira/general.md',
        'rules/laravel/architecture.md',
        'rules/laravel/dynamodb.md',
        'rules/laravel/filament.md',
        'rules/laravel/laravel.md',
        'rules/laravel/livewire.md',
        'rules/laravel/queue-debouncing.md',
        'rules/php/core-standards.md',
        'rules/php/dependency-selection.md',
        'rules/refactoring/general.md',
        'rules/reports/general.md',
        'rules/sql/optimalize.md',
        'rules/writing/general.md',
    ];
}

/**
 * The rules issue #277 renamed from `.mdc` to `.md`, finishing what issue #187 started so that
 * `rules/` ships one extension and one scoping key. Narrower than
 * `ruleExtensionRenamedFromMdcFiles()`, which is the whole retired-path sweep list: only these
 * paths were still spelled `.mdc` when the body digests the scoping tests pin were taken.
 *
 * @return array<int, string>
 */
function ruleExtensionRenamedInIssue277Files(): array
{
    return [
        'rules/code-review/general.md',
        'rules/code-testing/general.md',
        'rules/jira/general.md',
        'rules/laravel/architecture.md',
        'rules/laravel/dynamodb.md',
        'rules/laravel/filament.md',
        'rules/laravel/livewire.md',
        'rules/laravel/queue-debouncing.md',
        'rules/php/dependency-selection.md',
        'rules/refactoring/general.md',
        'rules/reports/general.md',
    ];
}

/**
 * A rule body — everything after the closing `---` — hashed with every rule path issue #277
 * respelled written back the way it read before. Repointing a cross-reference is the one body
 * edit that change was allowed to make, and the digests these tests pin were taken beforehand;
 * mapping the spellings back is what lets an unchanged digest keep proving that no normative
 * sentence moved, instead of being re-baselined into agreeing with whatever the file now says.
 *
 * Two spellings are mapped. Each renamed file's own path is the obvious one. The wildcard a rule
 * uses to name the rules a consuming project adds for itself — `@rules/**\/*.md`, retired
 * spelling `@rules/**\/*.mdc` — is the second: it matched every rule this package ships until
 * #277 renamed the last of them, and left matching none the moment it did.
 */
function ruleBodyDigest(string $path): string
{
    $content = (string) file_get_contents($path);
    $body = ltrim(substr($content, (int) strpos($content, '---', 3) + 3));
    $respellings = ['@rules/**/*.md' => '@rules/**/*.mdc'];

    foreach (ruleExtensionRenamedInIssue277Files() as $renamed) {
        $respellings[$renamed] = substr($renamed, 0, -3) . '.mdc';
    }

    return hash('sha256', str_replace(array_keys($respellings), array_values($respellings), $body));
}

/**
 * The references to a rule path issue #187 or #277 retired, found in the given file map, reported as
 * `<file> → <retired path>`. `CHANGELOG.md` and the project memory are append-only records of
 * what happened, so rewriting a path inside a dated entry would falsify the record — they are
 * excluded by design and the rename is explained in the changelog entry instead.
 *
 * @param array<string, string> $textFiles
 * @return array<int, string>
 */
function ruleExtensionStaleMdcReferences(array $textFiles): array
{
    $historicalRecord = ['CHANGELOG.md', 'docs/memory/PROJECT_MEMORY.md'];
    $retiredPaths = array_map(
        static fn (string $rule): string => substr($rule, 0, -3) . '.mdc',
        ruleExtensionRenamedFromMdcFiles(),
    );

    $stale = [];

    foreach ($textFiles as $relativePath => $contents) {
        if (in_array($relativePath, $historicalRecord, strict: true)) {
            continue;
        }

        foreach ($retiredPaths as $retired) {
            if (preg_match('~(?<!\.cursor/)' . preg_quote($retired, '~') . '~', $contents) === 1) {
                $stale[] = $relativePath . ' → ' . $retired;
            }
        }
    }

    return $stale;
}

/**
 * The rules whose author intent is "load into every session" (issue #187). Listed literally
 * rather than derived from the frontmatter, because the frontmatter key that used to carry that
 * intent is exactly what the fix removed — deriving the expectation from the file would make the
 * test agree with whatever the file happens to say.
 *
 * Issue #274 took four rules off this list by scoping them (see `ruleScopingExpectedGlobs()`).
 * The always-on general rule governs project context and agent behavior. It points to the
 * compound-engineering and Git rules when their workflows start. The writing rule applies to
 * every output.
 *
 * Issue #45 added seven more, on the reasoning that each governs an *activity* — reviewing a
 * diff, talking to JIRA, refactoring, publishing a report, reading external content — no path glob
 * names, so their token cost was a content problem, not a frontmatter one. The instruction-budget
 * fix reversed that for five of them. Claude Code now enforces a 150 000-character limit on the
 * **total** of every always-loaded instruction file, and the always-on rules alone came to
 * 344 317 bytes, so every consuming project exceeded it before its own `CLAUDE.md` was counted.
 * The three code-review files, `jira/general.md` and `refactoring/general.md` are now scoped to
 * their own installed path (see `ruleScopingGlobsAddedByTotalBudget()`), and the tracker-workflow
 * sections of `compound-engineering/general.md` moved into the scoped `tracker.md` sibling.
 * `security/general.md` stays always-on because external content can arrive unannounced.
 * `InstructionFileSizeTest.php` measures what the baseline costs.
 *
 * @return array<int, string>
 */
function ruleExtensionAlwaysOnFiles(): array
{
    return [
        'rules/general/general.md',
        'rules/writing/general.md',
        'rules/security/general.md',
    ];
}

/**
 * The `paths:` globs every path-scoped rule must declare, written out by hand for the same reason
 * `ruleExtensionAlwaysOnFiles()` is: an expectation read out of the file it checks agrees with any
 * edit made to that file, including a typo. Assembled from the three groups below because they
 * were scoped by three different kinds of change, and because one flat list outgrows the
 * function-length limit the project enforces on itself.
 *
 * Every entry declares at least one glob. The loader has two states, not three: no `paths:` key
 * loads the rule into every session, and a `paths:` list loads it when the session touches a
 * matching file. An empty list is the first state wearing the second one's spelling, so it is
 * banned outright (issue #45) — `ruleExtensionAlwaysOnFiles()` is where a rule that loads
 * everywhere belongs, and it says so without a key.
 *
 * @return array<string, array<int, string>>
 */
function ruleScopingExpectedGlobs(): array
{
    return array_merge(
        ruleScopingGlobsAddedByScoping(),
        ruleScopingGlobsTranslatedFromCursorGlobs(),
        ruleScopingGlobsAddedByIssue45(),
        ruleScopingGlobsAddedByTotalBudget(),
        codeReviewOnDemandCompanionGlobs(),
    );
}

/**
 * The rules that already shipped as `.md` and gained a `paths:` key they never had — the four
 * issue #274 took off the always-on list, plus the file issue #275 split out of
 * `compound-engineering/general.md`.
 *
 * @return array<string, array<int, string>>
 */
function ruleScopingGlobsAddedByScoping(): array
{
    return [
        'rules/api/general.md' => [
            'routes/**/*.php',
            'app/Http/**/*.php',
            'src/**/Http/**/*.php',
            'packages/**/Http/**/*.php',
            'Modules/**/Http/**/*.php',
        ],
        'rules/compound-engineering/orchestration.md' => ['.claude/run/**'],
        'rules/laravel/laravel.md' => ['**/*.php'],
        'rules/php/core-standards.md' => ['**/*.php'],
        'rules/sql/optimalize.md' => [
            '**/database/migrations/**/*.php',
            'database/migrations/**/*.php',
            '**/*Repository.php',
            '**/*ModelManager.php',
            '**/*.sql',
        ],
    ];
}

/**
 * The rules whose Cursor `globs:` list issue #277 translated into `paths:` while renaming them out
 * of `.mdc`. The glob strings are the ones those files already carried — the rename was not
 * allowed to widen or narrow a rule's reach, only to spell the key the way Claude Code reads it.
 *
 * @return array<string, array<int, string>>
 */
function ruleScopingGlobsTranslatedFromCursorGlobs(): array
{
    return [
        'rules/laravel/architecture.md' => [
            'vendor/pekral/arch-app-services/**',
            'app/Actions/**',
            'app/DataBuilders/**',
            'app/DataValidators/**',
            'app/ModelManagers/**',
            'app/Repositories/**',
            'app/Services/**',
            'app/Http/Controllers/**',
            'app/Jobs/**',
            'app/Console/Commands/**',
            'app/Listeners/**',
            'app/Livewire/**/*.php',
        ],
        'rules/laravel/dynamodb.md' => ['app/**/*.php', 'config/dynamodb.php', 'tests/**/*.php'],
        'rules/laravel/filament.md' => ['app/Filament/**/*.php'],
        'rules/laravel/livewire.md' => [
            'app/Livewire/**/*.php',
            'resources/views/livewire/**/*.blade.php',
        ],
        'rules/laravel/queue-debouncing.md' => ['app/**/*.php', 'routes/**/*.php', 'tests/**/*.php'],
    ];
}

/**
 * The two rules issue #45 moved off the retired `paths: []` spelling into real globs, because
 * each one names a concrete file the session has to touch for the rule to apply: testing
 * conventions apply when the session writes a test, and the dependency-selection gates apply when
 * it edits a Composer manifest. The other seven had no such file and became always-on instead —
 * see `ruleExtensionAlwaysOnFiles()`.
 *
 * Both fail safe when the glob does not match: `@skills/create-test/SKILL.md` and the code-review
 * rule set name `@rules/code-testing/general.md`, and `@rules/git/general.md` names
 * `@rules/php/dependency-selection.md` from its dependency-only-PR exemption. `rules/git/general.md`
 * is always-on and the code-review set is read by every review, so that fallback reaches every
 * session that needs it and an agent still reads either rule on demand.
 *
 * @return array<string, array<int, string>>
 */
function ruleScopingGlobsAddedByIssue45(): array
{
    return [
        'rules/code-testing/general.md' => ['tests/**', '**/tests/**', '**/*Test.php'],
        'rules/php/dependency-selection.md' => ['composer.json', '**/composer.json'],
    ];
}

/**
 * The rules the instruction-budget fix took off the always-on list. Claude Code enforces a
 * 150 000-character limit on the total of every always-loaded instruction file, and these six
 * carried 280 000 bytes of it between them. Each governs an activity rather than a file type, so
 * no glob of a consumer's source names it; each is scoped instead to its own installed path. That
 * glob matches exactly when an agent reads the file, which is what every skill and agent running
 * the activity is told to do through its `@rules/…` reference — so the rule attaches on the run
 * that needs it and on no other. `tracker.md` also carries `.claude/run/**`, the glob its
 * `orchestration.md` sibling uses, because the orchestrator's gather phase applies the comment
 * analysis and the claim before any specialist is dispatched.
 *
 * `.claude/run/**` is deliberately not given to the code-review files: every orchestrated run
 * touches that directory, including the orchestrator itself, which never reviews, so the glob would
 * pull 225 000 bytes of review rules into sessions that do not use them.
 *
 * @return array<string, array<int, string>>
 */
function ruleScopingGlobsAddedByTotalBudget(): array
{
    return [
        'rules/code-review/core-analysis.md' => ['.claude/rules/code-review/**'],
        'rules/code-review/general.md' => ['.claude/rules/code-review/**'],
        'rules/code-review/review-process.md' => ['.claude/rules/code-review/**'],
        'rules/compound-engineering/general.md' => ['.claude/rules/compound-engineering/general.md'],
        'rules/compound-engineering/memory.md' => [
            '.claude/run/**',
            'docs/memory/**',
            '.claude/rules/compound-engineering/memory.md',
        ],
        'rules/compound-engineering/tracker.md' => [
            '.claude/run/**',
            '.claude/rules/compound-engineering/tracker.md',
        ],
        'rules/git/general.md' => ['.claude/rules/git/general.md'],
        'rules/git/pull-requests.md' => ['.claude/run/**', '.claude/rules/git/pull-requests.md'],
        'rules/jira/general.md' => ['.claude/rules/jira/**'],
        'rules/refactoring/general.md' => ['.claude/rules/refactoring/**'],
        'rules/reports/general.md' => ['.claude/rules/reports/**'],
    ];
}

/**
 * The code-review companions issue #607 moved out of `general.md`. Each one holds a part that only
 * some review runs need, so it is scoped to its own installed path alone: it attaches when an agent
 * reads it through the pointer `general.md` keeps, and on no other run. The directory glob of the
 * three always-applied files would load every companion with them, which is the cost the move removes.
 *
 * @return array<string, array<int, string>>
 */
function codeReviewOnDemandCompanionGlobs(): array
{
    $globs = [];

    foreach (['hotfix-review.md', 'product-documentation.md', 'publishing-cases.md', 'review-rounds.md', 'several-pull-requests.md'] as $file) {
        $globs['rules/code-review/' . $file] = ['.claude/rules/code-review/' . $file];
    }

    return $globs;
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
 * Whether a `paths:` glob matches at least one of the given repository-relative paths. A double
 * asterisk followed by a separator spans any number of directories, including none; a single
 * asterisk stops at a separator; a question mark matches one character that is not a separator.
 *
 * These are the semantics this matcher assumes, not ones the vendor states: Claude Code's memory
 * documentation (https://code.claude.com/docs/en/memory, *Path-specific rules*) shows a pattern
 * table, brace expansion and bracket expressions, and never says whether a leading double-asterisk
 * segment may match zero directories. A glob that would depend on that therefore ships next to a root-anchored twin,
 * so the rule still loads if the assumption turns out to be wrong.
 *
 * @param array<int, string> $candidatePaths
 */
function ruleScopingGlobMatchesAny(string $glob, array $candidatePaths): bool
{
    $pattern = '#^' . strtr(preg_quote($glob, '#'), [
        '\*' => '[^/]*',
        '\*\*' => '.*',
        '\*\*/' => '(?:[^/]+/)*',
        '\?' => '[^/]',
    ]) . '$#';

    foreach ($candidatePaths as $candidatePath) {
        if (preg_match($pattern, $candidatePath) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * Representative file paths of a consuming Laravel project, written independently of the globs
 * they are matched against. This package ships instructions, so it holds no `app/`, no migrations
 * and no `.sql` file of its own — without this corpus a glob aimed at a consumer project could
 * match nothing anywhere and the rule would behave as if it had been deleted. Split across the
 * two functions below by the tree a path sits in, so neither outgrows the function-length limit
 * the project enforces on itself.
 *
 * @return array<int, string>
 */
function ruleScopingConsumerProjectPaths(): array
{
    return array_merge(ruleScopingConsumerAppTreePaths(), ruleScopingConsumerPathsOutsideAppTree());
}

/**
 * The consumer-project paths under `app/` — one per layer the shipped rules scope themselves to.
 *
 * @return array<int, string>
 */
function ruleScopingConsumerAppTreePaths(): array
{
    return [
        'app/Http/Controllers/OrderController.php',
        'app/Http/Requests/StoreOrderRequest.php',
        'app/Http/Resources/OrderResource.php',
        'app/Http/Middleware/EnsureTokenIsValid.php',
        'app/Actions/CreateOrderAction.php',
        'app/Console/Commands/SyncOrdersCommand.php',
        'app/DataBuilders/OrderDataBuilder.php',
        'app/DataValidators/Order/StoreOrderDataValidator.php',
        'app/Filament/Resources/OrderResource.php',
        'app/Jobs/ProcessOrderJob.php',
        'app/Listeners/SendOrderConfirmation.php',
        'app/Livewire/Order/OrderList.php',
        'app/ModelManagers/OrderModelManager.php',
        'app/Repositories/OrderRepository.php',
        'app/Services/OrderPricingService.php',
        'app/Shop/Order/OrderModelManager.php',
    ];
}

/**
 * The consumer-project paths outside `app/`. The `.claude/rules/…` entries are where the installer
 * puts the rules scoped to their own path, which is what an agent reads when a skill names them.
 * Two more are not the consumer's own source at all
 * and would never appear in `packageTextFiles()` either: `.claude/run/**` is `.gitignore`d in
 * every consuming project (per this package's own `commands/_shared/krang-workflow.inc` *Shared task brief*), and
 * the `vendor/pekral/arch-app-services/**` path the architecture rule scopes itself to sits in the
 * directory that walk skips. They live here for the same reason the rest of this corpus does.
 *
 * @return array<int, string>
 */
function ruleScopingConsumerPathsOutsideAppTree(): array
{
    return [
        'routes/api.php',
        'routes/web.php',
        'src/Billing/Http/Controllers/InvoiceController.php',
        'packages/billing/src/Http/Controllers/RefundController.php',
        'Modules/Shop/Http/Controllers/CartController.php',
        'database/migrations/2026_01_01_000000_create_orders_table.php',
        'database/schema/mysql-schema.sql',
        'resources/views/order/show.blade.php',
        'resources/views/livewire/order/list.blade.php',
        'config/database.php',
        'config/dynamodb.php',
        'vendor/pekral/arch-app-services/src/Concerns/DataValidator.php',
        '.claude/run/gh-123.md',
        '.claude/rules/code-review/general.md',
        '.claude/rules/code-review/hotfix-review.md',
        '.claude/rules/code-review/product-documentation.md',
        '.claude/rules/code-review/publishing-cases.md',
        '.claude/rules/code-review/review-rounds.md',
        '.claude/rules/code-review/several-pull-requests.md',
        '.claude/rules/compound-engineering/general.md',
        '.claude/rules/compound-engineering/tracker.md',
        '.claude/rules/jira/general.md',
        '.claude/rules/refactoring/general.md',
        '.claude/rules/git/general.md',
        '.claude/rules/git/pull-requests.md',
        '.claude/rules/compound-engineering/memory.md',
        '.claude/rules/reports/general.md',
    ];
}

/**
 * Every file under `rules/`, as a package-relative path. Walked from disk rather than listed, so
 * a rule added in the wrong format cannot escape the guards that read this.
 *
 * @return array<int, string>
 */
function ruleTreeFiles(): array
{
    $packageDir = dirname(__DIR__);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($packageDir . '/rules', FilesystemIterator::SKIP_DOTS),
    );
    $files = [];

    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile()) {
            $files[] = ltrim(substr($file->getPathname(), strlen($packageDir)), '/');
        }
    }

    sort($files);

    return $files;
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

/**
 * Reads one inline matrix list, such as `php: ['8.4', '8.5']`, out of a job of the PR workflow.
 *
 * @return list<string>
 */
function prWorkflowMatrixList(string $workflow, string $job, string $key): array
{
    expect(preg_match('/^        ' . preg_quote($key, '/') . ': \[([^\]]+)\]/m', prWorkflowJobBlock($workflow, $job), $list))->toBe(1);

    return array_map(static fn (string $item): string => trim($item, ' \''), explode(',', $list[1] ?? ''));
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
    static $result = null;

    if ($result === null) {
        $process = new Process([TEST_AI_TEAM_BINARY, 'verify-routes']);
        $process->mustRun();
        $result = $process->getOutput();
    }

    return $result;
}
