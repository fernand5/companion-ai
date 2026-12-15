<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'content' => ['required', 'string', 'max:4000'],
            // Kept by the client across retries of one send, so what the coach saves for it is saved once.
            'client_request_id' => ['nullable', 'uuid'],
        ];
    }
}
