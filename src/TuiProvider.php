<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

enum TuiProvider: string
{

    case Claude = 'claude';
    case Codex = 'codex';
    case Ask = 'ask';

    public static function load(): self
    {
        $path = self::path();

        if ($path === null || !is_file($path) || !is_readable($path)) {
            return self::Ask;
        }

        return self::tryFrom(trim((string) file_get_contents($path))) ?? self::Ask;
    }

    public function label(): string
    {
        return match ($this) {
            self::Claude => 'Claude Code',
            self::Codex => 'Codex',
            self::Ask => 'No preference',
        };
    }

    public function choose(TuiTerminal $terminal, bool $settings = false): ?self
    {
        $options = $settings ? self::cases() : [self::Claude, self::Codex];
        $cursor = (int) array_search($this, $options, strict: true);
        $title = $settings ? 'Default provider' : 'Choose AI provider';

        $labels = [];

        foreach ($options as $option) {
            $labels[] = $option->label() . ($this === $option && $option !== self::Ask ? '   ·   Default' : '');
        }

        $choice = $terminal->pick($title, $labels, $cursor, first: !$settings);

        return $choice === null ? null : $options[$choice];
    }

    public function save(): bool
    {
        $path = self::path();

        if ($path === null || is_link($path)) {
            return false;
        }

        try {
            InstallerPath::ensureDirectory(dirname($path));
        } catch (InstallerFailure) {
            return false;
        }

        if (file_exists($path) ? !is_file($path) || !is_writable($path) : !is_writable(dirname($path))) {
            return false;
        }

        $value = $this->value . PHP_EOL;

        return file_put_contents($path, $value, LOCK_EX) === strlen($value);
    }

    private static function path(): ?string
    {
        $home = getenv('AI_OLYMPUS_HOME');

        if (is_string($home) && $home !== '') {
            return rtrim($home, '/') . '/tui-provider';
        }

        $home = InstallerPath::resolveHomeDirectoryOrNull();

        return $home === null ? null : rtrim($home, '/') . '/.ai-olympus/tui-provider';
    }

}
