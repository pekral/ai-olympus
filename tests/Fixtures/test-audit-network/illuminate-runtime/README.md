# Illuminate synchronous-queue fixture

This optional fixture proves that the network scanner observes an actual `Illuminate\Queue\SyncQueue` job. It is isolated from the package dependencies.

From the repository root, install the fixture runtime, then run it behind the scanner:

```bash
composer install --working-dir=tests/Fixtures/test-audit-network/illuminate-runtime
php skills/test-audit/scripts/network-proxy-scan.php --test tests/Fixtures/test-audit-network/IlluminateSyncQueueTest.php --previous tests/Fixtures/test-audit-network/CleanTest.php -- php tests/Fixtures/test-audit-network/illuminate-runtime/sync-queue-outbound.php.fixture
```

The expected scanner result is exit `4` and one report line for `crm.invalid`. The local proxy accepts the connection only to record it, returns `502`, and never forwards the request.
