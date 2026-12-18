# 013 – Platby přes `bank-core-laravel-package` (dávky k podpisu a jejich stav)

Stav: done

## Cíl
Aplikace připraví platby do Monety stejně jako do jiných bank: `Bank::payments('moneta')->submit($batch)` a `Bank::paymentStatus('moneta')->paymentStatus($ref, $submission)`. Platby se vždy podepisují v Internet Bance.

## Kontext
- Jádro: `PaymentSubmitter`, `PaymentStatusSource`, `PaymentBatch`, `PaymentOrder` (`Domestic`, `Sepa`, `Foreign`, `priority`, `ownReference`…), `PaymentSubmission`, `PaymentMessage`, `PaymentStatus`, `PaymentRejected`, `InvalidPaymentOrder`.
- Balíček dnes (úkol 007): `payments()->createBatch(array<PaymentOrderData>)` → `batchId`, `batchStatus()`, `createOneByOne()` → ID pro každou platbu, `oneByOneStatus()`; stavy `ACTC` (čeká na podpis), `ACSP` (podepsáno), `RJCT` (zamítnuto); jen priorita `NORM`; až 200 plateb v dávce. Specifikace: `.ai/specs/moneta/VipPISPPaymentsBatch_v4.json`.
- Rozhodnutí Petra (22. 11. 2026): balíček umí vše, co API dovolí; **kdo smí platby zadávat, řeší aplikace**.

## Kroky
1. `MonetaDriver` implementuje `PaymentSubmitter` a `PaymentStatusSource`.
2. Mapování `PaymentOrder` → `PaymentOrderData`: účet odesílatele z `batch->from` (IBAN/BBAN), příjemce (BBAN `[prefix-]číslo/kód` nebo IBAN), částka, měna, symboly (`VS:…,KS:…,SS:…`), zpráva, datum, `instructionIdentification` = `ownReference`. Co specifikace nepodporuje (priorita Express/Instant, typ, který VIP PISP nezná – ověř ve spec), → `InvalidPaymentOrder` **před odesláním**. Víc než 200 příkazů → `InvalidPaymentOrder`.
3. Režim dávky: config `moneta.bank.payment_mode` (`batch` výchozí, `onebyone`) – jeden režim pro celou dávku.
4. `submit()`: `createBatch()` → `PaymentSubmission(bankReference: batchId, status: AwaitingAuthorization)`; `onebyone` → `bankReference` = první ID a `orderReferences` = ID každé platby. `ValidationException` s chybami → `PaymentRejected` s `PaymentMessage` (pole ze `scope`/`parameters`).
5. `paymentStatus()`: `ACTC` → `AwaitingAuthorization`, `ACSP` → `Authorized`, `RJCT` → `Rejected`, jiné → `Unknown` (+ `raw`). U `onebyone` stav každé platby do `raw`, celkový stav = nejhorší.
6. `MonetaFake` přes `Bank::payments('moneta')` – existující `assertBatchCreated()`, `withBatchStatus()`.
7. README a CHANGELOG (Unreleased → Added).

## Nedělat
- Trvalé příkazy přes jádro (jen Moneta, zůstávají v `Moneta::…`).
- Oprávnění.

## Hotovo když
- Testy: tuzemská dávka → `createBatch()` s očekávanými daty a `AwaitingAuthorization`; `onebyone` vrací ID každé platby; Instant → `InvalidPaymentOrder` bez volání API; 201 příkazů → `InvalidPaymentOrder`; chyba validace z API → `PaymentRejected` s hláškami; stavy ACTC/ACSP/RJCT; `Bank::capabilities()['moneta']` obsahuje `Payments` a `PaymentStatus`.
- `composer validate --strict` a `composer test` projdou.

## Po dokončení
Stav v `.ai/tasks/README.md`, shrnutí, necommitovat.

## Zpráva pro Clauda
_Doplněno zpětně 18. 12. 2026._
- **Stav:** done
- **Co je hotové:** Aplikace připraví platby do Monety stejně jako do jiných bank: Bank::payments('moneta')->submit($batch) a Bank::paymentStatus('moneta')->paymentStatus($ref, $submission). Platby se vždy podepisují v Internet Bance.
- **Odchylky:** nesoulad — stav v README je done, commit `^013:` v gitu není (doplněno zpětně)
- **Commit:** nenalezen
