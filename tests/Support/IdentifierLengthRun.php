<?php

declare(strict_types = 1);

namespace Tests\Support;

use Symfony\Component\Process\Process;

final readonly class IdentifierLengthRun
{

    public const SCRIPT = __DIR__ . '/../../skills/mysql-patterns/scripts/check-identifier-length.php';

    /**
     * @param array<mixed> $report
     */
    public function __construct(public int $exitCode, public string $output, public array $report, public string $root)
    {
    }

    /**
     * @param array<mixed> $head
     * @param array<string, string> $base
     */
    public static function over(array $head, array $base = []): self
    {
        $root = self::repository();
        self::commit($root, $base, 'base');
        $baseSha = self::git($root, 'rev-parse', 'HEAD');
        self::commit($root, $head, 'head');

        return self::run($root, ['--base', $baseSha, '--head', self::git($root, 'rev-parse', 'HEAD')]);
    }

    /**
     * @param list<string> $arguments
     */
    public static function run(string $root, array $arguments): self
    {
        $process = new Process(['php', self::SCRIPT, ...$arguments], $root);
        $process->run();
        $decoded = json_decode($process->getOutput(), associative: true);

        return new self((int) $process->getExitCode(), $process->getOutput(), is_array($decoded) ? $decoded : [], $root);
    }

    /**
     * @return list<string>
     */
    public function identifiers(): array
    {
        return $this->strings('findings', 'identifier');
    }

    /**
     * @return list<string>
     */
    public function reasons(): array
    {
        return $this->strings('not_checkable', 'reason');
    }

    /**
     * @return list<array<mixed>>
     */
    public function list(string $key): array
    {
        $entries = $this->report[$key] ?? [];

        return is_array($entries) ? array_values(array_filter($entries, is_array(...))) : [];
    }

    public static function base(): string
    {
        return sys_get_temp_dir() . '/ai-olympus-identifier-length-' . getmypid();
    }

    public static function repository(): string
    {
        $root = self::base() . '/' . bin2hex(random_bytes(6));
        mkdir($root, 0o700, recursive: true);
        self::git($root, 'init', '-q');

        return $root;
    }

    /**
     * @param array<mixed> $files
     */
    public static function commit(string $root, array $files, string $message): void
    {
        foreach ($files as $path => $content) {
            self::write($root . '/' . $path, $content);
        }

        self::git($root, 'add', '-A');
        self::git($root, 'commit', '-q', '--allow-empty', '-m', $message);
    }

    public static function git(string $root, string ...$arguments): string
    {
        $process = new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@t', '-c', 'commit.gpgsign=false', ...$arguments], $root);
        $process->mustRun();

        return trim($process->getOutput());
    }

    public static function migration(string $body, string $table = '\'orders\'', string $call = 'create'): string
    {
        return "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\n"
            . "use Illuminate\\Support\\Facades\\Schema;\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n"
            . "        Schema::{$call}({$table}, function (Blueprint \$table) {\n{$body}\n        });\n    }\n};\n";
    }

    /**
     * @return list<string>
     */
    private function strings(string $key, string $field): array
    {
        $values = [];

        foreach ($this->list($key) as $entry) {
            if (is_string($entry[$field] ?? null)) {
                $values[] = $entry[$field];
            }
        }

        return $values;
    }

    private static function write(string $target, mixed $content): void
    {
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0o700, recursive: true);
        }

        match (true) {
            $content === null => unlink($target),
            is_array($content) => symlink(is_string($content['link'] ?? null) ? $content['link'] : '', $target),
            default => file_put_contents($target, is_string($content) ? $content : ''),
        };
    }

}
