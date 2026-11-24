<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\EmployeeIndexRequest;
use App\Http\Resources\Api\V1\EmployeeApiResource;
use App\Models\Employee;
use App\Support\Api\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeeController extends Controller
{
    public function index(
        EmployeeIndexRequest $request
    ): JsonResponse {
        $user = $request->user();

        $query = TenantScope::apply(
            Employee::query(),
            $user
        );

        $search = trim(
            (string) $request->input(
                'search',
                ''
            )
        );

        if ($search !== '') {
            $query->where(
                function ($query) use ($search): void {
                    $query
                        ->where(
                            'name',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'job_title',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'workplace',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'organization_unit',
                            'like',
                            '%' . $search . '%'
                        );
                }
            );
        }

        $validated = $request->validated();

        $sort = $validated['sort'] ?? 'name';

        $direction = $validated['direction'] ?? 'asc';

        $perPage = (int) (
            $validated['per_page'] ?? 25
        );

        $employees = $query
            ->orderBy(
                $sort,
                $direction
            )
            ->orderBy('id')
            ->paginate($perPage);

        return response()->json([
            'data' =>
                EmployeeApiResource::collection(
                    $employees->items()
                )->resolve($request),

            'meta' => [
                'current_page' =>
                    $employees->currentPage(),

                'per_page' =>
                    $employees->perPage(),

                'total' =>
                    $employees->total(),

                'last_page' =>
                    $employees->lastPage(),
            ],
        ]);
    }

    public function show(
        Request $request,
        int $employee
    ): JsonResponse {
        $record = TenantScope::apply(
            Employee::query(),
            $request->user()
        )->findOrFail($employee);

        return response()->json([
            'data' =>
                EmployeeApiResource::make(
                    $record
                )->resolve($request),
        ]);
    }
}
