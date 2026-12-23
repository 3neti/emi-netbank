<?php

declare(strict_types=1);

namespace LBHurtado\PaymentGateway\Adapters;

use InvalidArgumentException;
use LBHurtado\EmiCore\Contracts\IdempotentAccountTransferProvider;
use LBHurtado\EmiCore\Contracts\StructuredAccountTransferDebitVerifier;
use LBHurtado\EmiCore\Data\Providers\AccountTransferEvidenceData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferResultData;
use LBHurtado\EmiCore\Enums\AccountTransferDebitVerification;
use LBHurtado\EmiCore\Enums\AccountTransferStatus;
use LBHurtado\PaymentGateway\Contracts\ProvidesNetbankDebitVerification;
use LBHurtado\PaymentGateway\Enums\NetbankDebitVerification;
use LBHurtado\PaymentGateway\Exceptions\NetbankFundingRequestFailed;
use LBHurtado\PaymentGateway\Funding\NetbankFundingApiClient;
use Throwable;

final readonly class NetbankAccountTransferProvider implements IdempotentAccountTransferProvider, ProvidesNetbankDebitVerification, StructuredAccountTransferDebitVerifier
{
    public const int MIN_IDEMPOTENCY_KEY_LENGTH = 8;

    public const int MAX_IDEMPOTENCY_KEY_LENGTH = 36;

    public function __construct(
        private NetbankFundingApiClient $client,
        private bool $requireBothLedgers = false,
        private bool $useSandboxDisburseDetail = false,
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
            return new AccountTransferResultData(AccountTransferStatus::Uncertain, $providerTransactionId);
        }

        return $this->result($response, $providerTransactionId, requireEvidence: true);
    }

    public function verifySettledDebit(AccountTransferRequestData $request, string $providerTransactionId): bool
    {
        return $this->inspectSettledDebit($request, $providerTransactionId) === NetbankDebitVerification::Verified;
    }

    public function inspectAccountTransferDebit(AccountTransferRequestData $request, string $providerTransactionId): AccountTransferDebitVerification
    {
        return AccountTransferDebitVerification::from($this->inspectSettledDebit($request, $providerTransactionId)->value);
    }

    public function inspectSettledDebit(AccountTransferRequestData $request, string $providerTransactionId): NetbankDebitVerification
    {
        if ($request->provider !== $this->providerCode() || trim($providerTransactionId) === '') {
            return NetbankDebitVerification::ConflictingEvidence;
        }

        try {
            $details = $this->client->accountTransferStatus($providerTransactionId);
            if (in_array($details['status'] ?? null, ['Pending', 'ForSettlement'], true)
                && $this->matches([...$details, 'status' => 'Settled'], $request, $providerTransactionId)) {
                return NetbankDebitVerification::SettlementPending;
            }
            if (! $this->matches($details, $request, $providerTransactionId)) {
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
            ? NetbankDebitVerification::Verified
            : NetbankDebitVerification::ConflictingEvidence;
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
            return new AccountTransferResultData(AccountTransferStatus::Uncertain, $expectedId);
        }
        $status = match (strtolower((string) ($response['status'] ?? ''))) {
            'settled' => AccountTransferStatus::Settled,
            'pending', 'forsettlement' => AccountTransferStatus::Pending,
            'rejected' => AccountTransferStatus::Rejected,
            default => AccountTransferStatus::Uncertain,
        };

        $evidence = $requireEvidence && in_array($status, [AccountTransferStatus::Settled, AccountTransferStatus::Rejected], true)
            ? $this->evidence($response, $id, $status) : null;
        if ($requireEvidence && $status === AccountTransferStatus::Settled && $evidence === null) {
            return new AccountTransferResultData(AccountTransferStatus::Uncertain, $id);
        }

        return new AccountTransferResultData($status, $id, $evidence);
    }

    /** @param array<string, mixed> $response */
    private function evidence(array $response, string $id, AccountTransferStatus $status): ?AccountTransferEvidenceData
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
        if ($this->requireBothLedgers && $status === AccountTransferStatus::Settled
            && (! $directPhp || ($feeMinor !== 0 && ! $principalEcho))) {
            return null;
        }

        if ($this->useSandboxDisburseDetail && $status === AccountTransferStatus::Settled) {
            if (! $directPhp
                || ! in_array($fields[1], ['113-001-00006-8', '113001000068'], true)
                || ! in_array($fields[2], ['113-001-00001-9', '113001000019'], true)
                || ! array_is_list($fees) || count($fees) > 1 || ($feeMinor !== 0 && ! $principalEcho)) {
                return null;
            }

            return new AccountTransferEvidenceData($fields[0], $fields[1], $fields[2], $fields[3], (int) $amount, 'PHP', 'DIRECT', 0);
        }

        if ($status === AccountTransferStatus::Settled && $directPhp && ($principalEcho || $this->requireBothLedgers)) {
            try {
                if (! $this->hasMatchingLedgerEntry($fields[1], $fields[0], $id, 'Debit', $amount)
                    || ! $this->hasMatchingLedgerEntry($fields[2], $fields[0], $id, 'Credit', $amount)) {
                    return null;
                }
            } catch (Throwable) {
                return null;
            }
            $feeMinor = 0;
        }

        return new AccountTransferEvidenceData($fields[0], $fields[1], $fields[2], $fields[3], (int) $amount, $fields[4], $fields[5], $feeMinor);
    }

    private function hasMatchingLedgerEntry(
        string $accountNumber,
        string $reference,
        string $id,
        string $direction,
        string $amount,
    ): bool {
        $entries = $this->client->accountTransactionsByReference($accountNumber, $reference);
        if (count($entries) !== 1) {
            return false;
        }

        $entry = $entries[0];

        return ($entry['transaction_id'] ?? null) === $id
            && ($entry['reference_id'] ?? null) === $reference
            && ($entry['type'] ?? null) === $direction
            && ($entry['status'] ?? null) === 'Settled'
            && ($entry['settlement_rail'] ?? null) === 'DIRECT'
            && data_get($entry, 'amount.cur') === 'PHP'
            && data_get($entry, 'amount.num') === $amount;
    }
}
