<?php

namespace App\Http\Controllers\PublicQr;

use App\Http\Controllers\Controller;
use App\Models\DocumentationItem;
use App\Models\QrCode;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentationQrController extends Controller
{
    public function show(
        string $token
    ) {
        $qrCode =
            $this->findQr(
                $token
            );

        /** @var DocumentationItem|null $documentationItem */
        $documentationItem =
            DocumentationItem::query()
                ->whereKey(
                    $qrCode->qrable_id
                )
                ->first();

        abort_unless(
            $documentationItem,
            404,
            'Dokumentacija nije dostupna.'
        );

        /*
         * QR mora pripadati istoj organizaciji
         * kao i dokumentacija.
         *
         * Legacy NULL-owner dokumentacija ne smije
         * biti dostupna preko javnog QR koda.
         */
        $ownerId =
            (int) $documentationItem->user_id;

        abort_unless(
            $ownerId > 0
            && $qrCode->owner_id !== null
            && (int) $qrCode->owner_id
                === $ownerId,
            404
        );

        $qrCode->recordScan();

        return view(
            'public.qr.documentation',
            compact(
                'documentationItem',
                'qrCode'
            )
        );
    }

    public function attachment(
        string $token,
        int $index
    ): StreamedResponse {
        $qrCode =
            $this->findQr(
                $token
            );

        /** @var DocumentationItem|null $documentationItem */
        $documentationItem =
            DocumentationItem::query()
                ->whereKey(
                    $qrCode->qrable_id
                )
                ->first();

        abort_unless(
            $documentationItem,
            404
        );

        /*
         * QR mora pripadati istoj organizaciji
         * kao i dokumentacija.
         *
         * Legacy NULL-owner dokumentacija ne smije
         * biti dostupna preko javnog QR koda.
         */
        $ownerId =
            (int) $documentationItem->user_id;

        abort_unless(
            $ownerId > 0
            && $qrCode->owner_id !== null
            && (int) $qrCode->owner_id
                === $ownerId,
            404
        );

        $files =
            is_array(
                $documentationItem->prilozi
            )
                ? array_values(
                    $documentationItem->prilozi
                )
                : [];

        abort_unless(
            array_key_exists(
                $index,
                $files
            ),
            404
        );

        $path =
            $files[$index];

        abort_unless(
            DocumentationItem::isSafeAttachmentPath(
                $path,
                $ownerId
            ),
            404
        );

        $path =
            ltrim(
                str_replace(
                    '\\',
                    '/',
                    trim($path)
                ),
                '/'
            );

        $disk =
            Storage::disk(
                'local'
            );

        abort_unless(
            $disk->exists(
                $path
            ),
            404
        );

        $filename =
            str_replace(
                [
                    "\r",
                    "\n",
                    '"',
                ],
                '',
                basename(
                    $path
                )
            );

        return $disk->response(
            $path,
            $filename,
            [
                'Content-Disposition' =>
                    'inline',

                'X-Content-Type-Options' =>
                    'nosniff',

                'Cache-Control' =>
                    'private, no-store, max-age=0',
            ]
        );
    }

    protected function findQr(
        string $token
    ): QrCode {
        $token =
            trim(
                $token
            );

        abort_unless(
            preg_match(
                '/^[A-Za-z0-9]{64}$/',
                $token
            ) === 1,
            404
        );

        return QrCode::query()
            ->where(
                'token',
                $token
            )
            ->where(
                'type',
                'documentation'
            )
            ->where(
                'is_active',
                true
            )
            ->where(
                'qrable_type',
                DocumentationItem::class
            )
            ->firstOrFail();
    }
}