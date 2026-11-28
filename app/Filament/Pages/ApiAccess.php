<?php

namespace App\Filament\Pages;

use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

class ApiAccess extends Page
{
    protected static ?string $title = 'API pristup';

    protected static ?string $navigationLabel = 'API pristup';

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-key';

    protected static string | \UnitEnum | null $navigationGroup = 'Administracija';

    protected static ?int $navigationSort = 95;

    protected static ?string $slug = 'api-pristup';

    protected string $view = 'filament.pages.api-access';

    private const TOKEN_PREFIX = 'ZNR API v1 - ';

    private const MAX_ACTIVE_TOKENS = 5;

    public string $tokenName = '';

    public int $expiresInDays = 90;

    #[Locked]
    public ?string $issuedToken = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && $user->isOrgAdmin()
            && ! $user->isSuperAdmin()
            && $user->canAccessApplication();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    private function authorizedUser(): User
    {
        abort_unless(static::canAccess(), 403);

        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function managedTokensQuery(User $user): MorphMany
    {
        return $user->tokens()
            ->where('name', 'like', self::TOKEN_PREFIX . '%');
    }

    /**
     * Only the logged-in organization's own,
     * unexpired tokens are displayed.
     */
    public function activeTokens(): Collection
    {
        $user = $this->authorizedUser();

        return $this->managedTokensQuery($user)
            ->where(function ($query): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->orderByDesc('id')
            ->get([
                'id',
                'name',
                'created_at',
                'last_used_at',
                'expires_at',
            ]);
    }

    public function createToken(): void
    {
        $user = $this->authorizedUser();

        $this->issuedToken = null;

        $validated = $this->validate([
            'tokenName' => [
                'required',
                'string',
                'min:3',
                'max:80',
            ],
            'expiresInDays' => [
                'required',
                'integer',
                Rule::in([7, 30, 90, 180, 365]),
            ],
        ]);

        $name = trim($validated['tokenName']);

        if (mb_strlen($name) < 3) {
            $this->addError(
                'tokenName',
                'Naziv mora imati najmanje 3 znaka.'
            );

            return;
        }

        $activeCount = $this->managedTokensQuery($user)
            ->where(function ($query): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->count();

        if ($activeCount >= self::MAX_ACTIVE_TOKENS) {
            Notification::make()
                ->title(
                    'Dosegnuto ograničenje od 5 aktivnih API tokena.'
                )
                ->danger()
                ->send();

            return;
        }

        $newToken = $user->createToken(
            self::TOKEN_PREFIX . $name,
            ['api:read'],
            now()->addDays(
                (int) $validated['expiresInDays']
            )
        );

        /*
         * Sanctum sprema hash tokena u bazu.
         * Original prikazujemo samo nakon izrade.
         */
        $this->issuedToken = $newToken->plainTextToken;

        $this->tokenName = '';
        $this->expiresInDays = 90;

        Notification::make()
            ->title(
                'API token izrađen. Kopirajte ga sada.'
            )
            ->success()
            ->send();
    }

    public function revokeToken(int $tokenId): void
    {
        $user = $this->authorizedUser();

        $token = $this->managedTokensQuery($user)
            ->whereKey($tokenId)
            ->firstOrFail();

        $token->delete();

        $this->issuedToken = null;

        Notification::make()
            ->title('API token je opozvan.')
            ->success()
            ->send();
    }

    public function clearIssuedToken(): void
    {
        $this->authorizedUser();

        $this->issuedToken = null;
    }
}
