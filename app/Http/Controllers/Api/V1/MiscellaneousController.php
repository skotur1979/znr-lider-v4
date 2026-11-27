<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MiscellaneousIndexRequest;
use App\Http\Resources\Api\V1\MiscellaneousApiResource;
use App\Models\Miscellaneous;
use App\Support\Api\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MiscellaneousController extends Controller
{
    public function index(
        MiscellaneousIndexRequest $request
    ): JsonResponse {
        $validated = $request->validated();

        /*
         * Tenant izolacija i učitavanje kategorije.
         */
        $query = TenantScope::apply(
            Miscellaneous::query()
                ->with('category:id,user_id,name'),
            $request->user()
        );

        /*
         * Pretraga poslovnih podataka.
         */
        $search = trim(
            (string) ($validated['search'] ?? '')
        );

        if ($search !== '') {
            $query->where(
                function (Builder $query) use ($search): void {
                    $query
                        ->where(
                            'name',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'examiner',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'report_number',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'remark',
                            'like',
                            '%' . $search . '%'
                        );
                }
            );
        }

        /*
         * Filter kategorije.
         *
         * Kategorija mora pripadati istom owneru
         * kao i zapis ispitivanja.
         */
        if (filled($validated['category_id'] ?? null)) {
            $categoryId = (int) $validated['category_id'];

            $query->whereHas(
                'category',
                function (Builder $categoryQuery) use (
                    $categoryId
                ): void {
                    $categoryQuery
                        ->whereKey($categoryId)
                        ->whereColumn(
                            'categories.user_id',
                            'miscellaneouses.user_id'
                        );
                }
            );
        }

        /*
         * Raspon datuma isteka ispitivanja.
         */
        if (filled($validated['due_from'] ?? null)) {
            $query->whereDate(
                'examination_valid_until',
                '>=',
                $validated['due_from']
            );
        }

        if (filled($validated['due_to'] ?? null)) {
            $query->whereDate(
                'examination_valid_until',
                '<=',
                $validated['due_to']
            );
        }

        /*
         * Status isteka:
         *
         * expired - rok je istekao
         * soon    - istječe unutar 30 dana
         * valid   - vrijedi dulje od 30 dana
         */
        $expiryStatus = $validated['expiry_status']
            ?? null;

        if (filled($expiryStatus)) {
            $today = Carbon::today(
                'Europe/Zagreb'
            );

            $soonUntil = $today->copy()
                ->addDays(30);

            if ($expiryStatus === 'expired') {
                $query->whereDate(
                    'examination_valid_until',
                    '<',
                    $today->toDateString()
                );
            } elseif ($expiryStatus === 'soon') {
                $query
                    ->whereDate(
                        'examination_valid_until',
                        '>=',
                        $today->toDateString()
                    )
                    ->whereDate(
                        'examination_valid_until',
                        '<=',
                        $soonUntil->toDateString()
                    );
            } elseif ($expiryStatus === 'valid') {
                $query->whereDate(
                    'examination_valid_until',
                    '>',
                    $soonUntil->toDateString()
                );
            }
        }

        /*
         * Sortiranje i paginacija.
         */
        $sort = $validated['sort']
            ?? 'examination_valid_until';

        $direction = $validated['direction']
            ?? 'asc';

        $perPage = (int) (
            $validated['per_page'] ?? 25
        );

        $records = $query
            ->orderBy($sort, $direction)
            ->orderBy('id')
            ->paginate($perPage);

        return response()->json([
            'data' =>
                MiscellaneousApiResource::collection(
                    $records->items()
                )->resolve($request),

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
        int $miscellaneous
    ): JsonResponse {
        $record = TenantScope::apply(
            Miscellaneous::query()
                ->with('category:id,user_id,name'),
            $request->user()
        )->findOrFail($miscellaneous);

        return response()->json([
            'data' =>
                MiscellaneousApiResource::make(
                    $record
                )->resolve($request),
        ]);
    }
}
