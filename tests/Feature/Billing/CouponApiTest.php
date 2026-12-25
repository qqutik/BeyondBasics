<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\CouponTypeEnum;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\Order;
use App\Modules\Catalog\Models\Course;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Models\User;
use App\Shared\Enums\CurrencyEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertModelExists;
use function Pest\Laravel\assertModelMissing;
use function Pest\Laravel\json;

use Symfony\Component\HttpFoundation\Response;

/**
 * @param  array<mixed>  $input
 * @return TestResponse<Response>
 */
function couponApi(User $user, string $method, string $path = '', array $input = []): TestResponse
{
    $headers = bearer(jwtGuard()->login($user));
    app('auth')->forgetGuards();

    return json($method, "/api/coupons{$path}", $input, $headers);
}

const PERCENT_COUPON = ['code' => 'TEN', 'type' => 'percent', 'value' => 10];
const FIXED_COUPON = ['code' => 'FIVE', 'type' => 'fixed', 'value' => 500, 'currency' => 'USD'];

describe('access', function () {
    it('refuses a guest', function (string $method, string $path) {
        json($method, "/api/coupons{$path}")->assertUnauthorized();
    })->with([['GET', ''], ['POST', ''], ['GET', '/1'], ['PUT', '/1'], ['DELETE', '/1'], ['POST', '/validate']]);

    it('refuses everybody except admins', function (string $method, bool $isOne) {
        $coupon = billingCoupon();

        couponApi(userWithRoles(Role::STUDENT, Role::AUTHOR), $method, $isOne ? "/{$coupon->id}" : '', PERCENT_COUPON)
            ->assertForbidden();

        assertModelExists($coupon);
        assertDatabaseCount('coupons', 1);
    })->with([
        'index' => ['GET', false],
        'store' => ['POST', false],
        'show' => ['GET', true],
        'update' => ['PUT', true],
        'destroy' => ['DELETE', true],
    ]);

    it('answers 404 for an unknown coupon', function (string $method) {
        couponApi(userWithRoles(Role::ADMIN), $method, '/999999')->assertNotFound();
    })->with(['GET', 'PUT', 'DELETE']);
});

describe('list', function () {
    it('shows the newest coupons first, in pages', function () {
        $admin = userWithRoles(Role::ADMIN);
        $author = userWithRoles(Role::AUTHOR);
        billingCoupon(['code' => 'FIRST']);
        billingCoupon(['code' => 'SECOND', 'user_id' => $author->id]);
        billingCoupon(['code' => 'THIRD']);

        couponApi($admin, 'GET', '?per_page=2')
            ->assertOk()
            ->assertJsonPath('data.*.code', ['THIRD', 'SECOND'])
            ->assertJsonPath('data.0.author', null)
            ->assertJsonPath('data.1.author.uuid', $author->uuid)
            ->assertJsonPath('meta.total', 3);
    });

    it('finds a part of a code in any case and does not treat "_" as a wildcard', function () {
        $admin = userWithRoles(Role::ADMIN);
        billingCoupon(['code' => 'VIP_10']);
        billingCoupon(['code' => 'VIPX10']);

        couponApi($admin, 'GET', '?code=ip_1')->assertOk()->assertJsonPath('data.*.code', ['VIP_10']);
    });

    it('refuses too large a page', function () {
        couponApi(userWithRoles(Role::ADMIN), 'GET', '?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');
    });
});

describe('store', function () {
    it('creates a coupon with all limits', function () {
        $author = userWithRoles(Role::AUTHOR);
        $course = sellableCourse(['user_id' => $author->id]);

        $response = couponApi(userWithRoles(Role::ADMIN), 'POST', input: [
            ...FIXED_COUPON,
            'code' => ' five ',
            'max_uses' => 100,
            // The offset must not be lost: this is 10:00 UTC.
            'valid_from' => '2026-06-01T12:00:00+02:00',
            'expires_at' => '2026-07-01T00:00:00Z',
            'course_id' => $course->id,
            'author_uuid' => $author->uuid,
        ]);

        $coupon = Coupon::query()->sole();
        $response->assertCreated()->assertExactJson(['data' => [
            'id' => $coupon->id,
            'code' => 'FIVE',
            'type' => 'fixed',
            'value' => 500,
            'currency' => 'USD',
            'max_uses' => 100,
            'used_count' => 0,
            'valid_from' => '2026-06-01T10:00:00+00:00',
            'expires_at' => '2026-07-01T00:00:00+00:00',
            'course_id' => $course->id,
            'is_for_author' => true,
            'author' => ['uuid' => $author->uuid, 'name' => $author->name],
            'created_at' => $coupon->created_at->toIso8601String(),
        ]]);
        expect($coupon->user_id)->toBe($author->id)
            ->and($coupon->type)->toBe(CouponTypeEnum::FIXED)
            ->and($coupon->currency)->toBe(CurrencyEnum::USD)
            ->and($coupon->valid_from?->toDateTimeString())->toBe('2026-06-01 10:00:00');
    });

    it('needs only a code, a type and a value', function () {
        $admin = userWithRoles(Role::ADMIN);

        couponApi($admin, 'POST')
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['code', 'type', 'value']);
        couponApi($admin, 'POST', input: PERCENT_COUPON)
            ->assertCreated()
            ->assertJsonPath('data.max_uses', null)
            ->assertJsonPath('data.is_for_author', false);
    });

    it('ignores used_count', function () {
        couponApi(userWithRoles(Role::ADMIN), 'POST', input: [...PERCENT_COUPON, 'used_count' => 7])
            ->assertCreated()
            ->assertJsonPath('data.used_count', 0);
    });

    it('refuses invalid values', function (array $input, string $field) {
        couponApi(userWithRoles(Role::ADMIN), 'POST', input: [...PERCENT_COUPON, ...$input])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors($field);

        assertDatabaseCount('coupons', 0);
    })->with([
        'code with a space' => [['code' => 'TEN OFF'], 'code'],
        'short code' => [['code' => 'AB'], 'code'],
        'code is an array' => [['code' => ['TEN']], 'code'],
        'unknown type' => [['type' => 'bogo'], 'type'],
        'zero value' => [['value' => 0], 'value'],
        'percent over 100' => [['value' => 101], 'value'],
        'percent with a currency' => [['currency' => 'USD'], 'currency'],
        'fixed without a currency' => [['type' => 'fixed'], 'currency'],
        'unknown currency' => [['type' => 'fixed', 'currency' => 'GBP'], 'currency'],
        'value over 4 bytes' => [['type' => 'fixed', 'currency' => 'USD', 'value' => 2147483648], 'value'],
        'zero max_uses' => [['max_uses' => 0], 'max_uses'],
        'date without an offset' => [['expires_at' => '2026-07-01 00:00:00'], 'expires_at'],
        'expires when it starts' => [
            ['valid_from' => '2026-07-01T02:00:00+02:00', 'expires_at' => '2026-07-01T00:00:00Z'], 'expires_at',
        ],
        'unknown course' => [['course_id' => 999999], 'course_id'],
        'unknown author' => [['author_uuid' => '018f4c3e-0000-7000-8000-000000000000'], 'author_uuid'],
    ]);

    it('refuses a user who is not an author', function () {
        couponApi(userWithRoles(Role::ADMIN), 'POST', input: [
            ...PERCENT_COUPON, 'author_uuid' => userWithRoles(Role::STUDENT)->uuid,
        ])->assertUnprocessable()->assertJsonValidationErrors(['author_uuid' => 'The author does not exist.']);
    });

    it('refuses a course of another author', function () {
        couponApi(userWithRoles(Role::ADMIN), 'POST', input: [
            ...PERCENT_COUPON,
            'course_id' => sellableCourse()->id,
            'author_uuid' => userWithRoles(Role::AUTHOR)->uuid,
        ])->assertUnprocessable()->assertJsonValidationErrors(['course_id' => 'belongs to another author']);
    });

    it('refuses a code that exists in another case', function () {
        billingCoupon(['code' => 'TEN']);

        couponApi(userWithRoles(Role::ADMIN), 'POST', input: [...PERCENT_COUPON, 'code' => 'ten'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code' => 'A coupon with this code already exists.']);
        assertDatabaseCount('coupons', 1);
    });
});

describe('update', function () {
    it('changes only the sent fields', function () {
        $coupon = billingCoupon(['code' => 'OLD', 'max_uses' => 5, 'expires_at' => '2026-07-01 00:00:00']);

        couponApi(userWithRoles(Role::ADMIN), 'PUT', "/{$coupon->id}", ['code' => 'new', 'max_uses' => null])
            ->assertOk()
            ->assertJsonPath('data.code', 'NEW')
            ->assertJsonPath('data.max_uses', null);

        $coupon->refresh();
        expect($coupon->code)->toBe('NEW')
            ->and($coupon->max_uses)->toBeNull()
            ->and($coupon->value)->toBe(10)
            ->and($coupon->expires_at?->toDateTimeString())->toBe('2026-07-01 00:00:00');
    });

    it('compares the sent fields with the saved ones', function (array $input, string $field) {
        $coupon = billingCoupon(['valid_from' => '2026-07-01 00:00:00']);

        couponApi(userWithRoles(Role::ADMIN), 'PUT', "/{$coupon->id}", $input)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors($field);
    })->with([
        'fixed without a currency' => [['type' => 'fixed'], 'currency'],
        'percent over 100' => [['value' => 150], 'value'],
        'expires before the saved start' => [['expires_at' => '2026-06-30T00:00:00Z'], 'expires_at'],
        'null code' => [['code' => null], 'code'],
    ]);

    it('freezes the price fields once there is an order, even an unpaid one', function (OrderStatusEnum $statusEnum) {
        $coupon = billingCoupon(['code' => 'TEN']);
        billingOrder(['coupon_id' => $coupon->id], $statusEnum);

        couponApi(userWithRoles(Role::ADMIN), 'PUT', "/{$coupon->id}", FIXED_COUPON)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['code', 'type', 'value', 'currency']);

        expect($coupon->refresh()->only(['code', 'value']))->toBe(['code' => 'TEN', 'value' => 10]);
    })->with([OrderStatusEnum::SUCCESS, OrderStatusEnum::EXPIRED]);

    it('turns off a used coupon, also when the same price fields are sent', function () {
        $coupon = billingCoupon(['code' => 'TEN']);
        billingOrder(['coupon_id' => $coupon->id], OrderStatusEnum::SUCCESS);

        couponApi(userWithRoles(Role::ADMIN), 'PUT', "/{$coupon->id}", [
            ...PERCENT_COUPON, 'expires_at' => now()->toIso8601String(),
        ])->assertOk();

        expect($coupon->refresh()->isValidAt(now()))->toBeFalse();
    });

    it('turns off a coupon whose course and author were deleted', function () {
        $author = userWithRoles(Role::AUTHOR);
        $course = sellableCourse(['user_id' => $author->id]);
        $coupon = billingCoupon(['course_id' => $course->id, 'user_id' => $author->id]);
        $course->delete();
        $author->delete();

        couponApi(userWithRoles(Role::ADMIN), 'PUT', "/{$coupon->id}", ['expires_at' => now()->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('data.is_for_author', true)
            ->assertJsonPath('data.author', null);

        expect($coupon->refresh()->user_id)->toBe($author->id);
    });

    it('does not lower max_uses under the number of uses', function () {
        $coupon = billingCoupon(['max_uses' => 5]);
        DB::table('coupons')->where('id', $coupon->id)->update(['used_count' => 3]);
        $admin = userWithRoles(Role::ADMIN);

        couponApi($admin, 'PUT', "/{$coupon->id}", ['max_uses' => 2])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['max_uses' => 'already been used 3 times']);
        couponApi($admin, 'PUT', "/{$coupon->id}", ['max_uses' => 3])->assertOk();
    });

    it('refuses the code of another coupon', function () {
        billingCoupon(['code' => 'TAKEN']);
        $coupon = billingCoupon(['code' => 'MINE']);

        couponApi(userWithRoles(Role::ADMIN), 'PUT', "/{$coupon->id}", ['code' => 'TAKEN'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        expect($coupon->refresh()->code)->toBe('MINE');
    });
});

describe('destroy', function () {
    it('deletes a coupon without orders', function () {
        $coupon = billingCoupon();

        couponApi(userWithRoles(Role::ADMIN), 'DELETE', "/{$coupon->id}")->assertOk();

        assertModelMissing($coupon);
    });

    it('keeps a coupon with orders', function () {
        $coupon = billingCoupon();
        billingOrder(['coupon_id' => $coupon->id], OrderStatusEnum::FAILED);

        couponApi(userWithRoles(Role::ADMIN), 'DELETE', "/{$coupon->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('coupon');

        assertModelExists($coupon);
    });
});

describe('validate', function () {
    it('gives the same discount as the checkout and reserves nothing', function () {
        fakePaymentGateway();
        $buyer = User::factory()->create();
        $covered = sellableCourse(['price' => 1999]);
        $other = sellableCourse(['price' => 1001]);
        $coupon = billingCoupon(['code' => 'THIRD', 'value' => 33, 'course_id' => $covered->id]);
        $cart = ['course_ids' => [$covered->id, $other->id], 'coupon_code' => ' third '];

        couponApi($buyer, 'POST', '/validate', $cart)
            ->assertOk()
            // 33% of 1999 only.
            ->assertExactJson(['data' => ['subtotal' => 3000, 'discount' => 660, 'total' => 2340, 'currency' => 'USD']]);

        expect($coupon->refresh()->used_count)->toBe(0);
        assertDatabaseCount('orders', 0);

        json('POST', '/api/checkout', $cart, bearer(jwtGuard()->login($buyer)))->assertCreated();
        $order = Order::query()->sole();
        expect([$order->subtotal, $order->discount, $order->total])->toBe([3000, 660, 2340]);
    });

    it('accepts a coupon whose last use is held by the own pending order, and leaves that order alone', function () {
        $buyer = User::factory()->create();
        $coupon = billingCoupon(['max_uses' => 1]);
        $order = billingOrder(['user_id' => $buyer->id, 'coupon_id' => $coupon->id]);
        DB::table('coupons')->where('id', $coupon->id)->update(['used_count' => 1]);
        $cart = ['course_ids' => [sellableCourse()->id], 'coupon_code' => $coupon->code];

        couponApi($buyer, 'POST', '/validate', $cart)->assertOk();
        couponApi(User::factory()->create(), 'POST', '/validate', $cart)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['coupon_code' => 'The coupon has no uses left.']);

        expect($order->refresh()->status)->toBe(OrderStatusEnum::PENDING)
            ->and($coupon->refresh()->used_count)->toBe(1);
    });

    it('answers the same for an unknown and an expired code', function () {
        $buyer = User::factory()->create();
        billingCoupon(['code' => 'EXPIRED', 'expires_at' => now()->subDay()]);
        $courseId = sellableCourse()->id;

        $unknown = couponApi($buyer, 'POST', '/validate', ['course_ids' => [$courseId], 'coupon_code' => 'UNKNOWN']);
        $expired = couponApi($buyer, 'POST', '/validate', ['course_ids' => [$courseId], 'coupon_code' => 'EXPIRED']);

        $unknown->assertUnprocessable()->assertJsonValidationErrors('coupon_code');
        expect($expired->status())->toBe($unknown->status())
            ->and($expired->json())->toBe($unknown->json());
    });

    it('refuses what the checkout refuses', function () {
        $buyer = User::factory()->create();
        $coupon = billingCoupon(['value' => 99]);
        $validate = fn (Course $course): TestResponse => couponApi($buyer, 'POST', '/validate', [
            'course_ids' => [$course->id], 'coupon_code' => $coupon->code,
        ]);

        $validate(sellableCourse(['user_id' => $buyer->id]))->assertJsonValidationErrors(['course_ids' => 'is your own']);
        // 1% of 10.00 is left, less than the provider can charge.
        $validate(sellableCourse(['price' => 1000]))->assertJsonValidationErrors(['course_ids' => 'must be at least']);
    });

    it('requires the courses and the code', function () {
        couponApi(User::factory()->create(), 'POST', '/validate')
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['course_ids', 'coupon_code']);
    });

    it('limits attempts per user', function () {
        $buyer = User::factory()->create();

        for ($i = 0; $i < 10; $i++) {
            couponApi($buyer, 'POST', '/validate')->assertUnprocessable();
        }

        couponApi($buyer, 'POST', '/validate')->assertTooManyRequests();
        couponApi(User::factory()->create(), 'POST', '/validate')->assertUnprocessable();
    });
});
