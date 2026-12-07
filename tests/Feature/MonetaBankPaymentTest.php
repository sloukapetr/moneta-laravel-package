<?php

declare(strict_types=1);

namespace SloukaPetr\Moneta\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use SloukaPetr\Bank\Data\AccountRef;
use SloukaPetr\Bank\Data\Credentials;
use SloukaPetr\Bank\Data\Payments\PaymentBatch;
use SloukaPetr\Bank\Data\Payments\PaymentOrder;
use SloukaPetr\Bank\Data\Payments\PaymentSubmission;
use SloukaPetr\Bank\Enums\Capability;
use SloukaPetr\Bank\Enums\PaymentPriority;
use SloukaPetr\Bank\Enums\PaymentStatus;
use SloukaPetr\Bank\Enums\PaymentType;
use SloukaPetr\Bank\Exceptions\InvalidPaymentOrder;
use SloukaPetr\Bank\Exceptions\PaymentRejected;
use SloukaPetr\Bank\Facades\Bank;
use SloukaPetr\Moneta\Enums\BatchStatus;
use SloukaPetr\Moneta\Facades\Moneta;
use SloukaPetr\Moneta\Tests\TestCase;

class MonetaBankPaymentTest extends TestCase
{
    private string $token = 'moneta-secret-token-value';

    public function test_domestic_batch_is_prepared_for_signature(): void
    {
        $fake = Moneta::fake();

        $submission = Bank::payments('moneta')->submit($this->batch([
            $this->domestic(),
        ]));

        $this->assertSame('batch-1', $submission->bankReference);
        $this->assertSame(PaymentStatus::AwaitingAuthorization, $submission->status);
        $this->assertSame('batch', $submission->raw['payment_mode']);
        $this->assertCount(0, Http::recorded());

        $fake->assertBatchCreated(function (array $payload): bool {
            $payment = $payload['payments'][0] ?? null;

            return is_array($payment)
                && ($payment['amount']['instructedAmount']['value'] ?? null) == 1500.5
                && ($payment['amount']['instructedAmount']['currency'] ?? null) === 'CZK'
                && ($payment['debtorAccount']['identification']['other']['identification'] ?? null) === '123456789/0600'
                && ($payment['creditorAccount']['identification']['other']['identification'] ?? null) === '19-2000145399/0800'
                && ($payment['paymentTypeInformation']['instructionPriority'] ?? null) === 'NORM'
                && ($payment['remittanceInformation']['structured']['creditorReferenceInformation']['reference'] ?? null) === 'VS:2026001,KS:308,SS:10'
                && ($payment['remittanceInformation']['unstructured'] ?? null) === 'Faktura'
                && ($payment['paymentIdentification']['instructionIdentification'] ?? null) === 'INV-1'
                && ($payment['requestedExecutionDate'] ?? null) === '2026-11-20'
                && ($payment['creditor']['name'] ?? null) === 'Dodavatel';
        });
    }

    public function test_one_by_one_mode_returns_each_payment_id(): void
    {
        config(['moneta.bank.payment_mode' => 'onebyone']);
        $fake = Moneta::fake();

        $submission = Bank::payments('moneta')->submit($this->batch([
            $this->domestic('INV-1'),
            $this->domestic('INV-2'),
        ]));

        $this->assertSame('tx-1', $submission->bankReference);
        $this->assertSame([0 => 'tx-1', 1 => 'tx-2'], $submission->orderReferences);
        $this->assertSame(PaymentStatus::AwaitingAuthorization, $submission->status);
        $fake->assertNoBatchCreated();

        $fake->withBatchStatus('tx-1', BatchStatus::Signed);
        $fake->withBatchStatus('tx-2', BatchStatus::Rejected);

        $status = Bank::paymentStatus('moneta')->paymentStatus($this->debtor(), $submission);

        $this->assertSame(PaymentStatus::Rejected, $status->status);
        $this->assertSame('ACSP', $status->raw['orders'][0]['instructionStatus']);
        $this->assertSame('RJCT', $status->raw['orders'][1]['instructionStatus']);
    }

    public function test_express_and_instant_and_oversized_batches_do_not_call_the_api(): void
    {
        $fake = Moneta::fake();

        foreach ([PaymentPriority::Express, PaymentPriority::Instant] as $priority) {
            try {
                Bank::payments('moneta')->submit($this->batch([
                    $this->domestic(priority: $priority),
                ]));
                $this->fail($priority->value.' was accepted.');
            } catch (InvalidPaymentOrder $exception) {
                $this->assertSame('priority', $exception->paymentMessage->field);
            }
        }

        $orders = [];

        for ($index = 0; $index < 201; $index++) {
            $orders[] = $this->domestic();
        }

        try {
            Bank::payments('moneta')->submit($this->batch($orders));
            $this->fail('A batch of 201 payments was accepted.');
        } catch (InvalidPaymentOrder $exception) {
            $this->assertSame('orders', $exception->paymentMessage->field);
        }

        $fake->assertNoBatchCreated();
        $fake->assertNothingFetched();
    }

    public function test_validation_error_becomes_payment_rejected_without_the_token(): void
    {
        Http::fake([
            'https://api.moneta.cz/api/v4/vip/pisp/my/payments/batch' => Http::response([
                'errors' => [[
                    'error' => 'PARAMETER_INVALID',
                    'message' => 'Invalid account '.$this->token,
                    'scope' => 'payments[0].creditorAccount',
                    'parameters' => ['creditorAccount'],
                ]],
            ], 400),
        ]);

        try {
            Bank::payments('moneta')->submit($this->batch([$this->domestic()]));
            $this->fail('A validation error was accepted.');
        } catch (PaymentRejected $exception) {
            $this->assertSame('payments[0].creditorAccount', $exception->messages[0]->field);
            $this->assertSame('PARAMETER_INVALID', $exception->messages[0]->code);
            $this->assertSame(0, $exception->messages[0]->orderIndex);
            $this->assertStringNotContainsString($this->token, $exception->getMessage());
            $this->assertStringContainsString('[redacted]', $exception->getMessage());
        }
    }

    public function test_batch_statuses_map_to_bank_core(): void
    {
        $fake = Moneta::fake();
        $submission = Bank::payments('moneta')->submit($this->batch([$this->domestic()]));
        $status = Bank::paymentStatus('moneta');

        $this->assertSame(PaymentStatus::AwaitingAuthorization, $status->paymentStatus($this->debtor(), $submission)->status);

        $fake->withBatchStatus('batch-1', BatchStatus::Signed);
        $this->assertSame(PaymentStatus::Authorized, $status->paymentStatus($this->debtor(), $submission)->status);

        $fake->withBatchStatus('batch-1', BatchStatus::Rejected);
        $rejected = $status->paymentStatus($this->debtor(), $submission);
        $this->assertSame(PaymentStatus::Rejected, $rejected->status);
        $this->assertSame('RJCT', $rejected->raw['instructionStatus']);
    }

    public function test_unknown_batch_status_stays_on_the_submission(): void
    {
        Http::fake([
            'https://api.moneta.cz/api/v4/vip/pisp/my/payments/batch/B-9/status' => Http::response([
                'instructionStatus' => 'FOO',
            ], 200),
        ]);

        $submission = new PaymentSubmission('B-9', PaymentStatus::AwaitingAuthorization, raw: ['payment_mode' => 'batch']);
        $status = Bank::paymentStatus('moneta')->paymentStatus($this->debtor(), $submission);

        $this->assertSame(PaymentStatus::Unknown, $status->status);
        $this->assertSame('FOO', $status->raw['instructionStatus']);
    }

    public function test_payment_capabilities_are_registered(): void
    {
        $this->assertTrue(Bank::supports('moneta', Capability::Payments));
        $this->assertTrue(Bank::supports('moneta', Capability::PaymentStatus));
        $this->assertFalse(Bank::supports('moneta', Capability::Statements));
    }

    /**
     * @param  list<PaymentOrder>  $orders
     */
    private function batch(array $orders): PaymentBatch
    {
        return new PaymentBatch($this->debtor(), $orders);
    }

    private function debtor(): AccountRef
    {
        return AccountRef::fromAccountNumber('123456789/0600', credentials: Credentials::of(['token' => $this->token]));
    }

    private function domestic(string $reference = 'INV-1', PaymentPriority $priority = PaymentPriority::Standard): PaymentOrder
    {
        return new PaymentOrder(
            type: PaymentType::Domestic,
            amountMinor: 150050,
            currency: 'CZK',
            requestedOn: CarbonImmutable::parse('2026-11-20', 'Europe/Prague'),
            counterAccountNumber: '19-2000145399',
            counterBankCode: '0800',
            variableSymbol: '2026001',
            constantSymbol: '0308',
            specificSymbol: '10',
            message: 'Faktura',
            counterName: 'Dodavatel',
            ownReference: $reference,
            priority: $priority,
        );
    }
}
