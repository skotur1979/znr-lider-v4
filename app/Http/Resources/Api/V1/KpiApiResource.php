<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class KpiApiResource extends JsonResource
{
    public function __construct(
        $resource,
        private readonly int $month,
        private readonly int $year,
        private readonly ?int $ownerId
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $value = null;

        $target = $this->target_value;

        $warningOffset = $this->warning_offset;

        /*
         * Organizacijski podaci dostupni su
         * samo kada je owner izričito određen
         * na temelju prijavljenog korisnika.
         */
        if (
            $this->ownerId !== null
            && $this->ownerId > 0
        ) {
            $valueRecord =
                $this->resource->relationLoaded('values')
                    ? $this->resource
                        ->getRelation('values')
                        ->first()
                    : null;

            $override =
                $this->resource->relationLoaded(
                    'targetOverrides'
                )
                    ? $this->resource
                        ->getRelation('targetOverrides')
                        ->first()
                    : null;

            $value = $valueRecord?->value;

            /*
             * Posljednji važeći override
             * ima prednost nad osnovnim ciljem.
             */
            $target =
                $override?->target_value
                ?? $target;

            $warningOffset =
                $override?->warning_offset
                ?? $warningOffset;
        }

        /*
         * Superadmin bez organizacijskog
         * konteksta dobiva neutralan status.
         */
        $status = $this->ownerId === null
            ? 'neutral'
            : $this->evaluateStatus(
                $value,
                $target,
                $warningOffset
            );

        /*
         * Stroga lista dopuštenih API polja.
         *
         * Ne vraćamo:
         * user_id, source_key, formula_text,
         * slug, pojedinačne zapise vrijednosti,
         * interne napomene ili owner ID-jeve.
         */
        return [
            'id' =>
                (int) $this->id,

            'name' =>
                $this->name,

            'category' =>
                $this->category,

            'unit' =>
                $this->unit,

            'description' =>
                $this->description,

            'scope' =>
                $this->user_id === null
                    ? 'global'
                    : 'organization',

            'direction' =>
                $this->direction,

            'calculation_type' =>
                $this->calculation_type,

            'is_active' =>
                (bool) $this->is_active,

            'show_on_dashboard' =>
                (bool) $this->show_on_dashboard,

            'month' =>
                $this->month,

            'year' =>
                $this->year,

            'value' =>
                $value === null
                    ? null
                    : (float) $value,

            'target_value' =>
                $target === null
                    ? null
                    : (float) $target,

            'warning_offset' =>
                $warningOffset === null
                    ? null
                    : (float) $warningOffset,

            'status' =>
                $status,
        ];
    }

    /**
     * Numerička pravila odgovaraju
     * Kpi::evaluateStatusForPeriod().
     *
     * Računamo nad prethodno učitanim
     * vrijednostima i ciljevima, bez dodatnih
     * upita prema podacima drugih organizacija.
     */
    private function evaluateStatus(
        ?float $value,
        ?float $target,
        ?float $warningOffset
    ): string {
        if (
            $value === null
            || $target === null
        ) {
            return 'neutral';
        }

        $offset = (float) (
            $warningOffset ?? 0
        );

        return match ($this->direction) {
            'lower_better' =>
                $value <= $target
                    ? 'success'
                    : (
                        $offset > 0
                        && $value <= (
                            $target + $offset
                        )
                            ? 'warning'
                            : 'danger'
                    ),

            'higher_better' =>
                $value >= $target
                    ? 'success'
                    : (
                        $offset > 0
                        && $value >= (
                            $target - $offset
                        )
                            ? 'warning'
                            : 'danger'
                    ),

            'target_value' =>
                abs($value - $target) == 0.0
                    ? 'success'
                    : (
                        $offset > 0
                        && abs(
                            $value - $target
                        ) <= $offset
                            ? 'warning'
                            : 'danger'
                    ),

            default => 'neutral',
        };
    }
}
