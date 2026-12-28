<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

test('the publisher confirms the returned comment id against the tracker', function (): void {
    expect(packageSource('agents/april.md'))->toContain('against the `id` field of each returned comment');
});

test('Bugsnag updates the bound marked report without a separate questions comment', function (): void {
    $directory = sys_get_temp_dir() . '/bugsnag-publisher-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $script = $directory . '/curl';
    file_put_contents($script, <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
[[ -z "${BUGSNAG_TOKEN:-}" ]] || exit 98
method=GET
output=''
data=''
auth_via_stdin=false
url="${!#}"
while [[ $# -gt 0 ]]; do
  [[ "$1" != *"offline-credential-placeholder"* ]] || exit 98
  case "$1" in
    -X) method="$2"; shift ;;
    -o) output="$2"; shift ;;
    -H)
      [[ "$2" != *"offline-credential-placeholder"* ]] || exit 98
      if [[ "$2" == '@-' ]]; then auth_via_stdin=true; fi
      shift ;;
    --data-binary) data="$2"; shift ;;
  esac
  shift
done
[[ "$auth_via_stdin" == true ]] && IFS= read -r header
[[ "$header" == "Authorization: token offline-credential-placeholder" ]]
printf '%s %s\n' "$method" "$url" >> "$FIXTURE/calls"
response_body() {
  case "$method $url" in
    'GET https://api.bugsnag.com/user/organizations') echo '[{"id":"11","slug":"acme"}]' ;;
    'GET https://api.bugsnag.com/organizations/11/projects?'*) echo '[{"id":"22","slug":"app"}]' ;;
    'GET https://api.bugsnag.com/projects/22/errors/aa/comments')
      jq -s '.' "$FIXTURE/stored" ;;
    'PATCH https://api.bugsnag.com/comments/33')
      jq -c '{id:"33",collaborator:{id:"44"},message}' > "$FIXTURE/stored"
      cat "$FIXTURE/stored" ;;
    *) exit 99 ;;
  esac
}

if [[ "$method" == GET ]]; then
  body="$(response_body)"
else
  [[ "$data" == @/* ]]
  body="$(response_body < "${data#@}")"
fi
if [[ -n "$output" ]]; then
  printf '%s\n' "$body" > "$output"
  printf '%s' 200
else
  printf '%s\n%s' "$body" 200
fi
SH);
    chmod($script, 0700);
    file_put_contents($directory . '/stored', json_encode([
        'id' => '33', 'collaborator' => ['id' => '44'], 'message' => "Previous report\n\ncr-comment:actor=44",
    ], JSON_THROW_ON_ERROR));
    $skills = dirname(__DIR__, 2) . '/skills';
    $env = [
        'PATH' => $directory . PATH_SEPARATOR . (string) getenv('PATH'),
        'FIXTURE' => $directory,
        'BUGSNAG_TOKEN' => 'offline-credential-placeholder',
    ];
    $report = new Process([TEST_AI_TEAM_BINARY, 'bugsnag-publish', $skills, '--comment-id', '33', 'acme/app/aa', '-'], env: $env, input: 'Updated report');

    try {
        $report->run();
        $calls = (string) file_get_contents($directory . '/calls');
        $stored = json_decode((string) file_get_contents($directory . '/stored'), associative: true, flags: JSON_THROW_ON_ERROR);

        expect($report->getExitCode())->toBe(0, $report->getErrorOutput())
            ->and($report->getOutput() . $report->getErrorOutput())
            ->not->toContain($env['BUGSNAG_TOKEN'])
            ->and(substr_count($calls, 'PATCH https://api.bugsnag.com/comments/33'))->toBe(1)
            ->and(substr_count($calls, 'POST https://api.bugsnag.com/projects/22/errors/aa/comments'))->toBe(0)
            ->and($stored)->toBe(['id' => '33', 'collaborator' => ['id' => '44'], 'message' => "Updated report\n\ncr-comment:actor=44"]);
    } finally {
        (new Process(['rm', '-rf', $directory]))->mustRun();
    }
});
