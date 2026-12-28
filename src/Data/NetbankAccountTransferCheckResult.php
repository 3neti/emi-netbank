<?php

declare(strict_types=1);

namespace LBHurtado\PaymentGateway\Data;

use LBHurtado\EmiCore\Data\Providers\AccountTransferEvidenceData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferResultData;
use LBHurtado\EmiCore\Enums\AccountTransferStatus;

final class NetbankAccountTransferCheckResult extends AccountTransferResultData
{
    public function __construct(
        AccountTransferStatus $status,
        ?string $providerTransactionId,
        ?AccountTransferEvidenceData $evidence,
        public readonly string $evidenceOutcome,
    ) {
        parent::__construct($status, $providerTransactionId, $evidence);
    }
}
