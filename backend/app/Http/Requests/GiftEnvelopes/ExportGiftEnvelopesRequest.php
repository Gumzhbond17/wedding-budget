<?php

namespace App\Http\Requests\GiftEnvelopes;

use App\Enums\ExportFormat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ?format=xlsx|pdf&sort=created_at. Authorization is the controller's can:view,wedding middleware.
 *
 * sort takes the list's values (ListGiftEnvelopesRequest), so the file's rows and their
 * numbers come in the order shown on screen. Filters are not applied: the file covers the
 * whole wedding.
 */
class ExportGiftEnvelopesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'format' => ['required', Rule::enum(ExportFormat::class)],
            'sort' => ['sometimes', Rule::in(ListGiftEnvelopesRequest::sorts())],
        ];
    }

    public function exportFormat(): ExportFormat
    {
        return $this->enum('format', ExportFormat::class);
    }

    /**
     * @return array{0: string, 1: 'asc'|'desc'} column and direction, whitelisted by rules()
     */
    public function sort(): array
    {
        $sort = (string) $this->validated('sort', ListGiftEnvelopesRequest::DEFAULT_SORT);

        return [ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc'];
    }
}
