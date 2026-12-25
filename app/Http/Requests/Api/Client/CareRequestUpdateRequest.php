<?php

namespace App\Http\Requests\Api\Client;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CareRequestUpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Prepare inputs for validation.
     */
    protected function prepareForValidation(): void
    {
        $professionId =
            $this->input('professionId') ?? $this->input('profession_id');

        if ($professionId !== null) {
            $this->merge([
                'profession_id' => $professionId !== '' ? (int) $professionId : null,
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'beneficiary_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('beneficiaries', 'id')->where('user_id', auth()->id()),
            ],
            'service_id' => [
                'sometimes',
                'required',
                'integer',
                'exists:services,id',
            ],
            'profession_id' => [
                'sometimes',
                'nullable',
                'integer',
                'exists:professions,id',
            ],
            'address_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('addresses', 'id')->where('user_id', auth()->id()),
            ],
            'scheduled_at' => ['sometimes', 'required'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'description' => ['sometimes', 'nullable', 'string'],
            'status' => ['sometimes', 'string', 'in:cancelled'],
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if (
                ! empty($this->input('profession_id')) &&
                ! empty($this->input('service_id'))
            ) {
                $pairExists = DB::table('profession_service')
                    ->where('service_id', (int) $this->input('service_id'))
                    ->where(
                        'profession_id',
                        (int) $this->input('profession_id'),
                    )
                    ->exists();
                if (! $pairExists) {
                    $validator
                        ->errors()
                        ->add(
                            'profession_id',
                            'La profession sélectionnée n\'est pas associée à ce service.',
                        );
                }
            }
        });
    }
}
