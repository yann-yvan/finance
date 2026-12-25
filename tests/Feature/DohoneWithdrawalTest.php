<?php

namespace NYCorp\Finance\Tests\Feature;

use Dohone\Gateway\Reference;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use NYCorp\Finance\Http\Payment\DefaultPaymentProvider;
use NYCorp\Finance\Http\Payment\DohonePaymentProvider;
use NYCorp\Finance\Http\Payment\PaymentProviderGateway;
use NYCorp\Finance\Http\Response\ResponseCode;
use NYCorp\Finance\Models\FinanceProvider;
use NYCorp\Finance\Models\FinanceTransaction;
use NYCorp\Finance\Tests\Fixtures\FakeGateway;
use NYCorp\Finance\Tests\Fixtures\OfflineDohoneGateway;
use NYCorp\Finance\Tests\Fixtures\User;
use NYCorp\Finance\Tests\TestCase;

/**
 * Payouts through the Dohone API Exchange (cash_in), answered by a faked Dohone
 */
class DohoneWithdrawalTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        // Real payout and notification code, in the account currency
        config()->set('finance.payment_providers', [DefaultPaymentProvider::class, FakeGateway::class, OfflineDohoneGateway::class]);
        config()->set('dohone.apiUrl', 'https://dohone.test/api');
        config()->set('dohone.apiUsername', 'merchant');
        config()->set('dohone.apiPassword', 'secret');
        config()->set('dohone.currency', 'XAF');
        PaymentProviderGateway::register();
        FinanceProvider::where(FinanceProvider::ASSIGNED_ID, DohonePaymentProvider::getId())->update(['is_withdrawal_available' => true]);
    }

    private function fakeDohone(mixed $payment): void
    {
        // TestCase fakes every request with an empty answer, matched first: start from a fresh client
        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
        Http::fake(static function ($request) use ($payment) {
            if (str_ends_with($request->url(), '/oauth/token')) {
                return Http::response(['access_token' => 'token', 'expires_in' => 3600]);
            }
            return is_array($payment) ? Http::response($payment) : (is_callable($payment) ? $payment($request) : $payment);
        });
    }

    private function withdraw(float $amount = 10): FinanceTransaction
    {
        $user = $this->owner = $this->user();
        $user->credit(DefaultPaymentProvider::getId(), 100, 'top up');
        request()->request->add(['phone_number' => '237699000000', 'payment_method' => '5', 'account_name' => 'Alice Doe']);

        $response = $user->debit(DohonePaymentProvider::getId(), $amount, 'cash out');
        $this->assertTrue($response->isSuccess(), $response->getMessage());

        return FinanceTransaction::where('description', 'cash out')->sole();
    }

    private function notifyPayout(FinanceTransaction $transaction, string $status, int $amount = 10, ?string $hash = null)
    {
        $data = ['transID' => Reference::encode($transaction->id), 'amount' => (string)$amount, 'refTrans' => 'DOH-77', 'status' => $status];
        $data['Hash'] = $hash ?? md5($data['refTrans'] . $data['transID'] . $data['amount'] . 'dohone-secret');

        return $this->getJson('/api/finance/withdrawal/notification/DHN?' . http_build_query($data));
    }

    public function test_accepted_payout_completes_at_once_and_sends_the_notify_url(): void
    {
        $this->fakeDohone(['state' => 'ACCEPTED', 'acquirertrxref' => 'DOH-1']);

        $transaction = $this->withdraw();

        $this->assertSame(FinanceTransaction::STATE_COMPLETED, $transaction->state);
        $this->assertSame('DOH-1', $transaction->external_id);
        $this->assertEquals(90, $this->owner->fresh()->balance);
        Http::assertSent(fn($request) => str_ends_with($request->url(), '/payment/send')
            && str_ends_with((string)$request['notifyUrl'], '/api/finance/withdrawal/notification/DHN')
            && $request['issuertrxref'] === Reference::encode($transaction->id));
    }

    public function test_pending_payout_then_success_notification_completes(): void
    {
        $this->fakeDohone(['state' => 'PENDING', 'acquirertrxref' => 'DOH-2']);

        $transaction = $this->withdraw();
        $this->assertSame(FinanceTransaction::STATE_PENDING, $transaction->state);
        $this->assertSame('DOH-2', $transaction->external_id);
        $this->assertEquals(100, $this->owner->fresh()->balance);

        $this->notifyPayout($transaction, 'SUCCESS')->assertOk()->assertJsonPath('body.state', 'COMPLETED');

        $transaction->refresh();
        $this->assertSame('DOH-77', $transaction->external_id);
        $this->assertTrue($transaction->verifyChecksum());
        $this->assertEquals(90, $this->owner->fresh()->balance);
    }

    public function test_pending_payout_then_canceled_notification_fails(): void
    {
        $this->fakeDohone(['state' => 'PENDING', 'acquirertrxref' => 'DOH-3']);
        $transaction = $this->withdraw();

        $this->notifyPayout($transaction, 'CANCELED')->assertOk()->assertJsonPath('body.state', 'FAILED');

        $this->assertEquals(100, $this->owner->fresh()->balance);
    }

    public function test_notification_with_a_bad_hash_or_amount_changes_nothing(): void
    {
        $this->fakeDohone(['state' => 'PENDING', 'acquirertrxref' => 'DOH-4']);
        $transaction = $this->withdraw();

        $this->notifyPayout($transaction, 'SUCCESS', hash: md5('forged'))
            ->assertJsonPath('success', false)->assertJsonPath('code', abs(ResponseCode::REQUEST_NOT_AUTHORIZED));
        // Authenticated but not the amount sent: the money left, a human settles it
        $this->notifyPayout($transaction, 'SUCCESS', 9)->assertJsonPath('body.state', 'PENDING');

        $this->assertSame(FinanceTransaction::STATE_PENDING, $transaction->fresh()->state);
    }

    public function test_timeout_stays_pending_without_reference_until_the_notification(): void
    {
        $this->fakeDohone(fn() => throw new ConnectionException('cURL error 28: Operation timed out'));

        $transaction = $this->withdraw();
        $this->assertSame(FinanceTransaction::STATE_PENDING, $transaction->state);
        $this->assertNull($transaction->external_id);

        $this->notifyPayout($transaction, 'SUCCESS')->assertJsonPath('body.state', 'COMPLETED');
    }

    public function test_server_error_after_sending_stays_pending(): void
    {
        // The payout may have been processed: a failure would give the money back to the wallet
        $this->fakeDohone(Http::response('Bad gateway', 502));

        $transaction = $this->withdraw();
        $this->assertSame(FinanceTransaction::STATE_PENDING, $transaction->state);
        $this->assertNull($transaction->external_id);
    }

    public function test_rejected_payout_fails_the_transaction(): void
    {
        $this->fakeDohone(Http::response(['state' => 'REJECTED', 'error' => 'insufficient_funds'], 400));

        $user = $this->user();
        $user->credit(DefaultPaymentProvider::getId(), 100, 'top up');
        request()->request->add(['phone_number' => '237699000000', 'payment_method' => '5', 'account_name' => 'Alice Doe']);
        $this->assertFalse($user->debit(DohonePaymentProvider::getId(), 10, 'cash out')->isSuccess());

        $this->assertSame(FinanceTransaction::STATE_FAILED, FinanceTransaction::where('description', 'cash out')->sole()->state);
        $this->assertEquals(100, $user->fresh()->balance);
    }

    public function test_expire_pending_never_cancels_a_payout_in_progress(): void
    {
        $this->fakeDohone(['state' => 'PENDING', 'acquirertrxref' => 'DOH-5']);
        $payout = $this->withdraw();
        $this->user()->credit(FakeGateway::getId(), 10, 'stale deposit');
        $this->travel(8)->days();

        $this->artisan('finance:expire-pending')
            ->expectsOutputToContain("Skipped transaction {$payout->id}: awaiting the provider's verdict")
            ->expectsOutputToContain('1 pending transaction(s) canceled, 1 skipped (0 acknowledged, 1 awaiting provider, 0 failed)')
            ->assertSuccessful();

        $this->assertSame(FinanceTransaction::STATE_PENDING, $payout->fresh()->state);
    }

    public function test_a_payout_in_progress_keeps_its_amount_reserved_beyond_the_ttl(): void
    {
        $this->fakeDohone(['state' => 'PENDING', 'acquirertrxref' => 'DOH-6']);
        $this->withdraw(80);
        $this->travel(2)->hours();

        // Without the reservation the same 80 could be paid out twice
        $this->assertFalse($this->owner->debit(DefaultPaymentProvider::getId(), 80, 'second payout')->isSuccess());
        $this->assertTrue($this->owner->debit(DefaultPaymentProvider::getId(), 20, 'what is left')->isSuccess());
    }
}
