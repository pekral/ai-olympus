<?php

declare(strict_types = 1);

const README_DEMO_ASSET = 'assets/demo-run.gif';
const README_DEMO_TRANSCRIPT = 'assets/demo-run.svg';
const README_DEMO_MAX_SECONDS = 60.0;

/**
 * @return list<string>
 */
function readmeDemoViolations(string $svg): array
{
    $body = str_replace('xmlns="http://www.w3.org/2000/svg"', '', $svg);
    $leaks = array_keys(array_filter(readmeDemoLeakPatterns(), static fn (string $pattern): bool => preg_match($pattern, $body) === 1));

    return [...$leaks, ...readmeDemoPromptViolations($body), ...readmeDemoTimeViolations($body)];
}

/**
 * @return array<string, string>
 */
function readmeDemoLeakPatterns(): array
{
    return [
        'e-mail' => '~[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+~',
        'external reference' => '~https?:|ftp:|//[a-z0-9]|<(?:image|use|foreignObject|iframe|object|embed|link)\b|href\s*=|url\s*\(|@import~i',
        'local path' => '~/Users/|/home/|/private/|/var/|/tmp/|/root/|[A-Za-z]:\\\\|\~/|file:~',
        'script' => '~<script\b|\bon[a-z]+\s*=|javascript:~i',
        'token' => '~gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|xox[abprs]-[A-Za-z0-9-]{10,}|AKIA[0-9A-Z]{16}'
            . '|sk-[A-Za-z0-9]{20,}|eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}|-----BEGIN|Bearer\s+\S|Authorization\s*:'
            . '|(?:token|secret|password|passwd|api[_-]?key)\s*[=:]\s*\S|[A-Za-z0-9_-]{32,}~i',
        'user name' => '~\b[\w.-]+@[\w-]+\s*[:\~$%#]|\bwhoami\b|\blogname\b~',
    ];
}

/**
 * @return list<string>
 */
function readmeDemoPromptViolations(string $svg): array
{
    preg_match_all('~<tspan class="p">([^<]*)</tspan>~', $svg, $prompts);
    $foreign = array_filter($prompts[1], static fn (string $prompt): bool => $prompt !== '$ ');

    return $prompts[1] === [] || $foreign !== [] ? ['prompt'] : [];
}

/**
 * @return list<string>
 */
function readmeDemoTimeViolations(string $svg): array
{
    $seconds = readmeDemoAnimationSeconds($svg);

    return array_keys(array_filter([
        'animation' => $seconds === 0.0,
        'duration' => $seconds !== null && $seconds > README_DEMO_MAX_SECONDS,
        'time value' => $seconds === null,
    ]));
}

function readmeDemoAnimationSeconds(string $svg): ?float
{
    if (preg_match('~<animate|<set|\b(?:dur|begin|repeatDur|style)\s*=|transition~i', $svg) === 1) {
        return null;
    }

    preg_match_all('~animation[^;}"\'<]*~i', $svg, $declarations);
    $seconds = [0.0];

    foreach ($declarations[0] as $declaration) {
        if (preg_match('~^animation:(?:none|k\d+ (\d+(?:\.\d+)?)s step-end infinite)$~', $declaration, $match) !== 1) {
            return null;
        }

        $seconds[] = (float) ($match[1] ?? '0');
    }

    return max($seconds);
}

test('the demo asset has no script, external reference, local path, user name, e-mail, or token and runs at most 60 seconds', function (): void {
    $svg = packageSource(README_DEMO_TRANSCRIPT);

    $violations = readmeDemoViolations($svg);

    expect($violations)->toBe([])
        ->and(readmeDemoAnimationSeconds($svg))->toBeGreaterThan(0.0)->toBeLessThanOrEqual(README_DEMO_MAX_SECONDS);
});

test('the demo check fails on every kind of leak and on a too long animation', function (string $payload, string $violation): void {
    $svg = str_replace('</svg>', $payload . "\n</svg>", packageSource(README_DEMO_TRANSCRIPT));

    expect(readmeDemoViolations($svg))->toContain($violation);
})->with([
    'animation delay' => ['<style>.late{animation-delay:35s}</style>', 'time value'],
    'animation length that cannot be computed' => ['<style>.late{animation:k0 calc(30s * 3) step-end infinite}</style>', 'time value'],
    'animation list' => ['<style>.late{animation:k0 10s step-end infinite,k1 90s step-end infinite}</style>', 'time value'],
    'animation over 60 seconds' => ['<style>.late{animation:k0 61s step-end infinite}</style>', 'duration'],
    'CSS transition' => ['<style>.late{transition:opacity 90s}</style>', 'time value'],
    'e-mail' => ['<text>jane.doe@example.com</text>', 'e-mail'],
    'embedded image' => ['<image href="data:image/png;base64,AAAA"/>', 'external reference'],
    'event handler' => ['<rect onload="run()"/>', 'script'],
    'external link' => ['<a href="https://example.com/page"><text>x</text></a>', 'external reference'],
    'GitHub token' => ['<text>ghp_' . str_repeat('a', 36) . '</text>', 'token'],
    'home directory' => ['<text>~/project</text>', 'local path'],
    'inline style' => ['<rect style="animation:k0 90s step-end infinite"/>', 'time value'],
    'local path' => ['<text>/Users/jane/project</text>', 'local path'],
    'long hex digest' => ['<text>' . str_repeat('0123456789abcdef', 3) . '</text>', 'token'],
    'personal prompt' => ['<text><tspan class="p">jane$ </tspan></text>', 'prompt'],
    'script element' => ['<script>alert(1)</script>', 'script'],
    'SMIL animation' => ['<rect><animate attributeName="opacity" dur="90s"/></rect>', 'time value'],
    'stylesheet import' => ['<style>@import url(https://example.com/a.css);</style>', 'external reference'],
    'user at host prompt' => ['<text>jane@laptop:~$ gh</text>', 'user name'],
]);

test('a still SVG is not a demo', function (): void {
    $still = (string) preg_replace('~animation[^;}]*[;}]?~', '', packageSource(README_DEMO_TRANSCRIPT));

    expect(readmeDemoViolations($still))->toContain('animation');
});

test('the README uses the verified 48.45-second replay of the Claude Code session', function (): void {
    expect(hash('sha256', packageSource(README_DEMO_ASSET)))->toBe('6529e0d7f047a642e6caad1772b58ba9d868f1b8f4afcff769b29ec2a87f76ee');
});

test('the demo is left out of the Composer dist in composer.json and .gitattributes', function (string $asset): void {
    /** @var array{archive: array{exclude: list<string>}} $composer */
    $composer = json_decode(packageSource('composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);

    expect($composer['archive']['exclude'])->toContain('/' . $asset)
        ->and(packageSource('.gitattributes'))->toContain('/' . $asset . ' export-ignore');
})->with([README_DEMO_ASSET, README_DEMO_TRANSCRIPT]);

test('the README first screen leads with the value statement, the replay of a finished run, and the two-line installation', function (): void {
    [$firstScreen, $afterWhy] = explode('## Why AI Olympus', packageSource('README.md'), 2);
    [$valueStatement, $fromDemo] = explode(README_DEMO_ASSET, $firstScreen, 2);

    expect($valueStatement)->toContain('reviewed and tested pull request')
        ->and($fromDemo)->toContain('https://github.com/pekral/ai-olympus/issues/911')
        ->toContain('https://github.com/pekral/ai-olympus/pull/916')
        ->toContain('https://github.com/pekral/ai-olympus/pull/916#pullrequestreview-6336011298')
        ->toContain('composer require pekral/ai-olympus:')
        ->toContain('vendor/bin/ai-olympus install --force')
        ->and($afterWhy)->toContain('## Documentation');

    $afterInstall = trim((string) preg_replace('~^.*?vendor/bin/ai-olympus install --force\n```~s', '', $fromDemo, 1));

    expect($afterInstall)->toStartWith('This needs PHP 8.2 or newer')
        ->and(preg_match('~^#{2,6} ~m', $afterInstall))->toBe(0)
        ->and(substr_count($afterInstall, '```'))->toBe(0);
});
