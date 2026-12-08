<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

// The Bugsnag loader talks to a remote API over several HTTP responses, and what
// it does across those responses — following a `Link: rel="next"` header, stopping
// at the first project page that carries the slug, keeping a pruned event from
// aborting the document — is what actually breaks. Per the project's test-isolation
// rule a Pest test cannot exec a real .sh against the network, so the behavioural
// proof lives in the script's own `--self-test` (the precedent is
// `skills/github-issue-triage/scripts/assign-priorities.sh --self-test`) and these
// guards pin the scenarios that self-test is required to cover. Pinning source
// patterns instead would prove only that a line exists, never that a second page
// is ever requested.

test('the Bugsnag loader is shipped, executable, and offers a self-test', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $script = $packageDir . '/skills/code-review-bugsnag/scripts/load-issue.sh';

    expect(is_file($script))->toBeTrue();
    expect(is_executable($script))->toBeTrue();

    $content = (string) file_get_contents($script);
    expect($content)->toStartWith('#!/usr/bin/env bash');
    expect($content)->toContain('set -euo pipefail');
    expect($content)->toContain('--self-test');
    expect($content)->toContain('load-issue.sh --self-test');
});

test('the loader self-test runs the script against a stubbed curl, not against the network', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $content = (string) file_get_contents($packageDir . '/skills/code-review-bugsnag/scripts/load-issue.sh');

    // The stub answers from a routing table so a case can serve two pages of one
    // endpoint; an unrouted URL is a failed test, never a 404, so a request the
    // case did not expect surfaces instead of being absorbed.
    expect($content)->toContain('BSNAG_STUB_ROUTES');
    expect($content)->toContain('curl stub: no route for $url');
    expect($content)->toContain('Link: <%s>; rel="next"');
    expect($content)->toContain('BUGSNAG_TOKEN=\'stub-token\'');
});

test('the loader self-test covers the multi-response behaviour of the fetch chain', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $content = (string) file_get_contents($packageDir . '/skills/code-review-bugsnag/scripts/load-issue.sh');

    // Each label is one case the self-test must run. The project-paging pair is
    // the safety net the shared page fetch is extracted under: one case proves a
    // second page is requested, the other that paging stops at the first match.
    $cases = [
        'loads the error, its project and its comments',
        'stops paging projects at the first match',
        'degrades a pruned latest event to null',
        'aborts when the comments request fails',
        'reports an unknown organization slug',
        'reports a project slug that is on no page',
        'reports the HTTP cause when a projects page fails',
        'follows comment pagination to the last page',
        'discloses a comment thread that hits the page cap',
        'refuses a pagination link that leaves the API host',
    ];

    foreach ($cases as $label) {
        expect($content)->toContain('\'' . $label . '\'');
    }
});

test('the loader self-test runs as part of the project build', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $composer = (array) json_decode((string) file_get_contents($packageDir . '/composer.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

    /** @var array<string, array<int, string>> $scripts */
    $scripts = $composer['scripts'];

    expect(implode(' ', $scripts['shell-self-tests']))->toContain(' skills/code-review-bugsnag/scripts/load-issue.sh');
    expect($scripts['check'])->toContain('@shell-self-tests');
});

test('the loader reads an error\'s comments across every page (issue #95)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $loader = (string) file_get_contents($packageDir . '/skills/code-review-bugsnag/scripts/load-issue.sh');
    $lib = (string) file_get_contents($packageDir . '/skills/code-review-bugsnag/scripts/_lib.sh');

    // The defect: one unpaginated request returned the first page and nothing said so, which
    // reads exactly like a complete thread. The fetch must ask for a page size and follow the
    // next link, so the single-request form must not come back.
    expect($loader)->toContain('bsnag_get_all_pages');
    expect($loader)->toContain('/comments?per_page=${BSNAG_PAGE_SIZE}');
    expect($loader)->not->toContain('bsnag_get "${API}/projects/${PROJ_ID}/errors/${ERROR_ID}/comments"');

    // Hitting the cap is disclosed rather than returned as a whole thread, and the same cap is
    // written into the loader's own Known limitations block so a reader of the script sees it too.
    expect($lib)->toContain('the result is truncated');
    expect($loader)->toContain('Comment threads longer than 3000 comments (30 pages of 100)');
});

test('the loader never follows a pagination link off the Bugsnag API host', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $lib = (string) file_get_contents($packageDir . '/skills/code-review-bugsnag/scripts/_lib.sh');

    // Following `Link: rel="next"` hands the response the choice of the next destination, and every
    // paged request carries the Data Access token in an Authorization header. Without the origin
    // check a tampered or compromised response walks that token to any host it names.
    expect($lib)->toContain('"$next" != "${API}/"*');
    expect($lib)->toContain('refused a pagination link outside ${API}');
});

test('the loader returns the id of each comment, so a publisher can confirm its own comment (issue #760)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $loader = (string) file_get_contents($packageDir . '/skills/code-review-bugsnag/scripts/load-issue.sh');
    $april = (string) file_get_contents($packageDir . '/agents/april.md');

    expect($loader)
        ->toContain('"comments":      [ { "id", "author", "email", "body", "createdAt", "updatedAt" } ]')
        ->toContain('id:        (.id // null),')
        ->toContain('.comments[0].id');
    expect($april)->toContain('against the `id` field of each returned comment');
});

test('Bugsnag updates the bound marked report and posts only the separate questions', function (): void {
    $directory = sys_get_temp_dir() . '/bugsnag-publisher-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $script = $directory . '/curl';
    file_put_contents($script, <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
method=GET
output=''
data=''
auth_via_stdin=false
url="${!#}"
while [[ $# -gt 0 ]]; do
  [[ "$1" != *"$BUGSNAG_TOKEN"* ]] || exit 98
  case "$1" in
    -X) method="$2"; shift ;;
    -o) output="$2"; shift ;;
    -H)
      [[ "$2" != *"$BUGSNAG_TOKEN"* ]] || exit 98
      if [[ "$2" == '@-' ]]; then auth_via_stdin=true; fi
      shift ;;
    --data-binary) data="$2"; shift ;;
  esac
  shift
done
[[ "$auth_via_stdin" == true ]] && IFS= read -r header
[[ "$header" == "Authorization: token $BUGSNAG_TOKEN" ]]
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
    'POST https://api.bugsnag.com/projects/22/errors/aa/comments')
      jq -c '{id:"55",collaborator:{id:"44"},message}' > "$FIXTURE/questions"
      cat "$FIXTURE/questions" ;;
    *) exit 99 ;;
  esac
}

if [[ "$method" == GET ]]; then
  body="$(response_body)"
else
  [[ "$data" == '@/dev/fd/3' ]]
  body="$(response_body <&3)"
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
    $command = dirname(__DIR__, 2) . '/skills/code-review-bugsnag/scripts/upsert-comment.sh';
    $env = [
        'PATH' => $directory . PATH_SEPARATOR . (string) getenv('PATH'),
        'FIXTURE' => $directory,
        'BUGSNAG_TOKEN' => 'offline-credential-placeholder',
    ];
    $report = new Process([$command, '--comment-id', '33', 'acme/app/aa', '-'], env: $env, input: 'Updated report');
    $questionBody = "The change affects one account. I suggest keeping the current rule. Do you agree?\n\nThis question does not block the merge.";
    $questions = new Process([$command, '--create', 'acme/app/aa', '-'], env: $env, input: $questionBody);

    try {
        $report->run();
        $questions->run();
        $calls = (string) file_get_contents($directory . '/calls');
        $stored = json_decode((string) file_get_contents($directory . '/stored'), associative: true, flags: JSON_THROW_ON_ERROR);
        $new = json_decode((string) file_get_contents($directory . '/questions'), associative: true, flags: JSON_THROW_ON_ERROR);

        expect($report->getExitCode())->toBe(0, $report->getErrorOutput())
            ->and($questions->getExitCode())->toBe(0, $questions->getErrorOutput())
            ->and($report->getOutput() . $report->getErrorOutput() . $questions->getOutput() . $questions->getErrorOutput())
            ->not->toContain($env['BUGSNAG_TOKEN'])
            ->and(substr_count($calls, 'PATCH https://api.bugsnag.com/comments/33'))->toBe(1)
            ->and(substr_count($calls, 'POST https://api.bugsnag.com/projects/22/errors/aa/comments'))->toBe(1)
            ->and($stored)->toBe(['id' => '33', 'collaborator' => ['id' => '44'], 'message' => "Updated report\n\ncr-comment:actor=44"])
            ->and($new)->toBe(['id' => '55', 'collaborator' => ['id' => '44'], 'message' => $questionBody]);
    } finally {
        (new Process(['rm', '-rf', $directory]))->mustRun();
    }
});
