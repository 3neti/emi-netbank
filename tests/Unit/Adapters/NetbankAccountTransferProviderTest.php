<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use LBHurtado\EmiCore\Contracts\StructuredAccountTransferDebitVerifier;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\EmiCore\Enums\AccountTransferDebitVerification;
use LBHurtado\EmiCore\Enums\AccountTransferStatus;
use LBHurtado\PaymentGateway\Adapters\NetbankAccountTransferProvider;
use LBHurtado\PaymentGateway\Enums\NetbankDebitVerification;

beforeEach(function (): void {
    Cache::clear();
    Http::preventStrayRequests();
    config()->set('payment-gateway.netbank.funding', ['api_url' => 'https://netbank.test', 'token_url' => 'https://auth.test/token', 'client_id' => 'id', 'client_secret' => 'secret']);
});

it('submits integer minor units and the stable idempotency key over DIRECT', function (): void {
    Http::fake(['https://auth.test/token' => Http::response(['access_token' => 'token']), 'https://netbank.test/v1/transactions' => Http::response(['status' => 'Pending', 'transaction_id' => '123'])]);
    $request = new AccountTransferRequestData('netbank', 'reserve-1', 'stable-key', '111-111-11111-1', 'customer-1', '222-222-22222-2', 1000, 'PHP', 'Source', 'Reserve', 'NETBANK');
    $result = app(NetbankAccountTransferProvider::class)->submit($request);
    expect($result->status)->toBe(AccountTransferStatus::Pending)->and($result->providerTransactionId)->toBe('123');
    Http::assertSent(fn ($r) => $r->url() === 'https://netbank.test/v1/transactions' && $r->hasHeader('idempotency-key', 'stable-key') && $r['settlement_rail'] === 'DIRECT' && $r['amount']['num'] === '1000' && $r['source_account_number'] === '111-111-11111-1');
});

it('leaves timeouts and mismatched status identities uncertain', function (): void {
    Http::fake(['https://auth.test/token' => Http::response(['access_token' => 'token']), 'https://netbank.test/v1/transactions' => Http::failedConnection(), 'https://netbank.test/v1/transactions/123' => Http::response(['status' => 'Settled', 'transaction_id' => '456'])]);
    $request = new AccountTransferRequestData('netbank', 'reserve-1', 'stable-key', '111-111-11111-1', 'customer-1', '222-222-22222-2', 1000, 'PHP', 'Source', 'Reserve', 'NETBANK');
    $provider = app(NetbankAccountTransferProvider::class);
    expect($provider->submit($request)->status)->toBe(AccountTransferStatus::Uncertain)
        ->and($provider->checkStatus('123')->status)->toBe(AccountTransferStatus::Uncertain);
});

it('returns the complete independently retrieved bank evidence', function (): void {
    Http::fake(['https://auth.test/token' => Http::response(['access_token' => 'token']), 'https://netbank.test/v1/transactions/123' => Http::response([
        'transaction_id' => '123', 'status' => 'Settled', 'reference_id' => 'reserve-1',
        'source_account' => ['account_number' => '111-111-11111-1'], 'customer_id' => 'customer-1',
        'destination_account' => ['account_number' => '222-222-22222-2'],
        'amount' => ['cur' => 'PHP', 'num' => '1000'], 'fees' => [], 'settlement_rail' => 'DIRECT',
    ])]);
    $result = app(NetbankAccountTransferProvider::class)->checkStatus('123');
    expect($result->status)->toBe(AccountTransferStatus::Settled)->and($result->evidence->amountMinor)->toBe(1000)
        ->and($result->evidence->feeMinor)->toBe(0)->and($result->evidence->reference)->toBe('reserve-1');
});

it('does not report settlement when the provider omits the fee evidence', function (): void {
    Http::fake(['https://auth.test/token' => Http::response(['access_token' => 'token']), 'https://netbank.test/v1/transactions/123' => Http::response([
        'transaction_id' => '123', 'status' => 'Settled', 'reference_id' => 'reserve-1',
        'source_account' => ['account_number' => '111-111-11111-1'], 'customer_id' => 'customer-1',
        'destination_account' => ['account_number' => '222-222-22222-2'],
        'amount' => ['cur' => 'PHP', 'num' => '1000'], 'settlement_rail' => 'DIRECT',
    ])]);
    expect(app(NetbankAccountTransferProvider::class)->checkStatus('123')->status)->toBe(AccountTransferStatus::Uncertain);
});

it('rejects invalid idempotency key lengths before contacting NetBank', function (int $length): void {
    Http::fake(['https://auth.test/token' => Http::response(['access_token' => 'token'])]);
    $request = new AccountTransferRequestData('netbank', 'reserve-1', str_repeat('a', $length), '111-111-11111-1', 'customer-1', '222-222-22222-2', 1000, 'PHP', 'Source', 'Reserve', 'NETBANK');

    expect(fn () => app(NetbankAccountTransferProvider::class)->submit($request))
        ->toThrow(InvalidArgumentException::class, 'between 8 and 36 characters');
    Http::assertNothingSent();
})->with([7, 37]);

it('accepts both NetBank idempotency key length boundaries', function (int $length): void {
    Http::fake(['https://auth.test/token' => Http::response(['access_token' => 'token']), 'https://netbank.test/v1/transactions' => Http::response(['status' => 'Pending', 'transaction_id' => '123'])]);
    $key = str_repeat('a', $length);
    $request = new AccountTransferRequestData('netbank', 'reserve-1', $key, '111-111-11111-1', 'customer-1', '222-222-22222-2', 1000, 'PHP', 'Source', 'Reserve', 'NETBANK');

    expect(app(NetbankAccountTransferProvider::class)->submit($request)->status)->toBe(AccountTransferStatus::Pending);
    Http::assertSent(fn ($r) => $r->url() === 'https://netbank.test/v1/transactions' && $r->hasHeader('idempotency-key', $key));
})->with([8, 36]);

it('registers its account transfer adapter in the provider registry', function (): void {
    $provider = config('emi.account_transfer_providers.netbank');
    expect($provider)->toBe(NetbankAccountTransferProvider::class)
        ->and(app($provider))->toBeInstanceOf(StructuredAccountTransferDebitVerifier::class);
});

it('verifies a DIRECT principal echoed as a fee or a scoped zero fee against both exact ledger entries', function (string $case, bool $strict): void {
    Http::preventStrayRequests();
    config()->set('payment-gateway.netbank.funding.account_transactions_endpoint', '/v1/accounts/{account_number}/transactions');
    $settled = [
        'transaction_id' => '522283283', 'status' => 'Settled', 'reference_id' => 'reserve-1',
        'source_account' => ['account_number' => '113-001-00006-8'], 'customer_id' => 'customer-1',
        'destination_account' => ['account_number' => '113-001-00001-9'],
        'amount' => ['cur' => 'PHP', 'num' => '1000'], 'settlement_rail' => 'DIRECT',
        'fees' => [['amount' => ['cur' => 'PHP', 'num' => $strict ? '0' : '1000']]],
    ];
    $debit = [...$settled, 'type' => 'Debit'];
    $credit = [...$settled, 'type' => 'Credit'];
    Http::fake([
        'https://auth.test/token' => Http::response(['access_token' => 'token']),
        'https://netbank.test/v1/transactions/522283283' => Http::response($settled),
        'https://netbank.test/v1/accounts/113-001-00006-8/transactions?*' => Http::response(['result' => $case === 'additional debit' ? [$debit, $debit] : [$debit]]),
        'https://netbank.test/v1/accounts/113-001-00001-9/transactions?*' => match ($case) {
            'missing credit' => Http::response(['result' => null]),
            'wrong amount' => Http::response(['result' => [[...$credit, 'amount' => ['cur' => 'PHP', 'num' => '900']]]]),
            'wrong reference' => Http::response(['result' => [[...$credit, 'reference_id' => 'different']]]),
            'unavailable' => Http::response([], 503),
            default => Http::response(['result' => [$credit]]),
        },
    ]);

    $adapter = $strict ? app('emi.account-transfer.two-ledger.netbank') : app(NetbankAccountTransferProvider::class);
    $result = $adapter->checkStatus('522283283');

    expect($result->status)->toBe($case === 'matched' ? AccountTransferStatus::Settled : AccountTransferStatus::Uncertain)
        ->and($result->evidence?->feeMinor)->toBe($case === 'matched' ? 0 : null)
        ->and($result->providerTransactionId)->toBe('522283283')
        ->and($result->evidenceOutcome)->toBe(match ($case) {
            'matched' => 'both_ledgers_verified',
            'missing credit' => 'credit_missing',
            'additional debit' => 'debit_conflicting',
            'unavailable' => 'credit_lookup_failed',
            default => 'credit_conflicting',
        });
    Http::assertSent(fn ($request) => str_contains($request->url(), '/accounts/113-001-00006-8/transactions?')
        && str_contains($request->url(), 'reference_id=reserve-1') && $request->method() === 'GET');
})->with(['matched', 'missing credit', 'wrong amount', 'wrong reference', 'additional debit', 'unavailable'])->with([false, true]);

it('verifies the settled debit against a frozen request without requiring the return credit', function (string $case): void {
    config()->set('payment-gateway.netbank.funding.account_transactions_endpoint', '/v1/accounts/{account_number}/transactions');
    $request = new AccountTransferRequestData('netbank', 'return-1', 'return-key', '113-001-00001-9', 'customer-1', '113-001-00006-8', 1000, 'PHP', 'Reserve', 'Source', 'NETBANK');
    $detail = [
        'transaction_id' => '522319596', 'status' => 'Settled', 'reference_id' => 'return-1',
        'source_account' => ['account_number' => '113-001-00001-9'], 'customer_id' => 'customer-1',
        'destination_account' => ['account_number' => '113-001-00006-8'],
        'amount' => ['cur' => 'PHP', 'num' => '1000'], 'settlement_rail' => 'DIRECT',
        'fees' => [['amount' => ['cur' => 'PHP', 'num' => '1000']]],
    ];
    $debit = [...$detail, 'type' => 'Debit'];
    Http::fake([
        'https://auth.test/token' => Http::response(['access_token' => 'token']),
        'https://netbank.test/v1/transactions/522319596' => Http::response($case === 'pending' ? [...$detail, 'status' => 'Pending'] : $detail),
        'https://netbank.test/v1/accounts/113-001-00001-9/transactions?*' => $case === 'unavailable' ? Http::response([], 503) : Http::response(['result' => match ($case) {
            'missing' => [],
            'wrong destination' => [[...$debit, 'destination_account' => ['account_number' => '113-001-00001-9']]],
            'real fee' => [[...$debit, 'fees' => [['amount' => ['cur' => 'PHP', 'num' => '100']]]]],
            'duplicate' => [$debit, $debit],
            default => [$debit],
        }]),
    ]);

    expect(app(NetbankAccountTransferProvider::class)->verifySettledDebit($request, '522319596'))->toBe($case === 'matched');
    $expected = match ($case) {
        'matched' => NetbankDebitVerification::Verified,
        'pending' => NetbankDebitVerification::SettlementPending,
        'missing' => NetbankDebitVerification::DebitMissing,
        'unavailable' => NetbankDebitVerification::ProviderUnavailable,
        default => NetbankDebitVerification::ConflictingEvidence,
    };
    $provider = app(NetbankAccountTransferProvider::class);
    expect($provider->inspectSettledDebit($request, '522319596'))->toBe($expected)
        ->and($provider->inspectAccountTransferDebit($request, '522319596'))
        ->toBe(AccountTransferDebitVerification::from($expected->value));
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET' && $request->url() !== 'https://auth.test/token');
})->with(['matched', 'missing', 'wrong destination', 'real fee', 'duplicate', 'pending', 'unavailable']);

it('checks the scoped 527670806 Disburse detail without account history', function (array $override, AccountTransferStatus $expected): void {
    $detail = [
        'transaction_id' => '527670806', 'status' => 'SETTLED', 'reference_id' => 'rsv-3e0bc2088a4fe669748d7d42ebfe6331',
        'source_account' => ['account_number' => '113-001-00006-8'], 'customer_id' => 'fixture-customer',
        'destination_account' => ['account_number' => '113-001-00001-9'], 'settlement_rail' => 'DIRECT',
        'amount' => ['cur' => 'PHP', 'num' => '2500'], 'fees' => [['amount' => ['cur' => 'PHP', 'num' => '0']]],
    ];
    Http::fake([
        'https://auth.test/token' => Http::response(['access_token' => 'token']),
        'https://netbank.test/v1/transactions/527670806' => Http::response(array_replace($detail, $override)),
    ]);

    $result = app('emi.account-transfer.sandbox-disburse-detail.netbank')->checkStatus('527670806');
    expect($result->status)->toBe($expected);
    if ($expected === AccountTransferStatus::Settled) {
        expect($result->evidence->reference)->toBe($detail['reference_id'])
            ->and($result->evidence->feeMinor)->toBe(0)
            ->and($result->evidence->amountMinor)->toBe(2500);
    } else {
        expect($result->evidence)->toBeNull();
    }
    Http::assertSentCount(2);
})->with([
    'explicit zero' => [[], AccountTransferStatus::Settled],
    'principal echo' => [['fees' => [['amount' => ['cur' => 'PHP', 'num' => '2500']]]], AccountTransferStatus::Settled],
    'real fee' => [['fees' => [['amount' => ['cur' => 'PHP', 'num' => '50']]]], AccountTransferStatus::Uncertain],
    'pending' => [['status' => 'Pending'], AccountTransferStatus::Pending],
    'missing identity' => [['transaction_id' => null], AccountTransferStatus::Uncertain],
    'rejection without identity' => [['status' => 'Rejected', 'transaction_id' => null], AccountTransferStatus::Uncertain],
    'different identity' => [['transaction_id' => '527670807'], AccountTransferStatus::Uncertain],
    'different source' => [['source_account' => ['account_number' => '113-001-00007-6']], AccountTransferStatus::Uncertain],
    'different destination' => [['destination_account' => ['account_number' => '113-001-00006-8']], AccountTransferStatus::Uncertain],
    'different rail' => [['settlement_rail' => 'INSTAPAY'], AccountTransferStatus::Uncertain],
    'different currency' => [['amount' => ['cur' => 'USD', 'num' => '2500']], AccountTransferStatus::Uncertain],
]);

it('requires exact zero-fee evidence on the transfer record and source debit', function (mixed $detailFees, mixed $debitFees, bool $verified): void {
    config()->set('payment-gateway.netbank.funding.account_transactions_endpoint', '/v1/accounts/{account_number}/transactions');
    $source = '113-001-00006-8';
    $destination = '113-001-00001-9';
    $transaction = '533572680';
    $request = new AccountTransferRequestData('netbank', 'escrow-1', 'escrow-key', $source, 'customer-1', $destination, 2700, 'PHP', 'Source', 'Escrow', 'NETBANK');
    $detail = [
        'transaction_id' => $transaction, 'status' => 'Settled', 'reference_id' => 'escrow-1',
        'source_account' => ['account_number' => $source], 'customer_id' => 'customer-1',
        'destination_account' => ['account_number' => $destination],
        'amount' => ['cur' => 'PHP', 'num' => '2700'], 'settlement_rail' => 'DIRECT',
    ];
    Http::preventStrayRequests();
    Http::fake([
        'https://auth.test/token' => Http::response(['access_token' => 'token']),
        "https://netbank.test/v1/transactions/{$transaction}" => Http::response([...$detail, 'fees' => $detailFees]),
        "https://netbank.test/v1/accounts/{$source}/transactions?*" => Http::response(['result' => [
            [...$detail, 'type' => 'Debit', 'fees' => $debitFees],
        ]]),
    ]);

    expect(app(NetbankAccountTransferProvider::class)->inspectZeroFeeAccountTransferDebit($request, $transaction))
        ->toBe($verified ? AccountTransferDebitVerification::Verified : AccountTransferDebitVerification::ConflictingEvidence);
})->with([
    'empty fee lists' => [[], [], true],
    'explicit zero' => [[['amount' => ['cur' => 'PHP', 'num' => '0']]], [], true],
    'principal echo in detail' => [[['amount' => ['cur' => 'PHP', 'num' => '2700']]], [], false],
    'principal echo in debit' => [[], [['amount' => ['cur' => 'PHP', 'num' => '2700']]], false],
    'unavailable fee evidence' => [[], null, false],
    'nonzero fee' => [[], [['amount' => ['cur' => 'PHP', 'num' => '25']]], false],
]);

it('requires an exact settled source debit when audited Collect shows a credit whose detail is pending', function (string $case, AccountTransferDebitVerification $expected): void {
    config()->set('payment-gateway.netbank.funding.account_transactions_endpoint', '/v1/accounts/{account_number}/transactions');
    $reference = 'rsv-87ce7b39f9726909f08986857209695d';
    $id = '534778168';
    $request = new AccountTransferRequestData('netbank', $reference, 'reserve-key', '113-001-00006-8', '2720777', '113-001-00001-9', 10000, 'PHP', 'Reserve', 'Source', 'NETBANK');
    $detail = [
        'transaction_id' => $id,
        'reference_id' => $reference,
        'status' => 'Pending',
        'type' => 'Credit',
        'source_account' => ['account_number' => '113-001-00006-8'],
        'destination_account' => ['account_number' => '113-001-00001-9'],
        'customer_id' => '2720777',
        'amount' => ['cur' => 'PHP', 'num' => '10000'],
        'settlement_rail' => 'DIRECT',
        'fees' => [['amount' => ['cur' => 'PHP', 'num' => '10000']]],
    ];
    $debit = [...$detail, 'type' => 'Debit', 'status' => 'Settled'];
    Http::fake([
        'https://auth.test/token' => Http::response(['access_token' => 'token']),
        'https://netbank.test/v1/transactions/534778168' => Http::response($case === 'wrong detail'
            ? [...$detail, 'destination_account' => ['account_number' => '113-001-00007-3']]
            : $detail),
        'https://netbank.test/v1/accounts/113-001-00006-8/transactions?*' => Http::response(['result' => match ($case) {
            'missing' => [],
            'duplicate' => [$debit, $debit],
            'still pending' => [[...$debit, 'status' => 'Pending']],
            'wrong amount' => [[...$debit, 'amount' => ['cur' => 'PHP', 'num' => '9999']]],
            default => [$debit],
        }]),
    ]);

    $provider = app(NetbankAccountTransferProvider::class);
    expect($provider->inspectAccountTransferDebit($request, $id))->toBe($expected)
        ->and($provider->verifySettledDebit($request, $id))->toBeFalse()
        ->and($provider->inspectZeroFeeAccountTransferDebit($request, $id))->toBe(
            $case === 'wrong detail'
                ? AccountTransferDebitVerification::ConflictingEvidence
                : AccountTransferDebitVerification::SettlementPending,
        );
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET' && $request->url() !== 'https://auth.test/token');
})->with([
    'exact settled debit' => ['matched', AccountTransferDebitVerification::Verified],
    'missing debit' => ['missing', AccountTransferDebitVerification::DebitMissing],
    'duplicate debit' => ['duplicate', AccountTransferDebitVerification::ConflictingEvidence],
    'pending debit' => ['still pending', AccountTransferDebitVerification::ConflictingEvidence],
    'wrong amount' => ['wrong amount', AccountTransferDebitVerification::ConflictingEvidence],
    'wrong detail destination' => ['wrong detail', AccountTransferDebitVerification::ConflictingEvidence],
]);

it('requires both exact settled escrow ledger entries even when the credit detail stays pending', function (string $scenario, string $outcome): void {
    config()->set('payment-gateway.netbank.funding.account_transactions_endpoint', '/v1/accounts/{account_number}/transactions');
    $detail = [
        'transaction_id' => '534778168', 'reference_id' => 'fixture-5baq', 'type' => 'Credit', 'status' => 'Pending',
        'source_account' => ['account_number' => '113-001-00006-8'],
        'destination_account' => ['account_number' => '113-001-00001-9'],
        'customer_id' => 'fixture-customer', 'settlement_rail' => 'DIRECT',
        'amount' => ['cur' => 'PHP', 'num' => '10000'],
        'fees' => [['amount' => ['cur' => 'PHP', 'num' => '10000']]],
    ];
    $debit = [...$detail, 'type' => 'Debit', 'status' => 'Settled'];
    $credit = [...$detail, 'status' => 'Settled'];

    Http::preventStrayRequests();
    Http::fake([
        'https://auth.test/token' => Http::response(['access_token' => 'token']),
        'https://netbank.test/v1/transactions/534778168' => Http::response($detail),
        'https://netbank.test/v1/accounts/113-001-00006-8/transactions?*' => Http::response([
            'result' => $scenario === 'missing debit' ? [] : [$debit],
        ]),
        'https://netbank.test/v1/accounts/113-001-00001-9/transactions?*' => Http::response(['result' => match ($scenario) {
            'missing credit' => [],
            'duplicate credit' => [$credit, $credit],
            'pending credit' => [$detail],
            'wrong currency' => [[...$credit, 'amount' => ['cur' => 'USD', 'num' => '10000']]],
            'wrong fee' => [[...$credit, 'fees' => [['amount' => ['cur' => 'PHP', 'num' => '25']]]]],
            'wrong account' => [[...$credit, 'destination_account' => ['account_number' => '113-001-00007-3']]],
            default => [$credit],
        }]),
    ]);

    $provider = app('emi.account-transfer.paired-escrow.netbank');
    $result = $provider->checkStatus('534778168');
    expect($result->status)->toBe($scenario === 'matched' ? AccountTransferStatus::Settled : AccountTransferStatus::Pending)
        ->and($result->evidenceOutcome)->toBe($outcome)
        ->and($result->evidence?->amountMinor)->toBe($scenario === 'matched' ? 10000 : null)
        ->and(app(NetbankAccountTransferProvider::class)->checkStatus('534778168')->status)->toBe(AccountTransferStatus::Pending);
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET' && $request->url() !== 'https://auth.test/token');
})->with([
    'both ledgers settled' => ['matched', 'both_ledgers_verified'],
    'debit missing' => ['missing debit', 'debit_missing'],
    'credit missing' => ['missing credit', 'credit_missing'],
    'credit pending' => ['pending credit', 'credit_pending'],
    'duplicate credits' => ['duplicate credit', 'credit_conflicting'],
    'wrong currency' => ['wrong currency', 'credit_conflicting'],
    'wrong fee' => ['wrong fee', 'credit_conflicting'],
    'wrong account' => ['wrong account', 'credit_conflicting'],
]);
