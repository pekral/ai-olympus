<?php

declare(strict_types = 1);

/**
 * Issue #906 — a migration that passes on SQLite can fail on MySQL when a generated index or
 * foreign-key name exceeds 64 characters, and a failure after `Schema::create` leaves a partial
 * schema. These tests pin the shared rule text that every installing project inherits.
 */
test('the SQL rule documents the MySQL identifier limit and explicit short names (issue #906)', function (): void {
    $rule = (string) file_get_contents(dirname(__DIR__, 2) . '/rules/sql/optimalize.md');

    expect($rule)->toContain('A name is at most 64 characters on MySQL');
    expect($rule)->toContain('error 1059');
    expect($rule)->toContain('ER_TOO_LONG_IDENT');
    expect($rule)->toContain('exactly 64 characters is valid');
    expect($rule)->toContain('https://dev.mysql.com/doc/refman/8.4/en/identifier-length.html');
    expect($rule)->toContain('`{table}_{columns joined by _}_{type}`');
    expect($rule)->toContain('`prefix_indexes`');
    expect($rule)->toContain('SQLite accepts the long name');
    expect($rule)->toContain('Pass a short explicit name to every composite index, unique key, and foreign key');
});

test('the SQL rule repairs a half-applied migration in place and keeps agents off production (issue #906)', function (): void {
    $rule = (string) file_get_contents(dirname(__DIR__, 2) . '/rules/sql/optimalize.md');

    expect($rule)->toContain('Laravel records a migration in `migrations` only after `up()` finishes');
    expect($rule)->toContain('"table already exists"');
    expect($rule)->toContain('Repair the failed migration itself.');
    expect($rule)->toContain('A new forward migration cannot repair it');
    expect($rule)->toContain('`Schema::hasTable()`');
    expect($rule)->toContain('`Schema::hasIndex($table, $name)`');
    expect($rule)->toContain('`Schema::getForeignKeys($table)`');
    expect($rule)->toContain('`down()` never runs for a migration that failed half-way');

    // The forbidden commands, each one named, so a later edit cannot drop one quietly.
    foreach (['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe', 'a manual insert into `migrations`'] as $forbidden) {
        expect($rule)->toContain($forbidden);
    }

    // Roles split: a person inspects the damaged database, an agent only works on a local or test MySQL.
    expect($rule)->toContain('A person with production access inspects the damaged database');
    expect($rule)->toContain('An agent never connects to production');
    expect($rule)->toContain('a local or test MySQL that it started or that the dispatch names');

    // Both paths are verified on the target engine, never on SQLite alone.
    expect($rule)->toContain('Verify on the target engine (MySQL), never on SQLite alone.');
    expect($rule)->toContain('a fresh migration, and the recovery from a partial state built by hand');
    expect($rule)->toContain('MySQL is the source of truth for deployment compatibility');
});

test('the Laravel rule points to the SQL sections once and corrects the foreign-key check (issue #906)', function (): void {
    $rule = (string) file_get_contents(dirname(__DIR__, 2) . '/rules/laravel/laravel.md');

    expect($rule)->toContain('`@rules/sql/optimalize.md` *Index and Constraint Naming* and *Deploy-safe schema changes* own the details.');
    expect(substr_count($rule, '*Index and Constraint Naming*'))->toBe(1);

    // Laravel 12.x Schema\Builder has no hasForeignKey(); the advice must say so and give the working check.
    expect($rule)->toContain('`Schema::hasForeignKey()` does not exist in the Laravel 12.x `Schema\Builder`');
    expect($rule)->toContain('array_column(Schema::getForeignKeys($table), \'name\')');
});

test('the SQL rule raises oversized or unnamed composite identifiers with severities and gating (issue #906)', function (): void {
    $rule = (string) file_get_contents(dirname(__DIR__, 2) . '/rules/sql/optimalize.md');

    expect($rule)->toContain('## Code Review Application');
    expect($rule)->toContain('- **Portable index and constraint names.**');
    expect($rule)->toContain('**Critical** when an explicit or generated name exceeds 64 characters');
    expect($rule)->toContain('**Moderate** when a composite index or foreign key is left unnamed');

    // One finding per line: the lock, duration, and rollback of the same statement stay with the
    // deploy-safe bullet of the code-review rule, which must still own them.
    expect($rule)->toContain('so a missing `ALGORITHM` or `LOCK` on that line stays its finding');
    expect(substr_count($rule, '## Code Review Application'))->toBe(1);
    expect(codeReviewRuleContents())->toContain('- **Deploy-safe schema changes (issue #20)**');
});
