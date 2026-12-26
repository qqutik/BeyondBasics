<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Http\Requests\Order\CheckoutRequest;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Builds and validates the request the way the router does (prepareForValidation, authorize, rules).
 *
 * @param  array<string, mixed>  $data
 */
function validatedCheckout(array $data, bool $loggedIn = true): CheckoutRequest
{
    if ($loggedIn) {
        auth('api')->setUser(User::factory()->create());
    }

    $request = CheckoutRequest::create('/api/checkout', 'POST', $data);
    $request->setContainer(app())->setRedirector(app('redirect'));
    $request->validateResolved();

    return $request;
}

/**
 * Field names that failed validation.
 *
 * @param  array<string, mixed>  $data
 * @return list<string>
 */
function checkoutErrors(array $data): array
{
    try {
        validatedCheckout($data);
    } catch (ValidationException $e) {
        return array_keys($e->errors());
    }

    return [];
}

it('builds the DTO with the current user, int ids, an upper case coupon and the default provider', function () {
    $request = validatedCheckout(['course_ids' => ['3', 7], 'coupon_code' => ' summer10 ']);
    $checkoutDTO = $request->toDTO();

    expect($checkoutDTO->userId)->toBe(auth('api')->id())
        ->and($checkoutDTO->courseIds)->toBe([3, 7])
        ->and($checkoutDTO->couponCode)->toBe('SUMMER10')
        ->and($checkoutDTO->provider)->toBe(PaymentProviderEnum::STRIPE);
});

it('takes the provider from the request', function () {
    expect(validatedCheckout(['course_ids' => [1], 'provider' => 'stripe'])->toDTO()->provider)
        ->toBe(PaymentProviderEnum::STRIPE);
});

it('treats an empty coupon as no coupon', function () {
    expect(validatedCheckout(['course_ids' => [1], 'coupon_code' => ''])->toDTO()->couponCode)->toBeNull();
});

it('rejects bad course ids', function (mixed $courseIds) {
    expect(checkoutErrors(['course_ids' => $courseIds]))->not->toBe([]);
})->with([
    'missing' => [null],
    'empty' => [[]],
    'not a list' => [['a' => 1]],
    'not integers' => [['abc']],
    'zero' => [[0]],
    'duplicates' => [[5, 5]],
    'too many' => [range(1, 21)],
]);

it('rejects a malformed coupon code', function (string $code) {
    expect(checkoutErrors(['course_ids' => [1], 'coupon_code' => $code]))->toBe(['coupon_code']);
})->with(['too short' => 'ab', 'space' => 'black friday', 'too long' => str_repeat('A', 33)]);

it('rejects an unknown provider', function () {
    expect(checkoutErrors(['course_ids' => [1], 'provider' => 'paypal']))->toBe(['provider']);
});

it('ignores prices and amounts sent by the client', function () {
    $checkoutDTO = validatedCheckout(['course_ids' => [1], 'total' => 1, 'price' => 1, 'user_id' => 999])->toDTO();

    expect($checkoutDTO->toArray())->toHaveKeys(['user_id', 'course_ids', 'coupon_code', 'provider'])
        ->and($checkoutDTO->userId)->not->toBe(999);
});

it('refuses a guest', function () {
    validatedCheckout(['course_ids' => [1]], loggedIn: false);
})->throws(AuthorizationException::class);
