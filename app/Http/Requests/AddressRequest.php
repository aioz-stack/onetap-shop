<?php

namespace App\Http\Requests;

use App\Support\ServiceLocation;
use Illuminate\Foundation\Http\FormRequest;

class AddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Region, province and city are fixed to Tuguegarao City whatever the client sends.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(ServiceLocation::fixed());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'label' => ['nullable', 'string', 'max:50'],
            'recipient_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'regex:/^(\+63|0)9\d{9}$/'],
            ...ServiceLocation::rules(),
            'street' => ['required', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'is_default' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['phone.regex' => 'Enter a valid Philippine mobile number (e.g. 09171234567).'] + ServiceLocation::messages();
    }
}
