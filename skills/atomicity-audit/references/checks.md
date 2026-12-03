# Atomicity checks

| Check | Inspect | Report only when | Not a finding |
|---|---|---|---|
| AT-1 file publish | In-place truncate/write and readers | A stop can expose partial or empty persistent state that breaks a named invariant | Readers require a validated snapshot/recovery path, or the value is rebuildable |
| AT-2 lock coverage | Lock acquisition, all writers/readers, publish step | A competing path bypasses the lock, or lock-only leaves partial state visible | Every relevant access shares the lock and the publish/recovery contract proves the invariant |
| AT-3 transaction boundary | Multi-statement database state and constraints | An exception or interleaving can commit only part of one invariant | One DML/constraint/upsert already preserves it, or a verified transaction rolls it back |
| AT-4 SQL lost update | Select-compute-write of a shared row | Two transactions can derive from the same old value and overwrite one result | Atomic update, version/CAS, locking read, or serializable retry proves the required semantics |
| AT-5 Redis/cache RMW | GET/SET or fetch/mutate/put | Two actors can lose one mutation of authoritative state | `INCR`/`INCRBY`, documented atomic command, CAS/Lua/transaction, or non-authoritative rebuildable cache |
| AT-6 crash boundary | Commit/publish ordering and retry | Termination after one durable side effect leaves an externally visible invariant broken | Documented recovery/compensation makes the invariant whole before observation |
| AT-7 async overlap | Jobs, listeners, workers, retries, idempotency | Reachable concurrent or replayed execution violates the same invariant | Idempotency key, unique constraint, or atomic claim proves safe repeat |

For every candidate, cite a concrete `file:line` and reader/writer path. `flock` is advisory mutual exclusion, not proof of atomic replacement or power-loss durability. Evaluate `rename`, database, and cache primitives only for the guarantee their backend documentation gives.
