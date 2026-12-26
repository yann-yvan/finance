<?php


namespace NYCorp\Finance\Http\Payment;


use Dohone\Gateway\Notification;
use Dohone\PayIn\DohonePayIn;
use Dohone\PayOut\DohonePayOut;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use NYCorp\Finance\Http\Controllers\FinanceTransactionController;
use NYCorp\Finance\Models\FinanceProviderGatewayResponse;
use NYCorp\Finance\Models\FinanceTransaction;
use NYCorp\Finance\Models\GatewayPayload;

class DohonePaymentProvider extends PaymentProviderGateway
{
    /**
     * Payouts go through the Dohone API Exchange (cash_in, dohone/payment ^1.1): an ACCEPTED payout is settled
     * at once, a PENDING one by the payout notification.
     */
    protected bool $isWithdrawalRealTime = false;

    public static function getId(): string
    {
        return "DHN";
    }

    public static function getName(): string
    {
        return "Dohone";
    }

    public static function getCurrency(): string
    {
        return 'XAF';
    }

    public function deposit(FinanceTransaction $transaction): PaymentProviderGateway
    {
        $payload = GatewayPayload::make()->load();
        $api = DohonePayIn::payWithAPI()
            ->setAmount($transaction->getConvertedAmount(asInt: true))
            ->setClientPhone($payload->getPhoneNumber() ?? request()->get('phone'))
            ->setClientName($payload->getAccountName())
            ->setClientEmail($payload->getAccountEmail())
            ->setCommandID($transaction->id)
            ->setNotifyPage($this->depositNotificationUrl())
            ->setOTPCode(request()->get('otp'))
            ->setDescription($transaction->description)
            ->setMethod($payload->getPaymentMethod() ?? request()->get('mode'));

        $result = $api->get();
        $this->successful = $result->isSuccess();
        $this->message = $result->getMessage();
        $this->response = new FinanceProviderGatewayResponse($transaction, $this->getWallet($transaction)->id, $result->getErrors(), $result->shouldVerifySMS(), $result->getPaymentUrl());
        return $this;
    }

    public function withdrawal(FinanceTransaction $transaction): PaymentProviderGateway
    {
        $payload = GatewayPayload::make()->load();
        $api = DohonePayOut::mobile()
            ->setAmount($transaction->getConvertedAmount(asInt: true))
            ->setMethod($payload->getPaymentMethod())
            ->setReceiverAccount($payload->getPhoneNumber())
            ->setReceiverCity($payload->getAccountCity())
            ->setTransactionID($transaction->id)
            ->setReceiverCountry($payload->getAccountCountry())
            ->setReceiverName($payload->getAccountName())
            ->setNotifyUrl($this->withdrawalNotificationUrl());

        $result = $api->post();

        $this->setTransaction($transaction);
        $this->message = $result->getMessage();
        $this->response = new FinanceProviderGatewayResponse($transaction, $this->getWallet($transaction)->id, $result->getErrors(), $result->shouldVerifySMS(), $result->getPaymentUrl());

        // isSuccess() only means that Dohone took the request: the money may not have left yet
        if (!$result->isSuccess() || (!$result->isAccepted() && !$result->isPending())) {
            $this->successful = false;
            return $this;
        }

        $this->successful = true;
        \request()->request->add([
            "response" => $result->getMessage(),
            "mode" => $api->getMethod(),
        ]);

        if ($result->isAccepted() && !empty($result->getReference())) {
            $this->message = "Well Done";
            $this->setExternalId($result->getReference());
            FinanceTransactionController::close($transaction, FinanceTransaction::STATE_COMPLETED);
            return $this;
        }

        // PENDING (or no answer before the timeout): the payout notification settles it. No reference after a timeout
        $this->message = "Withdrawal in progress";
        if (!empty($result->getReference())) {
            $transaction->external_id = $result->getReference();
            $transaction->save();
        }
        return $this;
    }

    /**
     * Pay-in notification: rI is our reference, the UUID encoded on 28 characters by the web payment / request to pay
     * of dohone/payment ^1.1 (a plain UUID with payWithAPI()). The hash is computed on rI as received.
     */
    public function onDepositSuccess(Request $request): PaymentProviderGateway
    {
        Log::debug("**Payment** | Dohone : deposit callback received");

        $data = $request->all();
        $request->merge(['finance_transaction_id' => Notification::payInTransactionId($data)]);
        if ($this->findTransaction($request, 'finance_transaction_id') === null) {
            return $this;
        }

        try {
            if (!Notification::verifyPayIn($data)) {
                $this->rejectCallback('invalid hash');
                $this->response = new FinanceProviderGatewayResponse($this->transaction, null, []);
                return $this;
            }

            $convertedAmount = $this->transaction->getConvertedAmount(asInt: true);
            if ((int)Arr::get($data, 'rMt') >= $convertedAmount) {
                $this->successful = true;
                $this->message = "Well Done";
                $this->setExternalId((string)$data["idReqDoh"]);
            } else {
                // Authenticated by the hash: the amount paid is definitively short
                Log::error("**Payment** | Dohone : Tx {$this->transaction->id} amount mismatch $convertedAmount <> " . Arr::get($data, 'rMt'));
                $this->markDefinitiveFailure();
                $this->message = "Amount mismatch";
            }
            $this->response = new FinanceProviderGatewayResponse($this->transaction, null, []);
        } catch (Exception $exception) {
            $this->message = $exception->getMessage();
        }

        return $this;
    }

    /**
     * Payout notification (GET): transID (our reference, the UUID encoded on 28 characters), amount, refTrans,
     * status SUCCESS | CANCELED and Hash = MD5(refTrans + transID + amount + hashing code).
     */
    public function onWithdrawalSuccess(Request $request): PaymentProviderGateway
    {
        Log::debug("**Payment** | Dohone : withdrawal callback received");

        $data = $request->all();
        $request->merge(['finance_transaction_id' => Notification::payOutTransactionId($data)]);
        if ($this->findTransaction($request, 'finance_transaction_id') === null) {
            return $this;
        }
        $this->response = new FinanceProviderGatewayResponse($this->transaction, null, []);

        if (!Notification::verifyPayOut($data)) {
            $this->rejectCallback('invalid hash');
            return $this;
        }

        $status = Notification::payOutStatus($data);
        if ($status === 'CANCELED') {
            $this->markDefinitiveFailure();
            $this->message = "Withdrawal canceled by Dohone";
            return $this;
        }

        if ($status !== 'SUCCESS') {
            $this->message = "Unknown payout status $status";
            return $this;
        }

        $expected = (int)$this->transaction->getConvertedAmount(asInt: true);
        $paid = (int)round((float)Arr::get($data, 'amount'));
        if ($paid !== $expected) {
            // The money left: failing would give it back to the wallet. Left PENDING for a human
            Log::critical("**Payment** | Dohone : withdrawal {$this->transaction->id} paid $paid instead of $expected, left pending");
            $this->message = "Amount mismatch";
            return $this;
        }

        $this->successful = true;
        $this->message = "Well Done";
        $this->setExternalId((string)Arr::get($data, 'refTrans'));
        return $this;
    }

    /**
     * A pending payout may have been paid: canceling it would give the money back to the wallet
     */
    public function mayExpire(FinanceTransaction $transaction): bool
    {
        return (float)$transaction->amount >= 0;
    }

    public function SMSConfirmation($code, $phone): PaymentProviderGateway
    {
        $result = DohonePayIn::sms()
            ->setCode($code)
            ->setPhone($phone)
            ->get();
        $this->successful = $result->isSuccess();
        $this->message = $result->getMessage();
        $this->response = new FinanceProviderGatewayResponse(null, null, $result->getErrors(), $result->shouldVerifySMS(), $result->getPaymentUrl());
        return $this;
    }

    public function channel(): string
    {
        return Arr::get($this->transaction->end_log, "parameters.mode", "");
    }
}