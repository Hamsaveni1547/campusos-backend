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

    public function test_each_marks_card_is_compared_with_its_own_qualification(): void
    {
        $application = (new Application)->forceFill([
            'personal' => ['full_name' => 'Ananya Rao', 'date_of_birth' => '2008-04-12'],
            'academic' => ['education' => [
                'sslc' => ['board' => 'Karnataka Secondary Education Examination Board', 'institution' => 'Sri Vidya High School', 'register_number' => '2019 12345', 'year_of_passing' => 2022, 'score_type' => 'percentage', 'score' => '91.2'],
                'puc' => ['board' => 'Department of Pre-University Education, Karnataka', 'institution' => 'Vidya PU College', 'register_number' => 'PU-778812', 'year_of_passing' => 2024, 'score_type' => 'grade', 'score' => 'A+'],
            ]],
        ]);
        $check = app(AdmissionDocumentCheck::class);

        // The SSLC card is checked against the SSLC details, not the PUC ones.
        $sslc = $check->verdict($application, 'sslc_marks_card', [
            'kind' => 'sslc_marks_card', 'confidence' => 0.95, 'legible' => true, 'name' => 'ANANYA RAO', 'date_of_birth' => '2008-04-12',
            'board' => 'Karnataka School Examination and Assessment Board', 'institution' => 'SRI VIDYA HIGH SCHOOL', 'register_number' => '201912345',
            'year_of_passing' => 2022, 'percentage' => 88.4, 'notes' => '',
        ]);
        $this->assertSame('SSLC / 10th', $sslc['qualification']);
        $this->assertSame(['name' => true, 'date_of_birth' => true, 'board' => true, 'institution' => true, 'register_number' => true, 'year_of_passing' => true, 'score' => false], array_column($sslc['fields'], 'match', 'field'));
        $this->assertSame(['91.2', '88.4'], [$sslc['fields'][6]['typed'], $sslc['fields'][6]['read']], 'the marks mismatch shows both values');

        // The PUC card: entered as a grade, so the grade is compared; a different register number is a mismatch.
        $puc = $check->verdict($application, 'puc_marks_card', [
            'kind' => 'puc_marks_card', 'confidence' => 0.9, 'legible' => true, 'name' => 'Ananya Rao', 'board' => 'Karnataka PUC Board',
            'institution' => 'Vidya PU College', 'register_number' => 'PU-778813', 'year_of_passing' => 2024, 'grade' => 'a+', 'percentage' => 86.0, 'notes' => '',
        ]);
        $this->assertSame('PUC / 12th', $puc['qualification']);
        $this->assertSame(['Grade', 'A+', 'a+', true], [$puc['fields'][6]['label'], $puc['fields'][6]['typed'], $puc['fields'][6]['read'], $puc['fields'][6]['match']]);
        $this->assertSame(false, array_column($puc['fields'], 'match', 'field')['register_number']);
        $this->assertSame(1, $puc['mismatches']);
    }
}
