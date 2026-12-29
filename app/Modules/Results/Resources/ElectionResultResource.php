<?php

namespace App\Modules\Results\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ElectionResultResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                 => $this->id,
            'uuid'               => $this->uuid,
            'status'             => $this->status,
            'captured_at'        => $this->captured_at?->toIso8601String(),
            'latitude'           => $this->latitude,
            'longitude'          => $this->longitude,
            'accuracy_m'         => $this->accuracy_m,
            'polling_unit_id'    => $this->polling_unit_id,
            'polling_unit'       => $this->whenLoaded('pollingUnit', fn () => [
                'id'        => $this->pollingUnit->id,
                'pu_code'   => $this->pollingUnit->pu_code,
                'name'      => $this->pollingUnit->name,
                'ward_name' => $this->pollingUnit->ward?->name,
                'lga_id'    => $this->pollingUnit->ward?->lga_id,
                'lga_name'  => $this->pollingUnit->ward?->lga?->name,
            ]),
            'election_schedule'  => $this->whenLoaded('electionSchedule', fn () => $this->electionSchedule ? [
                'id'            => $this->electionSchedule->id,
                'title'         => $this->electionSchedule->title,
                'starts_at'     => $this->electionSchedule->starts_at?->toIso8601String(),
                'election_name' => $this->electionSchedule->election?->name,
                'election_type' => $this->electionSchedule->election?->type,
            ] : null),
            'submitter'          => $this->whenLoaded('submitter', fn () => [
                'id'        => $this->submitter->id,
                'name'      => $this->submitter->name,
                'email'     => $this->submitter->email,
                'user_code' => $this->submitter->user_code,
                'role_type' => $this->submitter->role_type,
            ]),
            'photos'             => $this->whenLoaded('photos', fn () => $this->photos->map(fn ($photo) => [
                'id'         => $photo->id,
                'mime_type'  => $photo->mime_type,
                'size_bytes' => $photo->size_bytes,
                'url'        => "/election-results/{$this->id}/photos/{$photo->id}",
            ])->values()),
            'party_votes'        => $this->whenLoaded('partyVotes', fn () => $this->partyVotes->map(fn ($vote) => [
                'party_id'   => $vote->party_id,
                'short_code' => $vote->party?->short_code,
                'name'       => $vote->party?->name,
                'votes'      => $vote->votes,
            ])->values()),
            'totals'             => [
                'accredited_voters' => $this->accredited_voters,
                'total_valid_votes' => $this->total_valid_votes,
                'rejected_ballots'  => $this->rejected_ballots,
                'total_votes_cast'  => $this->total_votes_cast,
            ],
            // Empty when the stored figures are self-consistent. Any entry means
            // this row must not be trusted as an authoritative result.
            'integrity'          => $this->integrityViolations(),
            'reviewed_at'        => $this->reviewed_at?->toIso8601String(),
            'review_note'        => $this->review_note,
            'created_at'         => $this->created_at?->toIso8601String(),
        ];
    }
}
