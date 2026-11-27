
{{-- Pregled fotografije iz nalaza nadzora prije kreiranja zapažanja. --}}

@if (
    $this instanceof \App\Filament\Resources\Observations\Pages\CreateObservation
    && filled($this->validatedInspectionFindingId)
    && blank($get('picture_path'))
    && blank($get('camera_picture'))
)
    <div style="width: 100%;">

        <div
            style="
                font-size: 14px;
                font-weight: 600;
                margin-bottom: 8px;
            "
        >
            Fotografija iz nalaza nadzora
        </div>

        <div
            style="
                width: 100%;
                max-width: 520px;
                height: 240px;
                background-color: #111111;
                border-radius: 8px;
                overflow: hidden;
                border: 1px solid #444444;
            "
        >
            <a
                href="{{ route('inspections.findings.photo.preview', [
                    'finding' => $this->validatedInspectionFindingId,
                ]) }}"
                target="_blank"
                rel="noopener noreferrer"
                title="Otvori fotografiju u punoj veličini"
                style="
                    display: flex;
                    width: 100%;
                    height: 100%;
                    align-items: center;
                    justify-content: center;
                "
            >
                <img
                    src="{{ route('inspections.findings.photo.preview', [
                        'finding' => $this->validatedInspectionFindingId,
                    ]) }}"
                    alt="Fotografija iz nalaza nadzora"
                    loading="lazy"
                    style="
                        display: block;
                        max-width: 100%;
                        max-height: 100%;
                        width: auto;
                        height: auto;
                        object-fit: contain;
                    "
                >
            </a>
        </div>

        <p
            style="
                font-size: 12px;
                color: #777777;
                margin-top: 8px;
                max-width: 520px;
            "
        >
            Fotografija će se automatski prenijeti prilikom spremanja zapažanja.
            Ako dodate svoju fotografiju, ona će imati prednost.
        </p>

    </div>
@endif

