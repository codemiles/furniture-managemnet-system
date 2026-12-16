<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PublicTrackingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            't' => ['nullable', 'string', 'max:128'],
            'q' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function trackingToken(): string
    {
        return trim((string) $this->query('t', ''));
    }

    public function searchQuery(): string
    {
        return trim((string) $this->query('q', ''));
    }
}
