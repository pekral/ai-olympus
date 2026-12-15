<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

const CHANGED_LINE_COVERAGE_SCRIPT = 'commands/_shared/changed-line-coverage.sh';

/**
 * @param array<string, string> $baseFiles
 * @param array<string, string> $headFiles
 * @return array{directory: string, base: string, report: string}
 */
function changedLineCoverageFixture(array $baseFiles, array $headFiles): array
{
    $directory = sys_get_temp_dir() . '/ai-olympus-changed-line-coverage-' . bin2hex(random_bytes(4));
    mkdir($directory, 0777, recursive: true);
    (new Process(['git', 'init', '-q'], $directory))->mustRun();
    (new Process(['git', 'config', 'user.name', 'Test'], $directory))->mustRun();
    (new Process(['git', 'config', 'user.email', 'test@example.invalid'], $directory))->mustRun();

    foreach ($baseFiles as $path => $content) {
        installerWriteFile($directory . '/' . $path, $content);
    }

    (new Process(['git', 'add', '.'], $directory))->mustRun();
    (new Process(['git', 'commit', '-qm', 'base'], $directory))->mustRun();
    $base = trim((new Process(['git', 'rev-parse', 'HEAD'], $directory))->mustRun()->getOutput());

    foreach (array_keys($baseFiles) as $path) {
        if (!array_key_exists($path, $headFiles)) {
            unlink($directory . '/' . $path);
        }
    }

    foreach ($headFiles as $path => $content) {
        installerWriteFile($directory . '/' . $path, $content);
    }

    (new Process(['git', 'add', '-A'], $directory))->mustRun();
    (new Process(['git', 'commit', '-qm', 'head'], $directory))->mustRun();

    return [
        'base' => $base,
        'directory' => $directory,
        'report' => $directory . '/coverage.xml',
    ];
}

/**
 * @param array{directory: string, base: string, report: string} $fixture
 */
function changedLineCoverageRun(array $fixture): Process
{
    $process = new Process([
        'bash',
        dirname(__DIR__, 2) . '/' . CHANGED_LINE_COVERAGE_SCRIPT,
        '--base',
        $fixture['base'],
        '--clover',
        $fixture['report'],
    ], $fixture['directory']);
    $process->run();

    return $process;
}

function changedLineCoverageSource(int $return): string
{
    return "<?php\n\nfunction answer(): int\n{\n    return {$return};\n}\n";
}

test('the changed-line coverage helper reports an uncovered changed executable line', function (): void {
    $fixture = changedLineCoverageFixture(
        ['src/Answer.php' => changedLineCoverageSource(1)],
        ['src/Answer.php' => changedLineCoverageSource(2)],
    );
    file_put_contents($fixture['report'], coverageDiffCheckBuildClover([
        ['src/Answer.php', [[5, 'stmt', 0]]],
    ]));

    try {
        $process = changedLineCoverageRun($fixture);

        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getOutput() . $process->getErrorOutput())->toContain('src/Answer.php:5');
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
});

test('the changed-line coverage helper accepts a covered changed executable line and ignores a changed comment', function (): void {
    $fixture = changedLineCoverageFixture(
        ['src/Answer.php' => changedLineCoverageSource(1)],
        ['src/Answer.php' => "<?php\n\nfunction answer(): int\n{\n    // Changed documentation.\n    return 2;\n}\n"],
    );
    file_put_contents($fixture['report'], coverageDiffCheckBuildClover([
        ['src/Answer.php', [[6, 'stmt', 1]]],
    ]));

    try {
        $process = changedLineCoverageRun($fixture);

        expect($process->getExitCode())->toBe(0);
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
});

test('the changed-line coverage helper refuses a changed PHP source file absent from the report', function (): void {
    $fixture = changedLineCoverageFixture(
        ['src/Answer.php' => changedLineCoverageSource(1)],
        ['src/Answer.php' => changedLineCoverageSource(2)],
    );
    file_put_contents($fixture['report'], coverageDiffCheckBuildClover([
        ['src/Other.php', [[5, 'stmt', 1]]],
    ]));

    try {
        $process = changedLineCoverageRun($fixture);

        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getOutput() . $process->getErrorOutput())->toContain('src/Answer.php');
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
});

test('the changed-line coverage helper ignores a new function declaration and accepts its covered statement', function (): void {
    $fixture = changedLineCoverageFixture(
        ['src/Answer.php' => "<?php\n"],
        ['src/Answer.php' => changedLineCoverageSource(2)],
    );
    file_put_contents($fixture['report'], coverageDiffCheckBuildClover([
        ['src/Answer.php', [[3, 'method', 0], [5, 'stmt', 1]]],
    ]));

    try {
        $process = changedLineCoverageRun($fixture);

        expect($process->getExitCode())->toBe(0);
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
});

test('the changed-line coverage helper refuses a dirty tracked working tree', function (): void {
    $fixture = changedLineCoverageFixture(
        ['src/Answer.php' => changedLineCoverageSource(1)],
        ['src/Answer.php' => changedLineCoverageSource(2)],
    );
    file_put_contents($fixture['report'], coverageDiffCheckBuildClover([
        ['src/Answer.php', [[5, 'stmt', 1]]],
    ]));
    file_put_contents($fixture['directory'] . '/src/Answer.php', changedLineCoverageSource(3));

    try {
        $process = changedLineCoverageRun($fixture);

        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getOutput() . $process->getErrorOutput())->toContain('tracked working tree is dirty');
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
});

test('the changed-line coverage helper refuses malformed Clover XML', function (): void {
    $fixture = changedLineCoverageFixture(
        ['src/Answer.php' => changedLineCoverageSource(1)],
        ['src/Answer.php' => changedLineCoverageSource(2)],
    );
    file_put_contents($fixture['report'], '<coverage><project>');

    try {
        $process = changedLineCoverageRun($fixture);

        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getOutput() . $process->getErrorOutput())->toContain('Clover');
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
});

test('the changed-line coverage helper refuses a Clover document type before XML parsing', function (): void {
    $fixture = changedLineCoverageFixture(
        ['src/Answer.php' => changedLineCoverageSource(1)],
        ['src/Answer.php' => changedLineCoverageSource(2)],
    );
    file_put_contents($fixture['report'], '<!DOCTYPE coverage [<!ENTITY remote SYSTEM "https://example.invalid/coverage">]><coverage/>');

    try {
        $process = changedLineCoverageRun($fixture);

        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getOutput() . $process->getErrorOutput())->toContain('document type or entity');
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
});

test('the changed-line coverage helper handles a renamed PHP source file with spaces', function (): void {
    $before = "<?php\n\nfunction answer(): int\n{\n    \$unchanged = 'A statement carried through the rename';\n    return 1;\n}\n";
    $after = str_replace('return 1;', 'return 2;', $before);
    $fixture = changedLineCoverageFixture(['src/Old Answer.php' => $before], ['src/New Answer.php' => $after]);
    file_put_contents($fixture['report'], coverageDiffCheckBuildClover([
        ['src/New Answer.php', [[5, 'stmt', 0], [6, 'stmt', 1]]],
    ]));

    try {
        $process = changedLineCoverageRun($fixture);

        expect($process->getExitCode())->toBe(0);
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
});

test('the changed-line coverage helper requires proof when a changed PHP file has no statement rows', function (string $metrics, int $exit): void {
    $fixture = changedLineCoverageFixture(
        ['src/Contract.php' => "<?php\ninterface Contract {}\n"],
        ['src/Contract.php' => "<?php\ninterface Contract { public function answer(): int; }\n"],
    );
    file_put_contents(
        $fixture['report'],
        '<coverage><project><file name="src/Contract.php">' . $metrics . '</file></project></coverage>',
    );

    try {
        expect(changedLineCoverageRun($fixture)->getExitCode())->toBe($exit);
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
})->with([
    'explicitly non-executable file' => ['<metrics statements="0"/>', 0],
    'invalid metrics' => ['<metrics statements="invalid"/>', 3],
    'negative metrics' => ['<metrics statements="-1"/>', 3],
    'no evidence' => ['', 3],
    'omitted executable lines' => ['<metrics statements="2"/>', 3],
]);

test('the changed-line coverage helper accepts Clover\'s covered readonly promoted empty constructor representation', function (): void {
    $fixture = changedLineCoverageFixture(
        ['src/Outline.php' => "<?php\n\nfinal class Outline {}\n"],
        ['src/Outline.php' => "<?php\n\nfinal class Outline\n{\n    public function __construct(public readonly string \$name) {}\n}\n"],
    );
    file_put_contents($fixture['report'], <<<'XML'
<coverage><project><file name="src/Outline.php">
  <line num="5" type="method" count="1" name="__construct"/>
  <metrics statements="1" coveredstatements="1"/>
</file></project></coverage>
XML);

    try {
        expect(changedLineCoverageRun($fixture)->getExitCode())->toBe(0);
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
});

test('a promoted constructor does not hide coverage of a separate method', function (int $hits, int $expected): void {
    $fixture = changedLineCoverageFixture(
        ['src/Outline.php' => "<?php\n\nfinal class Outline {}\n"],
        ['src/Outline.php' => <<<'PHP'
<?php

final class Outline
{
    public function __construct(public readonly string $name) {}
    public function name(): string
    {
        return $this->name;
    }
}
PHP,
        ],
    );
    $covered = 1 + $hits;
    file_put_contents($fixture['report'], <<<XML
<coverage><project><file name="src/Outline.php">
  <line num="5" type="method" count="1" name="__construct"/>
  <line num="6" type="method" count="$hits" name="name"/>
  <line num="8" type="stmt" count="$hits"/>
  <metrics statements="2" coveredstatements="$covered"/>
</file></project></coverage>
XML);

    try {
        expect(changedLineCoverageRun($fixture)->getExitCode())->toBe($expected);
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
})->with(['covered getter' => [1, 0], 'uncovered getter' => [0, 1]]);

test(
    'the changed-line coverage helper refuses Clover metric mismatches outside the covered promoted empty constructor representation',
    function (string $source, string $line): void {
        $fixture = changedLineCoverageFixture(
            ['src/Outline.php' => "<?php\n\nfinal class Outline {}\n"],
            ['src/Outline.php' => $source],
        );
        file_put_contents(
            $fixture['report'],
            '<coverage><project><file name="src/Outline.php">' . $line . '<metrics statements="1" coveredstatements="1"/></file></project></coverage>',
        );

        try {
            expect(changedLineCoverageRun($fixture)->getExitCode())->toBe(3);
        } finally {
            installerRemoveDirectory($fixture['directory']);
        }
    },
)->with([
    'body starts on a different line' => [
        "<?php\n\nfinal class Outline\n{\n    public function __construct(public string \$name)\n    {}\n}\n",
        '<line num="5" type="method" count="1" name="__construct"/>',
    ],
    'constructor with a body' => [
        "<?php\n\nfinal class Outline\n{\n    public function __construct(public string \$name) { strlen(\$name); }\n}\n",
        '<line num="5" type="method" count="1" name="__construct"/>',
    ],
    'constructor without promoted property' => [
        "<?php\n\nfinal class Outline\n{\n    public function __construct(string \$name) {}\n}\n",
        '<line num="5" type="method" count="1" name="__construct"/>',
    ],
    'method record without a constructor name' => [
        "<?php\n\nfinal class Outline\n{\n    public function __construct(public string \$name) {}\n}\n",
        '<line num="5" type="method" count="1"/>',
    ],
    'uncovered constructor' => [
        "<?php\n\nfinal class Outline\n{\n    public function __construct(public string \$name) {}\n}\n",
        '<line num="5" type="method" count="0" name="__construct"/>',
    ],
]);

test('the changed-line coverage helper reads file totals separately from nested PHPUnit class metrics', function (): void {
    $fixture = changedLineCoverageFixture(
        ['src/Answer.php' => "<?php\nclass Answer\n{\n    public function value(): int\n    {\n        return 1;\n    }\n}\n"],
        ['src/Answer.php' => "<?php\nclass Answer\n{\n    public function value(): int\n    {\n        return 2;\n    }\n}\n"],
    );
    file_put_contents($fixture['report'], <<<'XML'
<coverage><project>
  <file name="src/Answer.php">
    <class name="Answer" namespace="global"><metrics statements="1" coveredstatements="1"/></class>
    <line num="4" type="method" count="1" name="value"/>
    <line num="6" type="stmt" count="1"/>
    <metrics classes="1" statements="1" coveredstatements="1"/>
  </file>
  <metrics statements="1" coveredstatements="1"/>
</project></coverage>
XML);

    try {
        expect(changedLineCoverageRun($fixture)->getExitCode())->toBe(0);
    } finally {
        installerRemoveDirectory($fixture['directory']);
    }
});
