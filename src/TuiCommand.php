<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiCommand
{

    public static function run(string $root, TuiTerminal $terminal): void
    {
        $terminal->fullscreen(active: true);

        try {
            self::dashboard($root, $terminal);
        } finally {
            $terminal->fullscreen(active: false);
        }
    }

    private static function dashboard(string $root, TuiTerminal $terminal): void
    {
        $preference = TuiProvider::preference();
        $default = $preference->provider ?? TuiProvider::Ask;
        $session = TuiSession::restore($preference) ?? self::start($default, $terminal);

        if (!$session instanceof TuiSession) {
            return;
        }

        $catalog = self::catalog($root);
        $dashboard = new TuiDashboard($terminal);
        $message = '';

        while (true) {
            $choice = $dashboard->choose($catalog, $session, $message);
            $message = '';

            if ($choice === '4') {
                [$default, $session, $message] = self::settings($terminal, $default, $session);
            } elseif (isset(TuiDashboard::ACTIONS[$choice])) {
                $message = self::quickAction($terminal, $session, $choice, $catalog['Workflows']);
            } elseif (!self::navigate($terminal, $session, $choice, $catalog)) {
                return;
            }
        }
    }

    /**
     * @return array<string, array<string, array{string, string, string}>>
     */
    private static function catalog(string $root): array
    {
        $catalog = [];
        $categories = ['Skills', 'Agents', 'Workflows'];

        foreach ($categories as $category) {
            $catalog[$category] = self::entries($root, $category === 'Workflows' ? 'commands' : strtolower($category));
        }

        return $catalog;
    }

    private static function start(TuiProvider $default, TuiTerminal $terminal): ?TuiSession
    {
        do {
            $provider = $default->choose($terminal);

            if (!$provider instanceof TuiProvider) {
                return null;
            }

            $session = TuiSession::choose($terminal, $provider);
        } while (!$session instanceof TuiSession);

        $session->save();

        return $session;
    }

    /**
     * @return array{\Pekral\AiOlympus\TuiProvider, \Pekral\AiOlympus\TuiSession, string}
     */
    private static function settings(TuiTerminal $terminal, TuiProvider $default, TuiSession $session): array
    {
        $selected = $default->choose($terminal, settings: true);

        if (!$selected instanceof TuiProvider) {
            return [$default, $session, ''];
        }

        if ($selected === TuiProvider::Ask) {
            return TuiProvider::clear()
                ? [TuiProvider::Ask, $session, 'Saved provider preference cleared.']
                : [$default, $session, 'Could not clear the saved provider preference.'];
        }

        $next = TuiSession::choose($terminal, $selected);

        if (!$next instanceof TuiSession) {
            return [$default, $session, ''];
        }

        if (!$next->save()) {
            return [$default, $next, 'Could not save provider, model and effort. Check your AI Olympus home directory.'];
        }

        return [$selected, $next, 'Saved provider, model and effort: ' . $next->label()];
    }

    /**
     * @param array<string, array{string, string, string}> $workflows
     */
    private static function quickAction(TuiTerminal $terminal, TuiSession $session, string $choice, array $workflows): string
    {
        [$workflow, $title] = TuiDashboard::ACTIONS[$choice];

        if (isset($workflows[$workflow])) {
            $terminal->clear();
            echo $terminal->accent('  ▲  AI OLYMPUS   /   ' . $title), "\n  ", $session->label(), "\n";

            return (new TuiLauncher($session))->quickAction($terminal, $workflow);
        }

        return '';
    }

    /**
     * @param array<string, array<string, array{string, string, string}>> $catalog
     */
    private static function navigate(TuiTerminal $terminal, TuiSession $session, string $choice, array $catalog): bool
    {
        if ($choice === 'esc') {
            return !$terminal->confirmExit();
        }

        if (in_array($choice, ['q', 'b'], strict: true)) {
            return false;
        }

        $browser = new TuiBrowser($terminal, $catalog, $session);
        $category = array_keys($catalog)[(int) $choice - 1] ?? null;

        if (str_starts_with($choice, '/')) {
            return $browser->browse('Search', trim(substr($choice, 1)));
        }

        self::project($terminal, $choice);

        return $category === null || $browser->browse($category);
    }

    private static function project(TuiTerminal $terminal, string $choice): void
    {
        if ($choice === 'c') {
            TuiProjectSettings::show($terminal);
        } elseif ($choice === '8') {
            TuiConsoleTools::show($terminal);
        } elseif (in_array($choice, ['5', '6', '7'], strict: true)) {
            self::workspace($terminal, $choice);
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
            echo TuiTerminal::plain($output);
        } else {
            self::summary($output);
        }

        echo "\n  Enter Back > ";
        $terminal->read();
    }

    private static function summary(string $output): void
    {
        /**
         * @var array{
         * items?: list<array{slug: string, offered: int, used: int}>,
         * entities?: list<array{file: string, line: int, id: string}>,
         * related?: list<array{role: string, file: string}>
         * } $data
         */
        $data = json_decode($output, associative: true);

        if (isset($data['items'])) {
            echo $data['items'] === [] ? "No review memory entries.\n" : "Code review memory\n";

            foreach ($data['items'] as $item) {
                printf("  %s   %d offered   %d used\n", TuiTerminal::plain($item['slug']), $item['offered'], $item['used']);
            }

            return;
        }

        $entities = $data['entities'] ?? [];
        $links = $data['related'] ?? [];

        foreach ($entities as $entity) {
            printf("  %s   %s:%d\n", TuiTerminal::plain($entity['id']), TuiTerminal::plain($entity['file']), $entity['line']);
        }

        foreach ($links as $related) {
            printf("  %-10s %s\n", TuiTerminal::plain($related['role']), TuiTerminal::plain($related['file']));
        }

        if (count($entities) + count($links) === 0) {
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

        if (!is_dir($folder)) {
            return [];
        }

        $suffix = $directory === 'skills' ? '/SKILL.md' : '';
        $files = scandir($folder);

        foreach (is_array($files) ? $files : [] as $file) {
            $path = $folder . '/' . $file . $suffix;

            if (str_starts_with($file, '.') || !str_ends_with($path, '.md') || !is_file($path)) {
                continue;
            }

            [$name, $entry] = self::entry($directory, $path, basename($file, '.md'));
            $entries[$name] = $entry;
        }

        return $entries;
    }

    /**
     * @return array{string, array{string, string, string}}
     */
    private static function entry(string $directory, string $path, string $name): array
    {
        try {
            [$metadata] = InstallerFrontMatter::split((string) file_get_contents($path), $path);
            $description = InstallerFrontMatter::value($metadata, 'description', $path);

            if ($directory !== 'commands') {
                $name = InstallerFrontMatter::value($metadata, 'name', $path);
            }
        } catch (InstallerFailure) {
            return [$name, ['Description unavailable', '', 'none']];
        }

        $hint = preg_match('/^argument-hint: (.+)$/m', $metadata, $matches) === 1 ? trim($matches[1]) : 'none';
        $usage = match ($directory) {
            'skills' => 'Codex: $' . $name . '    Claude Code: /' . $name,
            'agents' => 'Claude Code: claude --agent ' . $name,
            default => 'Claude Code: /' . $name . ($hint === 'none' ? '' : ' ' . $hint),
        };

        return [$name, [$description, $usage, $hint]];
    }

}
