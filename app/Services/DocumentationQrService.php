<?php

namespace App\Services;

use App\Models\DocumentationItem;
use App\Models\QrCode;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Auth;

class DocumentationQrService
{
    public function getOrCreate(
        DocumentationItem $documentationItem,
        ?User $actor = null
    ): QrCode {
        $actor ??=
            Auth::user();

        abort_unless(
            $actor,
            403
        );

        $ownerId =
            (int) $documentationItem->user_id;

        /*
         * Legacy NULL-owner dokumentacija ne smije
         * dobiti javni QR kod.
         */
        abort_unless(
            $ownerId > 0,
            404,
            'Dokumentacija bez organizacije nema QR kod.'
        );

        /*
         * Druga organizacija dobiva 404.
         */
        if (
            ! $actor->isSuperAdmin()
            && (int) $actor->ownerId()
                !== $ownerId
        ) {
            abort(404);
        }

        $qrCode =
            QrCode::query()
                ->firstOrCreate(
                    [
                        'type' =>
                            'documentation',

                        'qrable_type' =>
                            DocumentationItem::class,

                        'qrable_id' =>
                            $documentationItem->getKey(),
                    ],
                    [
                        'owner_id' =>
                            $ownerId,

                        'created_by' =>
                            $actor->id,

                        'name' =>
                            $this->qrName(
                                $documentationItem
                            ),

                        'is_active' =>
                            true,
                    ]
                );

        /*
         * Postojeći QR nikada ne smije biti vezan
         * uz drugog ownera.
         */
        abort_unless(
            (int) $qrCode->owner_id
                === $ownerId,
            409,
            'QR kod nije usklađen s organizacijom dokumentacije.'
        );

        return $qrCode;
    }

    public function publicUrl(
        QrCode $qrCode
    ): string {
        $this->assertDocumentationQr(
            $qrCode
        );

        return route(
            'public.documentation.show',
            [
                'token' =>
                    $qrCode->token,
            ]
        );
    }

    public function svg(
        QrCode $qrCode,
        int $size = 500
    ): string {
        $this->assertDocumentationQr(
            $qrCode
        );

        /*
         * Sprječavamo nerazumno velike SVG renderere.
         */
        $size =
            max(
                100,
                min(
                    $size,
                    2000
                )
            );

        $renderer =
            new ImageRenderer(
                new RendererStyle(
                    $size,
                    4
                ),
                new SvgImageBackEnd()
            );

        $writer =
            new Writer(
                $renderer
            );

        return $writer->writeString(
            $this->publicUrl(
                $qrCode
            )
        );
    }

    public function qrName(
        DocumentationItem $documentationItem
    ): string {
        $name =
            trim(
                (string) $documentationItem->naziv
            );

        if (
            filled(
                $documentationItem->tvrtka
            )
        ) {
            return
                $name
                . ' - '
                . trim(
                    (string) $documentationItem->tvrtka
                );
        }

        return $name;
    }

    public function regenerate(
        QrCode $qrCode
    ): QrCode {
        $this->assertDocumentationQr(
            $qrCode
        );

        $qrCode->forceFill([
            'token' =>
                QrCode::generateUniqueToken(),

            'is_active' =>
                true,

            'scan_count' =>
                0,

            'last_scanned_at' =>
                null,
        ])->save();

        return $qrCode->refresh();
    }

    public function deactivate(
        QrCode $qrCode
    ): void {
        $this->assertDocumentationQr(
            $qrCode
        );

        $qrCode->update([
            'is_active' =>
                false,
        ]);
    }

    public function activate(
        QrCode $qrCode
    ): void {
        $this->assertDocumentationQr(
            $qrCode
        );

        $qrCode->update([
            'is_active' =>
                true,
        ]);
    }

    protected function assertDocumentationQr(
        QrCode $qrCode
    ): void {
        abort_unless(
            $qrCode->type
                === 'documentation'
            && $qrCode->qrable_type
                === DocumentationItem::class
            && (int) $qrCode->qrable_id > 0,
            409,
            'Neispravan Documentation QR zapis.'
        );

        $documentationItem =
            DocumentationItem::query()
                ->whereKey(
                    $qrCode->qrable_id
                )
                ->first();

        abort_unless(
            $documentationItem,
            409,
            'Documentation zapis za QR kod više ne postoji.'
        );

        $ownerId =
            (int) $documentationItem->user_id;

        abort_unless(
            $ownerId > 0
            && $qrCode->owner_id !== null
            && (int) $qrCode->owner_id
                === $ownerId,
            409,
            'QR kod nije usklađen s organizacijom dokumentacije.'
        );
    }
}
