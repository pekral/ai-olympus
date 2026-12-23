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
        return self::preference()?->provider ?? self::Ask;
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
        $title = $settings ? 'Provider, model and effort' : 'Choose AI provider';

        $labels = [];

        foreach ($options as $option) {
            $labels[] = $option->label() . ($this === $option && $option !== self::Ask ? '   ·   Default' : '');
        }

        $choice = $terminal->pick($title, $labels, $cursor, first: !$settings);

        return $choice === null ? null : $options[$choice];
    }

    public function save(): bool
    {
        return self::savePreference(new TuiPreference($this, model: null, effort: null, complete: true));
    }

    public static function preference(): ?TuiPreference
    {
        $path = self::path();

        if ($path === null || !is_file($path) || !is_readable($path)) {
            return null;
        }

        $value = trim((string) file_get_contents($path));
        $legacy = self::tryFrom($value);

        if ($legacy === self::Claude || $legacy === self::Codex) {
            return new TuiPreference($legacy, model: null, effort: null, complete: false);
        }

        $profile = json_decode($value, associative: true);

        return self::profile($profile);
    }

    public static function savePreference(TuiPreference $preference): bool
    {
        $path = self::path();

        if ($preference->provider === self::Ask || $path === null || is_link($path)) {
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

        $value = json_encode([
            'effort' => $preference->effort,
            'model' => $preference->model,
            'provider' => $preference->provider->value,
        ], JSON_THROW_ON_ERROR) . PHP_EOL;

        return file_put_contents($path, $value, LOCK_EX) === strlen($value);
    }

    public static function clear(): bool
    {
        $path = self::path();

        if ($path === null || is_link($path)) {
            return false;
        }

        return !file_exists($path) || (is_file($path) && unlink($path));
    }

    private static function profile(mixed $value): ?TuiPreference
    {
        if (!is_array($value) || count($value) !== 3 || array_diff(array_keys($value), ['provider', 'model', 'effort']) !== []) {
            return null;
        }

        $provider = is_string($value['provider']) ? self::tryFrom($value['provider']) : null;
        $model = self::model($value['model']);
        $effort = self::effort($value['effort']);

        if (!in_array($provider, [self::Claude, self::Codex], strict: true)
            || $model === false || $effort === false || ($model === null && $effort !== null)
        ) {
            return null;
        }

        return new TuiPreference($provider, $model, $effort, complete: true);
    }

    private static function model(mixed $value): null|string|false
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) && preg_match('/^[a-z0-9][a-z0-9._:\/\[\]-]*$/iD', $value) === 1 ? $value : false;
    }

    private static function effort(mixed $value): null|string|false
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) && preg_match('/^[a-z0-9_-]+$/iD', $value) === 1 ? $value : false;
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
