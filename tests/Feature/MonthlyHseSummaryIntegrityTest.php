<?php

namespace Tests\Feature;

use App\Services\ActionPlanService;
use Tests\TestCase;

class MonthlyHseSummaryIntegrityTest extends TestCase
{
    private function row(
        string $id,
        array $overrides = []
    ): array {
        return array_replace([
            'id' => $id,
            'owner_id' => 10,
            'source_keys' => ['observations'],
            'source' => 'Zapažanja',
            'activity' => $id,
            'description' => null,
            'location' => null,
            'responsible' => null,
            'assigned_user' => null,
            'priority' => 'medium',
            'status' => 'open',
            'deadline' => 'overdue',
            'due_date' => '2026-12-01',
            'completed_at' => null,
        ], $overrides);
    }

    public function test_private_and_foreign_tasks_are_excluded(): void
    {
        $rows = collect([
            $this->row('visible-observation'),

            $this->row(
                'shared-task',
                [
                    'source_keys' => ['work_tasks'],
                    'is_shared_with_organization' => true,
                ]
            ),

            $this->row(
                'private-task',
                [
                    'source_keys' => ['work_tasks'],
                    'is_shared_with_organization' => false,
                ]
            ),

            $this->row(
                'unknown-visibility-task',
                [
                    'source_keys' => ['work_tasks'],
                ]
            ),

            $this->row(
                'foreign-shared-task',
                [
                    'owner_id' => 20,
                    'source_keys' => ['work_tasks'],
                    'is_shared_with_organization' => true,
                ]
            ),
        ]);

        $result = app(ActionPlanService::class)
            ->managementSummary(
                $rows,
                10,
                '2026-12-01',
                '2026-12-31'
            );

        $this->assertSame(
            2,
            $result['open']
        );

        $this->assertSame(
            2,
            $result['overdue']
        );

        $this->assertEqualsCanonicalizing(
            [
                'visible-observation',
                'shared-task',
            ],
            $result['priority_rows']
                ->pluck('id')
                ->all()
        );
    }

    public function test_only_closed_records_with_completion_date_in_period_are_counted(): void
    {
        $rows = collect([
            $this->row(
                'closed-in-period',
                [
                    'status' => 'closed',
                    'deadline' => 'closed',
                    'completed_at' => '2026-12-24',
                ]
            ),

            $this->row(
                'closed-previous-month',
                [
                    'status' => 'closed',
                    'deadline' => 'closed',
                    'completed_at' => '2026-11-30',
                ]
            ),

            $this->row(
                'closed-without-date',
                [
                    'status' => 'closed',
                    'deadline' => 'closed',
                ]
            ),

            $this->row(
                'private-closed',
                [
                    'source_keys' => ['work_tasks'],
                    'is_shared_with_organization' => false,
                    'status' => 'closed',
                    'deadline' => 'closed',
                    'completed_at' => '2026-12-20',
                ]
            ),

            $this->row(
                'transferred-finding',
                [
                    'status' => 'transferred',
                    'deadline' => 'transferred',
                    'completed_at' => '2026-12-20',
                ]
            ),

            $this->row(
                'linked-action',
                [
                    'source_keys' => [
                        'observations',
                        'inspections',
                    ],
                ]
            ),
        ]);

        $result = app(ActionPlanService::class)
            ->managementSummary(
                $rows,
                10,
                '2026-12-01',
                '2026-12-31'
            );

        $this->assertSame(
            1,
            $result['closed_in_period']
        );

        $this->assertSame(
            1,
            $result['open']
        );

        $this->assertSame(
            1,
            $result['overdue']
        );
    }

    public function test_priorities_are_sorted_and_limited_to_six_rows(): void
    {
        $rows = collect([
            $this->row(
                'valid-later',
                [
                    'deadline' => 'valid',
                    'due_date' => '2027-03-01',
                ]
            ),

            $this->row(
                'soon',
                [
                    'deadline' => 'due_soon',
                    'due_date' => '2027-01-05',
                ]
            ),

            $this->row(
                'overdue-low',
                [
                    'priority' => 'low',
                ]
            ),

            $this->row(
                'overdue-critical',
                [
                    'priority' => 'critical',
                ]
            ),

            $this->row(
                'no-date',
                [
                    'deadline' => 'no_date',
                    'due_date' => null,
                ]
            ),

            $this->row(
                'valid',
                [
                    'deadline' => 'valid',
                    'due_date' => '2027-02-01',
                ]
            ),

            $this->row(
                'overdue-high',
                [
                    'priority' => 'high',
                ]
            ),
        ]);

        $result = app(ActionPlanService::class)
            ->managementSummary(
                $rows,
                10,
                '2026-12-01',
                '2026-12-31'
            );

        $this->assertSame(
            7,
            $result['open']
        );

        $this->assertCount(
            6,
            $result['priority_rows']
        );

        $this->assertSame(
            [
                'overdue-critical',
                'overdue-high',
                'overdue-low',
                'soon',
                'no-date',
                'valid',
            ],
            $result['priority_rows']
                ->pluck('id')
                ->all()
        );
    }

    public function test_summary_template_renders_authorized_content(): void
    {
        $rows = collect([
            $this->row(
                'Odobrena korektivna mjera'
            ),

            $this->row(
                'PRIVATNI ZADATAK TEST',
                [
                    'source_keys' => ['work_tasks'],
                    'is_shared_with_organization' => false,
                ]
            ),
        ]);

        $managementPlan =
            app(ActionPlanService::class)
                ->managementSummary(
                    $rows,
                    10,
                    '2026-12-01',
                    '2026-12-31'
                );

        $html = view(
            'pdf.znr-monthly-summary',
            [
                'organizationName' =>
                    'TEST ORGANIZACIJA',

                'reportDate' =>
                    '24.12.2026. 12:00',

                'reportPeriodLabel' =>
                    'Prosinac 2026.',

                'periodIncomplete' => true,

                'access' => [
                    'incidents' => false,
                    'observations' => true,
                    'inspections' => false,
                    'onto_records' => false,
                    'kpis' => false,
                ],

                'periodLta' => 999,

                'periodNearMiss' => 0,
                'periodNegative' => 1,
                'periodPositive' => 0,
                'periodObservationTotal' => 1,

                'managementKpis' => collect(),

                'deadlineRows' => collect(),
                'deadlineExpired' => 0,
                'deadlineSoon' => 0,
                'topDeadlineRows' => collect(),

                'actionPlanAvailable' => true,

                'managementPlan' =>
                    $managementPlan,
            ]
        )->render();

        $this->assertStringContainsString(
            'TEST ORGANIZACIJA',
            $html
        );

        $this->assertStringContainsString(
            'Odobrena korektivna mjera',
            $html
        );

        $this->assertStringNotContainsString(
            'PRIVATNI ZADATAK TEST',
            $html
        );

        $this->assertStringNotContainsString(
            'Sigurnosni događaji',
            $html
        );

        $this->assertStringContainsString(
            'Prioritetne aktivnosti za voditelja',
            $html
        );
    }
}