<?php

namespace App\Http\Controllers;

use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

class EmailTwoFactorController extends Controller
{
    public function verify(Request $request)
    {
        $user =
            Filament::auth()->user()
            ?? auth()->user();

        abort_unless(
            $user
            && $this->requiresTwoFactor(
                $user
            ),
            403
        );

        if (
            ! $request->session()->get(
                'email_2fa_code_sent'
            )
        ) {
            $this->sendCode($user);

            $request->session()->put(
                'email_2fa_code_sent',
                true
            );
        }

        return view(
            'auth.email-2fa-verify'
        );
    }

    public function confirm(Request $request)
    {
        $request->validate([
            'code' => [
                'required',
                'digits:6',
            ],
        ]);

        $user =
            Filament::auth()->user()
            ?? auth()->user();

        abort_unless(
            $user
            && $this->requiresTwoFactor(
                $user
            ),
            403
        );

        if (
            ! $user->email_2fa_code_hash
            || ! $user->email_2fa_expires_at
            || now()->greaterThan(
                $user->email_2fa_expires_at
            )
        ) {
            return back()
                ->withErrors([
                    'code' =>
                        'Kod je istekao. Zatražite novi kod.',
                ]);
        }

        if (
            ! Hash::check(
                $request->code,
                $user->email_2fa_code_hash
            )
        ) {
            $failedAttempts =
                (int) $request->session()->get(
                    'email_2fa_failed_attempts',
                    0
                ) + 1;

            $request->session()->put(
                'email_2fa_failed_attempts',
                $failedAttempts
            );

            if ($failedAttempts >= 5) {
                $user->forceFill([
                    'email_2fa_code_hash' => null,
                    'email_2fa_expires_at' => null,
                ])->save();

                $request->session()->forget([
                    'email_2fa_code_sent',
                    'email_2fa_failed_attempts',
                ]);

                return back()
                    ->withErrors([
                        'code' =>
                            'Previše neuspjelih pokušaja. Zatražite novi sigurnosni kod.',
                    ]);
            }

            return back()
                ->withErrors([
                    'code' =>
                        'Kod nije ispravan.',
                ]);
        }

        $user->forceFill([
            'email_2fa_code_hash' =>
                null,

            'email_2fa_expires_at' =>
                null,

            'email_2fa_verified_at' =>
                now(),
        ])->save();

        $request->session()->put(
            'email_2fa_user_id',
            (int) $user->id
        );

        $request->session()->forget([
            'email_2fa_code_sent',
            'email_2fa_failed_attempts',
        ]);

        return redirect()->route('filament.admin.pages.dashboard');
    }

    public function resend(Request $request)
    {
        $user =
            Filament::auth()->user()
            ?? auth()->user();

        abort_unless(
            $user
            && $this->requiresTwoFactor(
                $user
            ),
            403
        );

        $this->sendCode($user);

        $request->session()->forget(
            'email_2fa_failed_attempts'
        );

        $request->session()->put(
            'email_2fa_code_sent',
            true
        );

        return back()
            ->with(
                'status',
                'Novi sigurnosni kod je poslan na vaš e-mail.'
            );
    }

    private function requiresTwoFactor(
        $user
    ): bool {
        return (
            method_exists(
                $user,
                'isSuperAdmin'
            )
            && $user->isSuperAdmin()
        )
            || (bool)
                $user->email_2fa_enabled;
    }

    private function sendCode($user): void
    {
        $code =
            (string) random_int(
                100000,
                999999
            );

        $user->forceFill([
            'email_2fa_code_hash' =>
                Hash::make($code),

            'email_2fa_expires_at' =>
                now()->addMinutes(10),
        ])->save();

        Mail::raw(
            "Vaš sigurnosni kod za prijavu u ZNR LIDER je: {$code}\n\n"
            . "Kod vrijedi 10 minuta.\n\n"
            . "Ako niste pokušali prijavu, odmah promijenite lozinku.",
            function ($message) use ($user) {
                $message
                    ->to($user->email)
                    ->subject(
                        'ZNR LIDER - sigurnosni kod za prijavu'
                    );
            }
        );
    }
}