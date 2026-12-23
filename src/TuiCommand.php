<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiCommand
{

    /**
     * @param resource $input
     */
    public static function run(string $root, $input): void
    {
        $terminal = new TuiTerminal($input);
        $terminal->fullscreen(active: true);

        try {
            self::dashboard($root, $terminal);
        } finally {
            $terminal->fullscreen(active: false);
        }
    }

    private static function dashboard(string $root, TuiTerminal $terminal): void
    {
        $default = TuiProvider::load();

        do {
            $provider = $default->choose($terminal);

            if (!$provider instanceof TuiProvider) {
                return;
            }

            $session = TuiSession::choose($terminal, $provider);
        } while (!$session instanceof TuiSession);

        $catalog = [];
        $categories = ['Skills', 'Agents', 'Workflows'];

        foreach ($categories as $category) {
            $catalog[$category] = self::entries($root, $category === 'Workflows' ? 'commands' : strtolower($category));
        }

        $dashboard = new TuiDashboard($terminal);
        $message = '';

        while (true) {
            $choice = $dashboard->choose($catalog, $session, $message);
            $message = '';

            if ($choice === 'esc' && !$terminal->confirmExit()) {
                continue;
            }

            if (in_array($choice, ['q', 'b', 'esc'], strict: true)) {
                return;
            }

            if ($choice === '4') {
                $selected = $default->choose($terminal, settings: true);

                if (!$selected instanceof TuiProvider) {
                    continue;
                }

                $next = $selected === TuiProvider::Ask ? $session : TuiSession::choose($terminal, $selected);

                if (!$next instanceof TuiSession) {
                    continue;
                }

                if ($selected !== $default && !$selected->save()) {
                    $message = 'Could not save the default provider. Check your AI Olympus home directory.';

                    continue;
                }

                $default = $selected;
                $message = 'Default provider: ' . $default->label();

                $session = $next;

                continue;
            }

            $browser = new TuiBrowser($terminal, $catalog, $session);
            $category = $categories[(int) $choice - 1] ?? null;

            if (isset(TuiDashboard::ACTIONS[$choice])) {
                [$workflow, $title] = TuiDashboard::ACTIONS[$choice];

                if (isset($catalog['Workflows'][$workflow])) {
                    $terminal->clear();
                    echo $terminal->accent('  ▲  AI OLYMPUS   /   ' . $title), "\n  ", $session->label(), "\n";
                    $message = (new TuiLauncher($session))->quickAction($terminal, $workflow);
                }
            } elseif (str_starts_with($choice, '/')) {
                if (!$browser->browse('Search', trim(substr($choice, 1)))) {
                    return;
                }
            } elseif (in_array($choice, ['5', '6', '7'], strict: true)) {
                self::workspace($terminal, $choice);
            } elseif ($category !== null && !$browser->browse($category)) {
                return;
            }
        }
    }

    private static function workspace(TuiTerminal $terminal, string $choice): void
    {
        $terminal->clear();
        $title = match ($choice) {
            '5' => 'Statistics',
            '6' => 'Knowledge Graph',
            default => 'Memory',
        };
        echo $terminal->accent('  ' . $title), "\n\n";
        $arguments = $choice === '5' ? ['stats'] : ['memory', 'stats'];

        if ($choice === '6') {
            echo '  File, class or symbol > ';
            $entity = $terminal->read(text: true);

            if ($entity === null || in_array($entity, ['', "\e", "\x03"], strict: true)) {
                return;
            }

            $arguments = ['graph', 'query', $entity];
        }

        ob_start();

        try {
            $result = Installer::run(['ai-olympus', ...$arguments]);
        } finally {
            $output = (string) ob_get_clean();
        }

        if ($choice === '5' || $result !== 0) {
            echo $output;
        } else {
            self::summary($output);
        }

        echo "\n  Enter Back > ";
        $terminal->read();
    }

    private static function summary(string $output): void
    {
        /** @var array{items?: list<array{slug: string, offered: int, used: int}>, entities?: list<array{file: string, line: int, id: string}>, related?: list<array{role: string, file: string}>} $data */
        $data = json_decode($output, associative: true);

        if (isset($data['items'])) {
            echo $data['items'] === [] ? "No review memory entries.\n" : "Code review memory\n";

            foreach ($data['items'] as $item) {
                printf("  %s   %d offered   %d used\n", $item['slug'], $item['offered'], $item['used']);
            }

            return;
        }

        foreach ($data['entities'] ?? [] as $entity) {
            printf("  %s   %s:%d\n", $entity['id'], $entity['file'], $entity['line']);
        }

        foreach ($data['related'] ?? [] as $related) {
            printf("  %-10s %s\n", $related['role'], $related['file']);
        }

        if (($data['entities'] ?? []) === [] && ($data['related'] ?? []) === []) {
            echo "No matches.\n";
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    private static function entries(string $root, string $directory): array
    {
        $entries = [];
        $folder = $root . '/' . $directory;

        foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $file) {
            $path = $folder . '/' . $file . ($directory === 'skills' ? '/SKILL.md' : '');

            if (str_starts_with($file, '.') || !str_ends_with($path, '.md') || !is_file($path)) {
                continue;
            }

            $name = basename($file, '.md');

            try {
                [$metadata] = InstallerFrontMatter::split((string) file_get_contents($path), $path);
                $description = InstallerFrontMatter::value($metadata, 'description', $path);

                if ($directory !== 'commands') {
                    $name = InstallerFrontMatter::value($metadata, 'name', $path);
                }
            } catch (InstallerFailure) {
                $entries[$name] = ['Description unavailable', '', 'none'];

                continue;
            }

            $hint = preg_match('/^argument-hint: (.+)$/m', $metadata, $matches) === 1 ? trim($matches[1]) : 'none';
            $usage = match ($directory) {
                'skills' => 'Codex: $' . $name . '    Claude Code: /' . $name,
                'agents' => 'Claude Code: claude --agent ' . $name,
                default => 'Claude Code: /' . $name . ($hint === 'none' ? '' : ' ' . $hint),
            };
            $entries[$name] = [$description, $usage, $hint];
        }

        return $entries;
    }

}
