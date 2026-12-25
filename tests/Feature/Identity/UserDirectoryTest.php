<?php

declare(strict_types=1);

use App\Modules\Identity\Contracts\UserDirectoryContract;
use App\Modules\Identity\Enums\Role;

function userDirectory(): UserDirectoryContract
{
    return app(UserDirectoryContract::class);
}

it('returns a user with roles by id and by uuid', function () {
    $user = userWithRoles(Role::STUDENT, Role::AUTHOR);

    $found = userDirectory()->findOneById($user->id);

    expect($found?->uuid)->toBe($user->uuid)
        ->and($found?->emailVerified)->toBeTrue()
        ->and($found?->roles)->toEqualCanonicalizing([Role::STUDENT, Role::AUTHOR])
        ->and($found?->isAuthor())->toBeTrue()
        ->and(userDirectory()->findOneByUuid($user->uuid)?->id)->toBe($user->id);
});

it('returns null for an unknown user', function () {
    expect(userDirectory()->findOneById(999999))->toBeNull()
        ->and(userDirectory()->findOneByUuid('00000000-0000-0000-0000-000000000000'))->toBeNull();
});

it('returns many users keyed by id, skipping duplicates and missing ones', function () {
    $first = userWithRoles(Role::AUTHOR);
    $second = userWithRoles();

    $found = userDirectory()->findMany([$second->id, $first->id, $first->id, 999999]);

    expect(array_keys($found))->toEqualCanonicalizing([$first->id, $second->id])
        ->and($found[$first->id]->roles)->toBe([Role::AUTHOR])
        ->and($found[$second->id]->roles)->toBe([])
        ->and(userDirectory()->findMany([]))->toBe([]);
});

it('checks a single role', function () {
    $author = userWithRoles(Role::AUTHOR);

    expect(userDirectory()->hasRole($author->id, Role::AUTHOR))->toBeTrue()
        ->and(userDirectory()->hasRole($author->id, Role::ADMIN))->toBeFalse();
});
