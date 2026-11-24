<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeApiResource extends JsonResource
{
    public function toArray(
        Request $request
    ): array {
        return [
            'id' =>
                (int) $this->id,

            'name' =>
                $this->name,

            'job_title' =>
                $this->job_title,

            'workplace' =>
                $this->workplace,

            'organization_unit' =>
                $this->organization_unit,

            'contract_type' =>
                $this->contract_type,

            'employeed_at' =>
                $this->employeed_at?->format(
                    'Y-m-d'
                ),

            'contract_ended_at' =>
                $this->contract_ended_at?->format(
                    'Y-m-d'
                ),

            'medical_examination_valid_from' =>
                $this
                    ->medical_examination_valid_from
                    ?->format('Y-m-d'),

            'medical_examination_valid_until' =>
                $this
                    ->medical_examination_valid_until
                    ?->format('Y-m-d'),

            'occupational_safety_valid_from' =>
                $this
                    ->occupational_safety_valid_from
                    ?->format('Y-m-d'),

            'fire_protection_valid_from' =>
                $this
                    ->fire_protection_valid_from
                    ?->format('Y-m-d'),

            'fire_protection_statement_at' =>
                $this
                    ->fire_protection_statement_at
                    ?->format('Y-m-d'),

            'evacuation_valid_from' =>
                $this
                    ->evacuation_valid_from
                    ?->format('Y-m-d'),

            'first_aid_valid_from' =>
                $this
                    ->first_aid_valid_from
                    ?->format('Y-m-d'),

            'first_aid_valid_until' =>
                $this
                    ->first_aid_valid_until
                    ?->format('Y-m-d'),

            'toxicology_valid_from' =>
                $this
                    ->toxicology_valid_from
                    ?->format('Y-m-d'),

            'toxicology_valid_until' =>
                $this
                    ->toxicology_valid_until
                    ?->format('Y-m-d'),

            'handling_flammable_materials_valid_from' =>
                $this
                    ->handling_flammable_materials_valid_from
                    ?->format('Y-m-d'),

            'handling_flammable_materials_valid_until' =>
                $this
                    ->handling_flammable_materials_valid_until
                    ?->format('Y-m-d'),

            'employers_authorization_valid_from' =>
                $this
                    ->employers_authorization_valid_from
                    ?->format('Y-m-d'),

            'employers_authorization_valid_until' =>
                $this
                    ->employers_authorization_valid_until
                    ?->format('Y-m-d'),

            'znr_training_due_date' =>
                $this
                    ->znrTrainingDueDate()
                    ?->format('Y-m-d'),

            'znr_training_status' =>
                $this->znrTrainingStatus(),
        ];
    }
}