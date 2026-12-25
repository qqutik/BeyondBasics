<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests\User;

use App\Modules\Identity\DTO\User\UserProfileDTO;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

final class ProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Auth::check();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'headline' => ['required', 'string', 'max:32'],
            'bio' => ['required', 'string', 'max:255'],
            'avatar_url' => ['nullable', 'string', 'max:255'],
            'website_url' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function toDTO(): UserProfileDTO
    {
        return new UserProfileDTO(
            headline: $this->string('headline')->toString(),
            bio: $this->string('bio')->toString(),
            avatarUrl: $this->filled('avatar_url') ? $this->string('avatar_url')->toString() : null,
            websiteUrl: $this->filled('website_url') ? $this->string('website_url')->toString() : null,
        );
    }
}
