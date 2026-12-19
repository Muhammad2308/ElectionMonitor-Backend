<?php

namespace App\Modules\Results\Requests;

use Illuminate\Contracts\Validation\Validator;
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

            // EC08 summary totals entered by the observer straight from the sheet.
            'accredited_voters' => ['required', 'integer', 'min:0'],
            'total_valid_votes' => ['required', 'integer', 'min:0'],
            'rejected_ballots'  => ['required', 'integer', 'min:0'],
            'total_votes_cast'  => ['required', 'integer', 'min:0'],

            // Per-party vote breakdown; one row per party on the ballot.
            'party_votes'            => ['required', 'array', 'min:1'],
            'party_votes.*.party_id' => ['required', 'integer', 'distinct', 'exists:parties,id'],
            'party_votes.*.votes'    => ['required', 'integer', 'min:0'],

            // The EC08 summary sheet: at least one photo, at most three.
            'photos'        => ['required', 'array', 'min:1', 'max:3'],
            'photos.*'      => ['file', 'mimes:jpeg,png,webp,jpg', 'max:10240'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $accredited = $this->input('accredited_voters');
            $valid      = $this->input('total_valid_votes');
            $rejected   = $this->input('rejected_ballots');
            $cast       = $this->input('total_votes_cast');
            $partyVotes = $this->input('party_votes');

            if (is_array($partyVotes) && is_numeric($valid)) {
                $sum = 0;
                foreach ($partyVotes as $row) {
                    if (is_array($row) && isset($row['votes']) && is_numeric($row['votes'])) {
                        $sum += (int) $row['votes'];
                    }
                }
                if ($sum !== (int) $valid) {
                    $validator->errors()->add(
                        'party_votes',
                        'The party vote counts must add up to the total valid votes.',
                    );
                }
            }

            if (is_numeric($valid) && is_numeric($rejected) && is_numeric($cast)
                && (int) $cast !== (int) $valid + (int) $rejected) {
                $validator->errors()->add(
                    'total_votes_cast',
                    'Total votes cast must equal total valid votes plus rejected ballots.',
                );
            }

            if (is_numeric($accredited) && is_numeric($cast) && (int) $cast > (int) $accredited) {
                $validator->errors()->add(
                    'total_votes_cast',
                    'Total votes cast cannot exceed the accredited voters.',
                );
            }
        });
    }
}
