<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\WasteTrackingFormIndexRequest;
use App\Http\Resources\Api\V1\WasteTrackingFormApiResource;
use App\Models\WasteTrackingForm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WasteTrackingFormController extends Controller
{
    public function index(
        WasteTrackingFormIndexRequest $request
    ): JsonResponse {
        $data = $request->validated();
        $query = $this->visibleQuery($request);

        $search = trim(
            (string) ($data['search'] ?? '')
        );

        if ($search !== '') {
            $query->where(
                function (Builder $q) use ($search): void {
                    foreach ([
                        'document_number',
                        'waste_code_manual',
                        'waste_description',
                        'description',
                        'sender_name',
                        'sender_person_name',
                        'carrier_name',
                        'receiver_name',
                    ] as $column) {
                        $q->orWhere(
                            'waste_tracking_forms.' . $column,
                            'like',
                            '%' . $search . '%'
                        );
                    }
                }
            );
        }

        foreach (
            ['status', 'form_version'] as $field
        ) {
            if (filled($data[$field] ?? null)) {
                $query->where(
                    'waste_tracking_forms.' . $field,
                    $data[$field]
                );
            }
        }

        /*
         * ONTO filter mora potvrditi da
         * PL-O i ONTO imaju istog vlasnika.
         */
        if (filled($data['onto_record_id'] ?? null)) {
            $query
                ->where(
                    'waste_tracking_forms.onto_record_id',
                    $data['onto_record_id']
                )
                ->whereHas(
                    'ontoRecord',
                    function (Builder $onto): void {
                        $onto->whereColumn(
                            'onto_records.user_id',
                            'waste_tracking_forms.user_id'
                        );
                    }
                );
        }

        /*
         * Godina odgovara godini ONTO
         * očevidnika, kao u Filamentu.
         */
        if (filled($data['year'] ?? null)) {
            $query->whereHas(
                'ontoRecord',
                function (Builder $onto) use ($data): void {
                    $onto
                        ->where(
                            'year',
                            (int) $data['year']
                        )
                        ->whereColumn(
                            'onto_records.user_id',
                            'waste_tracking_forms.user_id'
                        );
                }
            );
        }

        if (filled($data['date_from'] ?? null)) {
            $query->whereDate(
                'waste_tracking_forms.handover_date',
                '>=',
                $data['date_from']
            );
        }

        if (filled($data['date_to'] ?? null)) {
            $query->whereDate(
                'waste_tracking_forms.handover_date',
                '<=',
                $data['date_to']
            );
        }

        $perPage = (int) (
            $data['per_page'] ?? 25
        );

        if (filled($data['sort'] ?? null)) {
            $query->orderBy(
                'waste_tracking_forms.' . $data['sort'],
                $data['direction'] ?? 'asc'
            )->orderByDesc(
                'waste_tracking_forms.id'
            );
        } else {
            /*
             * Zadani redoslijed odgovara
             * postojećoj Filament tablici.
             */
            $query
                ->orderByDesc(
                    'waste_tracking_forms.handover_date'
                )
                ->orderByDesc(
                    'waste_tracking_forms.created_at'
                )
                ->orderByDesc(
                    'waste_tracking_forms.id'
                );
        }

        $records = $query->paginate($perPage);

        return response()->json([
            'data' => collect($records->items())
                ->map(
                    fn (WasteTrackingForm $record): array =>
                        (new WasteTrackingFormApiResource(
                            $record
                        ))->resolve($request)
                )
                ->values()
                ->all(),

            'meta' => [
                'current_page' =>
                    $records->currentPage(),

                'per_page' =>
                    $records->perPage(),

                'total' =>
                    $records->total(),

                'last_page' =>
                    $records->lastPage(),
            ],
        ]);
    }

    public function show(
        Request $request,
        int $wasteTrackingForm
    ): JsonResponse {
        /*
         * Ista tenant pravila vrijede
         * i za izravni pristup ID-ju.
         */
        $record = $this->visibleQuery($request)
            ->findOrFail($wasteTrackingForm);

        return response()->json([
            'data' => (
                new WasteTrackingFormApiResource(
                    $record,
                    true
                )
            )->resolve($request),
        ]);
    }

    /**
     * Superadmin vidi sve aktivne PL-O.
     * Organizacijski korisnik vidi samo svoje.
     *
     * ONTO relaciju učitavamo samo s poljima
     * potrebnima za provjeru vlasništva.
     */
    private function visibleQuery(
        Request $request
    ): Builder {
        $user = $request->user();

        $query = WasteTrackingForm::query()
            ->with(
                'ontoRecord:id,user_id,year,deleted_at'
            );

        if ($user->isSuperAdmin()) {
            return $query;
        }

        $ownerId = (int) $user->ownerId();

        return $ownerId > 0
            ? $query->where(
                'waste_tracking_forms.user_id',
                $ownerId
            )
            : $query->whereRaw('1 = 0');
    }
}
