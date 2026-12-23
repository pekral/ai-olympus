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
            4 => ['Settings', 'Choose the default provider'],
            5 => ['Statistics', 'Activity and usage'],
            6 => ['Knowledge Graph', 'Find a file, class or symbol'],
            7 => ['Memory', 'Code review statistics'],
        ];
        $keys = array_keys(array_replace(...array_values($sections)));
        $project = $this->context();

        while (true) {
            [$width, $height] = $this->terminal->dimensions();
            $this->terminal->clear();
            $context = $project . '   ·   ' . $session->label();

            if (strlen($context) + 21 > $width) {
                $context = $project . "\n  " . $session->label();
            }

            echo $this->terminal->accent('  ▲  AI OLYMPUS'), strlen($project) + 21 > $width ? "\n  " : '     ', $context, "\n";
            $line = str_repeat('─', min(76, max(1, $width - 5)));
            echo "  $line\n  /  Search skills, agents and workflows…\n";

            foreach ($sections as $heading => $rows) {
                if ($rows === []) {
                    continue;
                }

                echo $height >= 24 && $message === '' ? "\n" : '', $this->terminal->accent('  ' . $heading), "\n";

                foreach ($rows as $key => [$label, $description]) {
                    $active = $keys[$this->cursor] === $key;
                    $row = sprintf(' %s  %s   %-23s', $active ? '›' : ' ', $key, $label);

                    if ($width >= 67) {
                        $row .= '  ' . $description;
                    }

                    echo $active ? $this->terminal->accent($row) : $row, "\n";
                }
            }

            echo $message === '' ? '' : "  $message\n", "  $line\n  ↑↓ Move   Enter Open   / Search   q Quit\n  > ";
            $key = $this->terminal->key();

            if ($key !== 'up' && $key !== 'down') {
                if ($key === 'enter' || $key === 'right') {
                    return (string) $keys[$this->cursor];
                }

                $position = array_search($key, array_map('strval', $keys), strict: true);

                if ($position !== false) {
                    $this->cursor = $position;
                }

                return $key;
            }

            $this->cursor = ($this->cursor + count($keys) + ($key === 'up' ? -1 : 1)) % count($keys);
        }
    }

    private function context(): string
    {
        $project = basename((string) getcwd());

        if (is_file('.git/HEAD') && is_readable('.git/HEAD')) {
            $head = trim((string) file_get_contents('.git/HEAD'));
            $project .= '   ·   ' . (str_starts_with($head, 'ref: refs/heads/') ? substr($head, 16) : substr($head, 0, 8));
        }

        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('pekral/ai-olympus')) {
            $version = InstalledVersions::getPrettyVersion('pekral/ai-olympus');

            if (is_string($version) && preg_match('/^v?\d+\./', $version) === 1) {
                $project .= '   ·   v' . ltrim($version, 'v');
            }
        }

        return (string) preg_replace('/[[:cntrl:]]/', '', $project);
    }

}
