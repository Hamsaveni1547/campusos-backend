<?php

namespace Tests\Unit\AI;

use App\Modules\Admissions\Models\Application;
use App\Modules\AI\Services\AdmissionDocumentCheck;
use Tests\TestCase;

class AdmissionDocumentCheckTest extends TestCase
{
    private function application(): Application
    {
        return (new Application)->forceFill([
            'personal' => ['full_name' => 'Ananya Rao', 'date_of_birth' => '2008-04-12'],
            'academic' => ['board' => 'Karnataka Secondary Education Examination Board', 'year_of_passing' => 2024, 'percentage' => 91.2],
        ]);
    }

    public function test_requested_document_codes_map_to_kinds(): void
    {
        $this->assertSame('sslc_marks_card', AdmissionDocumentCheck::expectedKind('sslc_marks_card'));
        $this->assertSame('sslc_marks_card', AdmissionDocumentCheck::expectedKind('10th_marks'));
        $this->assertSame('puc_marks_card', AdmissionDocumentCheck::expectedKind('puc_marks_card'));
        $this->assertSame('transfer_certificate', AdmissionDocumentCheck::expectedKind('tc'));
        $this->assertSame('aadhaar', AdmissionDocumentCheck::expectedKind('aadhar_card'));
        $this->assertNull(AdmissionDocumentCheck::expectedKind('sports_quota_letter'));
    }

    public function test_a_wrong_document_is_named_and_not_compared_field_by_field(): void
    {
        $result = app(AdmissionDocumentCheck::class)->verdict($this->application(), 'sslc_marks_card', [
            'kind' => 'aadhaar', 'confidence' => 0.94, 'legible' => true, 'name' => 'Someone Else', 'notes' => '',
        ]);

        $this->assertSame('wrong_document', $result['status']);
        $this->assertSame('This looks like the Aadhaar card, not the SSLC / 10th marks card. Please upload the SSLC / 10th marks card.', $result['message']);
        $this->assertSame([], $result['fields'], 'no misleading name or board mismatch');
        $this->assertSame(0, $result['mismatches']);
    }

    public function test_the_right_document_compares_only_its_own_fields(): void
    {
        $check = app(AdmissionDocumentCheck::class);
        $marks = $check->verdict($this->application(), 'sslc_marks_card', [
            'kind' => 'sslc_marks_card', 'confidence' => 0.9, 'legible' => true, 'name' => 'RAO ANANYA', 'date_of_birth' => '2008-04-12',
            'board' => 'Karnataka School Examination and Assessment Board', 'year_of_passing' => 2023, 'percentage' => 91.0, 'notes' => '',
        ]);
        $this->assertSame('checked', $marks['status']);
        $this->assertSame(['name' => true, 'date_of_birth' => true, 'board' => true, 'year_of_passing' => false, 'percentage' => true, 'register_number' => null], array_column($marks['fields'], 'match', 'field'));
        $this->assertSame(1, $marks['mismatches']);

        $aadhaar = $check->verdict($this->application(), 'aadhaar', ['kind' => 'aadhaar', 'confidence' => 0.9, 'legible' => true, 'name' => 'Ananya Rao', 'notes' => '']);
        $this->assertSame(['name', 'date_of_birth'], array_column($aadhaar['fields'], 'field'), 'an ID card has no board or marks');

        $blurred = $check->verdict($this->application(), 'sslc_marks_card', ['kind' => 'other', 'confidence' => 0.2, 'legible' => false, 'notes' => 'Blurred']);
        $this->assertSame('unreadable', $blurred['status']);
    }
}
