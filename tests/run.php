<?php

declare(strict_types=1);

require __DIR__.'/../src/CheckoutFinalizer.php';

function connection(): PDO
{
    // No fallback to a machine's default DB. Run only against a disposable schema.
    $dsn = getenv('TEST_DSN');
    if (!$dsn || !str_starts_with($dsn, 'mysql:') || !str_contains($dsn, 'dbname=checkout_sample_test')) {
        throw new RuntimeException('Set TEST_DSN to the disposable checkout_sample_test MySQL database.');
    }

    return new PDO($dsn, getenv('TEST_DB_USER') ?: 'sample', getenv('TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejects(string $exception, callable $action): void
{
    try {
        $action();
    } catch (Throwable $error) {
        check($error instanceof $exception, 'Unexpected exception: '.$error::class);
        return;
    }

    throw new RuntimeException('Expected '.$exception);
}

function event(PDO $db, string $id, string $payment = '', ?string $session = null,
    int $amount = 2499, string $currency = 'USD'): int
{
    return finalizeCheckout($db, $id, $session ?? 'session_'.$id, $payment ?: 'pay_'.$id, $amount, $currency);
}

// Child workers use independent connections to exercise actual InnoDB locking.
if (($argv[1] ?? '') === '--worker') {
    $db = connection();
    echo "READY\n";
    fflush(STDOUT);
    echo event($db, $argv[2])."\n";
    exit(0);
}

$db = connection();
$prefix = 'test_'.bin2hex(random_bytes(5)).'_';

function seed(PDO $db, string $id): void
{
    $db->prepare('INSERT INTO checkouts VALUES (?, ?, ?, ?)')->execute([$id, 'session_'.$id, 2499, 'USD']);
}

function orders(PDO $db, string $id): array
{
    $query = $db->prepare('SELECT id, amount_cents, currency FROM orders WHERE checkout_id = ?');
    $query->execute([$id]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function pass(string $name): void
{
    echo "PASS: ".$name."\n";
}

$id = $prefix.'basic';
seed($db, $id);
$first = event($db, $id);
$stored = orders($db, $id);
check(count($stored) === 1 && (int) $stored[0]['id'] === $first &&
    (int) $stored[0]['amount_cents'] === 2499 && $stored[0]['currency'] === 'USD',
    'Expected one order with the original checkout snapshot.');
pass('settled event finalizes without a browser callback');

check(event($db, $id) === $first && count(orders($db, $id)) === 1, 'Replay created another order.');
pass('exact replay returns the existing order');

rejects(DomainException::class, fn () => event($db, $id, 'different_payment'));
check(count(orders($db, $id)) === 1, 'Conflicting payment modified the order.');
pass('second payment for the same checkout is rejected');

$id = $prefix.'mismatch';
seed($db, $id);
rejects(DomainException::class, fn () => event($db, $id, amount: 1));
rejects(DomainException::class, fn () => event($db, $id, currency: 'EUR'));
rejects(DomainException::class, fn () => event($db, $id, session: 'wrong_session'));
rejects(DomainException::class, fn () => event($db, $prefix.'missing'));
check(orders($db, $id) === [] && !$db->inTransaction(), 'Mismatch was not rolled back.');
pass('amount, currency, session and missing checkout are rejected');

event($db, $id);
check(count(orders($db, $id)) === 1, 'A valid event after rejection failed.');
pass('valid event can recover after rejection');

$other = $prefix.'duplicate_payment';
seed($db, $other);
rejects(PDOException::class, fn () => event($db, $other, 'pay_'.$id));
check(orders($db, $other) === [] && !$db->inTransaction(), 'Uniqueness failure did not roll back.');
pass('same provider payment cannot create orders for two checkouts');

$id = $prefix.'concurrent';
seed($db, $id);
$db->beginTransaction();
$lock = $db->prepare('SELECT id FROM checkouts WHERE id = ? FOR UPDATE');
$lock->execute([$id]);
$lock->closeCursor();

$workers = [];
try {
    for ($i = 0; $i < 2; $i++) {
        $process = proc_open([PHP_BINARY, __FILE__, '--worker', $id], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        check(is_resource($process), 'Could not start worker.');
        $workers[] = [$process, $pipes];
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 10);
        check(trim((string) fgets($pipes[1])) === 'READY', 'Worker did not reach the lock.');
    }
    $db->commit(); // Both workers can now compete for the same checkout lock.

    $ids = [];
    foreach ($workers as [$process, $pipes]) {
        $line = trim((string) fgets($pipes[1]));
        check(ctype_digit($line), 'Worker did not return an order ID.');
        $ids[] = (int) $line;
    }
    check($ids[0] === $ids[1] && count(orders($db, $id)) === 1, 'Concurrent delivery created duplicates.');
    pass('two independent workers return one order under concurrent delivery');
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    foreach ($workers as [$process, $pipes]) {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_terminate($process);
        proc_close($process);
    }
}
echo "All 7 checks passed.\n";
