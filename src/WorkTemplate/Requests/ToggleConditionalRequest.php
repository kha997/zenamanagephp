<?php declare(strict_types=1);

namespace Src\WorkTemplate\Requests;

use App\Support\ComponentTenantBoundary;
use Illuminate\Foundation\Http\FormRequest;

final class ToggleConditionalRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        // OWN-2026-024 WTPT-1: a foreign project is a 404 before any field is validated.
        ComponentTenantBoundary::assertProject((string) $this->route('projectId'), (string) ($this->user()?->tenant_id ?? ''));

        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'is_visible' => ['nullable', 'boolean'],
        ];
    }
}
