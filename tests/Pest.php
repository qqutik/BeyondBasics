<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\CouponTypeEnum;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Enums\RefundReasonEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\OrderItem;
use App\Modules\Billing\Models\Refund;
use App\Modules\Billing\Sdk\Stripe\StripeSdk;
use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use App\Modules\Catalog\Enums\Course\CourseStatusEnum;
use App\Modules\Catalog\Models\Course;
use App\Modules\Catalog\Models\CourseVersion;
use App\Modules\Enrollment\Enums\EnrollmentSourceEnum;
use App\Modules\Enrollment\Models\Enrollment;
use App\Modules\Enrollment\Services\EnrollmentService;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Models\User;
use App\Shared\Enums\CurrencyEnum;
use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\call;
use function Pest\Laravel\postJson;

use PHPOpenSourceSaver\JWTAuth\JWTGuard;
use Stripe\WebhookSignature;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fakes\FakePaymentGateway;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Feature tests boot the Laravel application and run against the
| PostgreSQL test database (beyond_basics_test), refreshed per test.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');

// Races between real connections: they do not see the transaction RefreshDatabase wraps a test in,
// so these tests commit their data and rebuild the schema instead.
pest()->extend(TestCase::class)
    ->use(DatabaseMigrations::class)
    ->in('Concurrency');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Token pair from an auth endpoint response, with the types checked.
 *
 * @param  TestResponse<Response>  $response
 * @return array{access_token: string, refresh_token: string, expires_in: int}
 */
function tokensFrom(TestResponse $response): array
{
    $access = $response->json('access_token');
    $refresh = $response->json('refresh_token');
    $expiresIn = $response->json('expires_in');

    if (! is_string($access) || ! is_string($refresh) || ! is_int($expiresIn)) {
        throw new RuntimeException('Response does not contain a token pair: '.$response->getContent());
    }

    // The next HTTP call in the test should start without a user cached on the guard, like a real request.
    app('auth')->forgetGuards();

    return ['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => $expiresIn];
}

/**
 * Log in through the API.
 *
 * @return array{access_token: string, refresh_token: string, expires_in: int}
 */
function apiLogin(string $email, string $password = 'password'): array
{
    return tokensFrom(postJson('/api/auth/login', ['email' => $email, 'password' => $password])->assertOk());
}

/**
 * @return array{Authorization: string}
 */
function bearer(string $accessToken): array
{
    return ['Authorization' => 'Bearer '.$accessToken];
}

function jwtGuard(): JWTGuard
{
    $guard = Auth::guard('api');

    if (! $guard instanceof JWTGuard) {
        throw new LogicException('The "api" guard must use the jwt driver.');
    }

    return $guard;
}

/**
 * A user with the given roles, written straight into user_roles (no RoleService events in tests).
 */
function userWithRoles(Role ...$roles): User
{
    $user = User::factory()->create();

    foreach ($roles as $role) {
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role' => $role->value, 'granted_by' => null, 'granted_at' => now()]);
    }

    return $user;
}

/**
 * A saved Billing coupon: 10% off any course unless $attributes say otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function billingCoupon(array $attributes = []): Coupon
{
    $coupon = new Coupon(array_merge([
        'code' => 'TEST'.Str::upper(Str::random(8)),
        'type' => CouponTypeEnum::PERCENT,
        'value' => 10,
    ], $attributes));
    $coupon->save();

    return $coupon;
}

/**
 * A saved Billing order: pending, 49.98 USD minus 5.00 unless told otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function billingOrder(array $attributes = [], OrderStatusEnum $status = OrderStatusEnum::PENDING): Order
{
    $order = new Order(array_merge([
        'provider' => PaymentProviderEnum::STRIPE,
        'user_id' => User::factory()->create()->id,
        'total' => 4498,
        'subtotal' => 4998,
        'discount' => 500,
        'currency' => CurrencyEnum::USD,
    ], $attributes));

    // status and paid_at are not fillable: the checkout / webhook workflow assigns them explicitly.
    $order->status = $status;
    $order->paid_at = $status->wasPaid() ? now() : null;
    $order->save();

    return $order;
}

/**
 * A saved item of the order: a new course for 24.99 minus 2.50, split 80/20 unless told otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function billingOrderItem(Order $order, array $attributes = []): OrderItem
{
    $course = Course::query()->create([
        'user_id' => User::factory()->create()->id,
        'slug' => 'course-'.Str::lower(Str::random(12)),
        'title' => 'Bought course',
        'price' => 2499,
        'currency' => $order->currency,
    ]);

    $version = new CourseVersion(['course_id' => $course->id, 'published_at' => now(), 'snapshot' => []]);
    $version->version = 1;
    $version->save();

    return $order->items()->create(array_merge([
        'course_id' => $course->id,
        'course_version_id' => $version->id,
        'author_id' => $course->user_id,
        'price' => 2499,
        'discount' => 250,
        'author_share' => 1799,
        'platform_fee' => 450,
    ], $attributes));
}

/**
 * A saved refund of the whole order, requested by the buyer unless told otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function billingRefund(Order $order, array $attributes = [], RefundStatusEnum $status = RefundStatusEnum::PENDING): Refund
{
    $refund = new Refund(array_merge([
        'order_id' => $order->id,
        'amount' => $order->total,
        'reason' => RefundReasonEnum::BUYER_REQUEST,
    ], $attributes));
    $refund->status = $status;
    $refund->save();

    return $refund;
}

/**
 * A paid order of two items, 22.49 USD each.
 */
function paidOrder(string $paymentId = 'pi_1'): Order
{
    $order = billingOrder(status: OrderStatusEnum::SUCCESS);
    $order->payment_id = $paymentId;
    $order->save();
    billingOrderItem($order);
    billingOrderItem($order);

    return $order;
}

/**
 * What Catalog tells Billing about a published course. Not saved.
 */
function pricedCourse(int $id, int $price, int $authorId = 1, CurrencyEnum $currency = CurrencyEnum::USD): CourseDirectoryDTO
{
    return new CourseDirectoryDTO(
        id: $id,
        uuid: "uuid-{$id}",
        authorId: $authorId,
        categoryId: null,
        slug: "course-{$id}",
        title: "Course {$id}",
        status: CourseStatusEnum::PUBLISHED,
        price: $price,
        currency: $currency,
        publishedVersionId: $id,
        publishedAt: null,
    );
}

/**
 * Replaces the Stripe SDK with a provider in memory.
 */
function fakePaymentGateway(): FakePaymentGateway
{
    $gateway = new FakePaymentGateway;
    app()->instance(StripeSdk::class, $gateway);

    return $gateway;
}

const TEST_WEBHOOK_SECRET = 'whsec_not_a_real_secret';

/**
 * Posts the exact bytes to the webhook endpoint, signed like Stripe does unless a signature is given.
 *
 * @return TestResponse<Response>
 */
function postWebhook(string $body, ?string $signature = null, string $provider = 'stripe'): TestResponse
{
    config(['services.stripe.webhook_secret' => TEST_WEBHOOK_SECRET]);
    // A singleton: it may have been created before the secret was set.
    app()->forgetInstance(StripeSdk::class);

    return call('POST', "/api/webhooks/{$provider}", server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $signature ?? WebhookSignature::generateSignatureHeader($body, TEST_WEBHOOK_SECRET),
    ], content: $body);
}

/**
 * A Stripe event about the order's checkout session: paid in full unless $session says otherwise.
 *
 * @param  array<string, mixed>  $session
 * @return array<string, mixed>
 */
function stripeCheckoutEvent(Order $order, string $type = 'checkout.session.completed', array $session = [], string $id = 'evt_1'): array
{
    $isCompleted = $type === 'checkout.session.completed';

    return ['id' => $id, 'object' => 'event', 'type' => $type, 'data' => ['object' => array_merge([
        'id' => $order->checkout_id ?? 'cs_'.$order->uuid,
        'object' => 'checkout.session',
        'client_reference_id' => $order->uuid,
        'status' => $isCompleted ? 'complete' : 'expired',
        'url' => null,
        'payment_status' => $isCompleted ? 'paid' : 'unpaid',
        'payment_intent' => $isCompleted ? 'pi_1' : null,
        'amount_total' => $order->total,
        'currency' => strtolower($order->currency->value),
    ], $session)]];
}

/**
 * Runs the task in separate PHP processes, each with its own connection, started at the same moment.
 *
 * @param  Closure(): int  $task
 * @return int sum of the results
 */
function sumOfParallelRuns(int $workers, Closure $task): int
{
    // With --parallel the database name is changed at runtime, a new process would not know it.
    $database = DB::connection()->getDatabaseName();

    // Pest runs the test inside a generated class that does not exist in the new process.
    $task = Closure::bind($task, null, TestCase::class);

    $worker = static function () use ($database, $workers, $task): int {
        config(['database.connections.pgsql.database' => $database]);
        DB::purge('pgsql');

        // Barrier: every worker counts itself and waits until all of them have. A sequence never goes down,
        // unlike a lock, which a fast worker gives back on exit before a slow one has seen it.
        DB::select("SELECT nextval('test_barrier')");
        $deadline = microtime(true) + 30;

        do {
            $ready = DB::scalar('SELECT last_value FROM test_barrier');

            if (microtime(true) > $deadline) {
                throw new RuntimeException('Not all workers have started.');
            }
        } while ($ready < $workers);

        return $task();
    };

    DB::statement('DROP SEQUENCE IF EXISTS test_barrier');
    DB::statement('CREATE SEQUENCE test_barrier');

    try {
        $results = app(ProcessDriver::class)->run(array_fill(0, $workers, $worker));
    } finally {
        DB::statement('DROP SEQUENCE test_barrier');
    }

    return array_sum(array_filter($results, is_int(...)));
}

/**
 * The jobs go to the jobs table, like outside the tests, and wait there for a worker.
 */
function useRealTransactionalQueue(): void
{
    config(['queue.connections.transactional.driver' => 'database']);
}

function runWorker(): void
{
    // The usual worker of the default connection: it reads the same table and queue.
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);
}

/**
 * A saved course that is on sale.
 *
 * @param  array<string, mixed>  $attributes
 */
function sellableCourse(array $attributes = [], CourseStatusEnum $status = CourseStatusEnum::PUBLISHED): Course
{
    $course = Course::query()->create(array_merge([
        'user_id' => User::factory()->create()->id,
        'slug' => 'course-'.Str::lower(Str::random(12)),
        'title' => 'Course on sale',
        'price' => 2499,
        'currency' => CurrencyEnum::USD,
    ], $attributes));

    $version = new CourseVersion(['course_id' => $course->id, 'published_at' => now(), 'snapshot' => []]);
    $version->version = 1;
    $version->save();

    $course->status = $status;
    $course->published_version_id = $version->id;
    $course->published_at = now();
    $course->save();

    return $course;
}

/**
 * A saved free enrollment of a new student in a new course unless $attributes say otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function enrollment(array $attributes = [], bool $isRevoked = false): Enrollment
{
    $course = isset($attributes['course_id'])
        ? Course::query()->where('id', $attributes['course_id'])->firstOrFail()
        : sellableCourse(['price' => 0]);

    $enrollment = new Enrollment(array_merge([
        'user_id' => $attributes['user_id'] ?? User::factory()->create()->id,
        'course_id' => $course->id,
        'course_version_id' => $course->published_version_id,
        'source' => EnrollmentSourceEnum::FREE,
        'enrolled_at' => now(),
    ], $attributes));

    // revoked_at is not fillable: only a refund takes the access away.
    $enrollment->revoked_at = $isRevoked ? now() : null;
    $enrollment->save();

    return $enrollment;
}

/**
 * Publishes one more version of the course with a single section.
 *
 * @param  list<array<string, mixed>>  $lessons  what differs from a plain open text lesson
 */
function publishVersion(Course $course, array $lessons): CourseVersion
{
    $version = new CourseVersion(['course_id' => $course->id, 'published_at' => now(), 'snapshot' => [
        'title' => $course->title,
        'sections' => [['id' => 1, 'position' => 1, 'title' => 'Intro', 'lessons' => array_map(
            static fn (array $lesson, int $index): array => [
                'id' => $index + 1, 'position' => $index + 1, 'type' => 'text', 'title' => 'Lesson', 'body' => 'SECRET TEXT',
                'media_id' => null, 'duration_sec' => 0, 'is_preview' => false, 'unlock_after_days' => null,
                ...$lesson,
            ],
            $lessons,
            array_keys($lessons),
        )]],
    ]]);
    $version->version = $course->versions()->count() + 1;
    $version->save();

    $course->published_version_id = $version->id;
    $course->save();

    return $version;
}

/**
 * A student enrolled at the given moment in a course with these lessons.
 *
 * @param  list<array<string, mixed>>  $lessons
 * @return array{student: User, course: Course}
 */
function studentOfCourse(array $lessons, string $enrolledAt = '2026-12-01 10:00:00'): array
{
    $course = sellableCourse(['price' => 0]);
    publishVersion($course, $lessons);
    $student = User::factory()->create();
    enrollment(['user_id' => $student->id, 'course_id' => $course->id, 'enrolled_at' => Carbon::parse($enrolledAt)]);

    return ['student' => $student, 'course' => $course];
}

/**
 * The student pays for the version of the course that is on sale now.
 */
function buyCourse(User $student, Course $course): void
{
    $order = billingOrder(['user_id' => $student->id], OrderStatusEnum::SUCCESS);
    $item = billingOrderItem($order, ['course_id' => $course->id, 'course_version_id' => $course->published_version_id]);

    app(EnrollmentService::class)->grant($student->id, $item->toPaidItemDTO($order->currency), now());
}
