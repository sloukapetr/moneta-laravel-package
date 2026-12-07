<?php

declare(strict_types=1);

namespace SloukaPetr\Moneta\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use SloukaPetr\Bank\Data\AccountRef;
use SloukaPetr\Bank\Data\Credentials;
use SloukaPetr\Bank\Data\Cursor;
use SloukaPetr\Bank\Enums\Capability;
use SloukaPetr\Bank\Enums\Direction;
use SloukaPetr\Bank\Enums\TransactionStatus;
use SloukaPetr\Bank\Exceptions\AuthenticationFailed;
use SloukaPetr\Bank\Exceptions\BankUnavailable;
use SloukaPetr\Bank\Exceptions\MissingCredentials;
use SloukaPetr\Bank\Exceptions\RateLimited;
use SloukaPetr\Bank\Exceptions\RequestRejected;
use SloukaPetr\Bank\Facades\Bank;
use SloukaPetr\Moneta\Exceptions\ApiException;
use SloukaPetr\Moneta\Exceptions\NetworkException;
use SloukaPetr\Moneta\Exceptions\NotFoundException;
use SloukaPetr\Moneta\Exceptions\RateLimitException;
use SloukaPetr\Moneta\Exceptions\TwoFactorRequiredException;
use SloukaPetr\Moneta\Exceptions\UnauthorizedException;
use SloukaPetr\Moneta\Exceptions\ValidationException;
use SloukaPetr\Moneta\Facades\Moneta;
use SloukaPetr\Moneta\Tests\TestCase;

class MonetaBankDriverTest extends TestCase
{
    private string $token = 'moneta-secret-token-value';

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_token_profile_and_missing_credentials_choose_the_client(): void
    {
        Http::fake([
            'https://api.moneta.cz/*' => Http::response([
                'accounts' => [],
                'pageNumber' => 0,
                'pageSize' => 1,
                'pageCount' => 0,
            ], 200),
        ]);

        Bank::accounts('moneta')->accounts(Credentials::of(['token' => $this->token]));

        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer '.$this->token));

        config(['moneta.profiles.firma' => ['api_token' => 'profile-token-value']]);
        Http::fake([
            'https://api.moneta.cz/*' => Http::response([
                'accounts' => [],
                'pageNumber' => 0,
                'pageSize' => 1,
                'pageCount' => 0,
            ], 200),
        ]);

        Bank::accounts('moneta')->accounts(Credentials::of(['profile' => 'firma']));

        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer profile-token-value'));

        $fake = Moneta::fake()->withAccount('acc-1');
        $ref = new AccountRef(null, null, null, meta: ['profile' => 'firma', 'account_id' => 'acc-1']);
        Bank::source('moneta')->fetch($ref);
        $fake->assertProfileUsed('firma');

        try {
            Bank::accounts('moneta')->accounts(Credentials::none());
            $this->fail('Missing credentials were accepted.');
        } catch (MissingCredentials $exception) {
            $this->assertStringNotContainsString($this->token, $exception->getMessage());
        }
    }

    public function test_verify_matches_iban_and_account_number_and_rejects_a_foreign_account(): void
    {
        $expiresAt = CarbonImmutable::parse('2026-12-31T23:59:59+01:00');
        $fake = Moneta::fake()
            ->withAccount('acc-9', [
                'nameI18N' => 'Provoz',
                'currency' => 'CZK',
                'productI18N' => 'Běžný účet',
                'identification' => [
                    'iban' => 'CZ6508000000001234567899',
                    'other' => '123456789/0800',
                ],
                'servicer' => [
                    'bankCode' => '0800',
                    'bic' => 'AGBACZPP',
                ],
            ])
            ->withTokenExpiration($expiresAt);

        $byIban = Bank::source('moneta')->verify(new AccountRef(
            accountNumber: null,
            bankCode: null,
            iban: 'CZ6508000000001234567899',
            credentials: Credentials::of(['token' => $this->token]),
        ));

        $this->assertSame('acc-9', $byIban->meta['account_id']);
        $this->assertSame('123456789', $byIban->accountNumber);
        $this->assertSame('0800', $byIban->bankCode);
        $this->assertSame('CZ6508000000001234567899', $byIban->iban);
        $this->assertSame('CZK', $byIban->currency);
        $this->assertSame($expiresAt->toIso8601String(), $byIban->meta['token_expires_at']);
        $this->assertSame($this->token, $byIban->credentials->get('token'));

        $byNumber = Bank::source('moneta')->verify(new AccountRef(
            accountNumber: '123456789',
            bankCode: '0800',
            iban: null,
            credentials: Credentials::of(['token' => $this->token]),
        ));

        $this->assertSame('acc-9', $byNumber->meta['account_id']);
        $this->assertTrue($byNumber->sameAccountAs($byIban));

        try {
            Bank::source('moneta')->verify(new AccountRef(
                accountNumber: null,
                bankCode: null,
                iban: 'DE89370400440532013000',
                credentials: Credentials::of(['token' => $this->token]),
            ));
            $this->fail('A foreign account was accepted.');
        } catch (AuthenticationFailed $exception) {
            $this->assertSame('Token nemá přístup k tomuto účtu', $exception->getMessage());
            $this->assertStringNotContainsString($this->token, $exception->getMessage());
        }

        $fake->assertAccountsFetched();
    }

    public function test_verify_omits_token_expiration_when_introspect_returns_403(): void
    {
        Http::fake([
            'https://api.moneta.cz/api/v4/vip/aisp/my/accounts*' => Http::response([
                'accounts' => [[
                    'id' => 'acc-9',
                    'currency' => 'CZK',
                    'identification' => [
                        'iban' => 'CZ6508000000001234567899',
                        'other' => '123456789/0800',
                    ],
                    'servicer' => ['bankCode' => '0800', 'bic' => 'AGBACZPP'],
                ]],
            ], 200),
            'https://api.moneta.cz/api/v1/vip/token/introspect' => Http::response([
                'errors' => [[
                    'error' => 'FORBIDDEN',
                    'message' => 'denied '.$this->token,
                ]],
            ], 403),
        ]);

        $verified = Bank::source('moneta')->verify(new AccountRef(
            accountNumber: '123456789',
            bankCode: '0800',
            iban: null,
            credentials: Credentials::of(['token' => $this->token]),
        ));

        $this->assertSame('acc-9', $verified->meta['account_id']);
        $this->assertArrayNotHasKey('token_expires_at', $verified->meta);
        $this->assertStringNotContainsString($this->token, json_encode($verified->toArray(), JSON_THROW_ON_ERROR));
    }

    public function test_balance_accounts_and_capabilities_come_from_the_fake(): void
    {
        Moneta::fake()
            ->withAccount('acc-9', [
                'nameI18N' => 'Provoz',
                'currency' => 'CZK',
                'productI18N' => 'Běžný účet',
                'identification' => [
                    'iban' => 'CZ6508000000001234567899',
                    'other' => '123456789/0800',
                ],
                'servicer' => ['bankCode' => '0800', 'bic' => 'AGBACZPP'],
            ])
            ->withBalance('acc-9', -15050, 9000);

        $balance = Bank::balances('moneta')->balance($this->account());

        $this->assertSame(-15050, $balance->bookedMinor);
        $this->assertSame(9000, $balance->availableMinor);
        $this->assertSame('CZK', $balance->currency);
        $this->assertSame('Europe/Prague', $balance->at->timezone->getName());
        $this->assertSame('acc-9', $balance->account->meta['account_id']);

        $accounts = Bank::accounts('moneta')->accounts(Credentials::of(['token' => $this->token]));

        $this->assertCount(1, $accounts);
        $this->assertSame('Provoz', $accounts[0]->name);
        $this->assertSame('Běžný účet', $accounts[0]->product);
        $this->assertSame('AGBACZPP', $accounts[0]->bic);
        $this->assertSame('acc-9', $accounts[0]->account->meta['account_id']);
        $this->assertSame('123456789', $accounts[0]->account->accountNumber);
        $this->assertSame('0800', $accounts[0]->account->bankCode);

        $this->assertSame([
            Capability::Transactions,
            Capability::Balances,
            Capability::Accounts,
            Capability::Payments,
            Capability::PaymentStatus,
        ], Bank::capabilities()['moneta']);
    }

    public function test_fetch_maps_sign_status_reversal_missing_reference_and_invalid_amount(): void
    {
        Moneta::fake()->withTransaction('acc-9', [
            'entryReference' => 'debit-1',
            'creditDebitIndicator' => 'DBIT',
            'reversalIndicator' => true,
            'amount' => ['currency' => 'CZK', 'value' => 10.5],
            'bookingDate' => ['date' => '2026-12-01'],
            'valueDate' => ['date' => '2026-12-02'],
            'entryDetails' => [
                'transactionDetails' => [
                    'remittanceInformation' => [
                        'unstructured' => 'Faktura',
                        'structured' => [
                            'creditorReferenceInformation' => [
                                'reference' => 'VS:2026001 KS:0308 SS:10',
                            ],
                        ],
                    ],
                    'references' => [
                        'clearingSystemReference' => 'PAYMENT_ORDER_DOMESTIC',
                    ],
                    'relatedParties' => [
                        'creditor' => ['name' => 'Dodavatel'],
                        'creditorAccount' => [
                            'identification' => [
                                'iban' => 'CZ1101000000000999888777',
                                'other' => ['identification' => '999888777/0100'],
                            ],
                        ],
                    ],
                ],
            ],
        ])->withTransaction('acc-9', [
            'entryReference' => 'pending-1',
            'status' => 'PDNG',
            'creditDebitIndicator' => 'CRDT',
            'amount' => ['currency' => 'CZK', 'value' => 20],
            'bookingDate' => ['date' => '2026-12-03'],
        ])->withTransaction('acc-9', [
            'entryReference' => '',
            'creditDebitIndicator' => 'CRDT',
            'amount' => ['currency' => 'CZK', 'value' => 5],
            'valueDate' => ['date' => '2026-12-04'],
        ])->withTransaction('acc-9', [
            'entryReference' => 'bad-amount',
            'creditDebitIndicator' => 'CRDT',
            'amount' => ['currency' => 'CZK', 'value' => '1.234'],
            'bookingDate' => ['date' => '2026-12-05'],
        ]);

        $batch = Bank::source('moneta')->fetch($this->account());

        $this->assertCount(3, $batch->transactions);
        $this->assertCount(1, $batch->skipped);
        $this->assertSame('invalid_amount', $batch->skipped[0]->reason);
        $this->assertSame('1.234', $batch->skipped[0]->raw['amount']['value']);

        $debit = $batch->transactions[0];
        $this->assertSame('debit-1', $debit->externalId);
        $this->assertSame(-1050, $debit->amountMinor);
        $this->assertSame(Direction::Debit, $debit->direction);
        $this->assertTrue($debit->isReversal);
        $this->assertSame(TransactionStatus::Booked, $debit->status);
        $this->assertSame('2026-12-01', $debit->bookedOn->toDateString());
        $this->assertSame('2026-12-02', $debit->valueOn?->toDateString());
        $this->assertSame('999888777', $debit->counterAccountNumber);
        $this->assertSame('0100', $debit->counterBankCode);
        $this->assertSame('CZ1101000000000999888777', $debit->counterIban);
        $this->assertSame('Dodavatel', $debit->counterName);
        $this->assertSame('2026001', $debit->variableSymbol);
        $this->assertSame('308', $debit->constantSymbol);
        $this->assertSame('10', $debit->specificSymbol);
        $this->assertSame('Faktura', $debit->message);
        $this->assertSame('PAYMENT_ORDER_DOMESTIC', $debit->type);

        $this->assertSame(TransactionStatus::Pending, $batch->transactions[1]->status);
        $this->assertSame(2000, $batch->transactions[1]->amountMinor);
        $this->assertNull($batch->transactions[2]->externalId);
        $this->assertSame('2026-12-04', $batch->transactions[2]->bookedOn->toDateString());
    }

    public function test_cursor_starts_thirty_days_back_and_overlaps_three_days(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 15:00:00', 'Europe/Prague'));
        $fake = Moneta::fake();

        $first = Bank::source('moneta')->fetch($this->account());

        $this->assertSame('2026-12-04', $first->cursor->get('from'));
        $fake->assertTransactionsFetched('acc-9', fn (array $query): bool => ($query['fromDate'] ?? null) === '2026-11-07'
            && ($query['toDate'] ?? null) === '2026-12-07');

        Bank::source('moneta')->fetch($this->account(), Cursor::startingFrom(CarbonImmutable::parse('2026-06-01')));

        $fake->assertTransactionsFetched('acc-9', fn (array $query): bool => ($query['fromDate'] ?? null) === '2026-06-01'
            && ($query['toDate'] ?? null) === '2026-12-07');
    }

    public function test_debug_info_and_every_exception_hide_the_token(): void
    {
        $manager = Moneta::withToken($this->token);
        ob_start();
        var_dump($manager);
        $debug = (string) ob_get_clean();

        $this->assertStringNotContainsString($this->token, $debug);
        $this->assertStringNotContainsString('Bearer', $debug);
        $this->assertStringContainsString('Accept', $debug);

        config(['moneta.retry' => 1, 'moneta.retry_sleep' => 0]);

        $cases = [
            [401, 'UNAUTHORIZED', null, UnauthorizedException::class, AuthenticationFailed::class, null],
            [401, 'NARR', null, TwoFactorRequiredException::class, RequestRejected::class, 'history_requires_strong_auth'],
            [400, 'PARAMETER_INVALID', null, ValidationException::class, RequestRejected::class, 'bad_request'],
            [404, 'ID_NOT_FOUND', null, NotFoundException::class, RequestRejected::class, 'bad_request'],
            [429, 'RATE_LIMIT', '9', RateLimitException::class, RateLimited::class, null],
            [429, 'RATE_LIMIT', null, RateLimitException::class, RateLimited::class, null],
            [503, 'UNAVAILABLE', null, ApiException::class, BankUnavailable::class, null],
        ];

        foreach ($cases as [$status, $code, $retryAfter, $monetaException, $bankException, $reason]) {
            $headers = $retryAfter === null ? [] : ['Retry-After' => $retryAfter];
            Http::swap(new Factory);
            Http::fake([
                'https://api.moneta.cz/*' => Http::response([
                    'errors' => [[
                        'error' => $code,
                        'message' => 'failed for '.$this->token,
                    ]],
                ], $status, $headers),
            ]);

            try {
                Moneta::withToken($this->token)->accounts()->all();
                $this->fail($code.' did not throw.');
            } catch (UnauthorizedException|ValidationException|NotFoundException|RateLimitException|ApiException $exception) {
                $this->assertInstanceOf($monetaException, $exception);
                $this->assertStringNotContainsString($this->token, $exception->getMessage());
                $this->assertStringNotContainsString($this->token, (string) $exception);
            }

            try {
                Bank::accounts('moneta')->accounts(Credentials::of(['token' => $this->token]));
                $this->fail($code.' was not mapped.');
            } catch (AuthenticationFailed|RequestRejected|RateLimited|BankUnavailable $exception) {
                $this->assertInstanceOf($bankException, $exception);
                $this->assertStringNotContainsString($this->token, $exception->getMessage());
                $this->assertStringNotContainsString($this->token, (string) $exception);

                if ($exception instanceof RequestRejected) {
                    $this->assertSame($reason, $exception->reason);
                }

                if ($exception instanceof RateLimited) {
                    $this->assertSame($retryAfter === null ? 60 : 9, $exception->retryAfterSeconds);
                }
            }
        }

        Http::swap(new Factory);
        Http::fake([
            'https://api.moneta.cz/*' => Http::failedConnection(),
        ]);

        try {
            Moneta::withToken($this->token)->accounts()->all();
            $this->fail('A connection error did not throw.');
        } catch (NetworkException $exception) {
            $this->assertStringNotContainsString($this->token, $exception->getMessage());
        }

        try {
            Bank::accounts('moneta')->accounts(Credentials::of(['token' => $this->token]));
            $this->fail('A connection error was not mapped.');
        } catch (BankUnavailable $exception) {
            $this->assertStringNotContainsString($this->token, $exception->getMessage());
        }
    }

    private function account(): AccountRef
    {
        return new AccountRef(
            accountNumber: '123456789',
            bankCode: '0800',
            iban: 'CZ6508000000001234567899',
            credentials: Credentials::of(['token' => $this->token]),
            meta: ['account_id' => 'acc-9'],
        );
    }
}
