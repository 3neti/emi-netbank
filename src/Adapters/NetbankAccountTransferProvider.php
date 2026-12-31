<?php

declare(strict_types=1);

namespace LBHurtado\PaymentGateway\Adapters;

use InvalidArgumentException;
use LBHurtado\EmiCore\Contracts\IdempotentAccountTransferProvider;
use LBHurtado\EmiCore\Contracts\ZeroFeeAccountTransferDebitVerifier;
use LBHurtado\EmiCore\Data\Providers\AccountTransferEvidenceData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferResultData;
use LBHurtado\EmiCore\Enums\AccountTransferDebitVerification;
use LBHurtado\EmiCore\Enums\AccountTransferStatus;
use LBHurtado\PaymentGateway\Contracts\ProvidesNetbankDebitVerification;
use LBHurtado\PaymentGateway\Data\NetbankAccountTransferCheckResult;
use LBHurtado\PaymentGateway\Enums\NetbankDebitVerification;
use LBHurtado\PaymentGateway\Exceptions\NetbankFundingRequestFailed;
use LBHurtado\PaymentGateway\Funding\NetbankFundingApiClient;
use Throwable;

final readonly class NetbankAccountTransferProvider implements IdempotentAccountTransferProvider, ProvidesNetbankDebitVerification, ZeroFeeAccountTransferDebitVerifier
{
    public const int MIN_IDEMPOTENCY_KEY_LENGTH = 8;

    public const int MAX_IDEMPOTENCY_KEY_LENGTH = 36;

    public function __construct(
        private NetbankFundingApiClient $client,
        private bool $requireBothLedgers = false,
        private bool $useSandboxDisburseDetail = false,
        private bool $usePairedEscrowLedgers = false,
    ) {}

    public function providerCode(): string
    {
        return 'netbank';
    }

    public function submit(AccountTransferRequestData $request): AccountTransferResultData
    {
        if ($request->provider !== 'netbank' || $request->currency !== 'PHP') {
            throw new InvalidArgumentException('NetBank requires a PHP account transfer.');
        }
        $keyLength = strlen($request->idempotencyKey);
        if ($keyLength < self::MIN_IDEMPOTENCY_KEY_LENGTH || $keyLength > self::MAX_IDEMPOTENCY_KEY_LENGTH) {
            throw new InvalidArgumentException('NetBank idempotency keys must be between 8 and 36 characters.');
        }

        try {
            $response = $this->client->submitAccountTransfer([
                'reference_id' => $request->reference,
                'settlement_rail' => 'DIRECT',
                'source_account_number' => $request->sourceAccountNumber,
                'sender' => ['name' => $request->sourceName, 'customer_id' => $request->sourceCustomerId],
                'destination_account' => ['bank_code' => $request->destinationBankCode, 'account_number' => $request->destinationAccountNumber],
                'recipient' => ['name' => $request->destinationName],
                'amount' => ['cur' => $request->currency, 'num' => (string) $request->amountMinor],
            ], $request->idempotencyKey);
        } catch (Throwable) {
            return new AccountTransferResultData(AccountTransferStatus::Uncertain);
        }

        return $this->result($response);
    }

    public function checkStatus(string $providerTransactionId): AccountTransferResultData
    {
        if (trim($providerTransactionId) === '') {
            throw new InvalidArgumentException('The provider transaction reference is required.');
        }
        try {
            $response = $this->client->accountTransferStatus($providerTransactionId);
        } catch (Throwable) {
            return new NetbankAccountTransferCheckResult(AccountTransferStatus::Uncertain, $providerTransactionId, null, 'transfer_lookup_failed');
        }

        return $this->result($response, $providerTransactionId, requireEvidence: true);
    }

    public function verifySettledDebit(AccountTransferRequestData $request, string $providerTransactionId): bool
    {
        return $this->inspectSettledDebit($request, $providerTransactionId) === NetbankDebitVerification::Verified;
    }

    public function inspectAccountTransferDebit(AccountTransferRequestData $request, string $providerTransactionId): AccountTransferDebitVerification
    {
        // The audited Collect path supplies independent destination-credit evidence.
        return AccountTransferDebitVerification::from(
            $this->inspectDebit($request, $providerTransactionId, allowPendingCreditDetail: true)->value,
        );
    }

    public function inspectZeroFeeAccountTransferDebit(AccountTransferRequestData $request, string $providerTransactionId): AccountTransferDebitVerification
    {
        return AccountTransferDebitVerification::from($this->inspectDebit($request, $providerTransactionId, requireZeroFee: true)->value);
    }

    public function inspectSettledDebit(AccountTransferRequestData $request, string $providerTransactionId): NetbankDebitVerification
    {
        return $this->inspectDebit($request, $providerTransactionId);
    }

    private function inspectDebit(
        AccountTransferRequestData $request,
        string $providerTransactionId,
        bool $requireZeroFee = false,
        bool $allowPendingCreditDetail = false,
    ): NetbankDebitVerification {
        if ($request->provider !== $this->providerCode() || trim($providerTransactionId) === '') {
            return NetbankDebitVerification::ConflictingEvidence;
        }

        try {
            $details = $this->client->accountTransferStatus($providerTransactionId);
            $status = $details['status'] ?? null;
            $pending = in_array($status, ['Pending', 'ForSettlement'], true);
            $detailForMatch = $pending ? [...$details, 'status' => 'Settled'] : $details;
            if (! $this->matches($detailForMatch, $request, $providerTransactionId)) {
                return NetbankDebitVerification::ConflictingEvidence;
            }

            if ($pending && (! $allowPendingCreditDetail || $status !== 'Pending' || ($details['type'] ?? null) !== 'Credit')) {
                return NetbankDebitVerification::SettlementPending;
            }

            if ($requireZeroFee && ! $this->hasExactZeroFee($details)) {
                return NetbankDebitVerification::ConflictingEvidence;
            }

            $debits = $this->client->accountTransactionsByReference($request->sourceAccountNumber, $request->reference);
        } catch (NetbankFundingRequestFailed $exception) {
            return ! $exception->invalidResponse && ($exception->status >= 500 || in_array($exception->status, [404, 408, 429], true))
                ? NetbankDebitVerification::ProviderUnavailable
                : NetbankDebitVerification::ConflictingEvidence;
        } catch (Throwable) {
            return NetbankDebitVerification::ProviderUnavailable;
        }

        if ($debits === []) {
            return NetbankDebitVerification::DebitMissing;
        }

        return count($debits) === 1 && ($debits[0]['type'] ?? null) === 'Debit'
            && $this->matches($debits[0], $request, $providerTransactionId)
            && (! $requireZeroFee || $this->hasExactZeroFee($debits[0]))
            ? NetbankDebitVerification::Verified
            : NetbankDebitVerification::ConflictingEvidence;
    }

    /** @param array<string, mixed> $entry */
    private function hasExactZeroFee(array $entry): bool
    {
        $fees = $entry['fees'] ?? null;

        return $fees === [] || (is_array($fees) && array_is_list($fees) && count($fees) === 1
            && data_get($fees, '0.amount.cur') === 'PHP'
            && data_get($fees, '0.amount.num') === '0');
    }

    /** @param array<string, mixed> $entry */
    private function matches(array $entry, AccountTransferRequestData $request, string $id): bool
    {
        $fees = $entry['fees'] ?? null;

        return ($entry['transaction_id'] ?? null) === $id
            && ($entry['reference_id'] ?? null) === $request->reference
            && ($entry['status'] ?? null) === 'Settled'
            && ($entry['settlement_rail'] ?? null) === 'DIRECT'
            && $request->currency === 'PHP'
            && data_get($entry, 'amount.cur') === 'PHP'
            && data_get($entry, 'amount.num') === (string) $request->amountMinor
            && preg_replace('/\D+/', '', (string) data_get($entry, 'source_account.account_number')) === preg_replace('/\D+/', '', $request->sourceAccountNumber)
            && preg_replace('/\D+/', '', (string) data_get($entry, 'destination_account.account_number')) === preg_replace('/\D+/', '', $request->destinationAccountNumber)
            && ($entry['customer_id'] ?? null) === $request->sourceCustomerId
            && ($fees === [] || (is_array($fees) && count($fees) === 1
                && data_get($fees, '0.amount.cur') === 'PHP'
                && in_array(data_get($fees, '0.amount.num'), ['0', (string) $request->amountMinor], true)));
    }

    /** @param array<string, mixed> $response */
    private function result(array $response, ?string $expectedId = null, bool $requireEvidence = false): AccountTransferResultData
    {
        $id = $response['transaction_id'] ?? ($this->useSandboxDisburseDetail ? null : $expectedId);
        if (! is_string($id) || trim($id) === '' || ($expectedId !== null && ! hash_equals($expectedId, $id))) {
            return $requireEvidence
                ? new NetbankAccountTransferCheckResult(AccountTransferStatus::Uncertain, $expectedId, null, 'transaction_id_mismatch')
                : new AccountTransferResultData(AccountTransferStatus::Uncertain, $expectedId);
        }
        $status = match (strtolower((string) ($response['status'] ?? ''))) {
            'settled' => AccountTransferStatus::Settled,
            'pending', 'forsettlement' => AccountTransferStatus::Pending,
            'rejected' => AccountTransferStatus::Rejected,
            default => AccountTransferStatus::Uncertain,
        };

        if (! $requireEvidence) {
            return new AccountTransferResultData($status, $id);
        }

        $outcome = match ($status) {
            AccountTransferStatus::Pending => 'transfer_pending',
            AccountTransferStatus::Uncertain => 'transfer_status_unknown',
            default => 'transfer_details_invalid',
        };
        $pendingCredit = $this->usePairedEscrowLedgers && ($response['status'] ?? null) === 'Pending'
            && ($response['type'] ?? null) === 'Credit';
        $evidence = $pendingCredit || in_array($status, [AccountTransferStatus::Settled, AccountTransferStatus::Rejected], true)
            ? $this->evidence($response, $id, $status, $outcome) : null;
        if ($pendingCredit && $evidence !== null) {
            $status = AccountTransferStatus::Settled;
        } elseif ($status === AccountTransferStatus::Settled && $evidence === null) {
            $status = AccountTransferStatus::Uncertain;
        }

        return new NetbankAccountTransferCheckResult($status, $id, $evidence, $outcome);
    }

    /** @param array<string, mixed> $response */
    private function evidence(array $response, string $id, AccountTransferStatus $status, string &$outcome): ?AccountTransferEvidenceData
    {
        $fields = [data_get($response, 'reference_id'), data_get($response, 'source_account.account_number'),
            data_get($response, 'destination_account.account_number'), data_get($response, 'customer_id'),
            data_get($response, 'amount.cur'), data_get($response, 'settlement_rail')];
        foreach ($fields as $field) {
            if (! is_string($field) || trim($field) === '') {
                return null;
            }
        }
        $amount = data_get($response, 'amount.num');
        $fees = $response['fees'] ?? null;
        if (! is_string($amount) || ! ctype_digit($amount) || filter_var($amount, FILTER_VALIDATE_INT) === false || ! is_array($fees)) {
            return null;
        }
        $feeMinor = 0;
        foreach ($fees as $fee) {
            $value = data_get($fee, 'amount.num');
            if (! is_string($value) || ! ctype_digit($value) || filter_var($value, FILTER_VALIDATE_INT) === false
                || data_get($fee, 'amount.cur') !== $fields[4] || (int) $value > PHP_INT_MAX - $feeMinor) {
                return null;
            }
            $feeMinor += (int) $value;
        }

        $directPhp = $fields[5] === 'DIRECT' && $fields[4] === 'PHP';
        $principalEcho = count($fees) === 1 && $feeMinor > 0 && $feeMinor === (int) $amount;
        $paired = $this->usePairedEscrowLedgers && $status !== AccountTransferStatus::Rejected;
        if (($paired || ($this->requireBothLedgers && $status === AccountTransferStatus::Settled))
            && (! $directPhp || ($feeMinor !== 0 && ! $principalEcho))) {
            $outcome = 'rail_currency_or_fee_mismatch';

            return null;
        }

        if ($this->useSandboxDisburseDetail && $status === AccountTransferStatus::Settled) {
            if (! $directPhp
                || ! in_array($fields[1], ['113-001-00006-8', '113001000068'], true)
                || ! in_array($fields[2], ['113-001-00001-9', '113001000019'], true)
                || ! array_is_list($fees) || count($fees) > 1 || ($feeMinor !== 0 && ! $principalEcho)) {
                return null;
            }

            $outcome = 'settled_disburse_detail';

            return new AccountTransferEvidenceData($fields[0], $fields[1], $fields[2], $fields[3], (int) $amount, 'PHP', 'DIRECT', 0);
        }

        if ($paired || ($status === AccountTransferStatus::Settled && $directPhp && ($principalEcho || $this->requireBothLedgers))) {
            $identity = $paired ? $response : null;
            $outcome = $this->ledgerOutcome($fields[1], $fields[0], $id, 'Debit', $amount, $identity);
            if ($outcome !== 'debit_verified') {
                return null;
            }
            $outcome = $this->ledgerOutcome($fields[2], $fields[0], $id, 'Credit', $amount, $identity);
            if ($outcome !== 'credit_verified') {
                return null;
            }
            $feeMinor = 0;
            $outcome = 'both_ledgers_verified';
        } else {
            $outcome = $status === AccountTransferStatus::Rejected ? 'transfer_rejected' : 'transfer_details_verified';
        }

        return new AccountTransferEvidenceData($fields[0], $fields[1], $fields[2], $fields[3], (int) $amount, $fields[4], $fields[5], $feeMinor);
    }

    private function ledgerOutcome(
        string $accountNumber,
        string $reference,
        string $id,
        string $direction,
        string $amount,
        ?array $identity = null,
    ): string {
        $side = strtolower($direction);
        try {
            $entries = $this->client->accountTransactionsByReference($accountNumber, $reference);
        } catch (Throwable) {
            return $side.'_lookup_failed';
        }
        if ($entries === []) {
            return $side.'_missing';
        }
        if (count($entries) !== 1) {
            return $side.'_conflicting';
        }

        $entry = $entries[0];

        if ($identity !== null && ! $this->pairedLedgerIdentityMatches($entry, $identity, $amount)) {
            return $side.'_conflicting';
        }

        $matches = ($entry['transaction_id'] ?? null) === $id
            && ($entry['reference_id'] ?? null) === $reference
            && ($entry['type'] ?? null) === $direction
            && ($entry['settlement_rail'] ?? null) === 'DIRECT'
            && data_get($entry, 'amount.cur') === 'PHP'
            && data_get($entry, 'amount.num') === $amount;

        if (! $matches) {
            return $side.'_conflicting';
        }

        return match ($entry['status'] ?? null) {
            'Settled' => $side.'_verified',
            'Pending', 'ForSettlement' => $identity === null ? $side.'_conflicting' : $side.'_pending',
            default => $side.'_conflicting',
        };
    }

    private function pairedLedgerIdentityMatches(array $entry, array $detail, string $amount): bool
    {
        foreach (['source_account.account_number', 'destination_account.account_number'] as $field) {
            if (preg_replace('/\D+/', '', (string) data_get($entry, $field))
                !== preg_replace('/\D+/', '', (string) data_get($detail, $field))) {
                return false;
            }
        }

        $fees = $entry['fees'] ?? null;

        return ($entry['customer_id'] ?? null) === $detail['customer_id']
            && ($fees === [] || (is_array($fees) && array_is_list($fees) && count($fees) === 1
                && data_get($fees, '0.amount.cur') === 'PHP'
                && in_array(data_get($fees, '0.amount.num'), ['0', $amount], true)));
    }
}
