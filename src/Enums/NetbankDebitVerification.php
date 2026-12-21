<?php

declare(strict_types=1);

namespace LBHurtado\PaymentGateway\Enums;

enum NetbankDebitVerification: string
{
    case Verified = 'verified';
    case SettlementPending = 'settlement_pending';
    case DebitMissing = 'debit_missing';
    case ProviderUnavailable = 'provider_unavailable';
    case ConflictingEvidence = 'conflicting_evidence';

    public function retryable(): bool
    {
        return match ($this) {
            self::SettlementPending, self::DebitMissing, self::ProviderUnavailable => true,
            self::Verified, self::ConflictingEvidence => false,
        };
    }
}
