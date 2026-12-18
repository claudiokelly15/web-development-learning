<?php

declare(strict_types=1);

use App\Staging\StagingIdentity;

// Run from the owned lab directory. No bootstrap of operational Laravel or transports.
if (PHP_SAPI !== 'cli' || ini_get('allow_url_fopen') || count($argv) !== 3) {
    exit(1);
}
require getcwd().'/backend/vendor/autoload.php';

try {
    $context = StagingIdentity::load($argv[1]);
    $root = $context['root'];
    $expected = $argv[2];
    StagingIdentity::check(in_array($expected, ['pending', 'delivered'], true));
    $fixture = StagingIdentity::verified(StagingIdentity::read($root.'/r27-verified-fixture-result.json'), $context['public']);
    foreach (['runtime', 'generation', 'release', 'store'] as $field) {
        StagingIdentity::check($fixture[$field] === $context[$field]);
    }
    StagingIdentity::check($fixture['purpose'] === 'fictional-r27-fixture-result-v1' && $fixture['expires'] > time());
    $pdo = new PDO('sqlite:'.StagingIdentity::path($root.'/financial.sqlite'), null, null, [
        Pdo\Sqlite::ATTR_OPEN_FLAGS => Pdo\Sqlite::OPEN_READONLY,
    ]);
    $pdo->exec('PRAGMA query_only=ON');
    $pdo->beginTransaction();
    $select = $pdo->prepare('SELECT d.*, e.kind FROM p10_deliveries d JOIN p10_events e ON e.id=d.event_id AND e.merchant_id=d.merchant_id WHERE d.merchant_id=?');
    $select->execute([$fixture['merchant']]);
    $rows = $select->fetchAll(PDO::FETCH_ASSOC);
    $byId = array_column($fixture['deliveries'], null, 'id');
    StagingIdentity::check(count($rows) === 5 && count($byId) === 5);
    $records = [];
    foreach (glob($root.'/r27-attempt-*.json') as $file) {
        $record = StagingIdentity::read(StagingIdentity::path(str_replace('\\', '/', $file)));
        $command = $record['command'];
        StagingIdentity::check(preg_match('/^[a-f0-9]{32}$/D', $command) === 1 && basename($file) === 'r27-attempt-'.$command.'.json');
        StagingIdentity::check(! isset($records[$record['delivery']]) && $record['fictional_only'] === true);
        StagingIdentity::check($record['runtime'] === $context['runtime'] && $record['store'] === $context['store']);
        StagingIdentity::check($record['status'] === 'delivered' && $record['receipt'] === 'fictional_r27_'.$command);
        StagingIdentity::check(file_get_contents(StagingIdentity::path($root.'/workflow-command-'.$command.'.outcome')) === 'completed');
        $records[$record['delivery']] = $record;
    }
    StagingIdentity::check(count($records) === ($expected === 'pending' ? 0 : 5));
    $history = $pdo->prepare('SELECT status FROM p10_history WHERE merchant_id=? AND delivery_id=? AND attempt>0 ORDER BY rowid');
    $channels = [];
    foreach ($rows as $row) {
        $id = $row['id'];
        $channels[] = $row['kind'].'/'.$row['channel'];
        StagingIdentity::check(isset($byId[$id]) && $row['event_id'] === $byId[$id]['event'] && $row['channel'] === $byId[$id]['channel']);
        StagingIdentity::check($row['status'] === $expected && $row['attempts'] === ($expected === 'pending' ? 0 : 1));
        $history->execute([$fixture['merchant'], $id]);
        StagingIdentity::check($history->fetchAll(PDO::FETCH_COLUMN) === ($expected === 'pending' ? [] : ['queued', 'delivered']));
        if ($expected === 'delivered') {
            StagingIdentity::check(isset($records[$id]));
            foreach (['channel', 'recipient_hash', 'receipt'] as $field) {
                StagingIdentity::check($row[$field] === $records[$id][$field]);
            }
        } else {
            StagingIdentity::check($row['receipt'] === null);
        }
    }
    sort($channels);
    StagingIdentity::check($channels === ['payment.confirmed/email', 'payout.confirmed/email', 'payout.confirmed/sms', 'withdrawal.requested/email', 'withdrawal.requested/sms']);
    $pdo->rollBack();
    echo "PASS 5 fictional deliveries, $expected".PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Recorder verification failed at '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
}
