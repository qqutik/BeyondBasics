<?php

declare(strict_types=1);

use App\Modules\Identity\Enums\Role;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\putJson;

it('creates the profile of an author and updates it on the next call', function () {
    $author = userWithRoles(Role::AUTHOR);
    $headers = bearer(apiLogin($author->email)['access_token']);

    putJson('/api/user/profile', [
        'headline' => 'PHP developer', 'bio' => 'Ten years of Laravel', 'website_url' => 'https://example.com',
    ], $headers)->assertSuccessful();

    assertDatabaseHas('user_profiles', [
        'user_id' => $author->id, 'headline' => 'PHP developer', 'bio' => 'Ten years of Laravel',
        'avatar_url' => null, 'website_url' => 'https://example.com',
    ]);

    putJson('/api/user/profile', ['headline' => 'Architect', 'bio' => 'Eleven years'], $headers)->assertSuccessful();

    assertDatabaseCount('user_profiles', 1);
    assertDatabaseHas('user_profiles', ['user_id' => $author->id, 'headline' => 'Architect', 'website_url' => null]);
});

it('refuses a profile without the required fields', function () {
    $author = userWithRoles(Role::AUTHOR);

    putJson('/api/user/profile', [], bearer(apiLogin($author->email)['access_token']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['headline', 'bio']);
});

it('is for logged-in authors only', function () {
    putJson('/api/user/profile')->assertUnauthorized();

    $student = userWithRoles(Role::STUDENT);

    putJson('/api/user/profile', [], bearer(apiLogin($student->email)['access_token']))->assertForbidden();
});
