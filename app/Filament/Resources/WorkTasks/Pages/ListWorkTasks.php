<?php

namespace App\Filament\Resources\WorkTasks\Pages;

use App\Exports\WorkTasksExport;
use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Filament\Resources\WorkTasks\WorkTaskResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Maatwebsite\Excel\Facades\Excel;

class ListWorkTasks extends ListRecords
{
    use ShowsFilterColumns;

    protected static string $resource = WorkTaskResource::class;

    /**
     * Aktivni filter statusa privremeno prikazuje pripadajuće kolone.
     * Za zatvorene zadatke prikazuje se i datum zatvaranja.
     */
    protected function getFilterRequiredColumns(): array
    {
        return match (data_get($this->getTableFilterState('status'), 'value')) {
            'open' => ['is_done'],
            'closed' => ['is_done', 'completed_at'],
            default => [],
        };
    }

    public function mount(): void
    {
        parent::mount();

        $status = request()->query('status');

        if ($status === 'open') {
            $this->tableFilters['status']['value'] = 'open';
            if (isset($this->table)) {
                $this->getTable()->flushCachedVisibleColumns();
            }

            return;
        }

        if ($status === 'closed') {
            $this->tableFilters['status']['value'] = 'closed';
            if (isset($this->table)) {
                $this->getTable()->flushCachedVisibleColumns();
            }

            return;
        }

        unset($this->tableFilters['status']);
        if (isset($this->table)) {
            $this->getTable()->flushCachedVisibleColumns();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Novi radni zadatak')
                ->icon('heroicon-o-plus')
                ->visible(
                    fn (): bool =>
                        WorkTaskResource::canCreate()
                ),

           Action::make('exportExcel')
            ->label('Izvoz u Excel')
            ->icon('heroicon-o-document-arrow-down')
            ->color('success')
            ->action(function () {
                $taskIds = $this
                    ->getFilteredSortedTableQuery()
                    ->pluck('work_tasks.id')
                    ->toArray();

                return Excel::download(
                    new WorkTasksExport($taskIds),
                    'radni-zadaci-' . now()->format('Y-m-d') . '.xlsx'
                );
            }),
        ];
    }
}