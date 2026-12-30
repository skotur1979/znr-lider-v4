<?php

namespace Tests\Feature;

use App\Filament\Resources\Employees\Pages\ListEmployees;
use Tests\TestCase;

class EmployeesFilterColumnVisibilityTest extends TestCase
{
    public function test_active_filter_temporarily_shows_hidden_column(): void
    {
        $page = new ListEmployees();

        $columns = [
            [
                'type' => 'column',
                'name' => 'name',
                'isToggled' => true,
            ],
            [
                'type' => 'column',
                'name' => 'fire_protection_valid_from',
                'isToggled' => false,
            ],
            [
                'type' => 'column',
                'name' => 'evacuation_valid_from',
                'isToggled' => false,
            ],
        ];

        $page->tableColumns = $columns;

        $page->tableFilters = [
            'validity_status' => [
                'value' => 'fire_protection_recorded',
            ],
        ];

        $this->assertFalse(
            $page->isTableColumnToggledHidden(
                'fire_protection_valid_from'
            )
        );

        $this->assertTrue(
            $page->isTableColumnToggledHidden(
                'evacuation_valid_from'
            )
        );

        $this->assertSame($columns, $page->tableColumns);

        $page->tableFilters = null;

        $this->assertTrue(
            $page->isTableColumnToggledHidden(
                'fire_protection_valid_from'
            )
        );

        $this->assertFalse(
            $page->isTableColumnToggledHidden('name')
        );

        $this->assertSame($columns, $page->tableColumns);
    }

    public function test_combined_filters_show_required_columns(): void
    {
        $page = new ListEmployees();

        $page->tableColumns = [
            [
                'type' => 'column',
                'name' => 'evacuation_valid_from',
                'isToggled' => false,
            ],
            [
                'type' => 'column',
                'name' => 'organization_unit',
                'isToggled' => false,
            ],
        ];

        $page->tableFilters = [
            'validity_status' => [
                'value' => 'evacuation_recorded',
            ],
            'organization_unit' => [
                'value' => 'Proizvodnja',
            ],
        ];

        $this->assertFalse(
            $page->isTableColumnToggledHidden(
                'evacuation_valid_from'
            )
        );

        $this->assertFalse(
            $page->isTableColumnToggledHidden(
                'organization_unit'
            )
        );

        $page->tableFilters = null;

        $this->assertTrue(
            $page->isTableColumnToggledHidden(
                'evacuation_valid_from'
            )
        );

        $this->assertTrue(
            $page->isTableColumnToggledHidden(
                'organization_unit'
            )
        );
    }
}