<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final readonly class TuiSession
{

    private function __construct(
        public TuiProvider $provider,
        private ?string $model = null,
        private ?string $effort = null,
        private bool $unavailable = false,
    )
    {
    }

    public static function choose(TuiTerminal $terminal, TuiProvider $provider): ?self
    {
        echo "\n  Loading models from ", $provider->label(), "…\n";
        $models = TuiModels::discover($provider, $terminal->canStart());

        if ($models === []) {
            return new self($provider, unavailable: true);
        }

        $names = array_keys($models);
        $cursor = 0;

        do {
            $cursor = $terminal->pick('Choose model   /   ' . $provider->label(), ['CLI default', ...$names], $cursor);

            if ($cursor === null) {
                return null;
            }

            if (!isset($names[$cursor - 1])) {
                return new self($provider);
            }

            $model = $names[$cursor - 1];
            $session = self::effort($terminal, $provider, $model, $models[$model]);
        } while (!$session instanceof self);

        return $session;
    }

    public function label(): string
    {
        if ($this->unavailable) {
            return $this->provider->label() . ' · CLI default (model list unavailable)';
        }

        return $this->provider->label() . ' · ' . ($this->model ?? 'CLI default') . ($this->effort === null ? '' : ' · ' . $this->effort);
    }

    /**
     * @return list<string>
     */
    public function options(): array
    {
        if ($this->model === null) {
            return [];
        }

        $options = ['--model', $this->model];

        if ($this->effort === null) {
            return $options;
        }

        return $this->provider === TuiProvider::Claude
            ? [...$options, '--effort', $this->effort]
            : [...$options, '-c', 'model_reasoning_effort="' . $this->effort . '"'];
    }

    /**
     * @param list<string> $levels
     */
    private static function effort(TuiTerminal $terminal, TuiProvider $provider, string $model, array $levels): ?self
    {
        if ($levels === []) {
            return new self($provider, $model);
        }

        $level = $terminal->pick('Effort   /   ' . $model, ['Model default', ...$levels]);

        return $level === null ? null : new self($provider, $model, $levels[$level - 1] ?? null);
    }

}
