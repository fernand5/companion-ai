<?php

namespace App\Http\Requests\Auth;

use App\Services\Legal\LegalDocuments;
use App\Support\ApiMessages;
use App\Support\AppLocale;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'timezone' => ['nullable', 'string', 'timezone'],
            // The language chosen on the sign-up screen. Optional: leaving it out means English.
            'locale' => ['nullable', 'string', Rule::in(AppLocale::values())],
            // Adults only (D-11). The year is a consistency check on the box, not a verification: it is self-declared.
            'adult_confirmation' => ['required', 'accepted'],
            'birth_year' => ['required', 'integer', 'min:1900', 'max:'.(now()->year - 18)],
            // {document: version} of each notice the person was shown, so what was accepted is what was current.
            'accepted_documents' => ['required', 'array'],
            'accepted_documents.*' => ['string', 'max:40'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $documents = app(LegalDocuments::class);
            $accepted = (array) $this->input('accepted_documents', []);

            foreach ($documents->requiredAtRegistration() as $document) {
                if (($accepted[$document] ?? null) !== $documents->version($document)) {
                    $validator->errors()->add('accepted_documents', ApiMessages::legalDocumentsRequired());

                    return;
                }
            }
        }];
    }
}
