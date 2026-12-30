<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

use App\Http\Controllers\TestAttemptController;
use App\Http\Controllers\ZnrGeneralReportController;
use App\Http\Controllers\LegalAcceptanceController;
use App\Http\Controllers\LegalDocumentPdfController;
use App\Http\Controllers\UserPrivacyController;
use App\Http\Controllers\AccountDeletionController;
use App\Http\Controllers\EmailTwoFactorController;
use App\Http\Controllers\PublicQr\MachineQrController;
use App\Http\Controllers\MachineQrAdminController;
use App\Http\Controllers\FireQrAdminController;
use App\Http\Controllers\PublicQr\FireQrController;
use App\Http\Controllers\ObservationQrAdminController;
use App\Http\Controllers\PublicQr\ObservationQrController;
use App\Http\Controllers\RiskAssessmentQrAdminController;
use App\Http\Controllers\PublicQr\RiskAssessmentQrController;
use App\Http\Controllers\DocumentationQrAdminController;
use App\Http\Controllers\PublicQr\DocumentationQrController;
use App\Http\Controllers\MiscellaneousQrAdminController;
use App\Http\Controllers\PublicQr\MiscellaneousQrController;
use App\Http\Controllers\PPEEquipmentQrAdminController;
use App\Http\Controllers\PublicQr\PPEEquipmentQrController;
use App\Http\Controllers\LearningMaterialQrAdminController;
use App\Http\Controllers\PublicQr\LearningMaterialQrController;
use App\Http\Controllers\FirstAidKitQrAdminController;
use App\Http\Controllers\PublicQr\FirstAidKitQrController;
use App\Http\Controllers\ChemicalQrAdminController;
use App\Http\Controllers\PublicQr\ChemicalQrController;
use App\Http\Controllers\QrProblemReportController;

/*
 |--------------------------------------------------------------------------
 | POCETNA STRANICA - ZNR LIDER
 |--------------------------------------------------------------------------
 |
 | Neprijavljeni korisnik vidi postojeci Filament Login.
 | Prijavljeni korisnik prelazi na dashboard.
 |
 */
Route::get(
    '/',
    \App\Filament\Pages\Auth\Login::class
)
    ->middleware([
        \Filament\Http\Middleware\SetUpPanel::class . ':admin',
        \Filament\Http\Middleware\AuthenticateSession::class,
        \Filament\Http\Middleware\DisableBladeIconComponents::class,
        \Filament\Http\Middleware\DispatchServingFilamentEvent::class,
        \App\Http\Middleware\RedirectAuthenticatedRoot::class,
    ])
    ->name('filament.admin.home');

/*
|--------------------------------------------------------------------------
| JAVNE QR RUTE
|--------------------------------------------------------------------------
|
| Ove rute MORAJU ostati izvan auth middlewarea.
|
| Radnik, posjetitelj ili druga osoba mora moći skenirati QR kod
| i otvoriti podatke o konkretnoj radnoj opremi bez prijave
| u ZNR LIDER.
|
*/

Route::prefix('qr')
    ->middleware('throttle:120,1')
    ->group(function () {

        Route::get(
            '/machine/{token}',
            [
                MachineQrController::class,
                'show',
            ]
        )
            ->where(
                'token',
                '[A-Za-z0-9]{64}'
            )
            ->name(
                'public.machine.show'
            );

        Route::get(
            '/machine/{token}/qr.svg',
            [
                MachineQrController::class,
                'svg',
            ]
        )
            ->where(
                'token',
                '[A-Za-z0-9]{64}'
            )
            ->name(
                'public.machine.svg'
            );

        Route::get(
            '/machine/{token}/attachment/{index}',
            [
                MachineQrController::class,
                'attachment',
            ]
        )
            ->where(
                'token',
                '[A-Za-z0-9]{64}'
            )
            ->whereNumber('index')
            ->name(
                'public.machine.attachment'
            );
    });
    
    Route::get(
        '/fire/{token}',
        [
            FireQrController::class,
            'show',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->name(
            'public.fire.show'
        );

    Route::get(
        '/fire/{token}/qr.svg',
        [
            FireQrController::class,
            'svg',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->name(
            'public.fire.svg'
        );

    Route::get(
        '/fire/{token}/attachment/{index}',
        [
            FireQrController::class,
            'attachment',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->whereNumber('index')
        ->name(
            'public.fire.attachment'
        );
    Route::get(
        '/qr/observation/{token}',
        [
            ObservationQrController::class,
            'show',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->name(
            'public.observation.show'
        );


    Route::post(
        '/qr/observation/{token}',
        [
            ObservationQrController::class,
            'store',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->middleware(
            'throttle:10,10'
        )
        ->name(
            'public.observation.store'
        );


    Route::get(
        '/qr/observation/{token}/success',
        [
            ObservationQrController::class,
            'success',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->name(
            'public.observation.success'
        );

    /*
    |--------------------------------------------------------------------------
    | QR - PROCJENE RIZIKA / DOKUMENTACIJA / OSTALA ISPITIVANJA
    |--------------------------------------------------------------------------
    |
    | Ove rute su JAVNE i moraju ostati izvan auth middlewarea.
    |
    */

    Route::get(
        '/qr/risk-assessment/{token}',
        [
            RiskAssessmentQrController::class,
            'show',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->name(
            'public.risk-assessment.show'
        );

    Route::get(
        '/qr/risk-assessment/{token}/attachment/{index}',
        [
            RiskAssessmentQrController::class,
            'attachment',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->whereNumber('index')
        ->name(
            'public.risk-assessment.attachment'
        );

    Route::get(
        '/qr/documentation/{token}',
        [
            DocumentationQrController::class,
            'show',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->name(
            'public.documentation.show'
        );

    Route::get(
        '/qr/documentation/{token}/attachment/{index}',
        [
            DocumentationQrController::class,
            'attachment',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->whereNumber('index')
        ->name(
            'public.documentation.attachment'
        );

    Route::get(
        '/qr/miscellaneous/{token}',
        [
            MiscellaneousQrController::class,
            'show',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->name(
            'public.miscellaneous.show'
        );

    Route::get(
        '/qr/miscellaneous/{token}/attachment/{index}',
        [
            MiscellaneousQrController::class,
            'attachment',
        ]
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->whereNumber('index')
        ->name(
            'public.miscellaneous.attachment'
        );

        Route::get(
            '/qr/ppe-equipment/{token}',
            [
                PPEEquipmentQrController::class,
                'show',
            ]
        )
            ->name(
                'public.ppe-equipment.show'
            );

        Route::get(
            '/qr/ppe-equipment/{token}/attachment/{index}',
            [
                PPEEquipmentQrController::class,
                'attachment',
            ]
        )
            ->whereNumber('index')
            ->name(
                'public.ppe-equipment.attachment'
            );
            Route::get(
        '/qr/learning-material/{token}',
        [
            LearningMaterialQrController::class,
            'show',
        ]
    )
        ->name(
            'public.learning-material.show'
        );

    Route::get(
        '/qr/learning-material/{token}/attachment/{index}',
        [
            LearningMaterialQrController::class,
            'attachment',
        ]
    )
        ->whereNumber('index')
        ->name(
            'public.learning-material.attachment'
        );

    Route::get(
        '/qr/first-aid-kit/{token}',
        [
            FirstAidKitQrController::class,
            'show',
        ]
    )
        ->name(
            'public.first-aid-kit.show'
        );

    Route::get(
        '/qr/chemical/{token}',
        [
            ChemicalQrController::class,
            'show',
        ]
    )
        ->name(
            'public.chemical.show'
        );

    Route::get(
        '/qr/chemical/{token}/attachment/{index}',
        [
            ChemicalQrController::class,
            'attachment',
        ]
    )
        ->whereNumber('index')
        ->name(
            'public.chemical.attachment'
        );

    Route::get(
        '/qr/report-problem/{token}',
        QrProblemReportController::class
    )
        ->where(
            'token',
            '[A-Za-z0-9]{64}'
        )
        ->middleware(
            'throttle:30,1'
        )
        ->name(
            'qr.problem-report'
        );

/*
|--------------------------------------------------------------------------
| AUTENTIFICIRANE RUTE
|--------------------------------------------------------------------------
*/

    Route::middleware([
        'auth',
        'app.access',
        'session.timeout',
        'superadmin.email2fa',
        'legal.accepted',
    ])->group(function () {

    /*
    |--------------------------------------------------------------------------
    | ZAPAŽANJA - SIGURAN PRIKAZ FOTOGRAFIJA
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/secure/observations/{observation}/photo',
        \App\Http\Controllers\ObservationPhotoController::class
    )
        ->whereNumber('observation')
        ->name('observations.photos.show');
    Route::get(
        '/secure/inspection-findings/{finding}/photo-preview',
        \App\Http\Controllers\InspectionFindingPhotoPreviewController::class
    )
        ->middleware('auth')
        ->name('inspections.findings.photo.preview');

    /*
    |--------------------------------------------------------------------------
    | Testovi
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/test-attempts/{attempt}',
        [TestAttemptController::class, 'show']
    )->name('test-attempts.show');

    Route::get(
        '/test-attempts/{attempt}/pdf',
        [TestAttemptController::class, 'downloadPdf']
    )->name('test-attempts.download');


    /*
    |--------------------------------------------------------------------------
    | ZNR General Report
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/znr-general-report/pdf',
        [ZnrGeneralReportController::class, 'pdf']
    )->name('znr.general-report.pdf');

    /*
    |--------------------------------------------------------------------------
    | EMAIL 2FA za Super Admina
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/email-2fa/verify',
        [EmailTwoFactorController::class, 'verify']
    )->name('email-2fa.verify');

    Route::post(
        '/email-2fa/confirm',
        [EmailTwoFactorController::class, 'confirm']
    )
        ->middleware('throttle:5,1')
        ->name('email-2fa.confirm');

    Route::post(
        '/email-2fa/resend',
        [EmailTwoFactorController::class, 'resend']
    )
        ->middleware('throttle:3,10')
        ->name('email-2fa.resend');


    /*
    |--------------------------------------------------------------------------
    | GDPR / Pravni dokumenti
    |--------------------------------------------------------------------------
    */

    Route::view(
        '/pravila-privatnosti',
        'legal.privacy'
    )->name('legal.privacy');

    Route::view(
        '/uvjeti-koristenja',
        'legal.terms'
    )->name('legal.terms');

    Route::view(
        '/politika-kolacica',
        'legal.cookies'
    )->name('legal.cookies');

    Route::get(
        '/pravila-privatnosti/pdf',
        [LegalDocumentPdfController::class, 'privacy']
    )->name('legal.privacy.pdf');

    Route::get(
        '/uvjeti-koristenja/pdf',
        [LegalDocumentPdfController::class, 'terms']
    )->name('legal.terms.pdf');


    /*
    |--------------------------------------------------------------------------
    | Prihvaćanje / ponovno prihvaćanje uvjeta
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/prihvacanje-uvjeta',
        [LegalAcceptanceController::class, 'show']
    )->name('legal.accept');

    Route::post(
        '/prihvacanje-uvjeta',
        [LegalAcceptanceController::class, 'store']
    )->name('legal.accept.store');


    /*
    |--------------------------------------------------------------------------
    | GDPR korisničke radnje
    |--------------------------------------------------------------------------
    */

    Route::post(
        '/gdpr/povlacenje-privole',
        [LegalAcceptanceController::class, 'withdraw']
    )->name('legal.withdraw');

    Route::get(
        '/moji-podaci/export',
        [UserPrivacyController::class, 'export']
    )->name('user.privacy.export');

    Route::post(
        '/moj-racun/zahtjev-brisanje',
        [AccountDeletionController::class, 'requestDeletion']
    )->name('account.deletion.request');

    Route::view(
        '/ugovor-o-obradi-podataka',
        'legal.dpa'
    )->name('legal.dpa');

    Route::view(
        '/politika-sigurnosti',
        'legal.security'
    )->name('legal.security');

    Route::view(
        '/politika-zadrzavanja-podataka',
        'legal.retention'
    )->name('legal.retention');

    Route::view(
        '/cesto-postavljana-pitanja',
        'legal.faq'
    )->name('legal.faq');

    Route::get(
        '/politika-kolacica/pdf',
        [LegalDocumentPdfController::class, 'cookies']
    )->name('legal.cookies.pdf');


    /*
    |--------------------------------------------------------------------------
    | QR KODOVI - ADMINISTRACIJA RADNE OPREME
    |--------------------------------------------------------------------------
    |
    | Ove rute zahtijevaju prijavljenog korisnika.
    |
    | Sam controller dodatno provjerava:
    | - organizaciju
    | - tenant ownership
    | - module permissions
    |
    */

    Route::prefix('machine-qr')
        ->group(function () {

            Route::get(
                '/{machine}',
                [
                    MachineQrAdminController::class,
                    'show',
                ]
            )
                ->name(
                    'machine.qr.admin'
                );

            Route::post(
                '/{machine}/regenerate',
                [
                    MachineQrAdminController::class,
                    'regenerate',
                ]
            )
                ->name(
                    'machine.qr.regenerate'
                );

            Route::post(
                '/{machine}/deactivate',
                [
                    MachineQrAdminController::class,
                    'deactivate',
                ]
            )
                ->name(
                    'machine.qr.deactivate'
                );

            Route::post(
                '/{machine}/activate',
                [
                    MachineQrAdminController::class,
                    'activate',
                ]
            )
                ->name(
                    'machine.qr.activate'
                );
            Route::get(
                '/{machine}/download-pdf',
                [
                    MachineQrAdminController::class,
                    'downloadPdf',
                ]
            )
                ->name(
                    'machine.qr.download.pdf'
                );
        });

    Route::prefix('fire-qr')
        ->group(function () {

            Route::get(
                '/{fire}',
                [
                    FireQrAdminController::class,
                    'show',
                ]
            )
                ->name(
                    'fire.qr.admin'
                );

            Route::get(
                '/{fire}/download-pdf',
                [
                    FireQrAdminController::class,
                    'downloadPdf',
                ]
            )
                ->name(
                    'fire.qr.download.pdf'
                );

            Route::post(
                '/{fire}/regenerate',
                [
                    FireQrAdminController::class,
                    'regenerate',
                ]
            )
                ->name(
                    'fire.qr.regenerate'
                );

            Route::post(
                '/{fire}/deactivate',
                [
                    FireQrAdminController::class,
                    'deactivate',
                ]
            )
                ->name(
                    'fire.qr.deactivate'
                );

            Route::post(
                '/{fire}/activate',
                [
                    FireQrAdminController::class,
                    'activate',
                ]
            )
                ->name(
                    'fire.qr.activate'
                );

            Route::post(
                '/{fire}/regular-inspection',
                [
                    FireQrAdminController::class,
                    'regularInspection',
                ]
            )
                ->name(
                    'fire.qr.regular-inspection'
                );
        });

            Route::prefix(
        'observation-qr'
    )
        ->group(function () {

            Route::get(
                '/',
                [
                    ObservationQrAdminController::class,
                    'show',
                ]
            )
                ->name(
                    'observation.qr.admin'
                );

            Route::get(
                '/download-pdf',
                [
                    ObservationQrAdminController::class,
                    'downloadPdf',
                ]
            )
                ->name(
                    'observation.qr.download.pdf'
                );

            Route::post(
                '/regenerate',
                [
                    ObservationQrAdminController::class,
                    'regenerate',
                ]
            )
                ->name(
                    'observation.qr.regenerate'
                );

            Route::post(
                '/deactivate',
                [
                    ObservationQrAdminController::class,
                    'deactivate',
                ]
            )
                ->name(
                    'observation.qr.deactivate'
                );

            Route::post(
                '/activate',
                [
                    ObservationQrAdminController::class,
                    'activate',
                ]
            )
                ->name(
                    'observation.qr.activate'
                );
        });

    /*
    |--------------------------------------------------------------------------
    | QR KODOVI - PROCJENE RIZIKA
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/risk-assessment-qr/{riskAssessment}',
        [
            RiskAssessmentQrAdminController::class,
            'show',
        ]
    )->name(
        'risk-assessment.qr.admin'
    );

    Route::post(
        '/risk-assessment-qr/{riskAssessment}/regenerate',
        [
            RiskAssessmentQrAdminController::class,
            'regenerate',
        ]
    )->name(
        'risk-assessment.qr.regenerate'
    );

    Route::post(
        '/risk-assessment-qr/{riskAssessment}/deactivate',
        [
            RiskAssessmentQrAdminController::class,
            'deactivate',
        ]
    )->name(
        'risk-assessment.qr.deactivate'
    );

    Route::post(
        '/risk-assessment-qr/{riskAssessment}/activate',
        [
            RiskAssessmentQrAdminController::class,
            'activate',
        ]
    )->name(
        'risk-assessment.qr.activate'
    );

    Route::get(
        '/risk-assessment-qr/{riskAssessment}/download/pdf',
        [
            RiskAssessmentQrAdminController::class,
            'downloadPdf',
        ]
    )->name(
        'risk-assessment.qr.download.pdf'
    );


    /*
    |--------------------------------------------------------------------------
    | QR KODOVI - DOKUMENTACIJA
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/documentation-qr/{documentationItem}',
        [
            DocumentationQrAdminController::class,
            'show',
        ]
    )->name(
        'documentation.qr.admin'
    );

    Route::post(
        '/documentation-qr/{documentationItem}/regenerate',
        [
            DocumentationQrAdminController::class,
            'regenerate',
        ]
    )->name(
        'documentation.qr.regenerate'
    );

    Route::post(
        '/documentation-qr/{documentationItem}/deactivate',
        [
            DocumentationQrAdminController::class,
            'deactivate',
        ]
    )->name(
        'documentation.qr.deactivate'
    );

    Route::post(
        '/documentation-qr/{documentationItem}/activate',
        [
            DocumentationQrAdminController::class,
            'activate',
        ]
    )->name(
        'documentation.qr.activate'
    );

    Route::get(
        '/documentation-qr/{documentationItem}/pdf',
        [
            DocumentationQrAdminController::class,
            'downloadPdf',
        ]
    )->name(
        'documentation.qr.download.pdf'
    );


    /*
    |--------------------------------------------------------------------------
    | QR KODOVI - OSTALA ISPITIVANJA
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/miscellaneous-qr/{miscellaneous}',
        [
            MiscellaneousQrAdminController::class,
            'show',
        ]
    )->name(
        'miscellaneous.qr.admin'
    );

    Route::post(
        '/miscellaneous-qr/{miscellaneous}/regenerate',
        [
            MiscellaneousQrAdminController::class,
            'regenerate',
        ]
    )->name(
        'miscellaneous.qr.regenerate'
    );

    Route::post(
        '/miscellaneous-qr/{miscellaneous}/deactivate',
        [
            MiscellaneousQrAdminController::class,
            'deactivate',
        ]
    )->name(
        'miscellaneous.qr.deactivate'
    );

    Route::post(
        '/miscellaneous-qr/{miscellaneous}/activate',
        [
            MiscellaneousQrAdminController::class,
            'activate',
        ]
    )->name(
        'miscellaneous.qr.activate'
    );

    Route::get(
        '/miscellaneous-qr/{miscellaneous}/pdf',
        [
            MiscellaneousQrAdminController::class,
            'downloadPdf',
        ]
    )->name(
        'miscellaneous.qr.download.pdf'
    );

    /*
    |--------------------------------------------------------------------------
    | QR KODOVI - OZO REGISTAR
    |--------------------------------------------------------------------------
    */

    Route::get(
    '/ppe-equipment-qr/{ppeEquipment}',
    [
        PPEEquipmentQrAdminController::class,
        'show',
    ]
)
    ->name(
        'ppe-equipment.qr.admin'
    );

    Route::post(
        '/ppe-equipment-qr/{ppeEquipment}/regenerate',
        [
            PPEEquipmentQrAdminController::class,
            'regenerate',
        ]
    )
        ->name(
            'ppe-equipment.qr.regenerate'
        );

    Route::post(
        '/ppe-equipment-qr/{ppeEquipment}/deactivate',
        [
            PPEEquipmentQrAdminController::class,
            'deactivate',
        ]
    )
        ->name(
            'ppe-equipment.qr.deactivate'
        );

    Route::post(
        '/ppe-equipment-qr/{ppeEquipment}/activate',
        [
            PPEEquipmentQrAdminController::class,
            'activate',
        ]
    )
        ->name(
            'ppe-equipment.qr.activate'
        );

    Route::get(
        '/ppe-equipment-qr/{ppeEquipment}/pdf',
        [
            PPEEquipmentQrAdminController::class,
            'downloadPdf',
        ]
    )
        ->name(
            'ppe-equipment.qr.download.pdf'
        );
        /*
    |--------------------------------------------------------------------------
    | QR KODOVI - LEARNING MATERIJALI
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/learning-material-qr/{learningMaterial}',
        [
            LearningMaterialQrAdminController::class,
            'show',
        ]
    )
        ->name(
            'learning-material.qr.admin'
        );

    Route::post(
        '/learning-material-qr/{learningMaterial}/regenerate',
        [
            LearningMaterialQrAdminController::class,
            'regenerate',
        ]
    )
        ->name(
            'learning-material.qr.regenerate'
        );

    Route::post(
        '/learning-material-qr/{learningMaterial}/deactivate',
        [
            LearningMaterialQrAdminController::class,
            'deactivate',
        ]
    )
        ->name(
            'learning-material.qr.deactivate'
        );

    Route::post(
        '/learning-material-qr/{learningMaterial}/activate',
        [
            LearningMaterialQrAdminController::class,
            'activate',
        ]
    )
        ->name(
            'learning-material.qr.activate'
        );

    Route::get(
        '/learning-material-qr/{learningMaterial}/pdf',
        [
            LearningMaterialQrAdminController::class,
            'downloadPdf',
        ]
    )
        ->name(
            'learning-material.qr.download.pdf'
        );

        Route::get(
    '/first-aid-kit-qr/{firstAidKit}',
    [
        FirstAidKitQrAdminController::class,
        'show',
    ]
)
    ->name(
        'first-aid-kit.qr.admin'
    );

    Route::post(
        '/first-aid-kit-qr/{firstAidKit}/regenerate',
        [
            FirstAidKitQrAdminController::class,
            'regenerate',
        ]
    )
        ->name(
            'first-aid-kit.qr.regenerate'
        );

    Route::post(
        '/first-aid-kit-qr/{firstAidKit}/deactivate',
        [
            FirstAidKitQrAdminController::class,
            'deactivate',
        ]
    )
        ->name(
            'first-aid-kit.qr.deactivate'
        );

    Route::post(
        '/first-aid-kit-qr/{firstAidKit}/activate',
        [
            FirstAidKitQrAdminController::class,
            'activate',
        ]
    )
        ->name(
            'first-aid-kit.qr.activate'
        );

    Route::get(
        '/first-aid-kit-qr/{firstAidKit}/pdf',
        [
            FirstAidKitQrAdminController::class,
            'downloadPdf',
        ]
    )
        ->name(
            'first-aid-kit.qr.download.pdf'
        );

    Route::get(
        '/chemical-qr/{chemical}',
        [
            ChemicalQrAdminController::class,
            'show',
        ]
    )
        ->name(
            'chemical.qr.admin'
        );

    Route::post(
        '/chemical-qr/{chemical}/regenerate',
        [
            ChemicalQrAdminController::class,
            'regenerate',
        ]
    )
        ->name(
            'chemical.qr.regenerate'
        );

    Route::post(
        '/chemical-qr/{chemical}/deactivate',
        [
            ChemicalQrAdminController::class,
            'deactivate',
        ]
    )
        ->name(
            'chemical.qr.deactivate'
        );

    Route::post(
        '/chemical-qr/{chemical}/activate',
        [
            ChemicalQrAdminController::class,
            'activate',
        ]
    )
        ->name(
            'chemical.qr.activate'
        );

    Route::get(
        '/chemical-qr/{chemical}/pdf',
        [
            ChemicalQrAdminController::class,
            'downloadPdf',
        ]
    )
        ->name(
            'chemical.qr.download.pdf'
        );
    /*
    |--------------------------------------------------------------------------
    | Siguran preview datoteka
    |--------------------------------------------------------------------------
    |
    | Datoteke se mogu otvoriti samo preko privremenog
    | potpisanog URL-a.
    |
    | Organizacijski korisnik smije koristiti samo URL
    | koji pripada njegovoj organizaciji.
    |
    | Superadmin može pregledavati sve priloge radi
    | administracije i korisničke podrške.
    |
    */

    Route::get(
        '/preview-file',
        function (Request $request) {
            $user = $request->user();

            abort_unless(
                $user,
                403
            );

            /*
             * Owner ID dolazi iz potpisanog URL-a.
             *
             * Kod superadmina:
             * owner = 0
             *
             * Kod organizacijskih korisnika:
             * owner = ownerId()
             */
            $ownerId = (int) $request->query(
                'owner',
                0
            );

            /*
             * Organizacijski korisnik smije koristiti
             * samo link svoje organizacije.
             *
             * Superadmin ovu provjeru preskače.
             */
            if (! $user->isSuperAdmin()) {
                $currentOwnerId = (int) $user->ownerId();

                abort_unless(
                    $currentOwnerId > 0
                    && $ownerId > 0
                    && $currentOwnerId === $ownerId,
                    403
                );
            }

            /*
             * Disk dolazi iz POTPISANOG URL-a.
             *
             * public:
             * - postojeći moduli i postojeći prilozi
             *
             * local:
             * - privatni prilozi, npr. Incidenti
             *
             * Ne dopuštamo proizvoljne Laravel diskove.
             */
            $disk = (string) $request->query(
                'disk',
                'public'
            );

            abort_unless(
                in_array(
                    $disk,
                    [
                        'public',
                        'local',
                    ],
                    true
                ),
                403
            );

            /*
             * Normalizacija putanje.
             */
            $file = str_replace(
                '\\',
                '/',
                (string) $request->query(
                    'file',
                    ''
                )
            );

            $file = ltrim(
                trim($file),
                '/'
            );

            abort_if(
                $file === '',
                404
            );

            /*
             * Zaštita od null-byte napada.
             */
            abort_if(
                str_contains(
                    $file,
                    "\0"
                ),
                403
            );

            /*
             * Zaštita od directory traversal napada:
             *
             * ../
             * /../
             * itd.
             */
            abort_if(
                preg_match(
                    '#(^|/)\.\.(/|$)#',
                    $file
                ) === 1,
                403
            );

            /*
            |--------------------------------------------------------------------------
            | Dodatna autorizacija priloga lokacija i radilišta
            |--------------------------------------------------------------------------
            |
            | Provjerava se:
            | - privatni disk
            | - pripadnost konkretnoj lokaciji
            | - vlasništvo organizacije
            | - pravo pregleda modula
            | - evidentiranost priloga u bazi
            |
            */

            $pathParts = array_values(
                array_filter(
                    explode('/', $file),
                    static fn (string $part): bool =>
                        $part !== '' && $part !== '.'
                )
            );

            /*
            |--------------------------------------------------------------------------
            | Dodatna autorizacija povijesnih priloga ispitivanja
            |--------------------------------------------------------------------------
            |
            | Provjerava se:
            | - privatni disk
            | - vlasništvo organizacije
            | - pravo pregleda odgovarajućeg modula
            | - pripadnost matičnom zapisu
            | - evidentiranost priloga u povijesti
            |
            */

            $isInspectionHistoryAttachment =
                strtolower(
                    rtrim($pathParts[0] ?? '', '. ')
                ) === 'inspection-histories';

            if ($isInspectionHistoryAttachment) {
                \App\Support\InspectionHistoryAttachment::authorizePreview(
                    $user,
                    $file,
                    $disk
                );
            }

            if (
                strtolower(
                    rtrim($pathParts[0] ?? '', '. ')
                ) === 'work-locations'
            ) {
                abort_unless(
                    $disk === 'local',
                    403
                );

                abort_unless(
                    preg_match(
                        '#\Awork-locations/([1-9][0-9]*)/([1-9][0-9]*)/attachments/[^/]+\z#',
                        $file,
                        $matches
                    ) === 1,
                    403
                );

                $workLocation =
                    \App\Models\WorkLocation::query()
                        ->whereKey((int) $matches[2])
                        ->where(
                            'user_id',
                            (int) $matches[1]
                        )
                        ->firstOrFail();

                if (! $user->isSuperAdmin()) {
                    abort_unless(
                        (int) $workLocation->user_id
                            === (int) $user->ownerId()
                        && $user->canViewModuleRecords(
                            'work_locations'
                        ),
                        403
                    );
                }

                abort_unless(
                    $workLocation->hasAttachment($file),
                    403
                );
            }
            /*
             * Koristimo samo prethodno dopušteni disk.
             */
            $filesystem = Storage::disk(
                $disk
            );

            /*
             * Datoteka mora postojati
             * na odabranom disku.
             */
            abort_unless(
                $filesystem->exists(
                    $file
                ),
                404
            );

            /*
             * Dohvaćamo stvarnu putanju datoteke.
             */
            $fullPath = $filesystem->path(
                $file
            );

            $diskRoot = realpath(
                $filesystem->path('')
            );

            $resolvedPath = realpath(
                $fullPath
            );

            /*
             * Dodatna sigurnosna provjera.
             *
             * Stvarna datoteka mora ostati unutar
             * root direktorija odabranog Laravel diska.
             */
            abort_unless(
                $diskRoot !== false
                && $resolvedPath !== false
                && (
                    $resolvedPath === $diskRoot
                    || str_starts_with(
                        $resolvedPath,
                        $diskRoot
                            . DIRECTORY_SEPARATOR
                    )
                ),
                403
            );

            $fileName = basename(
                $file
            );

            $extension = strtolower(
                pathinfo(
                    $fileName,
                    PATHINFO_EXTENSION
                )
            );

            /*
             * MIME tipovi koje aplikacija
             * standardno koristi.
             */
            $mime = match ($extension) {
                'pdf' =>
                    'application/pdf',

                'doc' =>
                    'application/msword',

                'docx' =>
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',

                'xls' =>
                    'application/vnd.ms-excel',

                'xlsx' =>
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',

                'jpg',
                'jpeg' =>
                    'image/jpeg',

                'png' =>
                    'image/png',

                'gif' =>
                    'image/gif',

                'webp' =>
                    'image/webp',

                'zip' =>
                    'application/zip',

                'rar' =>
                    'application/vnd.rar',

                default =>
                    mime_content_type(
                        $resolvedPath
                    )
                    ?: 'application/octet-stream',
            };

            /*
            * Povijesni prilog nepoznate ekstenzije
            * smije se samo preuzeti, a ne prikazivati
            * izravno u pregledniku.
            */
            if (
                $isInspectionHistoryAttachment
                && $extension === 'bin'
            ) {
                $mime = 'application/octet-stream';
            }

            /*
             * Sprječavamo ubacivanje znakova
             * koji bi mogli oštetiti HTTP zaglavlje.
             */
            $safeFileName = str_replace(
                [
                    "\r",
                    "\n",
                    '"',
                ],
                '',
                $fileName
            );

            $response =
                response()->file(
                    $resolvedPath,
                    [
                        'Content-Type' =>
                            $mime,

                        'Content-Disposition' =>
                            (
                                $isInspectionHistoryAttachment
                                && $extension === 'bin'
                                    ? 'attachment'
                                    : 'inline'
                            )
                            . '; filename="'
                            . $safeFileName
                            . '"',

                        'X-Content-Type-Options' =>
                            'nosniff',
                    ]
                );

            $response->setPrivate();

            $response->headers->set(
                'Cache-Control',
                'private, no-store, max-age=0'
            );

            return $response;
        }
    )
        ->middleware('signed:relative')
        ->name('file.preview');
});