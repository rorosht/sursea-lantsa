<?php

namespace App\Http\Requests;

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

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'role' => ['required', 'string', 'in:passenger,operator'],
            'username' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email', 'max:100'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'contact' => ['required', 'string', 'max:20'],
            'business' => ['required_if:role,operator', 'nullable', 'string', 'max:100'],
            'lantsa' => ['required_if:role,operator', 'nullable', 'string', 'max:100'],
            'documents' => ['nullable', 'array', 'max:5'],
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
            'email.required' => 'Please enter a valid email address.',
            'password.min' => 'Your password must be at least 6 characters.',
            'password.confirmed' => 'Password confirmation does not match.',
            'contact.required' => 'Please enter your contact number.',
            'business.required_if' => 'Business name is required when applying as an operator.',
            'lantsa.required_if' => 'Lantsa / vessel name is required when applying as an operator.',
            'documents.*.mimes' => 'Each uploaded requirement document must be a valid PDF file.',
            'documents.*.max' => 'Each PDF requirement document must not exceed 5 MB.',
        ];
    }
}
