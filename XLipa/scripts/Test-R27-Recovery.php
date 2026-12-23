<?php

// Offline evidence only. Never boot Laravel, load a runtime or issue a command.
use App\Staging\StagingIdentity as Identity;

require __DIR__.'/../backend/vendor/autoload.php';

Identity::check(PHP_SAPI === 'cli' && count($argv) === 5);
[, $lab, $id, $release, $stage] = $argv;
Identity::check(preg_match('/^XLipaLab-[a-f0-9]{32}$/D', $lab) === 1);
Identity::check(preg_match('/^run-[a-f0-9]{32}$/D', $id) === 1);
$onboarding = $stage === 'archive-onboarding';
Identity::check($onboarding || in_array($stage, ['archive', 'archive-web', 'before', 'after', 'owner'], true));
$archived = $onboarding || in_array($stage, ['archive', 'archive-web'], true);
$anchor = str_replace('\\', '/', getenv('LOCALAPPDATA')).'/'.$lab.'/scripts/.staging';
$root = $anchor.'/'.$id;
$trust = Identity::read($anchor.'/issuer-public.json');
$public = base64_decode($trust['public'], true);
$signed = function (string $name) use ($root, $public, $id, $release) {
    $value = Identity::verified(Identity::read($root.'/'.$name.'.json'), $public);
    Identity::check($value['runtime'] === $id && $value['generation'] === $id && $value['release'] === $release);

    return $value;
};
$manifest = $signed('manifest');
$plan = $signed('r27-ingress');
Identity::check($plan['phase'] === ($onboarding ? 'onboarding' : 'p10') && $manifest['issuer'] === $trust['issuer']);
if (!$onboarding) {
    $program = $signed('r27-program');
}
Identity::check(($manifest['expires'] <= time()) === $archived);
if ($onboarding) {
    Identity::check($plan['store'] === $manifest['store'] && $plan['issuer'] === $trust['issuer']
        && $plan['expires'] <= $manifest['expires']);
    $complete = Identity::read($root.'/r27-onboarding-complete.json');
    Identity::check($complete['runtime'] === $id && $complete['release'] === $release
        && $complete['handoff'] === Identity::read($root.'/browser-acceptance-handoff.json')
        && $complete['handoff']['owner']['merchant'] === $plan['merchants'][0]);
} elseif ($stage === 'owner') {
    Identity::check($release === Identity::release() && !file_exists($root.'/retired'));
    $fixture = $signed('r27-verified-fixture-result');
    $chain = $signed('r27-fixture-plan');
    foreach ([$plan, $program, $fixture, $chain] as $record) {
        Identity::check($record['store'] === $manifest['store']);
    }
    Identity::check($fixture['plan'] === $plan['id'] && $chain['plan'] === $plan['id']
        && $fixture['merchant'] === $chain['merchant'] && $fixture['actor'] === $chain['actor']
        && count($fixture['deliveries']) === 5 && count($chain['commands']) === 9
        && count(array_unique($chain['commands'])) === 9);
} else {
    $checkpoint = $signed('r27-interruption');
    foreach ([$plan, $program, $checkpoint] as $record) {
        Identity::check($record['store'] === $manifest['store']);
    }
    Identity::check($checkpoint['purpose'] === 'fictional-r27-after-begin' && $checkpoint['action'] === 'r27.preferences.update');
    Identity::check($checkpoint['resource'] === '/merchants/'.$checkpoint['merchant'].'/notifications/preferences');
}
$claims = glob($root.'/workflow-command-*.claimed');
Identity::check(count($claims) === count(glob($root.'/workflow-command-*.outcome')));
$hashes = [];
$pending = [];
foreach ($claims as $claim) {
    $claim = str_replace('\\', '/', $claim);
    Identity::check(preg_match('/workflow-command-([a-f0-9]{32})\.claimed$/D', $claim, $match) === 1);
    $outcome = substr($claim, 0, -8).'.outcome';
    $state = file_get_contents(Identity::path($outcome));
    Identity::check(in_array($state, ['completed', 'unresolved'], true));
    if ($state === 'unresolved') {
        $pending[] = $match[1];
    }
    $hashes[$match[1]] = [hash_file('sha256', Identity::path($claim)), hash('sha256', $state)];
}
if ($stage === 'owner' || $onboarding) {
    Identity::check(!$pending && count($claims) === ($onboarding ? 14 : 25));
    Identity::check($onboarding || !array_diff($chain['commands'], array_keys($hashes)));
    echo Identity::encode(['stage' => $stage, 'completed' => count($claims), 'unresolved' => 0,
        'commands' => hash('sha256', Identity::encode($hashes)), 'expires' => $manifest['expires']]).PHP_EOL;
    exit(0);
}
Identity::check($pending === [$checkpoint['command']]);
if ($archived) {
    $fixture = $signed('r27-verified-fixture-result');
    Identity::check($fixture['store'] === $manifest['store'] && count($fixture['deliveries']) === 5);
}
if ($stage !== 'archive') {
    $held = Identity::read($root.'/r27-interruption-evidence.json');
    Identity::check($held['command'] === $pending[0] && $held['status'] === 503 && $held['release'] === $release && $held['runtime'] === $id);
    Identity::check($held['resource'] === $checkpoint['resource']);
    $records = function (string $pattern) use ($root): array {
        $files = glob($root.'/'.$pattern);
        Identity::check(count($files) === 1);
        $path = Identity::path(str_replace('\\', '/', $files[0]));
        Identity::check(filesize($path) < 1048576);

        return array_map(fn ($line) => json_decode($line, true, 16, JSON_THROW_ON_ERROR), file($path, FILE_IGNORE_NEW_LINES));
    };
    $proxy = $records('multi-proxy-*.jsonl');
    $listener = array_shift($proxy);
    Identity::check($listener['event'] === 'listening' && $listener['runtime'] === $id
        && $listener['address'] === '127.0.0.2' && $listener['port'] === 18762);
    // Only the sequential acceptance prefix belongs to this comparison.
    // Subsequent manual sessions may include unrelated timeout events.
    $sequence = 0;
    $steps = ['onboarding', 'interruption'];
    if ($stage !== 'before') {
        $steps[] = 'replay';
    }
    foreach ($steps as $step) {
        $requests = $records('r27-http-'.$step.'-*.jsonl');
        foreach ($requests as $request) {
            $response = $proxy[$sequence++];
            Identity::check($response['id'] === $sequence && $response['status'] === $request['status']);
            if ($request['resourceHash'] === hash('sha256', $held['resource'])) {
                Identity::check(in_array($response['port'], range(18763, 18766), true));
                Identity::check($response['status'] === ($step === 'interruption' ? 503 : 403));
                $observations[] = [$step, $sequence, $response['port'], $response['status'], $response['end'] < $checkpoint['expires'] * 1000];
            }
        }
    }
    Identity::check(array_column($observations ?? [], 0) === array_slice($steps, 1));
    Identity::check($observations[0][4]);
    if ($stage === 'archive-web') {
        $snapshots = [];
        Identity::check($observations[1][4] && $observations[1][1] > $observations[0][1]);
        foreach (['before', 'after'] as $phase) {
            $snapshot = Identity::read(dirname($anchor, 2).'/.recovery/'.$phase.'.json');
            Identity::check($snapshot['stage'] === $phase && $snapshot['unresolved'] === 1
                && $snapshot['checkpoint'] === hash('sha256', Identity::encode($checkpoint))
                && $snapshot['web'] === array_slice($observations, 0, $phase === 'before' ? 1 : 2));
            $snapshots[] = [$snapshot['commands'], $snapshot['completed']];
        }
        Identity::check($snapshots[0] === $snapshots[1]);
    }
}
echo Identity::encode(['stage' => $stage, 'completed' => count($claims) - 1, 'unresolved' => 1,
    'commands' => hash('sha256', Identity::encode($hashes)), 'checkpoint' => hash('sha256', Identity::encode($checkpoint)),
    'web' => $observations ?? []]).PHP_EOL;
