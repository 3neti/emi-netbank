<?php

declare(strict_types=1);

namespace LBHurtado\PaymentGateway\Contracts;

use LBHurtado\EmiCore\Contracts\AccountTransferDebitVerifier;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\PaymentGateway\Enums\NetbankDebitVerification;

interface ProvidesNetbankDebitVerification extends AccountTransferDebitVerifier
{
    public function inspectSettledDebit(AccountTransferRequestData $request, string $providerTransactionId): NetbankDebitVerification;
}
