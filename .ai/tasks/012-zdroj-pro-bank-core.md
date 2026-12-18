# 012 – Ovladač `moneta` pro `bank-core-laravel-package` (pohyby, zůstatky, účty), přechod na Laravel 13

Stav: done

## Cíl
Moneta se zapojí do společného bankovního jádra jako ovladač `moneta`. Aplikace pak s Monetou pracuje stejně jako s ostatními bankami (`Bank::source('moneta')`, `Bank::balances('moneta')`, `Bank::accounts('moneta')`). Funguje s profilem z configu i s tokenem předaným v `credentials`. Platby přes jádro přidá úkol 013. Stávající API balíčku (`Moneta::transactions()` atd.) zůstane beze změny.

## Kontext
- Jádro `sloukapetr/bank-core-laravel-package` 1.x, namespace `SloukaPetr\Bank`: `Contracts\BankDriver`, `TransactionSource`, `BalanceSource`, `AccountDirectory`, `Support\Capabilities::fromInterfaces()`, `Data\AccountRef` (`credentials`, `meta`, `key()`, `sameAccountAs()`), `Data\AccountInfo`, `Data\Balance`, `Data\Credentials`, `Data\Transaction`, `Data\TransactionBatch`, `Data\SkippedTransaction`, `Data\Cursor` (klíč `from`), výjimky `AuthenticationFailed`, `RateLimited`, `BankUnavailable`, `RequestRejected`, `MissingCredentials`. Kontrakt: `C:\Users\slouka\bank-core-laravel-package\.ai\specs\contract.md`; přesné signatury ber z vydaného balíčku.
- Dnes: `MonetaManager::withToken()`, `profile()`, `accounts()->all()/find()/getBalance()`, `transactions()->between($accountId, $from, $to)` (`LazyCollection<TransactionData>`), `token()->introspect()`, `payments()->createBatch()/createOneByOne()/batchStatus()/oneByOneStatus()`. `TransactionData` má `entryReference`, `amountMinor` (bez znaménka), `direction` (`CreditDebit`), `statusEnum`, `isReversal`, symboly, protistranu, `raw`, `amountInvalid`, `hasReference()`. Výjimky `UnauthorizedException`, `RateLimitException`, `NetworkException`, `TwoFactorRequiredException`, `ValidationException`, `NotFoundException`.
- **Rozhodnutí Petra:**
  - 20. 11. 2026: všechny balíčky jen pro Laravel 13,
  - 22. 11. 2026: balíčky umí **všechno, co API dovolí**; `bank-core-laravel-package` je jednotná vrstva nad nimi; **kdo smí co použít, řeší aplikace** it-elektro. Balíček tedy žádný režim „jen čtení“ ani jiná oprávnění nezavádí.
- Token může vidět víc účtů (i víc IČO).

## Kroky
1. `composer.json`: `php: ^8.3`, `illuminate/*: ^13.0`, `orchestra/testbench: ^11.0`, `sloukapetr/bank-core-laravel-package: ^1.0`. CI matice PHP 8.3 a 8.5, Laravel 13.
2. **Token nesmí uniknout:** `MonetaManager::__debugInfo()` vrací hlavičky bez `Authorization`; zprávy výjimek neobsahují token (test pro `withToken()` + každou výjimku).
3. `src/Bank/MonetaDriver.php` (`final`, implementuje `TransactionSource`, `BalanceSource`, `AccountDirectory`; `capabilities()` přes `Capabilities::fromInterfaces($this)`):
   - `name()` = `moneta`,
   - **klient:** `credentials['token']` → `Moneta::withToken($token)`; jinak `meta['profile']` (nebo `credentials['profile']`) → `Moneta::profile($name)`; ani jedno → `MissingCredentials`,
   - `meta['account_id']` = Moneta API id účtu (když chybí, dohledá se jako ve `verify()`),
   - `fetch(AccountRef, ?Cursor)`: `from` = `cursor.from`, jinak dnes − 30 dní; `between(accountId, from, dnes)`; nový kurzor `from` = dnes − 3 dny (překryv; duplicity řeší otisk jádra),
   - `verify(AccountRef)`: `accounts()->all()`, najde účet podle `meta.account_id`, jinak IBAN, jinak čísla a kódu banky (`sameAccountAs()`); nenalezeno → `AuthenticationFailed` („Token nemá přístup k tomuto účtu“); vrátí `AccountRef` s číslem, kódem, IBAN, měnou a `meta` doplněným o `account_id` a `token_expires_at` (ISO datum z `token()->introspect()`; při 403 klíč chybí),
   - `balance(AccountRef)`: `getBalance()` → `Balance` (`CLBD` → `bookedMinor`, `CLAV` → `availableMinor`, se znaménkem),
   - `accounts(Credentials)`: všechny účty tokenu/profilu → `list<AccountInfo>` (`meta.account_id`, název, produkt, BIC).
4. **Mapování výjimek** na jádro: `UnauthorizedException` → `AuthenticationFailed`, `RateLimitException` → `RateLimited` (`retryAfter`, jinak 60 s), `NetworkException` a 5xx → `BankUnavailable`, `TwoFactorRequiredException` (NARR) → `RequestRejected('history_requires_strong_auth')`, `ValidationException`/`NotFoundException` → `RequestRejected('bad_request')`. Zprávy bez tokenu. Jedna sdílená metoda pro všechna volání ovladače.
5. Mapování `TransactionData` → `Transaction`:
   - `externalId` = `entryReference`, nebo `null`, když `hasReference()` vrací false,
   - `amountMinor` záporné u `DBIT`, `direction`, `status` (BOOK → booked, PDNG → pending), `isReversal`,
   - `bookedOn` = `bookingDate`, jinak `valueDate`; `valueOn` = `valueDate`,
   - protistrana (IBAN do `counterIban`, BBAN rozložit přes `AccountNumber` z jádra), symboly, zpráva, typ (`clearingSystemReference`), `raw`,
   - řádky s `amountInvalid` → `SkippedTransaction('invalid_amount', raw)`.
6. Registrace v `MonetaServiceProvider`: `Bank::extend('moneta', …)` (přes `callAfterResolving`).
7. `MonetaFake` musí fungovat i přes `Bank::source('moneta')`, `balances()` a `accounts()` (builder `withAccount()`, `withBalance()`, `withTokenExpiration()` už existují – jen ověřit).
8. README: sekce „Použití s bank-core-laravel-package“. CHANGELOG (Unreleased): Added (ovladač), Upgrade Notes (Laravel 11/12 a PHP 8.2 už nejsou podporované).

## Nedělat
- Neměnit chování ani signatury stávajících služeb a DTO.
- Platby přes jádro (013).
- `StatementSource` (výpisy Monety se vybírají podle měsíce a ID, ne podle roku a čísla – dostupné dál přes `Moneta::statements()`).
- Žádná oprávnění ani režim „jen čtení“ (aplikace).

## Hotovo když
- Testy:
  - s `credentials['token']` jde `Authorization: Bearer <token>`, s `meta['profile']` se použije profil; bez obojího `MissingCredentials`,
  - `verify()` najde účet podle IBAN i čísla, doplní `account_id` a `token_expires_at`; cizí účet → `AuthenticationFailed`,
  - `balance()` a `accounts()` z fake, `Bank::capabilities()['moneta']` = `Transactions`, `Balances`, `Accounts`,
  - mapování znaménka (DBIT záporné), pending, storno, pohyb bez reference má `externalId = null`, přeskočení `amountInvalid`,
  - kurzor se posune a má překryv,
  - mapování všech výjimek, žádná zpráva ani `__debugInfo()` neobsahuje token.
- `composer validate --strict` a `composer test` projdou.

## Otázka pro Petra (neblokuje úkol)
- Je Moneta API (Správa API tokenů v Internet Bance) dostupné všem firemním klientům Monety a zdarma?

## Po dokončení
Stav v `.ai/tasks/README.md`, shrnutí, necommitovat.

## Zpráva pro Clauda
_Doplněno zpětně 18. 12. 2026._
- **Stav:** done
- **Co je hotové:** Moneta se zapojí do společného bankovního jádra jako ovladač moneta. Aplikace pak s Monetou pracuje stejně jako s ostatními bankami (Bank::source('moneta'), Bank::balances('moneta'), Bank::accounts('moneta')). Funguje s profilem z configu i s tokenem předaným v credentials. Platby přes jádro přidá úkol 013. Stávající A…
- **Odchylky:** nesoulad — stav v README je done, commit `^012:` v gitu není (doplněno zpětně)
- **Commit:** nenalezen
