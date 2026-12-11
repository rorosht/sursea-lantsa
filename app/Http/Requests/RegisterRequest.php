<?php

namespace App\Http\Requests;

use App\Http\Controllers\Controller;
use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $fieldsToTrim = ['username', 'email', 'business', 'lantsa'];
        $trimmedData = [];

        foreach ($fieldsToTrim as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $trimmedData[$field] = trim($value);
            }
        }

        if ($this->has('contact') && is_string($this->input('contact'))) {
            $trimmedData['contact'] = Controller::normalizePhoneNumber($this->input('contact'));
        }

        if (count($trimmedData) > 0) {
            $this->merge($trimmedData);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'role' => ['required', 'string', 'in:passenger,operator'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'email' => ['required', 'email', 'max:100'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'contact' => ['required', 'string', 'max:20', 'regex:/^(?:\+63|63|0)9\d{9}$/'],
            'business' => ['required_if:role,operator', 'nullable', 'string', 'max:100'],
            'lantsa' => ['required_if:role,operator', 'nullable', 'string', 'max:100'],
            'documents' => ['required_if:role,operator', 'nullable', 'array', 'max:5'],
            'documents.business_permit' => ['required_if:role,operator', 'nullable', 'file', 'mimes:pdf', 'max:5120'],
            'documents.government_id' => ['required_if:role,operator', 'nullable', 'file', 'mimes:pdf', 'max:5120'],
            'documents.vessel_registration' => ['required_if:role,operator', 'nullable', 'file', 'mimes:pdf', 'max:5120'],
            'documents.*' => ['nullable', 'file', 'mimes:pdf', 'max:5120'],
        ];
    }

    /**
     * Custom validation messages for registration.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'role.required' => 'Please select whether you are registering as a Passenger or Operator.',
            'role.in' => 'Only Passenger and Operator accounts can self-register.',
            'username.required' => 'Please enter a username.',
            'username.min' => 'Username must be at least 3 characters.',
            'username.max' => 'Username must not exceed 50 characters.',
            'username.regex' => 'Username may only contain letters, numbers, dots, underscores, and hyphens.',
            'email.required' => 'Please enter your email address.',
            'email.email' => 'Please enter a valid email address.',
            'email.max' => 'Email address must not exceed 100 characters.',
            'password.required' => 'Please enter a password.',
            'password.min' => 'Your password must be at least 6 characters.',
            'password.confirmed' => 'Password confirmation does not match.',
            'contact.required' => 'Please enter your contact number.',
            'contact.max' => 'Contact number must not exceed 20 characters.',
            'contact.regex' => 'Please enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567).',
            'business.required_if' => 'Business name is required when applying as an operator.',
            'business.max' => 'Business name must not exceed 100 characters.',
            'lantsa.required_if' => 'Lantsa / vessel name is required when applying as an operator.',
            'lantsa.max' => 'Lantsa / vessel name must not exceed 100 characters.',
            'documents.required_if' => 'All three required PDF documents (Business permit, Government-issued ID, and Vessel registration) must be uploaded when applying as an operator.',
            'documents.business_permit.required_if' => 'Business permit (PDF) is required when applying as an operator.',
            'documents.government_id.required_if' => 'Government-issued ID (PDF) is required when applying as an operator.',
            'documents.vessel_registration.required_if' => 'Vessel registration (PDF) is required when applying as an operator.',
            'documents.max' => 'You may upload at most 5 requirement documents.',
            'documents.*.uploaded' => 'The :attribute failed to upload. Please make sure the PDF is under 5 MB.',
            'documents.*.file' => 'The :attribute must be a valid uploaded file.',
            'documents.*.mimes' => 'Each uploaded requirement document must be a valid PDF file.',
            'documents.*.max' => 'Each PDF requirement document must not exceed 5 MB.',
        ];
    }

    /**
     * Human-readable attribute names for validation messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'business' => 'Business name',
            'lantsa' => 'Lantsa / vessel name',
            'contact' => 'Contact number',
            'documents.business_permit' => 'Business permit',
            'documents.government_id' => 'Government-issued ID',
            'documents.vessel_registration' => 'Vessel registration',
        ];
    }
}
