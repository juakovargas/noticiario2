<?php

namespace App\Http\Requests\Editor;

use App\Models\Language;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateScriptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Approving and rejecting happen on the review page; here a script can only keep that status.
     *
     * @return array<int, string>
     */
    private function allowedStatuses(): array
    {
        return array_values(array_unique(['draft', 'review', 'archived', $this->route('script')->status]));
    }

    public function rules(): array
    {
        return [
            'edition_id' => ['sometimes', 'exists:editions,id'],
            'title' => ['required', 'string', 'max:255'],
            'status' => ['required', 'string', 'max:50', Rule::in($this->allowedStatuses())],
            'language' => ['nullable', 'string', 'max:10', Rule::exists(Language::class, 'code')->where('is_active', true)],
            'intro' => ['nullable', 'string'],
            'body' => ['nullable', 'string'],
            'outro' => ['nullable', 'string'],
            'estimated_duration_seconds' => ['nullable', 'integer', 'min:0'],
            'metadata' => ['nullable', 'array'],
        ];
    }
}
