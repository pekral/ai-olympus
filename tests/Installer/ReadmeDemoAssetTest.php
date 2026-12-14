<?php

declare(strict_types = 1);

/**
 * Issue #743 — the README first screen shows a short animated replay of one finished run. The SVG
 * lands in a public repository, in its history, and on every machine that clones it, so these tests
 * fail the asset when it carries anything that leaks or loads: a script, an external reference, a
 * local path, a user name, an e-mail, a token, or an animation that runs longer than 60 seconds.
 */
const README_DEMO_ASSET = 'assets/demo-run.svg';
const README_DEMO_MAX_SECONDS = 60.0;

/**
 * Every rule the demo asset must pass, as its violation name.
 *
 * @return list<string>
 */
function readmeDemoViolations(string $svg): array
{
    // The one namespace declaration every SVG carries is not a reference.
    $body = str_replace('xmlns="http://www.w3.org/2000/svg"', '', $svg);
    $rules = [
        'e-mail' => '~[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+~',
        'external reference' => '~https?:|ftp:|//[a-z0-9]|<(?:image|use|foreignObject|iframe|object|embed|link)\b|href\s*=|url\s*\(|@import~i',
        'local path' => '~/Users/|/home/|/private/|/var/|/tmp/|/root/|[A-Za-z]:\\\\|\~/|file:~',
        'script' => '~<script\b|\bon[a-z]+\s*=|javascript:~i',
        'token' => '~gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|xox[abprs]-[A-Za-z0-9-]{10,}|AKIA[0-9A-Z]{16}'
            . '|sk-[A-Za-z0-9]{20,}|eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}|-----BEGIN|Bearer\s+\S|Authorization\s*:'
            . '|(?:token|secret|password|passwd|api[_-]?key)\s*[=:]\s*\S|[A-Za-z0-9_-]{32,}~i',
        'user name' => '~\b[\w.-]+@[\w-]+\s*[:\~$%#]|\bwhoami\b|\blogname\b~',
    ];
    $violations = [];

    foreach ($rules as $name => $pattern) {
        if (preg_match($pattern, $body) === 1) {
            $violations[] = $name;
        }
    }

    preg_match_all('~<tspan class="p">([^<]*)</tspan>~', $body, $prompts);

    if ($prompts[1] === [] || array_filter($prompts[1], static fn (string $prompt): bool => $prompt !== '$ ') !== []) {
        $violations[] = 'prompt';
    }

    $seconds = readmeDemoLongestAnimation($body);

    if ($seconds === 0.0) {
        $violations[] = 'animation';
    }

    if ($seconds > README_DEMO_MAX_SECONDS) {
        $violations[] = 'duration';
    }

    return $violations;
}

/**
 * The longest animation in seconds: the largest duration plus the largest delay that the CSS or SMIL declares.
 * Zero when the asset declares no animation.
 */
function readmeDemoLongestAnimation(string $svg): float
{
    $times = readmeDemoDeclaredTimes($svg);
    $longest = max([0.0, ...$times['duration']]);

    return $longest === 0.0 ? 0.0 : $longest + max([0.0, ...$times['delay']]);
}

/**
 * @return array{duration: list<float>, delay: list<float>}
 */
function readmeDemoDeclaredTimes(string $svg): array
{
    $times = ['duration' => [], 'delay' => []];

    preg_match_all('~animation(-duration|-delay)?\s*:\s*([^;}]*)~i', $svg, $css, PREG_SET_ORDER);

    foreach ($css as [, $property, $value]) {
        $tokens = array_values(array_filter(
            explode(' ', str_replace(["\n", "\t"], ' ', $value)),
            static fn (string $token): bool => preg_match('~^\d*\.?\d+m?s$~', $token) === 1,
        ));
        $first = readmeDemoSeconds($tokens[0] ?? '0s');
        $times['duration'] = [...$times['duration'], ...($property === '-delay' ? [] : [$first])];
        $times['delay'] = [...$times['delay'], ...match ($property) {
            '-delay' => [$first],
            '' => [readmeDemoSeconds($tokens[1] ?? '0s')],
            default => [],
        },
        ];
    }

    preg_match_all('~\b(dur|begin)\s*=\s*"(\d*\.?\d+m?s)"~', $svg, $smil, PREG_SET_ORDER);

    foreach ($smil as [, $attribute, $value]) {
        $times[$attribute === 'dur' ? 'duration' : 'delay'][] = readmeDemoSeconds($value);
    }

    return $times;
}

function readmeDemoSeconds(string $time): float
{
    return str_ends_with($time, 'ms') ? (float) $time / 1_000 : (float) $time;
}

function readmeDemoFile(string $relative): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
}

test('the demo asset has no script, external reference, local path, user name, e-mail, or token and runs at most 60 seconds', function (): void {
    $svg = readmeDemoFile(README_DEMO_ASSET);

    $violations = readmeDemoViolations($svg);

    expect($violations)->toBe([])
        ->and(readmeDemoLongestAnimation($svg))->toBeGreaterThan(0.0)->toBeLessThanOrEqual(README_DEMO_MAX_SECONDS);
});

test('the demo check fails on every kind of leak and on a too long animation', function (string $payload, string $violation): void {
    $svg = str_replace('</svg>', $payload . "\n</svg>", readmeDemoFile(README_DEMO_ASSET));

    expect(readmeDemoViolations($svg))->toContain($violation);
})->with([
    'animation over 60 seconds' => ['<style>.late{animation:fade 61s step-end infinite}</style>', 'duration'],
    'delay pushes it over 60 seconds' => ['<style>.late{animation-delay:35s}</style>', 'duration'],
    'e-mail' => ['<text>jane.doe@example.com</text>', 'e-mail'],
    'embedded image' => ['<image href="data:image/png;base64,AAAA"/>', 'external reference'],
    'event handler' => ['<rect onload="run()"/>', 'script'],
    'external link' => ['<a href="https://example.com/page"><text>x</text></a>', 'external reference'],
    'GitHub token' => ['<text>ghp_' . str_repeat('a', 36) . '</text>', 'token'],
    'home directory' => ['<text>~/project</text>', 'local path'],
    'local path' => ['<text>/Users/jane/project</text>', 'local path'],
    'long hex digest' => ['<text>' . str_repeat('0123456789abcdef', 3) . '</text>', 'token'],
    'personal prompt' => ['<text><tspan class="p">jane$ </tspan></text>', 'prompt'],
    'script element' => ['<script>alert(1)</script>', 'script'],
    'SMIL animation over 60 seconds' => ['<rect><animate attributeName="opacity" dur="90s"/></rect>', 'duration'],
    'stylesheet import' => ['<style>@import url(https://example.com/a.css);</style>', 'external reference'],
    'user at host prompt' => ['<text>jane@laptop:~$ gh</text>', 'user name'],
]);

test('a still SVG is not a demo', function (): void {
    $still = (string) preg_replace('~animation[^;}]*[;}]?~', '', readmeDemoFile(README_DEMO_ASSET));

    expect(readmeDemoViolations($still))->toContain('animation');
});

test('the demo is left out of the Composer dist in composer.json and .gitattributes', function (): void {
    /** @var array{archive: array{exclude: list<string>}} $composer */
    $composer = json_decode(readmeDemoFile('composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);

    expect($composer['archive']['exclude'])->toContain('/' . README_DEMO_ASSET)
        ->and(readmeDemoFile('.gitattributes'))->toContain('/' . README_DEMO_ASSET . ' export-ignore');
});

test('the README first screen leads with the value statement, the replay of a finished run, and the two-line installation', function (): void {
    [$firstScreen, $afterWhy] = explode('## Why AI Olympus', readmeDemoFile('README.md'), 2);
    [$valueStatement, $fromDemo] = explode(README_DEMO_ASSET, $firstScreen, 2);

    expect($valueStatement)->toContain('reviewed and tested pull request')
        ->and($fromDemo)->toContain('https://github.com/pekral/ai-olympus/issues/911')
        ->toContain('https://github.com/pekral/ai-olympus/pull/916')
        ->toContain('https://github.com/pekral/ai-olympus/pull/916#pullrequestreview-6336011298')
        ->toContain('composer require pekral/ai-olympus:')
        ->toContain('vendor/bin/ai-olympus install --force')
        ->and($afterWhy)->toContain('## Documentation');
});
