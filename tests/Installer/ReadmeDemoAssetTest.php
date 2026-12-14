<?php

declare(strict_types = 1);

const README_DEMO_ASSET = 'assets/demo-run.svg';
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
    $seconds = readmeDemoLongestAnimation($svg);

    return array_keys(array_filter([
        'animation' => $seconds === 0.0,
        'duration' => $seconds > README_DEMO_MAX_SECONDS,
        'time value' => readmeDemoDeclaredTimes($svg)['unreadable'] > 0,
    ]));
}

function readmeDemoLongestAnimation(string $svg): float
{
    $times = readmeDemoDeclaredTimes($svg);
    $longest = max([0.0, ...$times['duration']]);

    return $longest === 0.0 ? 0.0 : $longest + max([0.0, ...$times['delay']]);
}

/**
 * @param list<float> $duration
 * @param list<float> $delay
 * @return array{duration: list<float>, delay: list<float>, unreadable: int}
 */
function readmeDemoTimes(array $duration = [], array $delay = [], int $unreadable = 0): array
{
    return ['duration' => $duration, 'delay' => $delay, 'unreadable' => $unreadable];
}

/**
 * @param array{duration: list<float>, delay: list<float>, unreadable: int} $first
 * @param array{duration: list<float>, delay: list<float>, unreadable: int} $second
 * @return array{duration: list<float>, delay: list<float>, unreadable: int}
 */
function readmeDemoMergeTimes(array $first, array $second): array
{
    return readmeDemoTimes(
        [...$first['duration'], ...$second['duration']],
        [...$first['delay'], ...$second['delay']],
        $first['unreadable'] + $second['unreadable'],
    );
}

/**
 * @return array{duration: list<float>, delay: list<float>, unreadable: int}
 */
function readmeDemoDeclaredTimes(string $svg): array
{
    return readmeDemoMergeTimes(readmeDemoCssTimes($svg), readmeDemoSmilTimes($svg));
}

/**
 * @return array{duration: list<float>, delay: list<float>, unreadable: int}
 */
function readmeDemoCssTimes(string $svg): array
{
    preg_match_all('~animation(-duration|-delay)?(?:\s|/\*.*?\*/)*:\s*([^;}"\'<>!]*)~is', $svg, $css, PREG_SET_ORDER);

    return array_reduce(
        $css,
        static fn (array $times, array $match): array => readmeDemoMergeTimes($times, readmeDemoCssDeclarationTimes(strtolower($match[1]), $match[2])),
        readmeDemoTimes(),
    );
}

/**
 * @return array{duration: list<float>, delay: list<float>, unreadable: int}
 */
function readmeDemoCssDeclarationTimes(string $property, string $value): array
{
    if (preg_match('~(?:var|calc)\s*\(~i', $value) === 1) {
        return readmeDemoTimes(unreadable: 1);
    }

    return array_reduce(
        explode(',', (string) preg_replace('~\([^)]*\)~', '', $value)),
        static fn (array $times, string $part): array => readmeDemoMergeTimes($times, readmeDemoCssPartTimes($property, $part)),
        readmeDemoTimes(),
    );
}

/**
 * @return array{duration: list<float>, delay: list<float>, unreadable: int}
 */
function readmeDemoCssPartTimes(string $property, string $part): array
{
    preg_match_all('~\S+~', $part, $found);
    $tokens = $found[0];
    $declared = readmeDemoDeclaredSeconds($tokens);
    $missing = $property !== '' && $declared === [] && strtolower(trim($part)) !== 'auto';
    $unreadable = readmeDemoUnreadableTokens($tokens) + (int) $missing;

    return match ($property) {
        '-delay' => readmeDemoTimes(delay: [max([0.0, ...$declared])], unreadable: $unreadable),
        '-duration' => readmeDemoTimes(duration: [max([0.0, ...$declared])], unreadable: $unreadable),
        default => readmeDemoTimes(duration: [$declared[0] ?? 0.0], delay: [$declared[1] ?? 0.0], unreadable: $unreadable),
    };
}

/**
 * @param list<string> $tokens
 * @return list<float>
 */
function readmeDemoDeclaredSeconds(array $tokens): array
{
    $declared = [];

    foreach ($tokens as $token) {
        $seconds = readmeDemoCssSeconds($token);

        if ($seconds !== null) {
            $declared[] = $seconds;
        }
    }

    return $declared;
}

/**
 * @param list<string> $tokens
 */
function readmeDemoUnreadableTokens(array $tokens): int
{
    return count(array_filter(
        $tokens,
        static fn (string $token): bool => readmeDemoCssSeconds($token) === null
            && preg_match('~^[+-]?\.?\d~', $token) === 1
            && preg_match('~^[+-]?\d*\.?\d+$~', $token) !== 1,
    ));
}

/**
 * @return array{duration: list<float>, delay: list<float>, unreadable: int}
 */
function readmeDemoSmilTimes(string $svg): array
{
    preg_match_all('~\b(dur|repeatDur|begin)\s*=\s*(["\'])(.*?)\2~i', $svg, $smil, PREG_SET_ORDER);

    return array_reduce(
        $smil,
        static fn (array $times, array $match): array => readmeDemoMergeTimes($times, readmeDemoSmilAttributeTimes(strtolower($match[1]), $match[3])),
        readmeDemoTimes(),
    );
}

/**
 * @return array{duration: list<float>, delay: list<float>, unreadable: int}
 */
function readmeDemoSmilAttributeTimes(string $attribute, string $value): array
{
    $times = readmeDemoTimes();

    foreach (explode(';', $value) as $item) {
        $seconds = readmeDemoClockSeconds($item);

        if ($seconds === null) {
            $times['unreadable']++;

            continue;
        }

        $times[$attribute === 'begin' ? 'delay' : 'duration'][] = $seconds;
    }

    return $times;
}

function readmeDemoCssSeconds(string $time): ?float
{
    if (preg_match('~^([+-]?\d*\.?\d+)(ms|s)$~i', $time, $match) !== 1) {
        return null;
    }

    return strtolower($match[2]) === 'ms' ? (float) $match[1] / 1_000 : (float) $match[1];
}

function readmeDemoClockSeconds(string $time): ?float
{
    $time = strtolower(trim($time));

    if ($time === 'indefinite') {
        return INF;
    }

    if (preg_match('~^[+-]?(?:(\d+):)?(\d+):(\d+(?:\.\d+)?)$~', $time, $clock) === 1) {
        return (float) $clock[1] * 3_600 + (float) $clock[2] * 60 + (float) $clock[3];
    }

    if (preg_match('~^([+-]?\d*\.?\d+)(h|min|s|ms)?$~', $time, $count) !== 1) {
        return null;
    }

    return (float) $count[1] * ['h' => 3_600.0, 'min' => 60.0, 's' => 1.0, 'ms' => 0.001, '' => 1.0][$count[2] ?? ''];
}

test('the demo asset has no script, external reference, local path, user name, e-mail, or token and runs at most 60 seconds', function (): void {
    $svg = packageSource(README_DEMO_ASSET);

    $violations = readmeDemoViolations($svg);

    expect($violations)->toBe([])
        ->and(readmeDemoLongestAnimation($svg))->toBeGreaterThan(0.0)->toBeLessThanOrEqual(README_DEMO_MAX_SECONDS);
});

test('the demo check fails on every kind of leak and on a too long animation', function (string $payload, string $violation): void {
    $svg = str_replace('</svg>', $payload . "\n</svg>", packageSource(README_DEMO_ASSET));

    expect(readmeDemoViolations($svg))->toContain($violation);
})->with([
    'animation over 60 seconds' => ['<style>.late{animation:fade 61s step-end infinite}</style>', 'duration'],
    'comment between the property and the colon' => ['<style>.late{animation/**/:fade 90s}</style>', 'duration'],
    'delay pushes it over 60 seconds' => ['<style>.late{animation-delay:35s}</style>', 'duration'],
    'duration in exponent notation' => ['<style>.late{animation-delay:1e2s}</style>', 'time value'],
    'duration list with the long value first' => ['<style>.late{animation-duration:90s,10s}</style>', 'duration'],
    'duration list with the long value last' => ['<style>.late{animation-duration:10s,90s}</style>', 'duration'],
    'duration that cannot be computed' => ['<style>.late{animation-duration:calc(30s * 3)}</style>', 'time value'],
    'duration with an unknown unit' => ['<style>.late{animation-duration:2m}</style>', 'time value'],
    'e-mail' => ['<text>jane.doe@example.com</text>', 'e-mail'],
    'embedded image' => ['<image href="data:image/png;base64,AAAA"/>', 'external reference'],
    'event handler' => ['<rect onload="run()"/>', 'script'],
    'external link' => ['<a href="https://example.com/page"><text>x</text></a>', 'external reference'],
    'GitHub token' => ['<text>ghp_' . str_repeat('a', 36) . '</text>', 'token'],
    'home directory' => ['<text>~/project</text>', 'local path'],
    'important flag after a space' => ['<style>.late{animation-duration:90s !important}</style>', 'duration'],
    'important flag right after the value' => ['<style>.late{animation:fade 90s!important}</style>', 'duration'],
    'inline style delay without a semicolon' => ['<rect style="animation-duration:1s;animation-delay:70s"/>', 'duration'],
    'inline style duration without a semicolon' => ['<rect style="animation-duration:90s"/>', 'duration'],
    'inline style shorthand in single quotes' => ['<rect style=\'animation:fade 90s\'/>', 'duration'],
    'inline style shorthand without a semicolon' => ['<rect style="animation:fade 90s"/>', 'duration'],
    'local path' => ['<text>/Users/jane/project</text>', 'local path'],
    'long hex digest' => ['<text>' . str_repeat('0123456789abcdef', 3) . '</text>', 'token'],
    'personal prompt' => ['<text><tspan class="p">jane$ </tspan></text>', 'prompt'],
    'script element' => ['<script>alert(1)</script>', 'script'],
    'shorthand list with a timing function' => ['<style>.late{animation:a 10s cubic-bezier(0.1,0.2,0.3,0.4),b 90s linear}</style>', 'duration'],
    'shorthand list with the long value first' => ['<style>.late{animation:a 90s step-end,b 10s step-end}</style>', 'duration'],
    'SMIL animation over 60 seconds' => ['<rect><animate attributeName="opacity" dur="90s"/></rect>', 'duration'],
    'SMIL clock value' => ['<rect><animate attributeName="opacity" dur="0:01:30"/></rect>', 'duration'],
    'SMIL indefinite animation' => ['<rect><animate attributeName="opacity" dur="indefinite"/></rect>', 'duration'],
    'SMIL minutes' => ['<rect><animate attributeName="opacity" dur="1.5min"/></rect>', 'duration'],
    'SMIL repeat duration' => ['<rect><animate attributeName="opacity" dur="1s" repeatDur="90s"/></rect>', 'duration'],
    'SMIL seconds without a unit' => ['<rect><animate attributeName="opacity" dur="90"/></rect>', 'duration'],
    'SMIL start list over 60 seconds' => ['<rect><animate attributeName="opacity" dur="30s" begin="0s;40s"/></rect>', 'duration'],
    'SMIL time that cannot be read' => ['<rect><animate attributeName="opacity" dur="soon"/></rect>', 'time value'],
    'style element without braces or a semicolon' => ['<style>animation:fade 90s</style>', 'duration'],
    'stylesheet import' => ['<style>@import url(https://example.com/a.css);</style>', 'external reference'],
    'upper-case millisecond unit' => ['<style>.late{animation:fade 61000MS step-end infinite}</style>', 'duration'],
    'upper-case unit' => ['<style>.late{animation:fade 61S step-end infinite}</style>', 'duration'],
    'user at host prompt' => ['<text>jane@laptop:~$ gh</text>', 'user name'],
    'value closed by a CDATA end' => ['<style><![CDATA[.late{animation:fade 90s]]></style>', 'time value'],
]);

test('a still SVG is not a demo', function (): void {
    $still = (string) preg_replace('~animation[^;}]*[;}]?~', '', packageSource(README_DEMO_ASSET));

    expect(readmeDemoViolations($still))->toContain('animation');
});

test('the demo is left out of the Composer dist in composer.json and .gitattributes', function (): void {
    /** @var array{archive: array{exclude: list<string>}} $composer */
    $composer = json_decode(packageSource('composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);

    expect($composer['archive']['exclude'])->toContain('/' . README_DEMO_ASSET)
        ->and(packageSource('.gitattributes'))->toContain('/' . README_DEMO_ASSET . ' export-ignore');
});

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

    // Only the install paragraph may sit between the Composer install block and `## Why AI Olympus`.
    $afterInstall = trim((string) preg_replace('~^.*?vendor/bin/ai-olympus install --force\n```~s', '', $fromDemo, 1));

    expect($afterInstall)->toStartWith('This needs PHP 8.2 or newer')
        ->and(preg_match('~^#{2,6} ~m', $afterInstall))->toBe(0)
        ->and(substr_count($afterInstall, '```'))->toBe(0);
});
