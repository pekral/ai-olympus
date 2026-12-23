<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiBrowser
{

    private int $cursor = 0;

    private bool $sidebar = false;

    private string $category;

    private string $query;

    /**
     * @var list<string>
     */
    private array $categories;

    /**
     * @param array<string, array<string, array{string, string, string}>> $catalog
     */
    public function __construct(private readonly TuiTerminal $terminal, private readonly array $catalog, private readonly TuiSession $session)
    {
    }

    public function browse(string $category, string $query = ''): bool
    {
        $this->categories = array_keys($this->catalog);
        $this->category = $category;
        $this->filter($query);

        if ($category === 'Search') {
            array_unshift($this->categories, 'Search');
        }

        $selected = null;

        while (true) {
            [, $height] = $this->terminal->dimensions();
            $size = max(1, min(12, $height - 9));
            $matches = $this->matches($this->category, $this->query);
            $total = count($matches);
            $page = intdiv($this->cursor, $size);
            $pages = max(1, (int) ceil($total / $size));
            $rows = array_slice($matches, $page * $size, $size);
            $key = $selected === null ? $this->listing($rows, $page, $pages, $size) : $this->detail(...$selected);

            if ($key === 'q') {
                return false;
            }

            if ($key === 'b') {
                return true;
            }

            $selected = $this->selection($key, $matches, $size);
        }
    }

    private function filter(string $query): void
    {
        $this->query = $query;
        $this->cursor = 0;
        $this->sidebar = false;
    }

    private function move(string $key, int $total, int $size): bool
    {
        if ($this->sidebar && $key === 'enter') {
            $key = 'right';
        }

        if (in_array($key, ['left', 'right'], strict: true)) {
            $this->sidebar = $key === 'left';
        } elseif (str_starts_with($key, '/')) {
            $this->filter(trim(substr($key, 1)));
        } elseif (in_array($key, ['up', 'down'], strict: true)) {
            $this->step($key === 'up' ? -1 : 1, $total);
        } else {
            return $this->select($key, $total, $size);
        }

        return false;
    }

    private function select(string $key, int $total, int $size): bool
    {
        $page = intdiv($this->cursor, $size);

        if ($key === 'n' || $key === 'p') {
            $last = intdiv(max(0, $total - 1), $size);
            $this->cursor = max(0, min($last, $page + ($key === 'n' ? 1 : -1))) * $size;

            return false;
        }

        $number = (int) $key;

        if ($number > 0 && $number <= min($size, $total - $page * $size)) {
            $this->cursor = $page * $size + $number - 1;

            return true;
        }

        return $key === 'enter';
    }

    private function step(int $delta, int $total): void
    {
        if (!$this->sidebar) {
            $this->cursor = ($this->cursor + $total + $delta) % max(1, $total);

            return;
        }

        $index = (int) array_search($this->category, $this->categories, strict: true);
        $count = count($this->categories);
        $this->category = $this->categories[($index + $count + $delta) % $count];
        $this->cursor = 0;
    }

    /**
     * @param list<array{string, string}> $rows
     */
    private function listing(array $rows, int $page, int $pages, int $size): string
    {
        [$width] = $this->terminal->dimensions();
        $title = $this->category . ($this->query === '' ? '' : '  /  ' . $this->query);
        $title .= $pages > 1 ? sprintf('   ·   Page %d/%d', $page + 1, $pages) : '';
        $this->terminal->clear();
        echo $this->terminal->accent('  ▲  AI OLYMPUS'), TuiTerminal::plain("   /   $title\n\n");
        $this->panels($rows, $this->cursor % $size, $width >= 70);
        $help = $width < 70
            ? '↑↓ Move  ←→ Panels  Enter Open  / Find  Esc Back'
            : '↑↓ Move   ←→ Panels   Enter Open   / Search   ' . ($pages > 1 ? 'n/p Pages   ' : '') . 'Esc Back';
        echo "\n  ", $help, "\n  > ";
        $key = $this->terminal->key();

        return $key === 'esc' ? 'b' : $key;
    }

    /**
     * @return list<array{string, string}>
     */
    private function matches(string $category, string $query): array
    {
        $matches = [];

        $groups = $category === 'Search' ? $this->catalog : [$category => $this->catalog[$category]];

        foreach ($groups as $group => $entries) {
            foreach ($entries as $name => [$description]) {
                if (stripos($name . "\n" . $description, $query) !== false) {
                    $matches[] = [$group, $name];
                }
            }
        }

        return $matches;
    }

    /**
     * @param list<array{string, string}> $rows
     */
    private function panels(array $rows, int $cursor, bool $wide): void
    {
        $groups = $this->groups();
        $left = $wide || $this->sidebar;
        $right = $wide || !$this->sidebar;

        $this->headings($left, $wide);

        $lines = max($left ? count($groups) : 0, $right ? count($rows) : 0, 1);

        for ($i = 0; $i < $lines; $i++) {
            echo $this->row(new TuiBrowserRow($left, $right, $groups[$i] ?? '', $rows[$i] ?? null, $i, $cursor)), "\n";
        }
    }

    private function row(TuiBrowserRow $row): string
    {
        $line = $row->left ? $this->group($row->group) : '';

        if (!$row->right) {
            return $line;
        }

        $line .= $row->left ? '│' : '';

        if ($row->item === null) {
            return $line . ($row->index === 0 ? '  No matches. Type / to clear the filter.' : '');
        }

        return $line . $this->item($row->item, $row->index, $row->cursor);
    }

    /**
     * @param array{string, string} $item
     */
    private function item(array $item, int $index, int $cursor): string
    {
        $active = !$this->sidebar && $index === $cursor;
        $label = sprintf(' %s %2d   %s', $active ? '›' : ' ', $index + 1, TuiTerminal::plain($item[1]));
        $line = $active ? $this->terminal->accent($label) : $label;

        return $line . ($this->category === 'Search' ? '  ·  ' . $item[0] : '');
    }

    private function group(string $group): string
    {
        $count = isset($this->catalog[$group]) ? (string) count($this->catalog[$group]) : '';
        $label = sprintf(' %s  %-12s %3s  ', $this->category === $group && $this->sidebar ? '›' : ' ', $group, $count);

        return $this->category === $group ? $this->terminal->accent($label) : $label;
    }

    private function detail(string $category, string $name): string
    {
        [$description, $usage, $hint] = $this->catalog[$category][$name];
        $status = '';
        $page = 0;
        $action = 'Continue with ' . $this->session->provider->label();
        $help = $this->help($usage, $action);

        while (true) {
            [$detail, $page] = $this->description($description, $usage, $status, $page);
            $this->terminal->clear();
            echo $this->terminal->accent('  ▲  AI OLYMPUS'), TuiTerminal::plain("   /   $category   /   $name\n\n" . $detail), "\n  ", $help, "\n  > ";
            $choice = $this->terminal->key();

            if (in_array($choice, ['n', 'p', 'up', 'down'], strict: true)) {
                $page = $this->nextPage($choice, $page);

                continue;
            }

            if ($choice !== 'enter' || $usage === '') {
                return $this->back($choice);
            }

            $status = "\n" . (new TuiLauncher($this->session))->launch($this->terminal, $category, $name, $hint) . "\n";
        }
    }

    /**
     * @return array{string, int}
     */
    private function description(string $description, string $usage, string $status, int $page): array
    {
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

        return [$detail, $page];
    }

    private function help(string $usage, string $action): string
    {
        return $usage === '' ? 'Enter or Esc Back' : "Enter $action   Esc Back";
    }

    private function nextPage(string $choice, int $page): int
    {
        return max(0, $page + (in_array($choice, ['n', 'down'], strict: true) ? 1 : -1));
    }

    /**
     * @param list<array{string, string}> $matches
     * @return array{string, string}|null
     */
    private function selection(string $key, array $matches, int $size): ?array
    {
        return $this->move($key, count($matches), $size) ? ($matches[$this->cursor] ?? null) : null;
    }

    /**
     * @return list<string>
     */
    private function groups(): array
    {
        return $this->category === 'Search' ? $this->categories : array_keys($this->catalog);
    }

    private function headings(bool $left, bool $wide): void
    {
        if ($left) {
            echo $this->terminal->accent('  EXPLORE             '), $wide ? '│  ' . $this->terminal->accent('ITEMS') : '', "\n";
        }
    }

    private function back(string $choice): string
    {
        return $choice === 'enter' ? 'esc' : $choice;
    }

}
