<?php

namespace App\Http\Requests\Auth;

use App\Support\ServiceLocation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize inputs so lookups behave the same on every database collation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => is_string($this->email) ? strtolower(trim($this->email)) : $this->email,
            'referral_code' => is_string($this->referral_code) && $this->referral_code !== '' ? strtoupper(trim($this->referral_code)) : null,
        ] + ServiceLocation::fixed());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'alpha_dash', 'unique:users,username'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            // Required: it is also the contact number on the delivery address created with the account.
            'phone' => ['required', 'string', 'regex:/^(\+63|0)9\d{9}$/', 'unique:users,phone'],
            'street' => ['required', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            ...ServiceLocation::rules(),
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'referral_code' => ['nullable', 'string', 'max:20', 'exists:customer_profiles,referral_code'],
            'terms' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a valid Philippine mobile number (e.g. 09171234567).',
            'referral_code.exists' => 'That referral code was not found.',
            'terms.accepted' => 'You must accept the terms to create an account.',
            'street.required' => 'Enter your house no., street or purok.',
        ] + ServiceLocation::messages();
    }
}
