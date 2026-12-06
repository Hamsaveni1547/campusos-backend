<?php

namespace App\Shared\Documents;

use App\Modules\Institution\Models\Institution;
use App\Shared\Files\FileStorage;
use App\Shared\Tenancy\CurrentInstitution;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders an official document as a PDF (dompdf, no external service) and records a verification code
 * printed on it. Re-downloading the same document keeps the same code.
 */
class DocumentPdf
{
    public function __construct(private CurrentInstitution $institution, private FileStorage $files) {}

    /**
     * @param  string  $type  receipt|payslip|hall_ticket|grade_card
     * @param  string  $reference  the record's id (ULID), unique per type
     * @param  array<string, mixed>  $data  passed to the Blade view
     * @param  array<string, string|int|float|null>  $summary  shown on the public verify page (no sensitive data)
     * @param  bool  $inline  open in the browser (to print) instead of downloading
     * @param  string  $orientation  portrait|landscape (A4)
     */
    public function download(string $type, string $reference, string $title, string $issuedTo, string $view, array $data, array $summary, string $filename, bool $inline = false, string $orientation = 'portrait'): Response
    {
        $code = $this->verificationCode($type, $reference, $title, $issuedTo, $summary);
        $institution = $this->institution->require();

        $pdf = Pdf::loadView($view, [
            ...$data,
            'institution' => $institution,
            'logo' => $this->logo($institution),
            'documentTitle' => $title,
            'verificationCode' => $code,
            'verifyUrl' => rtrim((string) config('campusos.frontend_url'), '/').'/verify/'.$code,
        ])->setPaper('a4', $orientation)->setOption('isFontSubsettingEnabled', true);

        return $inline ? $pdf->stream(Str::slug($filename).'.pdf') : $pdf->download(Str::slug($filename).'.pdf');
    }

    /**
     * The college logo as a data URI for the letterhead, or null when there is none (or it cannot be read).
     */
    private function logo(Institution $institution): ?string
    {
        if ($institution->logo === null) {
            return null;
        }

        try {
            return 'data:'.$institution->logo->mime_type.';base64,'.base64_encode($this->files->contents($institution->logo));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, string|int|float|null>  $summary
     */
    private function verificationCode(string $type, string $reference, string $title, string $issuedTo, array $summary): string
    {
        $institutionId = $this->institution->require()->id;
        $existing = DB::table('document_verifications')->where('institution_id', $institutionId)->where('type', $type)->where('reference', $reference)->first();

        if ($existing !== null) {
            DB::table('document_verifications')->where('id', $existing->id)->update(['title' => $title, 'issued_to' => $issuedTo, 'summary' => json_encode($summary), 'updated_at' => now()]);

            return (string) $existing->code;
        }

        do {
            $code = strtoupper(Str::random(4).'-'.Str::random(4));
        } while (DB::table('document_verifications')->where('code', $code)->exists());

        DB::table('document_verifications')->insert([
            'code' => $code, 'institution_id' => $institutionId, 'type' => $type, 'reference' => $reference, 'title' => $title,
            'issued_to' => $issuedTo, 'summary' => json_encode($summary), 'issued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $code;
    }
}
