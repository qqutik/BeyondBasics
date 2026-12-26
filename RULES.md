# RULES.md — how code is written in BeyondBasics

Rules for **new code** and for code a task already touches. Old code is not rewritten without a reason.

Module structure, boundaries, commands and git rules are in `CLAUDE.md`; this file does not repeat them.
Priority when sources disagree: `CLAUDE.md` → `RULES.md` → the `laravel-best-practices` skill.

---

## 1. Layers

Request → Controller → Service → Repository → Model. Everything lives in its own module, `app/Modules/<Module>/`.

| Layer | Folder | Does | Does not |
|---|---|---|---|
| `*Request` | `Http/Requests/<Entity>/` | `authorize()`, `rules()`, input normalization, `toDTO()` | business checks, reading another module's tables |
| `*Controller` | `Http/Controllers/` | takes the request, checks access (`Gate`), calls one service, returns a Resource | rules, queries, calculations, `try/catch` for business errors |
| `*Resource` | `Http/Resources/` | shape of the JSON response | queries, lazy loading of relations |
| `*Service` | `Services/` | all business logic, transactions, events | direct DB queries, HTTP calls to external APIs |
| `*Repository` | `Repositories/` | queries, locks, atomic updates, create / update / delete | business decisions, events |
| `*DTO` | `DTO/<Entity>/` | typed data between layers | logic beyond simple `is*` / `has*` |
| Model | `Models/` | casts, relations inside the module, scopes, small rules about its own state | calls to services, other modules' models |

- Services and repositories accept and return DTOs, models or scalars, not raw arrays of fields.
- `DB::transaction()` is opened in the service. Queries inside it, including `lockForUpdate()`, are repository methods.
- Classes are `final`. Services, repositories without state and controllers are `final readonly`.
- The folder is `Repositories/` (Identity still has the old `Repository/`).

### DTO

- `final class ... extends BaseDTO` of **its own module**, with promoted `public readonly` properties.
  Not `final readonly class`: PHP does not allow a readonly class to extend the non-readonly `BaseDTO`.
- Properties are camelCase (`$courseIds`, `$perPage`). `BaseDTO::toArray()` turns them into snake_case column names.
  Some existing DTOs use snake_case; do not mix both styles in one DTO.
- Create with named arguments. Arrays have a PHPDoc type: `@param list<int> $courseIds`.
- Money crosses layers as `Money`, dates as `Carbon` / `DateTimeImmutable`, fixed values as enums.

### Request

- `toDTO()` is the only way data leaves the request. Controllers and services never read `$request->input()`.
- It checks the shape of the data. What needs the database or another module is checked by the service.
- Prices, totals, owner ids and statuses are never accepted from the client.
- Limits come from the module's config, not from numbers in `rules()`.

---

## 2. List filters

Every filter of a list is a separate class. Reference: `app/Modules/Billing/Filters/Order/`.

- **Values — one DTO:** `<Entity>FilterDTO` with nullable typed fields. The request builds it; filters never read the request.
- **One filter — one class:** `<Field>Filter` in `Filters/<Entity>/`, implements the module's own `QueryFilterInterface`
  and leaves the query untouched while its value is `null`.
- **Set:** `<Entity>Filters`, `final readonly`, a `FILTERS` constant and `apply()`. A new filter is one class plus one line there.
- **Applied in the repository:** access scope first (`byUserId()`), then filters, then eager loading and sorting.
  The access scope is not a filter: it is always applied. No chains of `if ($filterDTO->x)` outside filter classes.
- Text search escapes `%`, `_` and `\` (see Catalog's `LikeHelper`).
- Sorting ends with a unique column (`id`), otherwise pages can overlap.
- **Tests:** `tests/Feature/<Module>/<Entity>FilterTest.php`: an empty DTO keeps every row, plus one test per filter.

---

## 3. Naming

- **Role suffix:** `*Service`, `*Repository`, `*DTO`, `*Request`, `*Resource`, `*Controller`, `*Policy`, `*Filter`, `*Enum`,
  `*Event`, `*Listener`, `*Job`, `*Exception`, `*Contract` (public module interface), `*Sdk`. Exception: the existing `Role` enum.
- **Pattern suffix** when a class implements one: `*Adapter`, `*Strategy`, `*Factory`, `*Builder`, `*Decorator`, `*Handler`.
- **Dependencies** are named after their class, in camelCase:

  ```php
  // yes
  private CourseService $courseService,
  private RefreshTokenRepository $refreshTokenRepository,

  // no
  private CourseService $courses,
  private RefreshTokenRepository $refreshTokens,
  ```

  Short `$service` / `$repository` / `$filters` only when it is the single dependency of that kind and belongs to the same entity
  (`OrderService` → `OrderRepository $repository`).
- **Variables** holding a DTO, enum or service carry the suffix: `$checkoutDTO`, `$statusEnum`, `$orderItemDTOs`.
  Models and scalars do not: `$order`, `$userId`. Enum properties of a DTO or model do not either: `$order->status`.
- **Methods:**

| Kind | Name |
|---|---|
| Lookup in the DB | `findOneById`, `findOneByUuid`, `findMany`, `findAll` |
| Other data | `get*`: `getPrice()`, `getPublishedStructure()` |
| Check | `is*`, `has*`, `can*` |
| Guard that throws | `assert*`: `assertPublishable()` |
| Conversion | `to*`, `with*` |
| Action | a verb: `store`, `update`, `destroy`, `reserve`, `release`, `approve` |

  No `get` on relations, `Money` accessors of models (`totalMoney()`) and names the framework requires (`rules()`, `casts()`).
- A nullable return type or an exception for "not found" is visible from the signature or the PHPDoc.
- Column names and API fields are snake_case. Public URLs use `uuid` or `slug`; the internal `id` of orders and users is not exposed.

---

## 4. Money, state, concurrency

- Amounts are calculated only through `App\Shared\ValueObjects\Money`. Percentages are basis points (`2000` = 20%).
  An amount is split with `allocate()`, or as "part + remainder", so the sum always matches.
- Amounts and rates that must not change later (price, platform fee) are copied into the order at purchase time.
- A status changes only through `canTransitionTo()` on a **locked** row. Never assign a status without the check.
- Limits are taken with one atomic `UPDATE ... WHERE`, not with "read, compare, write".
- An invariant is also protected by the database: `UNIQUE`, a partial index, `CHECK`. The expected violation is turned into 409 or 422, not 500.
- No calls to external APIs inside `DB::transaction()`.
- Rows are locked in the same order everywhere (order → coupon), to avoid deadlocks.

## 5. Events, listeners, jobs

- An event is `final readonly`, implements `ShouldDispatchAfterCommit` and carries ids, scalars or DTOs, never Eloquent models.
- **Exception: an event that must not be lost** (money, access, data removal), such as `OrderPaidEvent`. After the commit it lives
  only in memory, and a crash at that moment loses it for good. So it does **not** implement `ShouldDispatchAfterCommit`
  and is dispatched inside the transaction of the change. Every listener of it:
  - implements `ShouldQueue` (not `ShouldQueueAfterCommit`) with `$connection = 'transactional'` and `$afterCommit = false`:
    its job is a row in `jobs`, saved or rolled back together with the change;
  - is never synchronous and never on another connection (Redis): it would run before the commit, or for a change that was rolled back.

  `tests/Feature/Billing/OrderEventDeliveryTest.php` checks this for the listeners of the order events; a new event of this kind gets the same check.
- It is a fact in the past tense: `OrderPaidEvent`, not `GrantAccessEvent`.
- Listeners and jobs are idempotent: a second run changes nothing. Slow ones are queued.
- A job has explicit `tries`, `backoff` and `timeout`, and receives ids, not whole objects.

## 6. Errors

- An expected business refusal is a `ValidationException` (422) or the module's own exception from `Exceptions/`.
- Someone else's resource gives 404 when its existence must not be revealed, otherwise 403.
- No empty `catch`. A caught exception is handled, reported (`report()`) or rethrown.
- Logs and messages contain no tokens, keys, card data or personal data; internal ids are enough.

---

## 7. External APIs

Every external API (Stripe, later S3-compatible or video providers) is connected through its own SDK layer.

- **Place:** `app/Modules/<Module>/Sdk/<Provider>/`, class `<Provider>Sdk`. A large API is split by resource
  (`StripeCheckoutSdk`, `StripeRefundSdk`) over a shared client. It is internal to the module.
- **Only the SDK knows the provider:** URL, keys, headers, timeouts, retries, response format. Neither `Http::` nor vendor classes
  (`\Stripe\*`) appear outside it.
- **Input and output are DTOs:** `*RequestDTO` in, `*ResponseDTO` out.
- **Behind an interface** in the module's `Sdk/` folder, bound in its ServiceProvider. Not in `Contracts/`: that folder is public.
- **Errors** become the module's own exceptions (`StripeApiException`) with the provider's error code.
- **No business logic:** the service decides what the response means.
- **Repeats are safe:** every call that creates something sends an idempotency key.
- **Settings** come from `config()` only.
- **Incoming webhooks:** signature checked on the raw body, event stored with a unique id, processed in a queue.
- **Tests** make no real requests: a fake implementation, or `Http::fake()` with `Http::preventStrayRequests()`.

---

## 8. Style and comments

- `declare(strict_types=1);`, types on every parameter, property and return value. Generics in PHPDoc for collections, builders and arrays.
- No `mixed`, `@phpstan-ignore` or baseline to silence Larastan: fix the type.
- Early return instead of nested `if`; `match` instead of `switch`.
- Queries start with `Model::query()`. Relations a Resource needs are eager-loaded in the repository.
- Comments are in English and explain **why**: a race, a DB constraint, a provider's quirk. Do not retell the code.
- No commented-out code, empty methods or routes to unfinished actions.
- **Balance between few files and small files.** Before creating a class, look for an existing one where the method logically belongs:
  no service, DTO, resource or test file for a single small method. Split a class when it gets a second responsibility
  or becomes hard to read (roughly 300 lines), not earlier.
- **The same for DB columns and tables:** no column for a value that can be derived from others or that nothing reads yet.
  Exceptions are amounts and other facts fixed at purchase time, and separate meanings are not packed into one column to save a column.
- No abstraction "for later": an interface appears with a second implementation, a module border or an external API.

## 9. Tests

- New logic ships with tests in the same commit: `tests/Unit/<Module>` for pure calculations and enums, `tests/Feature/<Module>` for HTTP and DB.
- For an endpoint: success, guest (401), someone else's resource (403 / 404), invalid data (422), each business refusal.
- For anything concurrent: a test with real parallel connections, without `RefreshDatabase`.
- For a migration: its CHECK and UNIQUE constraints and the rollback.
- A test checks the result (response, DB row, event), not which internal method was called.
- Helpers used by several files live in `tests/Pest.php`: every file must pass alone and with `--parallel`.

## 10. Before "done"

- [ ] Pint, Larastan and Pest are green.
- [ ] No imports of another module's internals; new tables have an owner module.
- [ ] A new migration has a working `down()`; migrations that already ran are untouched.
- [ ] No `env()` outside `config/`, no secrets in code, logs or tests.
- [ ] The step is written into `docs/tasks/<module>-report.md`; the plan itself is not edited.
