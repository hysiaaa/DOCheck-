<?php
declare(strict_types=1);
/**
 * One-time, explicit SQLite -> PostgreSQL data copy.
 * Run from a trusted machine with pdo_sqlite + pdo_pgsql enabled:
 * SOURCE_SQLITE=/path/to/docheck.sqlite DATABASE_URL='postgres://...' php tools/migrate-sqlite-to-postgres.php
 * The target must be empty. This script does not delete or modify the source SQLite file.
 */
require_once __DIR__ . '/../private/app/bootstrap.php';
$source = env('SOURCE_SQLITE');
if ($source === '' || !is_file($source)) { fwrite(STDERR, "Set SOURCE_SQLITE to an existing SQLite database file.\n"); exit(1); }
if (db_driver() !== 'pgsql') { fwrite(STDERR, "Set DB_DRIVER=pgsql and DATABASE_URL for the destination.\n"); exit(1); }
$src = new PDO('sqlite:' . $source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
// Suppress first-run account/demo provisioning: the source database is authoritative.
foreach (['BOOTSTRAP_ADMIN_EMAIL','BOOTSTRAP_ADMIN_PASSWORD','BOOTSTRAP_STAFF_EMAIL','BOOTSTRAP_STAFF_PASSWORD',
          'CREATE_ADMIN_EMAIL','CREATE_ADMIN_PASSWORD','CREATE_ADMIN_TOKEN','RECOVER_ADMIN_EMAIL','RECOVER_ADMIN_PASSWORD','RECOVER_ADMIN_TOKEN',
          'RECOVER_STAFF_EMAIL','RECOVER_STAFF_PASSWORD','RECOVER_STAFF_TOKEN','DOCK_ADMIN_EMAIL','DOCK_ADMIN_PASSWORD'] as $key) { putenv($key . '='); $_ENV[$key] = ''; }
putenv('SEED_DEMO_DOCTORS=false'); $_ENV['SEED_DEMO_DOCTORS'] = 'false';
$dst = db();
$tables = ['users','rhu_units','doctors','schedules','checkups','yakap','kb','audit','account_recovery_events','rate_limit','registration_requests'];
foreach ($tables as $table) {
    if ($table === 'rhu_units') continue; // db() pre-seeds the standard RHU units; these are merged below.
    $n = (int)$dst->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn();
    if ($n > 0) { fwrite(STDERR, "Target table $table is not empty; refusing to merge or overwrite data.\n"); exit(1); }
}
$dst->beginTransaction();
try {
    // Remove the three bootstrap RHU rows so source primary keys remain authoritative.
    $dst->exec('DELETE FROM rhu_units');
    foreach ($tables as $table) {
        $rows = $src->query('SELECT * FROM "' . $table . '"')->fetchAll();
        if (!$rows) continue;
        $columns = array_keys($rows[0]);
        $quoted = implode(',', array_map(fn($c) => '"' . str_replace('"', '""', $c) . '"', $columns));
        $marks = implode(',', array_fill(0, count($columns), '?'));
        $conflict = $table === 'rhu_units' ? ' ON CONFLICT DO NOTHING' : '';
        $ins = $dst->prepare('INSERT INTO "' . $table . '" (' . $quoted . ') VALUES (' . $marks . ')' . $conflict);
        foreach ($rows as $row) $ins->execute(array_values($row));
        fwrite(STDOUT, "$table: copied " . count($rows) . " rows\n");
    }
    foreach (['users','rhu_units','doctors','schedules','checkups','kb','audit','registration_requests'] as $table) {
        $sql = "SELECT setval(pg_get_serial_sequence(?, 'id'), COALESCE(MAX(id),1), MAX(id) IS NOT NULL) FROM \"$table\"";
        $st = $dst->prepare($sql); $st->execute([$table]);
    }
    $dst->commit();
    fwrite(STDOUT, "Migration completed. Source SQLite file was left unchanged.\n");
} catch (Throwable $e) {
    if ($dst->inTransaction()) $dst->rollBack();
    fwrite(STDERR, 'Migration failed; PostgreSQL transaction rolled back: ' . $e->getMessage() . "\n");
    exit(1);
}
