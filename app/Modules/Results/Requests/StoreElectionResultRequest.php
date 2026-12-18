<?php

namespace App\Modules\Results\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreElectionResultRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        return $user->status === 'active'
            && ($user->can('results.submit') || $user->can('results.review'));
    }

    public function rules(): array
    {
        return [
            'assignment_id' => ['required', 'integer'],
            'captured_at'   => ['nullable', 'date'],

            'latitude'      => ['nullable', 'numeric', 'between:-90,90'],
            'longitude'     => ['nullable', 'numeric', 'between:-180,180'],
            // Allow up to 1,000,000m accuracy for coarse/desktop testing and remote cell triangulation.
            'accuracy_m'    => ['nullable', 'numeric', 'min:0', 'max:1000000'],

            // The EC08 summary sheet: at least one photo, at most three.
            'photos'        => ['required', 'array', 'min:1', 'max:3'],
            'photos.*'      => ['file', 'mimes:jpeg,png,webp,jpg', 'max:10240'],
        ];
    }
}
