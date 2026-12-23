<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final readonly class TuiBrowser
{

    /**
     * @param array<string, array<string, array{string, string, string}>> $catalog
     */
    public function __construct(private TuiTerminal $terminal, private array $catalog, private TuiSession $session)
    {
    }

    public function browse(string $category, string $query = ''): bool
    {
        $categories = array_keys($this->catalog);

        if ($category === 'Search') {
            array_unshift($categories, 'Search');
        }

        $sidebar = false;
        $cursor = 0;
        $selected = null;

        while (true) {
            [$width, $height] = $this->terminal->dimensions();
            $size = max(1, min(12, $height - 9));
            $matches = $this->matches($category, $query);
            $total = count($matches);
            $page = intdiv($cursor, $size);
            $pages = max(1, (int) ceil($total / $size));
            $rows = array_slice($matches, $page * $size, $size);
            $title = $query === '' ? $category : $category . '  /  ' . $query;
            $title .= $pages > 1 ? sprintf('   ·   Page %d/%d', $page + 1, $pages) : '';

            if ($selected !== null) {
                $key = $this->detail(...$selected);
                $selected = null;
            } else {
                $this->terminal->clear();
                echo $this->terminal->accent('  ▲  AI OLYMPUS'), "   /   $title\n\n";
                $this->panels($category, $rows, $cursor % $size, $sidebar);
                $help = $width < 70
                    ? '↑↓ Move  ←→ Panels  Enter Open  / Find  Esc Back'
                    : '↑↓ Move   ←→ Panels   Enter Open   / Search   ' . ($pages > 1 ? 'n/p Pages   ' : '') . 'Esc Back';
                echo "\n  ", $help, "\n  > ";
                $key = $this->terminal->key();

                if ($key === 'esc') {
                    return true;
                }
            }

            if ($key === 'q' || $key === 'b') {
                return $key === 'b';
            }

            if ($key === 'left' || $key === 'right' || ($sidebar && $key === 'enter')) {
                $sidebar = $key === 'left';
            } elseif (str_starts_with($key, '/')) {
                $query = trim(substr($key, 1));
                $cursor = 0;
                $sidebar = false;
            } elseif ($key === 'up' || $key === 'down') {
                $delta = $key === 'up' ? -1 : 1;

                if ($sidebar) {
                    $index = (int) array_search($category, $categories, strict: true);
                    $category = $categories[($index + count($categories) + $delta) % count($categories)];
                    $cursor = 0;
                } else {
                    $cursor = ($cursor + $total + $delta) % max(1, $total);
                }
            } elseif ($key === 'n' || $key === 'p') {
                $cursor = max(0, min($pages - 1, $page + ($key === 'n' ? 1 : -1))) * $size;
            } elseif ($key === 'enter' || isset($rows[(int) $key - 1])) {
                $cursor = $key === 'enter' ? $cursor : $page * $size + (int) $key - 1;
                $selected = $matches[$cursor] ?? null;
            }
        }
    }

    /**
     * @return list<array{string, string}>
     */
    private function matches(string $category, string $query): array
    {
        $matches = [];

        foreach ($this->catalog as $group => $entries) {
            if ($category !== 'Search' && $group !== $category) {
                continue;
            }

            foreach ($entries as $name => [$description]) {
                if ($query === '' || stripos($name, $query) !== false || stripos($description, $query) !== false) {
                    $matches[] = [$group, $name];
                }
            }
        }

        return $matches;
    }

    /**
     * @param list<array{string, string}> $rows
     */
    private function panels(string $category, array $rows, int $cursor, bool $sidebar): void
    {
        [$width] = $this->terminal->dimensions();
        $wide = $width >= 70;
        $groups = array_keys($this->catalog);

        if ($category === 'Search') {
            array_unshift($groups, 'Search');
        }

        if ($wide || $sidebar) {
            echo $this->terminal->accent('  EXPLORE             '), $wide ? '│  ' . $this->terminal->accent('ITEMS') : '', "\n";
        }

        $lines = !$wide && $sidebar ? count($groups) : max($wide ? count($groups) : 0, count($rows), 1);

        for ($i = 0; $i < $lines; $i++) {
            if ($wide || $sidebar) {
                $group = $groups[$i] ?? '';
                $count = isset($this->catalog[$group]) ? (string) count($this->catalog[$group]) : '';
                $label = sprintf(' %s  %-12s %3s  ', $category === $group && $sidebar ? '›' : ' ', $group, $count);
                echo $category === $group ? $this->terminal->accent($label) : $label, $wide ? '│' : '';
            }

            if ($wide || !$sidebar) {
                if (isset($rows[$i])) {
                    [$group, $name] = $rows[$i];
                    $active = !$sidebar && $i === $cursor;
                    $label = sprintf(' %s %2d   %s', $active ? '›' : ' ', $i + 1, $name);
                    echo $active ? $this->terminal->accent($label) : $label, $category === 'Search' ? '  ·  ' . $group : '';
                } elseif ($rows === [] && $i === 0) {
                    echo '  No matches. Type / to clear the filter.';
                }
            }

            echo "\n";
        }
    }

    private function detail(string $category, string $name): string
    {
        [$description, $usage, $hint] = $this->catalog[$category][$name];
        $status = '';
        $page = 0;
        $action = 'Continue with ' . $this->session->provider->label();
        $help = $usage === '' ? 'Enter or Esc Back' : "Enter $action   Esc Back";

        while (true) {
            [$width, $height] = $this->terminal->dimensions();
            $wrap = max(20, min($width - 2, 76));
            $usageText = wordwrap($usage, $wrap);
            $size = max(1, $height - 10 - substr_count($usageText . $status, "\n"));
            $pages = array_chunk(explode("\n", wordwrap($description, $wrap)), $size);
            $page = min($page, count($pages) - 1);
            $detail = $usageText . "\n\n" . implode("\n", $pages[$page]) . "\n" . $status;

            if (count($pages) > 1) {
                $detail .= sprintf("\n  Description %d/%d   n/p Pages\n", $page + 1, count($pages));
            }

            $this->terminal->clear();
            echo $this->terminal->accent('  ▲  AI OLYMPUS'), "   /   $category   /   $name\n\n", $detail, "\n  ", $help, "\n  > ";
            $choice = $this->terminal->key();

            if (in_array($choice, ['n', 'p', 'up', 'down'], strict: true)) {
                $page = max(0, $page + (in_array($choice, ['n', 'down'], strict: true) ? 1 : -1));

                continue;
            }

            if ($choice !== 'enter' || $usage === '') {
                return $choice === 'enter' ? 'esc' : $choice;
            }

            $status = "\n" . (new TuiLauncher($this->session))->launch($this->terminal, $category, $name, $hint) . "\n";
        }
    }

}
