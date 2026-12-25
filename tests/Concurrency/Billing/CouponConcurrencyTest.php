<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Services\CouponService;
use App\Modules\Billing\Services\OrderService;
use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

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

        // Barrier: every worker holds the same shared lock and waits until all of them do.
        DB::select('SELECT pg_advisory_lock_shared(4242)');
        $deadline = microtime(true) + 30;

        do {
            $ready = DB::scalar("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND objid = 4242
                AND database = (SELECT oid FROM pg_database WHERE datname = current_database())");

            if (microtime(true) > $deadline) {
                throw new RuntimeException('Not all workers have started.');
            }
        } while ($ready < $workers);

        return $task();
    };

    $results = app(ProcessDriver::class)->run(array_fill(0, $workers, $worker));

    return array_sum(array_filter($results, is_int(...)));
}

it('never gives out more uses than the coupon has', function () {
    $couponId = billingCoupon(['max_uses' => 10])->id;

    // 100 attempts over 10 connections: 100 connections would hit the default Postgres limit.
    $reserved = sumOfParallelRuns(10, static function () use ($couponId): int {
        $coupon = Coupon::query()->findOrFail($couponId);
        $reserved = 0;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            try {
                app(CouponService::class)->reserve($coupon, static fn (): bool => true);
                $reserved++;
            } catch (ValidationException) {
                // No uses left.
            }
        }

        return $reserved;
    });

    expect($reserved)->toBe(10)
        ->and(Coupon::query()->findOrFail($couponId)->used_count)->toBe(10);
});

it('gives the coupon use back once when an order is abandoned in parallel', function () {
    $coupon = billingCoupon(['max_uses' => 10]);
    DB::table('coupons')->where('id', $coupon->id)->update(['used_count' => 5]);
    $orderId = billingOrder(['coupon_id' => $coupon->id])->id;

    $abandoned = sumOfParallelRuns(
        5,
        static fn (): int => (int) app(OrderService::class)->abandon($orderId, OrderStatusEnum::EXPIRED),
    );

    expect($abandoned)->toBe(1)
        ->and($coupon->refresh()->used_count)->toBe(4);
});
