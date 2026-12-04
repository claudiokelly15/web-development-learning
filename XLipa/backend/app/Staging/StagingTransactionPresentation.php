<?php

namespace App\Staging;

use App\Actions\Payments\LedgerLifecycle;
use App\Actions\Payments\PaymentStore;
use App\Models\User;

/** Staging-only read adapter; the lifecycle validates evidence and existing authority. */
final class StagingTransactionPresentation
{
    public function __construct(private readonly LedgerLifecycle $funds) {}

    public function present(User $actor, string $merchant, array $data): array
    {
        return $this->funds->run($actor, $merchant, 'read', function (PaymentStore $store) use ($merchant, $data): array {
            $present = function (array $row) use ($store, $merchant): array {
                $settlements = $row['journal_id'] === null ? [] : $store->rows("SELECT j.id,j.amount_tzs,j.posted_at,j.source_journal FROM ledger_lifecycle_journals j JOIN ledger_lifecycle_seals s ON s.journal_id=j.id JOIN ledger_journals source ON source.id=j.source_journal JOIN ledger_seals seal ON seal.journal_id=source.id WHERE j.merchant_id=? AND source.merchant_id=? AND j.kind='settlement' AND source.id=? AND source.payment_reference=? AND source.amount_tzs=?", [$merchant, $merchant, $row['journal_id'], $row['payment_reference'], $row['amount_tzs']]);
                abort_unless(count($settlements) <= 1, 409);
                $settlement = $settlements[0] ?? null;
                $status = $settlement !== null ? 'settled_simulated' : match ($row['status']) {
                    'confirmed' => $row['journal_id'] === null ? 'awaiting_accounting' : 'unsettled',
                    'pending' => 'pending',
                    'failed' => 'not_applicable',
                    default => 'unresolved',
                };

                return [...$row, 'settlement_status' => $status, 'settled_tzs' => $settlement['amount_tzs'] ?? null,
                    'settled_at' => $settlement['posted_at'] ?? null, 'settlement_journal_id' => $settlement['id'] ?? null,
                    'withdrawable_tzs' => null, 'availability_scope' => 'merchant_pool_not_attributed'];
            };
            if (isset($data['transaction'])) {
                $data['transaction'] = $present($data['transaction']);
            }
            if (isset($data['transactions'])) {
                $data['transactions'] = array_map($present, $data['transactions']);
            }

            return $data;
        });
    }

    public static function settlementLabel(string $status): string
    {
        return match ($status) {
            'settled_simulated' => 'Settled — fictional funds',
            'unsettled' => 'Awaiting verified settlement',
            'awaiting_accounting' => 'Awaiting ledger posting',
            'pending' => 'Awaiting payment confirmation',
            'not_applicable' => 'Not applicable — payment failed',
            default => 'Unresolved — settlement not established',
        };
    }
}
