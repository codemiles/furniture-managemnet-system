<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;

class ReportExportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        $type = (string) $this->query('type', 'orders');
        if ($type === 'model_wise_sales') {
            return $user->isAdminTier() || $user->isRole(UserRole::SalesManager);
        }

        return $user->isAdminTier();
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'type' => ['nullable', 'string', 'in:orders,financial_summary,channel_collection,expenses,overdue,stock,model_wise_sales'],
            'format' => ['nullable', 'string', 'in:pdf,csv'],
            'preset' => ['nullable', 'string', 'in:today,this_week,this_month,custom,all_time'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'type' => $this->query('type'),
            'format' => $this->query('format'),
            'preset' => $this->query('preset'),
            'start_date' => $this->query('start_date'),
            'end_date' => $this->query('end_date'),
        ]);
    }
}
