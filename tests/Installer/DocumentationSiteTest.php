<?php

declare(strict_types = 1);

/**
 * @return list<string>
 */
function documentationSitePages(): array
{
    return ['README.md', 'docs/agents.md', 'docs/commands.md', 'docs/installation.md', 'docs/rules.md', 'docs/skills.md', 'docs/workflows.md'];
}

/**
 * @return array{
 *     url: string,
 *     baseurl: string,
 *     repository_links: list<string>,
 *     defaults: list<array{scope: array{path: string}, values: array<string, string>}>,
 *     exclude: list<string>
 * }
 */
function documentationSiteConfig(): array
{
    $yamlWithJsonBody = (string) file_get_contents(dirname(__DIR__, 2) . '/_config.yml');

    /**
     * @var array{
     *     url: string,
     *     baseurl: string,
     *     repository_links: list<string>,
     *     defaults: list<array{scope: array{path: string}, values: array<string, string>}>,
     *     exclude: list<string>
     * } $config
     */
    $config = json_decode((string) preg_replace('/\A(?:#[^\n]*\n)+/', '', $yamlWithJsonBody), associative: true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($config));

    return $config;
}

/**
 * @return list<string>
 */
function documentationSitePathWithAncestors(string $path): array
{
    return $path === '.' ? [] : [$path, ...documentationSitePathWithAncestors(dirname($path))];
}

function documentationSiteExcluded(string $path): bool
{
    $matchingItems = array_filter(
        documentationSiteConfig()['exclude'],
        static fn (string $item): bool => array_filter(
            documentationSitePathWithAncestors($path),
            static fn (string $entry): bool => fnmatch($item, $entry) || str_starts_with($entry, $item),
        ) !== [],
    );

    return $matchingItems !== [];
}

function documentationSiteIgnoredByGit(string $path, bool $isDirectory): bool
{
    $lines = file(dirname(__DIR__, 2) . '/.gitignore', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $patterns = array_filter($lines === false ? [] : $lines, static fn (string $line): bool => !str_starts_with($line, '#'));
    $matchingPatterns = array_filter(
        $patterns,
        static fn (string $pattern): bool => ($isDirectory || !str_ends_with($pattern, '/'))
            && fnmatch(trim($pattern, '/'), str_contains(rtrim($pattern, '/'), '/') ? $path : basename($path), FNM_PATHNAME),
    );

    return $matchingPatterns !== [];
}

function documentationSiteResolve(string $page, string $link): string
{
    $segments = [];

    foreach (explode('/', dirname($page) . '/' . (string) preg_replace('/[?#].*$/', '', $link)) as $segment) {
        if ($segment === '..') {
            array_pop($segments);
        } elseif (!in_array($segment, ['', '.'], strict: true)) {
            $segments[] = $segment;
        }
    }

    return implode('/', $segments);
}

/**
 * @return list<array{string, string, bool}>
 */
function documentationSiteLinksIn(string $page, string $markdown): array
{
    $markdownWithoutCode = (string) preg_replace(['/^```.*?^```/ms', '/`[^`\n]*`/'], '', $markdown);
    preg_match_all('/(!\[[^\]]*)?\]\(([^)\s]+)|(href|src)="([^"]+)"/', $markdownWithoutCode, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
    $links = [];

    foreach ($matches as $match) {
        $link = $match[4] ?? $match[2] ?? '';
        $embedded = isset($match[4]) ? $match[3] === 'src' : isset($match[1]);

        if (preg_match('~^(?:$|#|//|[a-z][a-z0-9+.-]*:)~i', $link) !== 1) {
            $links[($embedded ? '!' : '') . $link] = [$link, documentationSiteResolve($page, $link), $embedded];
        }
    }

    return array_values($links);
}

/**
 * @return list<array{string, string, bool}>
 */
function documentationSiteLinks(string $page): array
{
    return documentationSiteLinksIn($page, (string) file_get_contents(dirname(__DIR__, 2) . '/' . $page));
}

function documentationSiteRepositoryLink(string $page, string $link): bool
{
    $up = str_contains($page, '/') ? '../' : '';
    $matchingEntries = array_filter(
        documentationSiteConfig()['repository_links'],
        static fn (string $entry): bool => str_ends_with($entry, '/')
            ? str_starts_with($link, $up . $entry)
            : $link === $up . $entry || str_starts_with($link, $up . $entry . '#'),
    );

    return $matchingEntries !== [];
}

/**
 * @param list<array{string, string, bool}> $links
 * @return list<string>
 */
function documentationSiteUnreachable(string $page, array $links): array
{
    $published = documentationSitePublished();
    $unreachable = array_filter(
        $links,
        static fn (array $link): bool => !in_array($link[1], $published, strict: true)
            && ($link[2] || !documentationSiteRepositoryLink($page, $link[0])),
    );

    return array_values(array_column($unreachable, 0));
}

/**
 * @return list<string>
 */
function documentationSitePublished(): array
{
    $links = array_merge(...array_map(documentationSiteLinks(...), documentationSitePages()));
    $images = array_filter(
        $links,
        static fn (array $link): bool => $link[2] || $link[1] === 'assets/demo-run.svg' || preg_match('/\.(?:png|webp)$/', $link[1]) === 1,
    );

    return array_values(array_unique([...documentationSitePages(), 'llms.txt', ...array_column($images, 1)]));
}

/**
 * @param list<string> $allowed
 * @return list<string>
 */
function documentationSiteUncovered(string $directory, array $allowed): array
{
    $root = dirname(__DIR__, 2);
    $uncovered = [];

    foreach (array_diff((array) scandir($root . '/' . $directory), ['.', '..', '.git']) as $name) {
        $path = ltrim($directory . '/' . $name, '/');
        $isDirectory = is_dir($root . '/' . $path);

        if (in_array($path, $allowed, strict: true) || documentationSiteExcluded($path) || documentationSiteIgnoredByGit($path, $isDirectory)) {
            continue;
        }

        $uncovered = [...$uncovered, ...($isDirectory ? documentationSiteUncovered($path, $allowed) : [$path])];
    }

    return $uncovered;
}

function documentationSitePageUrl(string $page): string
{
    $config = documentationSiteConfig();
    $pagePath = $page === 'README.md' ? '' : (string) preg_replace('/\.md$/', '.html', $page);

    return $config['url'] . $config['baseurl'] . '/' . $pagePath;
}

test('the site publishes only the allowlisted pages, llms.txt, and the images they reference (issue #744)', function (): void {
    $published = documentationSitePublished();
    $allowed = [...$published, '_config.yml', '_layouts/default.html'];

    expect(documentationSiteUncovered('', $allowed))->toBe([])
        ->and(array_values(array_filter($published, documentationSiteExcluded(...))))->toBe([])
        ->and(array_values(array_filter($published, static fn (string $path): bool => !is_file(dirname(__DIR__, 2) . '/' . $path))))->toBe([])
        ->and($published)->toContain('assets/demo-run.gif', 'assets/demo-run.svg', 'assets/agents/thumbnails/krang.png');
});

test('the site excludes {0} (issue #744)', function (string $path): void {
    expect(file_exists(dirname(__DIR__, 2) . '/' . $path))->toBeTrue()
        ->and(documentationSiteExcluded($path))->toBeTrue();
})->with([
    'skills/security-review/datasets',
    'tests',
    'docs/memory',
    'docs/marketing',
    'assets/agents/preview.html',
]);

test('every published page has its own title and description (issue #744)', function (): void {
    $pages = documentationSitePages();
    $values = array_column(
        array_map(static fn (array $default): array => [$default['scope']['path'], $default['values']], documentationSiteConfig()['defaults']),
        1,
        0,
    );

    expect(array_keys($values))->toEqualCanonicalizing($pages)
        ->and([...array_column($values, 'title'), ...array_column($values, 'description')])->not->toContain('')
        ->and(array_unique(array_column($values, 'title')))->toHaveCount(count($pages))
        ->and(array_unique(array_column($values, 'description')))->toHaveCount(count($pages));
});

test('every link of a published page reaches a published file or the repository on GitHub (issue #744)', function (string $page): void {
    expect(documentationSiteUnreachable($page, documentationSiteLinks($page)))->toBe([]);
})->with(documentationSitePages());

test(
    'an embedded link reaches only a published file, while a plain link may reach the repository on GitHub (issue #744)',
    function (string $markdown, string $unreachable): void {
        expect(implode(' ', documentationSiteUnreachable('docs/agents.md', documentationSiteLinksIn('docs/agents.md', $markdown))))->toBe($unreachable);
    },
)->with([
    'a Markdown image on an unpublished repository path' => ['![x](../skills/a/b.png)', '../skills/a/b.png'],
    'a Markdown image on a published file' => ['![x](../assets/agents/thumbnails/krang.png)', ''],
    'a plain link to a repository path' => ['[x](../skills/a/)', ''],
    'a src attribute on an unpublished repository path' => ['<img src="../skills/a/b.svg">', '../skills/a/b.svg'],
]);

test('{0} carries no Liquid syntax that GitHub Pages would render (issue #744)', function (string $page): void {
    expect((string) file_get_contents(dirname(__DIR__, 2) . '/' . $page))->not->toMatch('/\{\{|\{%/');
})->with(documentationSitePages());

test('llms.txt links every published page of the site (issue #744)', function (): void {
    $summary = (string) file_get_contents(dirname(__DIR__, 2) . '/llms.txt');

    expect($summary)->toContain(...array_map(
        static fn (string $page): string => '](' . documentationSitePageUrl($page) . ')',
        documentationSitePages(),
    ));
});

test('the Composer package names the site as its homepage (issue #744)', function (): void {
    /** @var array{homepage: string} $composer */
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);

    expect($composer['homepage'])->toBe('https://pekral.github.io/ai-olympus/')
        ->and(documentationSitePageUrl('README.md'))->toBe($composer['homepage']);
});
