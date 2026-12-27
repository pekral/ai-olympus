<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

function maintenanceGit(string $root, string ...$arguments): string
{
    return (new Process(['git', ...$arguments], $root))->mustRun()->getOutput();
}

/**
 * @param array<string, mixed> $plan
 */
function maintenancePackage(string $root, array $plan, string ...$arguments): Process
{
    $process = new Process(['python3', $root . '/.agents/skills/repository-maintenance/scripts/package.py', ...$arguments], $root);
    $process->setInput(json_encode($plan, JSON_THROW_ON_ERROR));
    $process->run();

    return $process;
}

test('the installed maintenance skill generates and applies only a reviewed patch without running project scripts', function (string $stack): void {
    $root = installerCreateProjectRoot();
    $rules = "# Local rules\r\n\r\nKeep this rule exactly as written.";
    installerWriteFile($root . '/AGENTS.md', $rules);
    installerWriteFile($root . '/.gitattributes', ".ai-olympus/** text eol=crlf\n");
    installerWriteFile($root . '/check.sh', "touch project-command-ran\n");

    try {
        maintenanceGit($root, 'init', '-b', 'trunk');
        maintenanceGit($root, 'config', 'user.email', 'maintenance@example.test');
        maintenanceGit($root, 'config', 'user.name', 'Maintenance fixture');
        maintenanceGit($root, 'config', 'core.autocrlf', 'false');
        maintenanceGit($root, 'config', 'core.hooksPath', '/dev/null');

        if ($stack === 'php') {
            installerWriteFile($root . '/composer.json', '{"scripts":{"build:project":"sh check.sh"}}' . "\n");
            installerWriteFile($root . '/composer.lock', '{"packages":[],"packages-dev":[]}' . "\n");
            $manifest = 'composer.json';
            $lock = 'composer.lock';
            $install = 'composer install';
            $update = 'composer update';
            $verify = 'composer build:project';
            $script = 'scripts.build:project';
        } else {
            installerWriteFile($root . '/package.json', '{"scripts":{"check":"sh check.sh"}}' . "\n");
            installerWriteFile($root . '/package-lock.json', '{"lockfileVersion":3,"packages":{"":{}}}' . "\n");
            $manifest = 'package.json';
            $lock = 'package-lock.json';
            $install = 'npm ci';
            $update = 'npm update';
            $verify = 'npm run check';
            $script = 'scripts.check';
        }

        $blockers = [];
        $checks = [];
        $missingCheckReason = 'No verification command in project rules, package scripts, or CI.';

        if ($stack === 'no-check') {
            installerWriteFile($root . '/package.json', '{}' . "\n");
            $blockers[] = $missingCheckReason;
        } else {
            installerWriteFile($root . '/.github/workflows/check.yml', "jobs:\n  check:\n    steps:\n      - run: $verify\n");
            $checks[] = [
                'command' => $verify,
                'cwd' => '.',
                'sources' => [$manifest => $script, '.github/workflows/check.yml' => 'jobs.check.steps', 'check.sh' => 'check implementation'],
            ];
        }

        $installer = new Process([
            PHP_BINARY,
            '-r',
            'require $argv[1]; exit(Pekral\\AiOlympus\\Installer::run(["ai-olympus", "install"]));',
            dirname(__DIR__, 2) . '/vendor/autoload.php',
        ], $root);
        $installer->mustRun();
        expect($root . '/.claude/skills/repository-maintenance/SKILL.md')->toBeFile()
            ->and($root . '/.agents/skills/repository-maintenance/SKILL.md')->toBeFile();

        if ($stack !== 'php') {
            unlink($root . '/composer.json');
        }

        // Installer output is part of the inspected checkout in this fixture.
        maintenanceGit($root, 'add', '.');
        maintenanceGit($root, 'commit', '-m', 'Installed project fixture');
        $revision = trim(maintenanceGit($root, 'rev-parse', 'HEAD'));
        $before = maintenanceGit($root, 'status', '--porcelain');
        $plan = [
            'blockers' => $blockers,
            'default_branch' => 'trunk',
            'revision' => $revision,
            'steps' => [
                'install' => [['cwd' => '.', 'command' => $install, 'sources' => [$manifest => 'root manifest', $lock => 'committed lock']]],
                'update' => [['cwd' => '.', 'command' => $update, 'sources' => [$manifest => 'root manifest', $lock => 'committed lock']]],
                'verify' => $checks,
            ],
        ];

        $generated = maintenancePackage($root, $plan, 'generate', $root);
        expect($generated->isSuccessful())->toBeTrue($generated->getErrorOutput());
        /** @var array{files:array<string,string>,patch:string,sha256:string,patch_base:string} $package */
        $package = json_decode($generated->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);
        expect($package['patch_base'])->toBe($revision)
            ->and($package['files']['AGENTS.md'])->toStartWith($rules)
            ->and($root . '/.ai-olympus/maintenance.json')->not->toBeFile()
            ->and($root . '/project-command-ran')->not->toBeFile()
            ->and(maintenanceGit($root, 'status', '--porcelain'))->toBe($before)
            ->and(maintenancePackage($root, $plan, 'generate', $root)->getOutput())->toBe($generated->getOutput());

        $profile = $package['files']['.ai-olympus/maintenance.json'];

        if ($stack === 'no-check') {
            expect($profile)->toContain($missingCheckReason)->toContain('"verify": []');
        } else {
            expect($profile)->toContain($verify, $script, '".github/workflows/check.yml"')->toContain('"blockers": []');
        }

        expect($profile)->toContain($install, $update);

        $patchCheck = new Process(['git', 'apply', '--check', '-'], $root);
        $patchCheck->setInput($package['patch']);
        $patchCheck->mustRun();
        $rejected = maintenancePackage($root, $plan, 'apply', $root, '--approved-sha256', str_repeat('0', 64));
        expect($rejected->getErrorOutput())->toContain('does not match the approved SHA-256')
            ->and(maintenanceGit($root, 'status', '--porcelain'))->toBe($before);

        $applied = maintenancePackage($root, $plan, 'apply', $root, '--approved-sha256', $package['sha256']);
        expect($applied->isSuccessful())->toBeTrue($applied->getErrorOutput());

        foreach ($package['files'] as $path => $contents) {
            expect(file_get_contents($root . '/' . $path))->toBe($contents);
        }

        expect(maintenanceGit($root, 'status', '--porcelain', '--untracked-files=all'))->toBe(
            " M AGENTS.md\n?? .ai-olympus/maintenance-agent.md\n?? .ai-olympus/maintenance.json\n",
        )->and(trim(maintenanceGit($root, 'rev-parse', 'HEAD')))->toBe($revision)
            ->and($root . '/project-command-ran')->not->toBeFile();

        maintenanceGit($root, 'add', 'AGENTS.md', '.ai-olympus');
        maintenanceGit($root, 'commit', '-m', 'Apply maintenance configuration');
        $plan['revision'] = trim(maintenanceGit($root, 'rev-parse', 'HEAD'));
        $repeat = maintenancePackage($root, $plan, 'generate', $root);
        expect($repeat->isSuccessful())->toBeTrue($repeat->getErrorOutput())
            ->and($repeat->getOutput())->toContain('"patch": ""')
            ->and(substr_count((string) file_get_contents($root . '/AGENTS.md'), 'For repository maintenance'))->toBe(1);
    } finally {
        installerRemoveDirectory($root);
    }
})->with(['php', 'node', 'no-check']);
