<?php

namespace App\Filament\Resources\Concerns;

use Filament\Support\Components\Attributes\Unexposed;

/**
 * Privremeni prikaz kolona koje odgovaraju aktivnim filterima.
 * Uključuje se samo u pregledanim ListRecords stranicama.
 */
trait ShowsFilterColumns
{
    /**
     * Svaki modul izričito određuje koje kolone pripadaju njegovim filterima.
     *
     * @return array<int, string>
     */
    abstract protected function getFilterRequiredColumns(): array;

    #[Unexposed]
    public function isTableColumnToggledHidden(string $name): bool
    {
        if (in_array($name, $this->getFilterRequiredColumns(), true)) {
            return false;
        }

        return parent::isTableColumnToggledHidden($name);
    }

    protected function handleTableFilterUpdates(): void
    {
        parent::handleTableFilterUpdates();

        $this->getTable()->flushCachedVisibleColumns();
    }

    /**
     * Koristi primijenjeno stanje filtera, a ne nepotvrđeni odabir.
     */
    protected function hasColumnVisibilityFilterValue(string $name): bool
    {
        return filled(
            data_get($this->getTableFilterState($name), 'value')
        );
    }

    protected function hasColumnVisibilityToggleFilter(string $name): bool
    {
        return filter_var(
            data_get($this->getTableFilterState($name), 'isActive', false),
            FILTER_VALIDATE_BOOLEAN
        );
    }
}
