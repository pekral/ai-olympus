<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use Composer\InstalledVersions;

final class TuiDashboard
{

    public const ACTIONS = [
        'r' => ['prepare-issue-for-merge', 'Resolve an issue', 'Krang · Prepare a pull request'],
        'v' => ['report-code-review', 'Review a pull request', 'Krang · Review and publish findings'],
    ];

    private int $cursor = 0;

    public function __construct(private readonly TuiTerminal $terminal)
    {
    }

    /**
     * @param array<string, array<string, array{string, string, string}>> $catalog
     */
    public function choose(array $catalog, TuiSession $session, string $message): string
    {
        $sections = $this->sections($catalog);
        $keys = array_keys(array_replace(...array_values($sections)));
        $project = $this->context();

        while (true) {
            [$width, $height] = $this->terminal->dimensions();
            $this->terminal->clear();
            $line = $this->header($project, $session, $width);

            $space = $height >= 30 && $message === '';
            $section = new TuiDashboardSection($keys[$this->cursor], $width, $space);

            $this->render($sections, $section, $session);

            $message = TuiTerminal::plain($message);
            echo $message === '' ? '' : "  $message\n", "  $line\n  ↑↓ Move   Enter Open   / Search   q Quit\n  > ";
            $key = $this->terminal->key();

            if (!in_array($key, ['up', 'down'], strict: true)) {
                return $this->shortcut($keys, $key);
            }

            $this->move($key, count($keys));
        }
    }

    /**
     * @param array<string, array<int|string, array{string, string}>> $sections
     */
    private function render(array $sections, TuiDashboardSection $section, TuiSession $session): void
    {
        foreach ($sections as $heading => $rows) {
            if ($heading === 'WORKSPACE') {
                $this->workspace($session, $rows, $section);

                continue;
            }

            $this->section($heading, $rows, $section);
        }
    }

    private function context(): string
    {
        $project = basename((string) getcwd());

        if (is_file('.git/HEAD') && is_readable('.git/HEAD')) {
            $head = trim((string) file_get_contents('.git/HEAD'));
            $project .= '   ·   ' . (str_starts_with($head, 'ref: refs/heads/') ? substr($head, 16) : substr($head, 0, 8));
        }

        $project .= $this->version();

        return (string) preg_replace('/[[:cntrl:]]/', '', $project);
    }

    /**
     * @param array<string, array<string, array{string, string, string}>> $catalog
     * @return array<string, array<int|string, array{string, string}>>
     */
    private function sections(array $catalog): array
    {
        $sections = ['QUICK ACTIONS' => []];

        foreach (self::ACTIONS as $key => [$name, $label, $description]) {
            if (isset($catalog['Workflows'][$name])) {
                $sections['QUICK ACTIONS'][$key] = [$label, $description];
            }
        }

        foreach (array_keys($catalog) as $index => $category) {
            $sections['EXPLORE'][$index + 1] = [$category, count($catalog[$category]) . ' available'];
        }

        $sections['WORKSPACE'] = [
            4 => ['Settings', 'Provider, model and effort'],
        ];
        $sections['PROJECT'] = [
            'c' => ['Project settings', 'AI Olympus in composer.json'],
            5 => ['Statistics', 'Activity and usage'],
            6 => ['Knowledge Graph', 'Find a file, class or symbol'],
            7 => ['Memory', 'Code review statistics'],
        ];
        $sections['CONSOLE TOOLS'] = [
            8 => ['Check connections', 'GitHub (gh) and Jira (acli)'],
        ];

        return $sections;
    }

    private function header(string $project, TuiSession $session, int $width): string
    {
        $context = $project . '   ·   ' . $session->label();

        if (strlen($context) + 21 > $width) {
            $context = $project . "\n  " . $session->label();
        }

        echo $this->terminal->accent('  ▲  AI OLYMPUS'), strlen($project) + 21 > $width ? "\n  " : '     ', $context, "\n";
        $line = str_repeat('─', min(76, max(1, $width - 5)));
        echo "  $line\n  /  Search skills, agents and workflows…\n";

        return $line;
    }

    /**
     * @param array<int|string, array{string, string}> $rows
     */
    private function section(string $heading, array $rows, TuiDashboardSection $section): void
    {
        if ($rows === []) {
            return;
        }

        echo str_repeat("\n", (int) $section->space), $this->terminal->accent('  ' . $heading), "\n";

        $this->rows($rows, $section);
    }

    /**
     * @param array<int|string, array{string, string}> $rows
     */
    private function workspace(TuiSession $session, array $rows, TuiDashboardSection $section): void
    {
        echo str_repeat("\n", (int) $section->space), $this->terminal->accent('  WORKSPACE'), "\n";
        $model = $session->modelLabel();
        $effort = $session->effortLabel();
        $available = max(4, $section->width - 26 - strlen($effort));
        $name = strlen($model) > $available ? substr($model, 0, $available - 1) . '…' : $model;
        echo "    Model  $name   ·   Effort  $effort\n";

        $this->rows($rows, $section);
    }

    /**
     * @param array<int|string, array{string, string}> $rows
     */
    private function rows(array $rows, TuiDashboardSection $section): void
    {
        foreach ($rows as $key => [$label, $description]) {
            $active = $section->selected === $key;
            $row = sprintf(' %s  %s   %-23s', $active ? '›' : ' ', $key, $label);

            $row .= $section->width >= 67 ? '  ' . $description : '';

            echo $active ? $this->terminal->accent($row) : $row, "\n";
        }
    }

    /**
     * @param list<int|string> $keys
     */
    private function shortcut(array $keys, string $key): string
    {
        if ($key === 'enter' || $key === 'right') {
            return (string) $keys[$this->cursor];
        }

        $position = array_search($key, array_map('strval', $keys), strict: true);

        if ($position !== false) {
            $this->cursor = $position;
        }

        return $key;
    }

    private function version(): string
    {
        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('pekral/ai-olympus')) {
            $version = InstalledVersions::getPrettyVersion('pekral/ai-olympus');

            if (is_string($version) && preg_match('/^v?\d+\./', $version) === 1) {
                return '   ·   v' . ltrim($version, 'v');
            }
        }

        return '';
    }

    private function move(string $key, int $count): void
    {
        $this->cursor = ($this->cursor + $count + ($key === 'up' ? -1 : 1)) % $count;
    }

}
