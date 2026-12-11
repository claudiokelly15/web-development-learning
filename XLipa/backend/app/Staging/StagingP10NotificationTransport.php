<?php

namespace App\Staging;

use App\Actions\Payments\NotificationTransport;

/** A local fictional recorder. It contains no network or real messaging adapter. */
final class StagingP10NotificationTransport implements NotificationTransport
{
    public static function recipient(string $merchant, string $channel): string
    {
        $context = StagingP10Authority::runtime();
        $registry = StagingIdentity::read($context['root'].'/r27-recipients.json');
        $fixture = $registry[$merchant] ?? null;
        StagingIdentity::check(is_array($fixture) && $fixture['fictional'] === true && in_array($channel, ['email', 'sms'], true));
        $recipient = $fixture[$channel];
        StagingIdentity::check(is_string($recipient) && ($channel === 'email' ? filter_var($recipient, FILTER_VALIDATE_EMAIL) !== false && str_ends_with($recipient, '@example.test') : $recipient === '+255000000001'));

        return $recipient;
    }

    public function send(string $channel, string $recipient, string $subject, string $message, string $deliveryId): array
    {
        $c = StagingP10Authority::current();
        StagingIdentity::check(PHP_SAPI === 'cli' && $c['action'] === 'r27.notifications.attempt' && $c['resource'] === '/r27/merchants/'.$c['merchant'].'/notifications/deliveries/'.$deliveryId.'/attempt');
        StagingIdentity::check(hash_equals(self::recipient($c['merchant'], $channel), $recipient));
        $context = StagingP10Authority::runtime();
        $input = StagingP10Authority::input($c['action'], app('r27.custodian.input'));
        $status = $input['outcome'];
        $receipt = $status === 'delivered' ? 'fictional_r27_'.$c['command'] : null;
        $record = ['fictional_only' => true, 'runtime' => $c['runtime'], 'store' => $c['store'], 'command' => $c['command'], 'delivery' => $deliveryId, 'channel' => $channel,
            'recipient_hash' => hash('sha256', $recipient), 'subject_hash' => hash('sha256', $subject), 'message_hash' => hash('sha256', $message), 'status' => $status, 'receipt' => $receipt];
        $handle = fopen(StagingIdentity::path($context['root']).'/r27-attempt-'.$c['command'].'.json', 'x');
        StagingIdentity::check($handle !== false);
        try {
            $body = StagingIdentity::encode($record);
            StagingIdentity::check(fwrite($handle, $body) === strlen($body) && fflush($handle) && fsync($handle));
        } finally {
            fclose($handle);
        }

        return ['status' => $status, 'receipt' => $receipt];
    }
}
