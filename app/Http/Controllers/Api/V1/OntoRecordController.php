<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OntoEntryIndexRequest;
use App\Http\Requests\Api\V1\OntoRecordIndexRequest;
use App\Http\Resources\Api\V1\OntoEntryApiResource;
use App\Http\Resources\Api\V1\OntoRecordApiResource;
use App\Models\OntoEntry;
use App\Models\OntoRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OntoRecordController extends Controller
{
    public function index(
        OntoRecordIndexRequest $request
    ): JsonResponse {
        $data = $request->validated();

        $query = $this->visibleQuery($request)
            ->withCount('entries');

        $search = trim((string) ($data['search'] ?? ''));

        if ($search !== '') {
            $query->where(
                function (Builder $q) use ($search): void {
                    $q->where(
                        'onto_records.responsible_person',
                        'like',
                        '%' . $search . '%'
                    )->orWhere(
                        'onto_records.notes',
                        'like',
                        '%' . $search . '%'
                    );
                }
            );
        }

        foreach ([
            'year',
            'waste_organization_id',
            'waste_organization_location_id',
            'waste_type_id',
        ] as $field) {
            if (filled($data[$field] ?? null)) {
                $query->where(
                    'onto_records.' . $field,
                    $data[$field]
                );
            }
        }

        if (
            array_key_exists('is_closed', $data)
            && $data['is_closed'] !== null
        ) {
            $query->where(
                'onto_records.is_closed',
                (bool) $data['is_closed']
            );
        }

        $sort = $data['sort'] ?? 'year';
        $direction = $data['direction'] ?? 'desc';
        $perPage = (int) ($data['per_page'] ?? 25);

        $records = $query
            ->orderBy('onto_records.' . $sort, $direction)
            ->orderBy('onto_records.id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($records->items())
                ->map(
                    fn (OntoRecord $record): array =>
                        (new OntoRecordApiResource($record))
                            ->resolve($request)
                )
                ->all(),

            'meta' => [
                'current_page' => $records->currentPage(),
                'per_page' => $records->perPage(),
                'total' => $records->total(),
                'last_page' => $records->lastPage(),
            ],
        ]);
    }

    public function show(
        Request $request,
        int $ontoRecord
    ): JsonResponse {
        $record = $this->visibleQuery($request)
            ->withCount('entries')
            ->findOrFail($ontoRecord);

        return response()->json([
            'data' => (new OntoRecordApiResource($record))
                ->resolve($request),
        ]);
    }

    public function entries(
        OntoEntryIndexRequest $request,
        int $ontoRecord
    ): JsonResponse {
        /*
         * Prvo se provjerava vlasništvo ONTO obrasca.
         * Tek tada pristupamo njegovim stavkama.
         */
        $record = $this->visibleQuery($request)
            ->findOrFail($ontoRecord);

        $data = $request->validated();

        $query = OntoEntry::query()
            ->where('onto_record_id', $record->id);

        if (filled($data['entry_type'] ?? null)) {
            $query->where(
                'entry_type',
                $data['entry_type']
            );
        }

        if (filled($data['date_from'] ?? null)) {
            $query->whereDate(
                'entry_date',
                '>=',
                $data['date_from']
            );
        }

        if (filled($data['date_to'] ?? null)) {
            $query->whereDate(
                'entry_date',
                '<=',
                $data['date_to']
            );
        }

        $direction = $data['direction'] ?? 'asc';
        $perPage = (int) ($data['per_page'] ?? 25);

        /*
         * Redoslijed iz OntoRecord::entries():
         * datum, ulaz prije izlaza, broj stavke, ID.
         */
        $entries = $query
            ->orderBy('entry_date', $direction)
            ->orderByRaw(
                "CASE WHEN entry_type = 'input' THEN 0 ELSE 1 END"
            )
            ->orderBy('entry_no')
            ->orderBy('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($entries->items())
                ->map(
                    fn (OntoEntry $entry): array =>
                        (new OntoEntryApiResource($entry))
                            ->resolve($request)
                )
                ->all(),

            'meta' => [
                'onto_record_id' => $record->id,
                'current_page' => $entries->currentPage(),
                'per_page' => $entries->perPage(),
                'total' => $entries->total(),
                'last_page' => $entries->lastPage(),
            ],
        ]);
    }

    /**
     * Jedinstveno ograničenje pristupa za sve rute.
     *
     * Organizacijski korisnik vidi samo svoje
     * ONTO obrasce. Superadmin vidi sve aktivne.
     *
     * Nazive povezanih podataka također ograničavamo
     * na stvarnog vlasnika, radi zaštite od
     * neispravnih legacy relacija.
     */
    private function visibleQuery(Request $request): Builder
    {
        $user = $request->user();

        $isSuperAdmin = $user->isSuperAdmin();

        $ownerId = $isSuperAdmin
            ? null
            : (int) $user->ownerId();

        $query = OntoRecord::query();

        if (! $isSuperAdmin) {
            if ($ownerId <= 0) {
                return $query->whereRaw('1 = 0');
            }

            $query->where(
                'onto_records.user_id',
                $ownerId
            );
        }

        return $query->with([
            'organization' => function ($relation) use (
                $ownerId
            ): void {
                if ($ownerId !== null) {
                    $relation->where('user_id', $ownerId);
                }
            },

            'organizationLocation' => function (
                $relation
            ) use ($ownerId): void {
                if ($ownerId !== null) {
                    $relation->whereHas(
                        'organization',
                        fn (Builder $q): Builder =>
                            $q->where('user_id', $ownerId)
                    );
                }
            },

            'wasteType' => function ($relation) use (
                $ownerId
            ): void {
                if ($ownerId !== null) {
                    $relation->where('user_id', $ownerId);
                }
            },
        ]);
    }
}
