<?php

declare(strict_types = 1);

use Pekral\AiOlympus\TuiProjectSettings;
use Pekral\AiOlympus\TuiTerminal;

it('shows only local Olympus settings and pages through them without running commands', function (): void {
    $settings = [
        'helper-agents' => false,
        'env' => ['LOCAL' => 'private-value'],
        'api-key' => 'private-key',
        'pr-gate' => ['touch executed'],
        'fast-checks' => array_fill(0, 20, ['command' => 'check']),
        'merge' => ['low-risk-path' => true],
    ];
    $json = json_encode(['extra' => ['ai-olympus' => $settings, 'other' => 'outside']], JSON_THROW_ON_ERROR);
    $output = tuiProjectOutput($json, "n\nn\np\n");

    expect($output)->toContain('Project settings', 'Local composer.json', 'extra.ai-olympus', '"helper-agents"  false', '"LOCAL"  [hidden]')
        ->toContain('touch executed', 'n/p Pages', '"low-risk-path"  true')
        ->and(str_contains($output, 'private-'))->toBeFalse()
        ->and(str_contains($output, 'outside'))->toBeFalse();
});

it('explains unavailable project settings', function (?string $json, string $message): void {
    expect(tuiProjectOutput($json))->toContain($message);
})->with([
    [null, 'No readable composer.json'],
    ['{', 'Check the JSON'],
    ['{}', 'No project settings configured'],
]);

function tuiProjectOutput(?string $json, string $keys = ''): string
{
    $root = installerCreateProjectRoot();

    $directory = getcwd();
    $input = fopen('php://memory', 'w+');
    assert(is_resource($input));
    fwrite($input, $keys . "\n");
    rewind($input);
    chdir($root);
    ob_start();

    try {
        if ($json === null) {
            unlink('composer.json');
        } else {
            installerWriteFile($root . '/composer.json', $json);
        }

        TuiProjectSettings::show(new TuiTerminal($input));
        expect(is_file($root . '/executed'))->toBeFalse();

        return (string) ob_get_contents();
    } finally {
        ob_end_clean();
        fclose($input);
        chdir((string) $directory);
        installerRemoveDirectory($root);
    }
}
