<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WasteTrackingFormApiResource extends JsonResource
{
    public function __construct(
        $resource,
        private readonly bool $detailed = false
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $onto = $this->resource
            ->relationLoaded('ontoRecord')
                ? $this->resource
                    ->getRelation('ontoRecord')
                : null;

        /*
         * Provjera da ONTO i PL-O
         * pripadaju istoj organizaciji.
         */
        $validOnto = $onto !== null
            && $this->user_id !== null
            && $onto->user_id !== null
            && (int) $this->user_id
                === (int) $onto->user_id;

        /*
         * Osnovni podaci za listu i detalje.
         */
        $result = [
            'id' => (int) $this->id,

            'document_number' =>
                $this->document_number,

            'form_version' =>
                $this->form_version,

            'handover_date' =>
                $this->handover_date
                    ?->format('Y-m-d'),

            'quantity_kg' =>
                (float) $this->quantity_kg,

            'status' =>
                $this->status,

            'is_locked' =>
                $this->status === 'locked',

            'locked_at' =>
                $this->locked_at
                    ?->format('Y-m-d H:i:s'),

            'waste_code' =>
                $this->waste_code_manual,

            'waste_kind' =>
                $this->waste_kind,

            'waste_description' =>
                $this->waste_description,

            'sender_name' =>
                $this->sender_name,

            'carrier_name' =>
                $this->carrier_name,

            'receiver_name' =>
                $this->receiver_name,

            'onto_record_id' =>
                $validOnto
                    ? (int) $onto->id
                    : null,

            'onto_year' =>
                $validOnto
                && $onto->year !== null
                    ? (int) $onto->year
                    : null,
        ];

        if (! $this->detailed) {
            return $result;
        }

        /*
         * Puni prikaz A-H.
         *
         * Prilozi: vraćamo samo broj.
         * Ne izlažemo storage putanje.
         */
        $result['sections'] = [
            'A' => [
                'waste_code_manual' =>
                    $this->waste_code_manual,

                'waste_kind' =>
                    $this->waste_kind,

                'waste_source_types' =>
                    $this->waste_source_types,

                'hazard_properties' =>
                    $this->hazard_properties,

                'physical_properties' =>
                    $this->physical_properties,

                'physical_properties_other' =>
                    $this->physical_properties_other,

                'packaging_types' =>
                    $this->packaging_types,

                'packaging_other' =>
                    $this->packaging_other,

                'package_count' =>
                    $this->package_count,

                'waste_description' =>
                    $this->waste_description,

                'municipal_origin_note' =>
                    $this->municipal_origin_note,
            ],

            'B' => [
                'sender_person_name' =>
                    $this->sender_person_name,

                'sender_name' =>
                    $this->sender_name,

                'sender_oib' =>
                    $this->sender_oib,

                'sender_nkd_code' =>
                    $this->sender_nkd_code,

                'sender_address' =>
                    $this->sender_address,

                'sender_contact_person' =>
                    $this->sender_contact_person,

                'sender_contact_data' =>
                    $this->sender_contact_data,
            ],

            'C' => [
                'carrier_name' =>
                    $this->carrier_name,

                'carrier_oib' =>
                    $this->carrier_oib,

                'carrier_authorization' =>
                    $this->carrier_authorization,

                'carrier_contact_person' =>
                    $this->carrier_contact_person,

                'carrier_contact_data' =>
                    $this->carrier_contact_data,

                'transport_modes' =>
                    $this->transport_modes,

                'carrier_vehicle_registration' =>
                    $this->carrier_vehicle_registration,

                'carrier_taken_over_by' =>
                    $this->carrier_taken_over_by,

                'carrier_taken_over_at' =>
                    $this->carrier_taken_over_at
                        ?->format('Y-m-d H:i:s'),

                'carrier_delivered_by' =>
                    $this->carrier_delivered_by,
            ],

            'D' => [
                'receiver_name' =>
                    $this->receiver_name,

                'receiver_oib' =>
                    $this->receiver_oib,

                'receiver_authorization' =>
                    $this->receiver_authorization,

                'receiver_address' =>
                    $this->receiver_address,

                'receiver_contact_person' =>
                    $this->receiver_contact_person,

                'receiver_contact_data' =>
                    $this->receiver_contact_data,

                'receiver_taken_over_by' =>
                    $this->receiver_taken_over_by,

                'receiver_weighing_time' =>
                    $this->receiver_weighing_time
                        ?->format('Y-m-d H:i:s'),

                'receiver_measured_quantity_kg' =>
                    $this->receiver_measured_quantity_kg
                        === null
                            ? null
                            : (float)
                                $this->receiver_measured_quantity_kg,
            ],

            'E' => [
                'trader_name' =>
                    $this->trader_name,

                'trader_oib' =>
                    $this->trader_oib,

                'trader_authorization' =>
                    $this->trader_authorization,

                'trader_contact_person' =>
                    $this->trader_contact_person,

                'trader_contact_data' =>
                    $this->trader_contact_data,
            ],

            'F' => [
                'waste_owner_at_handover' =>
                    $this->waste_owner_at_handover,

                'report_choice' =>
                    $this->report_choice,

                'purpose_choice' =>
                    $this->purpose_choice,

                'dispatch_point' =>
                    $this->dispatch_point,

                'destination_point' =>
                    $this->destination_point,

                'quantity_kg' =>
                    (float) $this->quantity_kg,

                'quantity_m3' =>
                    $this->quantity_m3 === null
                        ? null
                        : (float) $this->quantity_m3,

                'quantity_determination_choice' =>
                    $this->quantity_determination_choice,

                'handover_datetime' =>
                    $this->handover_datetime
                        ?->format('Y-m-d H:i:s'),

                'handed_over_by' =>
                    $this->handed_over_by,
            ],

            'G' => [
                'processor_name' =>
                    $this->processor_name,

                'processor_oib' =>
                    $this->processor_oib,

                'processor_authorization' =>
                    $this->processor_authorization,

                'processing_completed_at' =>
                    $this->processing_completed_at
                        ?->format('Y-m-d'),

                'final_processing_method' =>
                    $this->final_processing_method,

                'processor_confirmed_by' =>
                    $this->processor_confirmed_by,
            ],

            'H' => [
                'note' => $this->note,

                'attachment_count' =>
                    is_array($this->attachments)
                        ? count($this->attachments)
                        : 0,
            ],
        ];

        $result['description'] = $this->description;

        return $result;

    }
}
