<?php

namespace App\Http\Controllers;

use App\Models\LegalAcceptance;
use App\Models\LegalConsentWithdrawal;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LegalAcceptanceController extends Controller
{
    public function show()
    {
        return view('legal.accept', [
            'termsVersion' => config('legal.terms_version'),
            'privacyVersion' => config('legal.privacy_version'),
            'cookiesVersion' => config('legal.cookies_version'),
            'dpaVersion' => config('legal.dpa_version'),
            'securityVersion' => config('legal.security_version'),
            'retentionVersion' => config('legal.retention_version'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'accepted_terms' => ['required', 'accepted'],
            'accepted_privacy' => ['required', 'accepted'],
            'accepted_cookies' => ['required', 'accepted'],
            'accepted_dpa' => ['required', 'accepted'],
            'accepted_security' => ['required', 'accepted'],
            'accepted_retention' => ['required', 'accepted'],
            'newsletter_opt_in' => ['nullable', 'boolean'],
        ]);

        $user = $request->user();
        $now = now();

        DB::transaction(
            function () use (
                $user,
                $now,
                $data,
                $request
            ): void {
                $user->forceFill([
                    'accepted_terms_at' => $now,
                    'accepted_privacy_at' => $now,
                    'cookies_accepted_at' => $now,
                    'dpa_accepted_at' => $now,
                    'security_accepted_at' => $now,
                    'retention_accepted_at' => $now,

                    'terms_version' =>
                        config('legal.terms_version'),

                    'privacy_version' =>
                        config('legal.privacy_version'),

                    'cookies_version' =>
                        config('legal.cookies_version'),

                    'dpa_version' =>
                        config('legal.dpa_version'),

                    'security_version' =>
                        config('legal.security_version'),

                    'retention_version' =>
                        config('legal.retention_version'),

                    'newsletter_opt_in' =>
                        (bool) (
                            $data['newsletter_opt_in']
                            ?? false
                        ),

                    'legal_consent_withdrawn_at' => null,
                    'legal_consent_withdrawn_reason' => null,
                ])->save();

                LegalAcceptance::create([
                    'user_id' => $user->id,
                    'user_name' => $user->name,
                    'user_email' => $user->email,
                    'organization_name' =>
                        $user->organization_name,

                    'terms_version' =>
                        config('legal.terms_version'),

                    'privacy_version' =>
                        config('legal.privacy_version'),

                    'cookies_version' =>
                        config('legal.cookies_version'),

                    'dpa_version' =>
                        config('legal.dpa_version'),

                    'security_version' =>
                        config('legal.security_version'),

                    'retention_version' =>
                        config('legal.retention_version'),

                    'accepted_documents' => [
                        'terms',
                        'privacy',
                        'cookies',
                        'dpa',
                        'security',
                        'retention',
                    ],

                    'newsletter_opt_in' =>
                        (bool) (
                            $data['newsletter_opt_in']
                            ?? false
                        ),

                    'accepted_at' => $now,

                    'ip_address' =>
                        $request->ip(),

                    'user_agent' =>
                        mb_substr(
                            (string) $request->userAgent(),
                            0,
                            4000
                        ),
                ]);
            }
        );
        return redirect()->route('filament.admin.pages.dashboard');
    }

    public function withdraw(Request $request)
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $withdrawn = DB::transaction(
            function () use ($request, $data): bool {
                $user = User::query()
                    ->lockForUpdate()
                    ->findOrFail($request->user()->id);

                /*
                * Ne stvaramo dupli audit događaj ako je
                * privola već trenutačno povučena.
                */
                if ($user->legal_consent_withdrawn_at) {
                    return false;
                }

                $latestAcceptance = LegalAcceptance::query()
                    ->where('user_id', $user->id)
                    ->latest('accepted_at')
                    ->latest('id')
                    ->first();

                $now = now();

                LegalConsentWithdrawal::create([
                    'user_id' => $user->id,

                    'legal_acceptance_id' =>
                        $latestAcceptance?->id,

                    'user_name' => $user->name,
                    'user_email' => $user->email,
                    'organization_name' =>
                        $user->organization_name,

                    'terms_version' =>
                        $user->terms_version,

                    'privacy_version' =>
                        $user->privacy_version,

                    'cookies_version' =>
                        $user->cookies_version,

                    'dpa_version' =>
                        $user->dpa_version,

                    'security_version' =>
                        $user->security_version,

                    'retention_version' =>
                        $user->retention_version,

                    'reason' =>
                        $data['reason'] ?? null,

                    'withdrawn_at' => $now,

                    'ip_address' =>
                        $request->ip(),

                    'user_agent' =>
                        mb_substr(
                            (string) $request->userAgent(),
                            0,
                            4000
                        ),
                ]);

                $user->forceFill([
                    'legal_consent_withdrawn_at' => $now,
                    'legal_consent_withdrawn_reason' =>
                        $data['reason'] ?? null,

                    /*
                    * Povlačenje pravnog prihvaćanja ne smije
                    * ostaviti marketinški newsletter aktivnim.
                    */
                    'newsletter_opt_in' => false,
                ])->save();

                return true;
            }
        );

        return back()->with(
            'status',
            $withdrawn
                ? 'Privola je povučena.'
                : 'Privola je već bila povučena.'
        );
    }
}