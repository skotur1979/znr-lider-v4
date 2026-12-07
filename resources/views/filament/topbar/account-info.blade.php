@php
    $user = \Filament\Facades\Filament::auth()->user();
@endphp

@if ($user instanceof \App\Models\User)
    @php
        $isSuperAdmin = $user->isSuperAdmin();

        $roleLabel = match (true) {
            $isSuperAdmin => 'Superadministrator',
            $user->isOrgAdmin() => 'Glavni korisnik',
            $user->isOrgUser() => 'Korisnik organizacije',
            default => null,
        };

        $organizationName = '';

        if ($roleLabel !== null && ! $isSuperAdmin) {
            $owner = $user->owner();

            if ($owner->isOrgAdmin()) {
                $organizationName = trim((string) $owner->organization_name);
            }

            if ($organizationName === '') {
                $organizationName = 'Organizacija bez naziva';
            }
        }
    @endphp

    @if ($roleLabel !== null)
        <div style="min-width: 0; max-width: min(24rem, 40vw); text-align: right; font-size: 0.75rem; line-height: 1.2;">
            @if ($organizationName !== '')
                <div
                    title="{{ $organizationName }}"
                    style="overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-weight: 600;"
                >
                    {{ $organizationName }}
                </div>
            @endif

            <div style="display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 0.125rem 0.375rem;">
                <span
                    title="{{ $user->name }}"
                    style="min-width: 0; max-width: 100%; overflow: hidden; white-space: nowrap; text-overflow: ellipsis;"
                >
                    {{ $user->name }}
                </span>
                <span style="opacity: 0.8;">{{ $roleLabel }}</span>
            </div>
        </div>
    @endif
@endif