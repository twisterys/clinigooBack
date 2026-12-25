<?php

namespace App\Http\Requests\Api\Client;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CareRequestStoreRequest extends FormRequest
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
        $serviceId = $this->input('serviceId') ?? $this->input('service_id');
        $professionId =
            $this->input('professionId') ?? $this->input('profession_id');
        $beneficiaryId =
            $this->input('beneficiaryId') ?? $this->input('beneficiary_id');
        $addressId = $this->input('addressId') ?? $this->input('address_id');
        // $durationHours = $this->input('durationHours') ?? $this->input('duration_hours');
        // $freeMobility = $this->input('free_mobility') ?? $this->input('freeMobility');
        $urgent = $this->input('urgent');
        $description = $this->input('description') ?? $this->input('notes');

        $date = $this->input('date');
        if ($date === '' || $date === 'null') {
            $date = null;
        }

        $time = $this->input('time');
        if ($time === '' || $time === 'null') {
            $time = null;
        }

        $evaluation = $this->input('evaluation');
        if ($evaluation === '' || $evaluation === 'null') {
            $evaluation = null;
        }

        $this->merge([
            'service_id' => $serviceId !== null ? (int) $serviceId : null,
            'profession_id' => $professionId !== null && $professionId !== ''
                    ? (int) $professionId
                    : null,
            'beneficiary_id' => $beneficiaryId !== null ? (int) $beneficiaryId : null,
            'address_id' => $addressId !== null ? (int) $addressId : null,
            'urgent' => $urgent !== null
                    ? filter_var($urgent, FILTER_VALIDATE_BOOLEAN)
                    : null,
            'description' => $description,
            'evaluation' => null,
            'notes' => $description,
            'date' => $date,
            'time' => $time,
            'evaluation' => $evaluation !== null ? (float) $evaluation : null,
            'gender' => $this->input('gender') ?? 'all',
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'service_id' => ['required', 'integer', 'exists:services,id'],
            'profession_id' => ['nullable', 'integer', 'exists:professions,id'],
            'beneficiary_id' => [
                'required',
                'integer',
                Rule::exists('beneficiaries', 'id')->where('user_id', auth()->id()),
            ],
            'address_id' => ['nullable', 'integer', Rule::exists('addresses', 'id')->where('user_id', auth()->id())],
            'address' => ['nullable', 'array'],
            'address.latitude' => ['required_with:address'],
            'address.longitude' => ['required_with:address'],
            'urgent' => ['required', 'boolean'],
            'date' => ['nullable', 'date'],
            'time' => ['nullable', 'string'],
            // 'duration_hours' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'documents' => ['nullable', 'array'],
            'documents.*' => ['nullable'],
            // 'perimeter' => ['required', 'integer', 'min:0'],
            'evaluation' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'gender' => ['required', 'string', 'in:all,male,female'],
            // 'certified' => ['required', 'boolean'],
            // 'free_mobility' => ['required', 'boolean'],
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $urgent = filter_var(
                $this->input('urgent'),
                FILTER_VALIDATE_BOOLEAN,
            );

            if ($urgent) {
                if ($this->input('date') !== null) {
                    $validator
                        ->errors()
                        ->add(
                            'date',
                            'The date field must be null when urgent is true.',
                        );
                }
                if ($this->input('time') !== null) {
                    $validator
                        ->errors()
                        ->add(
                            'time',
                            'The time field must be null when urgent is true.',
                        );
                }
            }
            if (
                empty($this->input('address_id')) &&
                empty($this->input('address'))
            ) {
                $validator
                    ->errors()
                    ->add(
                        'address_id',
                        'Either addressId or address object (latitude and longitude) must be provided.',
                    );
            }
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

            $rawDocs = $this->file('documents', []);
            $docs = is_array($rawDocs) ? $rawDocs : ($rawDocs ? [$rawDocs] : []);
            foreach ($docs as $idx => $file) {
                if ($file instanceof UploadedFile && ! $file->isValid()) {
                    $msg = in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                        ? 'Le fichier joint est trop volumineux. Veuillez choisir un fichier plus léger.'
                        : 'Impossible de téléverser le fichier joint. Veuillez réessayer.';
                    $validator->errors()->add("documents.{$idx}", $msg);
                }
            }
        });
    }
}
