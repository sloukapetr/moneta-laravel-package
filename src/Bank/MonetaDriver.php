<?php

declare(strict_types=1);

namespace SloukaPetr\Moneta\Bank;

use Carbon\CarbonImmutable;
use SloukaPetr\Bank\Contracts\AccountDirectory;
use SloukaPetr\Bank\Contracts\BalanceSource;
use SloukaPetr\Bank\Contracts\PaymentStatusSource;
use SloukaPetr\Bank\Contracts\PaymentSubmitter;
use SloukaPetr\Bank\Contracts\TransactionSource;
use SloukaPetr\Bank\Data\AccountInfo;
use SloukaPetr\Bank\Data\AccountRef;
use SloukaPetr\Bank\Data\Balance;
use SloukaPetr\Bank\Data\Credentials;
use SloukaPetr\Bank\Data\Cursor;
use SloukaPetr\Bank\Data\Payments\PaymentBatch;
use SloukaPetr\Bank\Data\Payments\PaymentMessage;
use SloukaPetr\Bank\Data\Payments\PaymentOrder;
use SloukaPetr\Bank\Data\Payments\PaymentSubmission;
use SloukaPetr\Bank\Data\SkippedTransaction;
use SloukaPetr\Bank\Data\Transaction;
use SloukaPetr\Bank\Data\TransactionBatch;
use SloukaPetr\Bank\Enums\Capability;
use SloukaPetr\Bank\Enums\Direction;
use SloukaPetr\Bank\Enums\PaymentPriority;
use SloukaPetr\Bank\Enums\PaymentStatus;
use SloukaPetr\Bank\Enums\PaymentType;
use SloukaPetr\Bank\Enums\TransactionStatus as BankTransactionStatus;
use SloukaPetr\Bank\Exceptions\AuthenticationFailed;
use SloukaPetr\Bank\Exceptions\BankUnavailable;
use SloukaPetr\Bank\Exceptions\InvalidPaymentOrder;
use SloukaPetr\Bank\Exceptions\MissingCredentials;
use SloukaPetr\Bank\Exceptions\PaymentRejected;
use SloukaPetr\Bank\Exceptions\RateLimited;
use SloukaPetr\Bank\Exceptions\RequestRejected;
use SloukaPetr\Bank\Support\AccountNumber;
use SloukaPetr\Bank\Support\Capabilities;
use SloukaPetr\Bank\Support\Iban;
use SloukaPetr\Moneta\Data\AccountData;
use SloukaPetr\Moneta\Data\BalanceData;
use SloukaPetr\Moneta\Data\PaymentOrderData;
use SloukaPetr\Moneta\Data\TransactionData;
use SloukaPetr\Moneta\Enums\BalanceType;
use SloukaPetr\Moneta\Enums\CreditDebit;
use SloukaPetr\Moneta\Enums\TransactionStatus;
use SloukaPetr\Moneta\Exceptions\ApiException;
use SloukaPetr\Moneta\Exceptions\InvalidPaymentOrderException;
use SloukaPetr\Moneta\Exceptions\NetworkException;
use SloukaPetr\Moneta\Exceptions\NotFoundException;
use SloukaPetr\Moneta\Exceptions\RateLimitException;
use SloukaPetr\Moneta\Exceptions\TwoFactorRequiredException;
use SloukaPetr\Moneta\Exceptions\UnauthorizedException;
use SloukaPetr\Moneta\Exceptions\ValidationException;
use SloukaPetr\Moneta\Facades\Moneta;
use SloukaPetr\Moneta\MonetaManager;

final class MonetaDriver implements AccountDirectory, BalanceSource, PaymentStatusSource, PaymentSubmitter, TransactionSource
{
    public function name(): string
    {
        return 'moneta';
    }

    /**
     * @return list<Capability>
     */
    public function capabilities(): array
    {
        return Capabilities::fromInterfaces($this);
    }

    public function supports(Capability $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }

    public function verify(AccountRef $account): AccountRef
    {
        return $this->guard(function () use ($account): AccountRef {
            $client = $this->client($account);
            $found = $this->findAccount($client, $account);
            $meta = $account->meta;
            unset($meta['token_expires_at']);

            try {
                $expiresAt = $client->token()->introspect()->expiresAt;

                if ($expiresAt !== null) {
                    $meta['token_expires_at'] = $expiresAt->toIso8601String();
                }
            } catch (ApiException $exception) {
                if ($exception->statusCode() !== 403) {
                    throw $exception;
                }
            }

            return $this->accountRef($found, $account->credentials, $meta);
        }, $account->credentials->get('token'));
    }

    public function fetch(AccountRef $account, ?Cursor $cursor = null): TransactionBatch
    {
        return $this->guard(function () use ($account, $cursor): TransactionBatch {
            $client = $this->client($account);
            $accountId = $this->accountId($client, $account);
            $today = CarbonImmutable::now('Europe/Prague')->startOfDay();
            $from = $this->fetchFrom($cursor, $today);
            $transactions = [];
            $skipped = [];

            foreach ($client->transactions()->between($accountId, $from, $today) as $row) {
                $mapped = $this->mapTransaction($row);

                if ($mapped instanceof SkippedTransaction) {
                    $skipped[] = $mapped;

                    continue;
                }

                $transactions[] = $mapped;
            }

            return new TransactionBatch(
                $transactions,
                Cursor::empty()->with('from', $today->subDays(3)->toDateString()),
                $skipped,
            );
        }, $account->credentials->get('token'));
    }

    public function balance(AccountRef $account): Balance
    {
        return $this->guard(function () use ($account): Balance {
            $client = $this->client($account);
            $accountId = $this->accountId($client, $account);
            $balances = $client->accounts()->getBalances($accountId);
            $bookedMinor = 0;
            $availableMinor = null;
            $currency = $account->currency;
            $at = CarbonImmutable::now('Europe/Prague');
            $bookedAt = false;

            foreach ($balances as $balance) {
                if ($balance->currency !== '') {
                    $currency = $balance->currency;
                }

                if ($this->isBookedBalance($balance)) {
                    $bookedMinor = $balance->signedAmountMinor;
                    $moment = $this->moment($balance->dateTime);

                    if ($moment !== null) {
                        $at = $moment;
                        $bookedAt = true;
                    }

                    continue;
                }

                if ($this->isAvailableBalance($balance)) {
                    $availableMinor = $balance->signedAmountMinor;

                    if (! $bookedAt) {
                        $moment = $this->moment($balance->dateTime);

                        if ($moment !== null) {
                            $at = $moment;
                        }
                    }
                }
            }

            return new Balance(
                account: $account->withMeta(array_merge($account->meta, ['account_id' => $accountId])),
                bookedMinor: $bookedMinor,
                availableMinor: $availableMinor,
                currency: $currency !== '' ? $currency : 'CZK',
                at: $at,
            );
        }, $account->credentials->get('token'));
    }

    /**
     * @return list<AccountInfo>
     */
    public function accounts(Credentials $credentials): array
    {
        return $this->guard(function () use ($credentials): array {
            $accounts = [];

            foreach ($this->client($credentials)->accounts()->all() as $account) {
                $accounts[] = new AccountInfo(
                    account: $this->accountRef($account, Credentials::none(), []),
                    name: $this->blank($account->name),
                    product: $this->blank($account->productName),
                    bic: $this->blank($account->bic),
                );
            }

            return $accounts;
        }, $credentials->get('token'));
    }

    public function submit(PaymentBatch $batch): PaymentSubmission
    {
        $mode = $this->paymentMode();
        $this->assertPaymentBatch($batch);
        $orders = $this->paymentOrders($batch);

        return $this->guard(function () use ($batch, $mode, $orders): PaymentSubmission {
            $client = $this->client($batch->from);

            if ($mode === 'onebyone') {
                return $this->submitOneByOne($client, $orders);
            }

            return new PaymentSubmission(
                bankReference: $client->payments()->createBatch($orders),
                status: PaymentStatus::AwaitingAuthorization,
                raw: ['payment_mode' => 'batch'],
            );
        }, $batch->from->credentials->get('token'), true);
    }

    public function paymentStatus(AccountRef $account, PaymentSubmission $submission): PaymentSubmission
    {
        return $this->guard(function () use ($account, $submission): PaymentSubmission {
            $client = $this->client($account);

            if ($this->submissionMode($submission) === 'onebyone') {
                return $this->oneByOneStatus($client, $submission);
            }

            return $this->batchPaymentStatus($client, $submission);
        }, $account->credentials->get('token'));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guard(callable $callback, ?string $secret, bool $payments = false): mixed
    {
        try {
            return $callback();
        } catch (InvalidPaymentOrderException $exception) {
            throw new InvalidPaymentOrder(new PaymentMessage(
                level: 'error',
                message: $this->scrub($exception->getMessage(), $secret),
            ));
        } catch (TwoFactorRequiredException) {
            throw new RequestRejected('history_requires_strong_auth');
        } catch (UnauthorizedException $exception) {
            throw new AuthenticationFailed($this->scrub($exception->getMessage(), $secret));
        } catch (RateLimitException $exception) {
            throw new RateLimited($exception->retryAfterSeconds ?? 60);
        } catch (NetworkException $exception) {
            throw new BankUnavailable($this->scrub($exception->getMessage(), $secret));
        } catch (ValidationException $exception) {
            if ($payments) {
                throw $this->paymentRejected($exception, $secret);
            }

            throw new RequestRejected('bad_request');
        } catch (NotFoundException) {
            throw new RequestRejected('bad_request');
        } catch (ApiException $exception) {
            $message = $this->scrub($exception->getMessage(), $secret);

            if ($exception->statusCode() >= 500) {
                throw new BankUnavailable($message);
            }

            throw new RequestRejected('bad_request');
        }
    }

    private function client(AccountRef|Credentials $source): MonetaManager
    {
        $credentials = $source instanceof AccountRef ? $source->credentials : $source;
        $meta = $source instanceof AccountRef ? $source->meta : [];
        $token = $credentials->get('token');

        if (is_string($token) && trim($token) !== '') {
            return Moneta::withToken(trim($token));
        }

        $profile = $meta['profile'] ?? $credentials->get('profile');

        if (is_string($profile) && trim($profile) !== '') {
            return Moneta::profile(trim($profile));
        }

        throw new MissingCredentials('Moneta credentials require a token or a profile.');
    }

    private function findAccount(MonetaManager $client, AccountRef $wanted): AccountData
    {
        $accounts = $client->accounts()->all();
        $wantedId = $wanted->meta['account_id'] ?? null;

        if (is_scalar($wantedId) && (string) $wantedId !== '') {
            foreach ($accounts as $account) {
                if ($account->id === (string) $wantedId) {
                    return $account;
                }
            }
        }

        foreach ($accounts as $account) {
            if ($this->accountRef($account, Credentials::none(), [])->sameAccountAs($wanted)) {
                return $account;
            }
        }

        throw new AuthenticationFailed('Token nemá přístup k tomuto účtu');
    }

    private function accountId(MonetaManager $client, AccountRef $account): string
    {
        $id = $account->meta['account_id'] ?? null;

        if (is_scalar($id) && (string) $id !== '') {
            return (string) $id;
        }

        return $this->findAccount($client, $account)->id;
    }

    /**
     * @param  array<string, scalar|null>  $meta
     */
    private function accountRef(AccountData $account, Credentials $credentials, array $meta): AccountRef
    {
        $bankCode = $account->bankCode !== '' ? $account->bankCode : null;
        $number = null;
        $other = $account->accountNumber;

        if (is_string($other) && $other !== '') {
            $candidate = str_contains($other, '/') || $bankCode === null ? $other : $other.'/'.$bankCode;

            try {
                if (str_contains($candidate, '/')) {
                    $parsed = AccountNumber::parse($candidate);
                    $number = $parsed->format(withBankCode: false);
                    $bankCode = $parsed->bankCode;
                } else {
                    $number = $other;
                }
            } catch (\InvalidArgumentException) {
                $number = $other;
            }
        }

        $meta['account_id'] = $account->id;

        return new AccountRef(
            accountNumber: $number,
            bankCode: $bankCode,
            iban: $account->iban !== '' ? Iban::normalize($account->iban) : null,
            currency: $account->currency !== '' ? $account->currency : 'CZK',
            credentials: $credentials,
            meta: $meta,
        );
    }

    private function fetchFrom(?Cursor $cursor, CarbonImmutable $today): CarbonImmutable
    {
        $from = $cursor?->get('from');

        if (! is_string($from) || trim($from) === '') {
            return $today->subDays(30);
        }

        return CarbonImmutable::parse($from, 'Europe/Prague')->startOfDay();
    }

    private function mapTransaction(TransactionData $data): Transaction|SkippedTransaction
    {
        if ($data->amountInvalid) {
            return new SkippedTransaction('invalid_amount', $data->raw);
        }

        if ($data->direction === null) {
            return new SkippedTransaction('missing_direction', $data->raw);
        }

        $bookedOn = $this->day($data->bookingDate) ?? $this->day($data->valueDate);

        if ($bookedOn === null) {
            return new SkippedTransaction('missing_date', $data->raw);
        }

        $signed = abs($data->amountMinor);
        $direction = Direction::Credit;

        if ($data->direction === CreditDebit::Debit) {
            $signed = -$signed;
            $direction = Direction::Debit;
        }

        [$counterAccount, $counterBank, $counterIban] = $this->counterparty($data);

        return new Transaction(
            externalId: $data->hasReference() ? $data->entryReference : null,
            bookedOn: $bookedOn,
            valueOn: $this->day($data->valueDate),
            amountMinor: $signed,
            currency: $data->currency !== '' ? $data->currency : 'CZK',
            direction: $direction,
            status: $data->statusEnum === TransactionStatus::Pending
                ? BankTransactionStatus::Pending
                : BankTransactionStatus::Booked,
            isReversal: $data->isReversal,
            counterAccountNumber: $counterAccount,
            counterBankCode: $counterBank,
            counterIban: $counterIban,
            counterName: $this->blank($data->counterpartyName),
            variableSymbol: $data->variableSymbol,
            constantSymbol: $data->constantSymbol,
            specificSymbol: $data->specificSymbol,
            message: $this->blank($data->message),
            type: $this->blank($data->paymentType),
            raw: $data->raw,
        );
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private function counterparty(TransactionData $data): array
    {
        $iban = $this->blank($data->counterpartyIban);
        $account = $this->blank($data->counterpartyAccount);

        if ($account === null || $account === $iban) {
            return [null, null, $iban];
        }

        try {
            $parsed = AccountNumber::parse($account);

            return [$parsed->format(withBankCode: false), $parsed->bankCode, $iban];
        } catch (\InvalidArgumentException) {
            return [null, null, $iban];
        }
    }

    private function isBookedBalance(BalanceData $balance): bool
    {
        return $balance->balanceTypeEnum === BalanceType::Booked || $balance->type === BalanceType::Booked->value;
    }

    private function isAvailableBalance(BalanceData $balance): bool
    {
        return $balance->balanceTypeEnum === BalanceType::Available || $balance->type === BalanceType::Available->value;
    }

    private function paymentMode(): string
    {
        $mode = config('moneta.bank.payment_mode', 'batch');
        $mode = is_string($mode) ? strtolower(trim($mode)) : '';

        if (! in_array($mode, ['batch', 'onebyone'], true)) {
            throw new InvalidPaymentOrder(new PaymentMessage(
                level: 'error',
                message: 'Moneta payment mode must be batch or onebyone.',
                field: 'payment_mode',
            ));
        }

        return $mode;
    }

    private function assertPaymentBatch(PaymentBatch $batch): void
    {
        if (count($batch->orders) > 200) {
            throw new InvalidPaymentOrder(new PaymentMessage(
                level: 'error',
                message: 'A Moneta payment batch accepts at most 200 payments.',
                field: 'orders',
            ));
        }

        foreach ($batch->orders as $index => $order) {
            if ($order->priority !== PaymentPriority::Standard) {
                throw new InvalidPaymentOrder(new PaymentMessage(
                    level: 'error',
                    message: 'Moneta prepares only standard-priority payments. Express and instant payments are not supported.',
                    orderIndex: $index,
                    field: 'priority',
                ));
            }
        }
    }

    /**
     * @return list<PaymentOrderData>
     */
    private function paymentOrders(PaymentBatch $batch): array
    {
        $debtor = $this->debtorAccount($batch->from);
        $orders = [];

        foreach ($batch->orders as $index => $order) {
            try {
                $orders[] = new PaymentOrderData(
                    amountMinor: $order->amountMinor,
                    currency: $order->currency,
                    debtorAccount: $debtor,
                    creditorAccount: $this->creditorAccount($order),
                    vs: $order->variableSymbol,
                    ks: $order->constantSymbol,
                    ss: $order->specificSymbol,
                    message: $order->message,
                    creditorName: $order->counterName,
                    requestedExecutionDate: $order->requestedOn->toDateString(),
                    instructionId: $order->ownReference,
                );
            } catch (InvalidPaymentOrderException $exception) {
                throw new InvalidPaymentOrder(new PaymentMessage(
                    level: 'error',
                    message: $exception->getMessage(),
                    orderIndex: $index,
                ));
            }
        }

        return $orders;
    }

    private function debtorAccount(AccountRef $from): string
    {
        if (is_string($from->accountNumber) && $from->accountNumber !== '' && is_string($from->bankCode) && $from->bankCode !== '') {
            return $from->accountNumber.'/'.$from->bankCode;
        }

        if (is_string($from->iban) && $from->iban !== '') {
            return $from->iban;
        }

        throw new InvalidPaymentOrder(new PaymentMessage(
            level: 'error',
            message: 'Moneta payment needs a debtor IBAN or a Czech account number and bank code.',
            field: 'from',
        ));
    }

    private function creditorAccount(PaymentOrder $order): string
    {
        if ($order->type === PaymentType::Domestic) {
            if (! is_string($order->counterAccountNumber) || ! is_string($order->counterBankCode)) {
                throw new InvalidPaymentOrder(new PaymentMessage(
                    level: 'error',
                    message: 'Moneta domestic payment needs a Czech account number and bank code.',
                    field: 'counterAccountNumber',
                ));
            }

            return $order->counterAccountNumber.'/'.$order->counterBankCode;
        }

        if (is_string($order->counterIban) && $order->counterIban !== '') {
            return $order->counterIban;
        }

        if (is_string($order->counterAccountNumber) && $order->counterAccountNumber !== '' && is_string($order->counterBankCode) && $order->counterBankCode !== '') {
            return $order->counterAccountNumber.'/'.$order->counterBankCode;
        }

        throw new InvalidPaymentOrder(new PaymentMessage(
            level: 'error',
            message: 'Moneta payment needs a creditor IBAN or a Czech account number and bank code.',
            field: 'counterIban',
        ));
    }

    /**
     * @param  list<PaymentOrderData>  $orders
     */
    private function submitOneByOne(MonetaManager $client, array $orders): PaymentSubmission
    {
        $map = $client->payments()->createOneByOne($orders);
        $ids = array_values($map);
        $references = [];

        foreach ($orders as $index => $order) {
            $instruction = $order->instructionId;

            if (is_string($instruction) && $instruction !== '' && isset($map[$instruction])) {
                $references[$index] = $map[$instruction];

                continue;
            }

            if (isset($ids[$index])) {
                $references[$index] = $ids[$index];
            }
        }

        $bankReference = $references[0] ?? ($ids[0] ?? null);

        if (! is_string($bankReference) || $bankReference === '') {
            throw new RequestRejected('bad_request');
        }

        return new PaymentSubmission(
            bankReference: $bankReference,
            status: PaymentStatus::AwaitingAuthorization,
            orderReferences: $references,
            raw: ['payment_mode' => 'onebyone'],
        );
    }

    private function submissionMode(PaymentSubmission $submission): string
    {
        $stored = $submission->raw['payment_mode'] ?? null;

        if ($stored === 'batch' || $stored === 'onebyone') {
            return $stored;
        }

        return $submission->orderReferences !== [] ? 'onebyone' : $this->paymentMode();
    }

    private function batchPaymentStatus(MonetaManager $client, PaymentSubmission $submission): PaymentSubmission
    {
        $batchId = $submission->bankReference;

        if (! is_string($batchId) || $batchId === '') {
            throw new RequestRejected('bad_request');
        }

        $response = $client->get('api/v4/vip/pisp/my/payments/batch/'.rawurlencode($batchId).'/status');
        $code = (string) ($response['instructionStatus'] ?? '');

        return new PaymentSubmission(
            bankReference: $batchId,
            status: $this->mapPaymentStatus($code),
            orderReferences: $submission->orderReferences,
            raw: [
                'payment_mode' => 'batch',
                'instructionStatus' => $code,
                'response' => $response,
            ],
        );
    }

    private function oneByOneStatus(MonetaManager $client, PaymentSubmission $submission): PaymentSubmission
    {
        $ids = $submission->orderReferences !== []
            ? array_values($submission->orderReferences)
            : (is_string($submission->bankReference) && $submission->bankReference !== '' ? [$submission->bankReference] : []);

        if ($ids === []) {
            throw new RequestRejected('bad_request');
        }

        $orders = [];
        $statuses = [];

        foreach ($ids as $id) {
            $response = $client->get('api/v4/vip/pisp/my/payments/batch/onebyone/'.rawurlencode($id).'/status');
            $code = (string) ($response['instructionStatus'] ?? '');
            $status = $this->mapPaymentStatus($code);
            $statuses[] = $status;
            $orders[] = [
                'id' => $id,
                'instructionStatus' => $code,
                'status' => $status->value,
            ];
        }

        return new PaymentSubmission(
            bankReference: $submission->bankReference,
            status: $this->worstStatus($statuses),
            orderReferences: $submission->orderReferences,
            raw: [
                'payment_mode' => 'onebyone',
                'orders' => $orders,
            ],
        );
    }

    private function mapPaymentStatus(string $code): PaymentStatus
    {
        return match ($code) {
            'ACTC' => PaymentStatus::AwaitingAuthorization,
            'ACSP' => PaymentStatus::Authorized,
            'RJCT' => PaymentStatus::Rejected,
            default => PaymentStatus::Unknown,
        };
    }

    /**
     * @param  list<PaymentStatus>  $statuses
     */
    private function worstStatus(array $statuses): PaymentStatus
    {
        $rank = [
            PaymentStatus::Authorized->value => 0,
            PaymentStatus::Executed->value => 0,
            PaymentStatus::AcceptedWithWarnings->value => 1,
            PaymentStatus::AwaitingAuthorization->value => 2,
            PaymentStatus::Unknown->value => 3,
            PaymentStatus::Rejected->value => 4,
        ];
        $worst = PaymentStatus::Authorized;

        foreach ($statuses as $status) {
            if ($rank[$status->value] > $rank[$worst->value]) {
                $worst = $status;
            }
        }

        return $worst;
    }

    private function paymentRejected(ValidationException $exception, ?string $secret): PaymentRejected
    {
        $messages = [];
        $errors = $exception->payload['errors'] ?? null;

        if (is_array($errors)) {
            foreach ($errors as $error) {
                if (! is_array($error)) {
                    continue;
                }

                $parameters = $error['parameters'] ?? null;
                $field = is_string($error['scope'] ?? null) && $error['scope'] !== ''
                    ? $error['scope']
                    : $this->fieldFromParameters($parameters);
                $orderIndex = null;

                if (is_string($field) && preg_match('/payments\[(\d+)\]/', $field, $matches) === 1) {
                    $orderIndex = (int) $matches[1];
                }

                $messages[] = new PaymentMessage(
                    level: 'error',
                    message: $this->scrub((string) ($error['message'] ?? $exception->getMessage()), $secret),
                    orderIndex: $orderIndex,
                    field: $field,
                    code: is_string($error['error'] ?? null) ? $error['error'] : null,
                );
            }
        }

        if ($messages === []) {
            $messages[] = new PaymentMessage(
                level: 'error',
                message: $this->scrub($exception->getMessage(), $secret),
                field: is_string($exception->scope) ? $exception->scope : null,
                code: $exception->errorCode,
            );
        }

        return new PaymentRejected($messages);
    }

    private function fieldFromParameters(mixed $parameters): ?string
    {
        if (is_string($parameters) && $parameters !== '') {
            return $parameters;
        }

        if (! is_array($parameters) || $parameters === []) {
            return null;
        }

        if (array_is_list($parameters)) {
            $first = $parameters[0] ?? null;

            return is_scalar($first) && (string) $first !== '' ? (string) $first : null;
        }

        $key = array_key_first($parameters);

        return is_string($key) && $key !== '' ? $key : null;
    }

    private function day(?string $value): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'Europe/Prague')->startOfDay();
        } catch (\Exception) {
            return null;
        }
    }

    private function moment(?string $value): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->setTimezone('Europe/Prague');
        } catch (\Exception) {
            return null;
        }
    }

    private function blank(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function scrub(string $message, ?string $secret): string
    {
        if (! is_string($secret) || strlen($secret) < 8) {
            return $message;
        }

        return str_replace([$secret, 'Bearer '.$secret], '[redacted]', $message);
    }
}
